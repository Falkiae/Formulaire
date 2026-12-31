<?php

declare(strict_types=1);

namespace Keepnew\Brevo;

use Keepnew\Core\Database;
use Keepnew\Notification\ClientMute;
use Keepnew\Notification\NotificationListener;
use Keepnew\Support\Clock;
use Keepnew\Support\Phone;
use Keepnew\Support\SchemaStatus;

/**
 * Synchronisation sortante vers Brevo.
 *
 * Rien n'est envoyé pendant une réservation : chaque changement ajoute une
 * ligne à `brevo_sync_queue`, que le cron expédie (et réessaie en cas de
 * panne, avec un délai croissant). Une réservation ne dépend donc jamais de la
 * disponibilité de Brevo.
 *
 *   - Fiches contacts : recalculées en entier (ContactProfile) pour chaque
 *     client dont une commande, un rendez-vous ou la fiche a changé depuis le
 *     dernier passage (curseur `brevo.sync_cursor`) — aucun chemin de code
 *     n'a besoin d'y penser.
 *   - Événements : un par message client (réservation confirmée, déplacée,
 *     prestation terminée…), plus `panier_abandonne` et `relance_prestation`,
 *     pour déclencher les scénarios Brevo.
 */
final class BrevoSync implements NotificationListener
{
    /** Événements de l'application → événements Brevo. */
    public const EVENTS = [
        'booking_created' => 'demande_recue',
        'booking_confirmed' => 'reservation_confirmee',
        'booking_rescheduled' => 'rendez_vous_deplace',
        'booking_cancelled' => 'reservation_annulee',
        'job_completed' => 'prestation_terminee',
        'review_request' => 'avis_demande',
        'cart_abandoned' => 'panier_abandonne',
    ];
    public const REBOOK_EVENT = 'relance_prestation';

    private const MAX_ATTEMPTS = 8;

    public function __construct(
        private readonly Database $db,
        private readonly BrevoClient $client,
        private readonly ContactProfile $profiles,
        private readonly string $webhookUrl,
    ) {
    }

    public function enabled(): bool
    {
        return $this->client->configured() && $this->setting('brevo.sync_enabled') === '1';
    }

    // ------------------------------------------------------------------
    //  Mise en file
    // ------------------------------------------------------------------

    /** Client supprimé : son contact part aussi de Brevo, à la prochaine tâche planifiée. */
    public function enqueueDelete(string $email): void
    {
        if (!$this->enabled() || $email === '' || self::isDemoEmail($email) || $this->sharedByLiveCustomer($email)) {
            return;
        }
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $this->db->run('DELETE FROM brevo_sync_queue WHERE email = :e', ['e' => $email]);
        $this->db->insert('brevo_sync_queue', ['kind' => 'delete', 'customer_id' => null, 'email' => $email, 'next_attempt_at' => $now, 'created_at' => $now]);
    }

    /**
     * Qui entre dans Brevo : les vrais clients qui ont une adresse e-mail. Il
     * faut au moins une réservation, un abonnement, une commande de tapis ou une
     * facture ici, ou avoir été client avant la plateforme (`past_client`). Un
     * contact qui n'est jamais venu n'y entre pas (RGPD). `c` = customers.
     */
    private function eligible(): string
    {
        return "c.anonymized_at IS NULL AND c.email LIKE '%_@_%' AND c.email NOT LIKE '%@demo.invalid'
            AND (EXISTS (SELECT 1 FROM bookings eb WHERE eb.customer_id = c.id AND eb.reference NOT LIKE 'KN-DEMO-%')
              OR EXISTS (SELECT 1 FROM subscriptions es WHERE es.customer_id = c.id)
              OR EXISTS (SELECT 1 FROM rug_orders er WHERE er.customer_id = c.id)
              OR EXISTS (SELECT 1 FROM invoices ei WHERE ei.customer_id = c.id)"
            . (SchemaStatus::hasColumn($this->db, 'customers', 'past_client') ? ' OR c.past_client = 1' : '') . ')';
    }

    /**
     * Pour la page Lancement : combien de clients dans Brevo, combien restent à
     * transmettre, et qui reste dehors.
     *
     * @return array{enabled:bool, clients:int, waiting:int, refused:int, never:int, no_email:int}
     */
    public function launchState(): array
    {
        $on = $this->enabled();
        $count = fn (string $where): int => (int) $this->db->scalar("SELECT COUNT(*) FROM customers c WHERE {$where}");
        $clients = $count($this->eligible());
        // Dernière ligne de la file pour chaque client : c'est elle qui compte.
        $queue = $on ? $this->db->select(
            "SELECT q.status, COUNT(*) AS n FROM brevo_sync_queue q
               JOIN (SELECT MAX(id) AS id FROM brevo_sync_queue WHERE kind = 'contact' GROUP BY customer_id) last ON last.id = q.id
              WHERE q.status IN ('queued', 'failed') GROUP BY q.status",
        ) : [];
        $queue = array_column($queue, 'n', 'status');

        return [
            'enabled' => $on,
            'clients' => $clients,
            'waiting' => (int) ($queue['queued'] ?? 0),
            'refused' => (int) ($queue['failed'] ?? 0),
            'never' => $count("c.anonymized_at IS NULL AND c.email LIKE '%_@_%' AND c.email NOT LIKE '%@demo.invalid'") - $clients,
            'no_email' => $count("c.anonymized_at IS NULL AND c.email NOT LIKE '%_@_%'"),
        ];
    }

    public function enqueueContact(int $customerId): void
    {
        $email = $this->db->scalar('SELECT c.email FROM customers c WHERE c.id = :id AND ' . $this->eligible(), ['id' => $customerId]);
        if ($email === null) {
            return;
        }
        $already = $this->db->scalar(
            "SELECT COUNT(*) FROM brevo_sync_queue WHERE kind = 'contact' AND customer_id = :c AND status = 'queued'",
            ['c' => $customerId],
        );
        if ((int) $already > 0) {
            return;
        }
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $this->db->insert('brevo_sync_queue', [
            'kind' => 'contact', 'customer_id' => $customerId, 'email' => (string) $email,
            // Heures écrites en UTC par l'application : le DEFAULT
            // CURRENT_TIMESTAMP de la colonne suit l'heure du serveur MySQL
            // (Paris chez OVH), ce qui retardait l'envoi d'une heure.
            'next_attempt_at' => $now, 'created_at' => $now,
        ]);
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $contactProperties champs de fiche à poser en même temps (prospect)
     */
    public function enqueueEvent(?int $customerId, string $email, string $event, array $properties, array $contactProperties = []): void
    {
        if (self::isDemoEmail($email)) {
            return; // adresse de démonstration : jamais de fiche chez Brevo
        }
        if (\Keepnew\Notification\TestMode::isActive($this->db)) {
            return; // mode test : un événement Brevo peut déclencher un e-mail au client
        }
        $this->db->insert('brevo_sync_queue', [
            'kind' => 'event',
            'customer_id' => $customerId,
            'email' => mb_strtolower(trim($email)),
            'event_name' => $event,
            'payload' => json_encode(['properties' => $properties, 'contact' => $contactProperties, 'at' => Clock::nowUtc()->format(DATE_ATOM)], JSON_UNESCAPED_UNICODE),
            'next_attempt_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
            'created_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
        ]);
    }

    /** NotificationListener : un message client part → un événement Brevo. */
    public function onBookingEvent(string $eventKey, int $bookingId): void
    {
        if (!$this->enabled() || !isset(self::EVENTS[$eventKey])) {
            return;
        }
        $b = $this->db->selectOne(
            'SELECT b.id, b.reference, b.status, b.total_cents, b.customer_id, c.email
               FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE b.id = :id',
            ['id' => $bookingId],
        );
        if ($b === null || str_starts_with((string) $b['reference'], 'KN-DEMO-')) {
            return;
        }
        // Notifications coupées pour ce rendez-vous : aucun événement, il
        // pourrait déclencher un e-mail. La fiche du contact suit quand même.
        if (ClientMute::booking($this->db, $bookingId)) {
            $this->enqueueContact((int) $b['customer_id']);

            return;
        }
        $items = $this->db->select(
            'SELECT bi.label_snapshot, bi.mode, s.category_id FROM booking_items bi
               LEFT JOIN services s ON s.id = bi.service_id WHERE bi.booking_id = :b ORDER BY bi.id',
            ['b' => $bookingId],
        );
        $categories = $this->profiles->categories();
        $codes = [];
        foreach ($items as $it) {
            if ($it['category_id'] !== null && isset($categories[(int) $it['category_id']])) {
                $codes[] = $categories[(int) $it['category_id']]['code'];
            }
        }
        $start = $this->db->scalar(
            "SELECT MIN(scheduled_start) FROM jobs WHERE booking_id = :b AND status <> 'cancelled' AND scheduled_start IS NOT NULL",
            ['b' => $bookingId],
        );

        $this->enqueueEvent((int) $b['customer_id'], (string) $b['email'], self::EVENTS[$eventKey], [
            'reference' => $b['reference'],
            'montant' => round(((int) $b['total_cents']) / 100, 2),
            'categories' => implode(',', array_values(array_unique($codes))),
            'prestations' => mb_substr(implode(', ', array_map(static fn (array $i): string => (string) $i['label_snapshot'], $items)), 0, 500),
            'mode' => ($items[0]['mode'] ?? '') === 'workshop' ? 'atelier' : 'domicile',
            'date_rdv' => $start !== null ? (new \DateTimeImmutable((string) $start, new \DateTimeZone('UTC')))->format(DATE_ATOM) : '',
        ]);
        // La fiche suit (statut, prochain rendez-vous…) : le curseur la
        // reprendrait au prochain passage, autant la placer tout de suite.
        $this->enqueueContact((int) $b['customer_id']);
    }

    /**
     * NotificationListener : panier abandonné.
     *
     * Seulement pour quelqu'un qui est déjà client. Un prospect (personne qui
     * n'a jamais réservé) n'entre jamais dans Brevo : sa relance part comme un
     * e-mail ponctuel, sans fiche contact, pour qu'il ne puisse recevoir
     * aucune campagne, et ses coordonnées sont effacées peu après (RGPD,
     * CartService::forgetStaleContacts).
     */
    public function onCartEvent(string $eventKey, int $cartId, array $context): void
    {
        if (!$this->enabled() || $eventKey !== 'cart_abandoned') {
            return;
        }
        $email = (string) ($context['customer']['email'] ?? '');
        if ($email === '') {
            return;
        }
        $customerId = $this->db->scalar(
            'SELECT c.id FROM customers c WHERE c.email = :e AND ' . $this->eligible() . ' ORDER BY c.id DESC LIMIT 1',
            ['e' => $email],
        );
        if ($customerId === null) {
            return;
        }
        $this->enqueueEvent((int) $customerId, $email, self::EVENTS['cart_abandoned'], [
            'prestations' => (string) ($context['cart']['services'] ?? ''),
            'montant' => (string) ($context['cart']['total'] ?? ''),
            'lien_reprise' => (string) ($context['cart']['resume_url'] ?? ''),
        ]);
    }

    /**
     * Met en file la fiche de chaque client dont quelque chose a changé
     * depuis le dernier passage.
     */
    public function collectChanges(): int
    {
        // Horloge de la base, pas celle de l'application : updated_at est
        // rempli par MySQL (ON UPDATE CURRENT_TIMESTAMP), à son heure locale.
        $now = (string) $this->db->scalar('SELECT NOW()');
        $cursor = $this->setting('brevo.sync_cursor');
        if ($cursor === '') {
            // Premier passage : rien d'ancien (la synchronisation complète se
            // lance explicitement depuis Admin → Brevo).
            $this->saveSetting('brevo.sync_cursor', $now);

            return 0;
        }
        // Fenêtre [curseur, maintenant[ : une modification faite pendant la
        // seconde en cours sera prise au passage suivant, une seule fois.
        $ids = $this->db->select(
            "SELECT DISTINCT b.customer_id AS id FROM bookings b WHERE b.updated_at >= :c AND b.updated_at < :now AND b.reference NOT LIKE 'KN-DEMO-%'
             UNION SELECT DISTINCT b.customer_id FROM jobs j JOIN bookings b ON b.id = j.booking_id WHERE j.updated_at >= :c AND j.updated_at < :now AND b.reference NOT LIKE 'KN-DEMO-%'
             UNION SELECT id FROM customers WHERE updated_at >= :c AND updated_at < :now AND anonymized_at IS NULL AND email NOT LIKE '%@demo.invalid'",
            ['c' => $cursor, 'now' => $now],
        );
        foreach ($ids as $row) {
            $this->enqueueContact((int) $row['id']);
        }
        $this->saveSetting('brevo.sync_cursor', $now);

        return count($ids);
    }

    /** Synchronisation complète des clients existants (bouton de l'admin). */
    public function backfill(): int
    {
        $ids = $this->db->select(
            'SELECT c.id FROM customers c WHERE ' . $this->eligible(),
        );
        foreach ($ids as $row) {
            $this->enqueueContact((int) $row['id']);
        }

        return count($ids);
    }

    /**
     * Signale à Brevo les clients dont le délai de relance d'une catégorie
     * est atteint (événement `relance_prestation`), une seule fois par
     * prestation. Pas de signal si un rendez-vous dans la même catégorie est
     * déjà prévu ou demandé : on ne relance pas quelqu'un qui a déjà réservé.
     */
    public function signalRebookings(?\DateTimeImmutable $today = null): int
    {
        $today ??= Clock::nowUtc();
        $categories = $this->profiles->categories();
        $count = 0;
        foreach ($this->db->select(
            "SELECT b.customer_id, s.category_id, DATE(MAX(j.scheduled_start)) AS last_done, c.email, sc.rebook_after_days
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               JOIN booking_items bi ON bi.job_id = j.id
               JOIN services s ON s.id = bi.service_id
               JOIN service_categories sc ON sc.id = s.category_id
              WHERE j.status = 'completed' AND sc.rebook_after_days > 0
                AND c.anonymized_at IS NULL AND c.email NOT LIKE '%@demo.invalid' AND b.reference NOT LIKE 'KN-DEMO-%'
              GROUP BY b.customer_id, s.category_id, c.email, sc.rebook_after_days
             HAVING DATE_ADD(MAX(j.scheduled_start), INTERVAL sc.rebook_after_days DAY) <= :today
                AND MAX(j.scheduled_start) >= :oldest
                AND DATE_ADD(MAX(j.scheduled_start), INTERVAL sc.rebook_after_days DAY) >= :since
              LIMIT 200",
            [
                'today' => $today->format('Y-m-d 23:59:59'),
                // Échéance tombée avant la reprise des envois : pas rattrapée.
                'since' => \Keepnew\Notification\SendingPause::notBefore($this->db, '1970-01-01 00:00:00'),
                // Au-delà de deux ans, ce n'est plus une relance mais une réactivation.
                'oldest' => $today->modify('-730 days')->format('Y-m-d'),
            ],
        ) as $row) {
            $cat = $categories[(int) $row['category_id']] ?? null;
            if ($cat === null) {
                continue;
            }
            $done = $this->db->scalar(
                'SELECT COUNT(*) FROM brevo_rebook_signals WHERE customer_id = :c AND category_id = :k AND last_service_on = :d',
                ['c' => (int) $row['customer_id'], 'k' => (int) $row['category_id'], 'd' => $row['last_done']],
            );
            if ((int) $done > 0) {
                continue;
            }
            // Notifications coupées pour ce dernier rendez-vous : pas de relance.
            if (ClientMute::enabled($this->db) && $this->db->scalar(
                "SELECT 1 FROM jobs j JOIN bookings b ON b.id = j.booking_id JOIN booking_items bi ON bi.job_id = j.id JOIN services s ON s.id = bi.service_id
                  WHERE b.customer_id = :c AND s.category_id = :k AND j.status = 'completed' AND DATE(j.scheduled_start) = :d AND b.notify_client = 0 LIMIT 1",
                ['c' => (int) $row['customer_id'], 'k' => (int) $row['category_id'], 'd' => $row['last_done']],
            ) !== null) {
                continue;
            }
            $upcoming = $this->db->scalar(
                "SELECT COUNT(*) FROM bookings b
                   JOIN booking_items bi ON bi.booking_id = b.id
                   JOIN services s ON s.id = bi.service_id
                  WHERE b.customer_id = :c AND s.category_id = :k AND b.status IN ('pending','confirmed','in_progress')",
                ['c' => (int) $row['customer_id'], 'k' => (int) $row['category_id']],
            );
            $this->db->insert('brevo_rebook_signals', [
                'customer_id' => (int) $row['customer_id'],
                'category_id' => (int) $row['category_id'],
                'last_service_on' => $row['last_done'],
            ]);
            if ((int) $upcoming > 0) {
                continue;
            }
            $this->enqueueEvent((int) $row['customer_id'], (string) $row['email'], self::REBOOK_EVENT, [
                'categorie' => $cat['code'],
                'categorie_nom' => $cat['name'],
                'derniere_prestation' => (string) $row['last_done'],
                'delai_jours' => (int) $row['rebook_after_days'],
            ]);
            $count++;
        }

        return $count;
    }

    // ------------------------------------------------------------------
    //  Envoi
    // ------------------------------------------------------------------

    /**
     * Expédie ce qui est dû. Renvoie [envoyés, échecs].
     *
     * @return array{0:int, 1:int}
     */
    public function process(int $limit = 100): array
    {
        if (\Keepnew\Notification\TestMode::isActive($this->db)) {
            return [0, 0]; // mode test : rien ne part vers Brevo, la file attend
        }
        $rows = $this->db->select(
            "SELECT * FROM brevo_sync_queue WHERE status = 'queued' AND next_attempt_at <= UTC_TIMESTAMP()
              ORDER BY FIELD(kind, 'contact', 'event', 'delete'), id LIMIT {$limit}",
        );
        $sent = 0;
        $failed = 0;
        $names = $rows !== [] ? $this->nameAttributes() : ['first' => 'PRENOM', 'last' => 'NOM'];
        $listId = (int) $this->setting('brevo.list_id');
        foreach ($rows as $row) {
            try {
                match ($row['kind']) {
                    'contact' => $this->pushContact((int) $row['customer_id'], $names, $listId),
                    'event' => $this->pushEvent($row),
                    'delete' => $this->dropContact((string) $row['email']),
                    default => null,
                };
                $this->db->run(
                    "UPDATE brevo_sync_queue SET status = 'done', done_at = UTC_TIMESTAMP(), attempts = attempts + 1, last_error = NULL WHERE id = :id",
                    ['id' => (int) $row['id']],
                );
                $sent++;
            } catch (BrevoException $e) {
                $failed++;
                $attempts = (int) $row['attempts'] + 1;
                $final = !$e->retryable() || $attempts >= self::MAX_ATTEMPTS;
                $this->db->run(
                    'UPDATE brevo_sync_queue SET status = :s, attempts = :a, last_error = :e,
                            next_attempt_at = :next WHERE id = :id',
                    [
                        's' => $final ? 'failed' : 'queued',
                        'a' => $attempts,
                        'e' => mb_substr($e->getMessage(), 0, 255),
                        // 2, 4, 8… minutes, plafonné à 6 h.
                        'next' => Clock::nowUtc()->modify('+' . min(360, 2 ** $attempts) . ' minutes')->format('Y-m-d H:i:s'),
                        'id' => (int) $row['id'],
                    ],
                );
                // Clé refusée ou quota atteint : inutile de vider la file contre un mur.
                if ($e->status === 401 || $e->status === 429) {
                    break;
                }
            }
        }

        return [$sent, $failed];
    }

    /**
     * @param array{first:string, last:string} $names
     */
    private function pushContact(int $customerId, array $names, int $listId): void
    {
        $profile = $this->profiles->forCustomer($customerId, $names);
        $ok = $this->db->selectOne('SELECT c.unsubscribed_at FROM customers c WHERE c.id = :id AND ' . $this->eligible(), ['id' => $customerId]);
        if ($profile === null || $ok === null) {
            return; // jamais client, anonymisé, démonstration ou supprimé : rien à envoyer
        }
        $body = ['email' => $profile['email'], 'attributes' => $profile['attributes'], 'updateEnabled' => true];
        // Désinscrit ici (« Ne plus recevoir ces e-mails ») : plus aucune campagne
        // chez Brevo non plus. Jamais l'inverse : une désinscription faite chez
        // Brevo n'est pas annulée. Les e-mails de rendez-vous partent toujours.
        if ($ok['unsubscribed_at'] !== null) {
            $body['emailBlacklisted'] = true;
        }
        if ($listId > 0) {
            $body['listIds'] = [$listId];
        }
        try {
            $this->client->post('/contacts', $body);
        } catch (BrevoException $e) {
            // Un même numéro sur deux fiches (couple, entreprise) : Brevo
            // refuse le doublon de SMS. La fiche part sans le numéro plutôt
            // que pas du tout.
            if ($e->status === 400 && isset($body['attributes']['SMS']) && stripos($e->getMessage(), 'sms') !== false) {
                unset($body['attributes']['SMS']);
                $this->client->post('/contacts', $body);

                return;
            }
            throw $e;
        }
    }

    /** Contact retiré de Brevo ; absent de Brevo (404) : c'est déjà fait. */
    private function dropContact(string $email): void
    {
        if (!$this->sharedByLiveCustomer($email)) {
            try {
                $this->client->delete('/contacts/' . rawurlencode($email));
            } catch (BrevoException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
            }
        }
        // L'adresse d'un client supprimé ne reste pas dans la file.
        $this->db->run('DELETE FROM brevo_sync_queue WHERE email = :e AND customer_id IS NULL', ['e' => $email]);
    }

    private function sharedByLiveCustomer(string $email): bool
    {
        return $this->db->scalar('SELECT 1 FROM customers WHERE email = :e AND anonymized_at IS NULL LIMIT 1', ['e' => $email]) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function pushEvent(array $row): void
    {
        $payload = json_decode((string) $row['payload'], true) ?: [];
        // Un événement sans client (ancien panier de prospect mis en file
        // avant le cloisonnement) n'est pas envoyé : Brevo créerait le contact.
        if ($row['customer_id'] === null) {
            return;
        }
        $event = [
            'event_name' => (string) $row['event_name'],
            'identifiers' => ['email_id' => (string) $row['email']],
            'event_properties' => (object) ($payload['properties'] ?? []),
        ];
        if (!empty($payload['at'])) {
            $event['event_date'] = (string) $payload['at'];
        }
        $this->client->post('/events', $event);
    }

    // ------------------------------------------------------------------
    //  Préparation du compte
    // ------------------------------------------------------------------

    /**
     * Prépare un compte Brevo neuf : champs de fiche, dossier et listes,
     * webhooks de retour. Rejouable : ce qui existe déjà est laissé tel quel.
     *
     * @return list<string> compte rendu
     */
    public function setup(): array
    {
        $report = [];
        $existing = [];
        foreach (($this->client->get('/contacts/attributes')['attributes'] ?? []) as $a) {
            $existing[strtoupper((string) $a['name'])] = true;
        }
        $names = isset($existing['PRENOM']) || !isset($existing['FIRSTNAME'])
            ? ['first' => 'PRENOM', 'last' => 'NOM']
            : ['first' => 'FIRSTNAME', 'last' => 'LASTNAME'];
        $this->saveSetting('brevo.attr_first', $names['first']);
        $this->saveSetting('brevo.attr_last', $names['last']);

        $wanted = [$names['first'] => 'text', $names['last'] => 'text']
            + ContactProfile::ATTRIBUTES
            + $this->profiles->categoryAttributes();
        $created = [];
        foreach ($wanted as $name => $type) {
            if (isset($existing[$name])) {
                continue;
            }
            $this->client->post('/contacts/attributes/normal/' . rawurlencode($name), ['type' => $type]);
            $created[] = $name;
        }
        $report[] = $created === []
            ? 'Champs de fiche : tous présents (' . count($wanted) . ').'
            : 'Champs de fiche créés : ' . implode(', ', $created) . '.';

        $folderId = null;
        foreach ($this->existing('/contacts/folders?limit=50&offset=0', 'folders') as $f) {
            if ($f['name'] === 'Keepnew') {
                $folderId = (int) $f['id'];
            }
        }
        if ($folderId === null) {
            $folderId = (int) ($this->client->post('/contacts/folders', ['name' => 'Keepnew'])['id'] ?? 0);
        }
        $lists = [];
        foreach ($this->existing('/contacts/lists?limit=50&offset=0', 'lists') as $l) {
            $lists[(string) $l['name']] = (int) $l['id'];
        }
        // Une seule liste : les prospects n'entrent pas dans Brevo.
        foreach (['brevo.list_id' => 'Clients Keepnew'] as $key => $name) {
            $id = $lists[$name] ?? (int) ($this->client->post('/contacts/lists', ['name' => $name, 'folderId' => $folderId])['id'] ?? 0);
            $this->saveSetting($key, (string) $id);
            $report[] = 'Liste « ' . $name . ' » : n° ' . $id . '.';
        }

        foreach ([
            'transactional' => ['delivered', 'hardBounce', 'softBounce', 'blocked', 'spam', 'invalid', 'opened', 'click', 'unsubscribed'],
            'marketing' => ['hardBounce', 'spam', 'unsubscribed'],
        ] as $type => $events) {
            $label = 'Retours ' . ($type === 'transactional' ? 'e-mails' : 'campagnes');
            // Les retours sont utiles mais pas indispensables : un refus ici
            // n'empêche ni la synchronisation ni l'envoi des messages.
            $step = 'lecture des webhooks existants';
            try {
                $hooks = $this->existing('/webhooks?type=' . $type, 'webhooks');
                $exists = array_filter($hooks, fn (array $h): bool => ($h['url'] ?? '') === $this->webhookUrl) !== [];
                if (!$exists) {
                    $step = 'création du webhook';
                    $this->client->post('/webhooks', [
                        'url' => $this->webhookUrl,
                        'type' => $type,
                        'events' => $events,
                        'description' => 'Keepnew : retours ' . ($type === 'transactional' ? 'des e-mails envoyés' : 'des campagnes'),
                    ]);
                }
                $report[] = $label . ' : ' . ($exists ? 'déjà branchés.' : 'branchés.');
            } catch (BrevoException $e) {
                $report[] = $label . ' : NON BRANCHÉS — ' . $step . ' refusée par Brevo (HTTP ' . $e->status
                    . ($e->brevoCode !== '' ? ', ' . $e->brevoCode : '') . ') : ' . preg_replace('/^Brevo : /', '', $e->getMessage());
            }
        }

        return $report;
    }

    public static function isDemoEmail(string $email): bool
    {
        return str_ends_with(mb_strtolower(trim($email)), '@demo.invalid');
    }

    /**
     * Liste d'objets existants. Sur un compte neuf, Brevo répond 404
     * (« Webhook record does not exist ») au lieu d'une liste vide.
     *
     * @return list<array<string, mixed>>
     */
    private function existing(string $path, string $key): array
    {
        try {
            $items = $this->client->get($path)[$key] ?? [];
        } catch (BrevoException $e) {
            if ($e->status === 404 || $e->brevoCode === 'document_not_found' || stripos($e->getMessage(), 'does not exist') !== false) {
                return [];
            }
            throw $e;
        }

        return is_array($items) ? array_values($items) : [];
    }

    /** @return array{first:string, last:string} */
    public function nameAttributes(): array
    {
        return [
            'first' => $this->setting('brevo.attr_first') ?: 'PRENOM',
            'last' => $this->setting('brevo.attr_last') ?: 'NOM',
        ];
    }

    /** @return array{queued:int, failed:int, done_24h:int, errors:list<array<string, mixed>>} */
    public function stats(): array
    {
        return [
            'queued' => (int) $this->db->scalar("SELECT COUNT(*) FROM brevo_sync_queue WHERE status = 'queued'"),
            'failed' => (int) $this->db->scalar("SELECT COUNT(*) FROM brevo_sync_queue WHERE status = 'failed'"),
            'done_24h' => (int) $this->db->scalar("SELECT COUNT(*) FROM brevo_sync_queue WHERE status = 'done' AND done_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY"),
            'errors' => $this->db->select(
                "SELECT kind, email, event_name, attempts, last_error, status, created_at FROM brevo_sync_queue
                  WHERE last_error IS NOT NULL ORDER BY id DESC LIMIT 10",
            ),
        ];
    }

    public function retryFailed(): int
    {
        return $this->db->run(
            "UPDATE brevo_sync_queue SET status = 'queued', attempts = 0, next_attempt_at = UTC_TIMESTAMP() WHERE status = 'failed'",
        )->rowCount();
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }

    private function saveSetting(string $key, string $value): void
    {
        $this->db->run(
            "INSERT INTO settings (`key`, `value`, value_type, `group`) VALUES (:k, :v, 'string', 'integrations')
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['k' => $key, 'v' => $value],
        );
    }
}

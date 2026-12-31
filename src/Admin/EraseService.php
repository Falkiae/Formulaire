<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Brevo\BrevoSync;
use Keepnew\Core\Database;
use Keepnew\Coupon\CouponService;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Invoice\PaymentCorrection;
use Keepnew\Push\Bell;
use Keepnew\Push\PushDevices;
use Keepnew\Rug\RugTourService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\SchemaStatus;
use Keepnew\Tech\Ui;

/**
 * Suppression définitive d'une prestation, d'un client, d'une demande ou
 * d'une commande de tapis (administrateurs seulement).
 *
 * Tout part : photos sur le disque, messages, liens, notifications, historique.
 * Rien n'est noté sur qui a supprimé quoi. Restent seulement, parce que la loi
 * le demande :
 *  - les tickets, factures et notes de crédit numérotés, avec leur paiement :
 *    ils portent eux-mêmes le nom, l'adresse, la date et la référence, puis
 *    n'ont plus besoin de la prestation ;
 *  - les heures pointées par les techniciens.
 *
 * Deux refus : de l'argent reçu sans document numéroté, et des tapis encore
 * chez Keepnew.
 */
final class EraseService
{
    /** Tapis entre nos mains. */
    private const HELD = "('taken', 'atelier', 'partner', 'control', 'ready')";

    private const LOCK_TEXT = 'Un ticket ou une facture numérotés se gardent 10 ans, avec leur paiement. Émis par erreur ? Faites une note de crédit.';

    /** Fin de l'adresse mise à la place de celle du client effacé. */
    private const GONE_DOMAIN = '@supprime.invalid';

    /** @var list<string> fichiers à retirer du disque une fois la base à jour */
    private array $files = [];

    /** @var list<int> tournées de tapis à recalculer */
    private array $toursTouched = [];

    public function __construct(
        private readonly Database $db,
        private readonly InvoicePdf $pdf,
        private readonly ?RugTourService $tours = null,
        private readonly ?BrevoSync $brevo = null,
    ) {
    }

    /** La migration 038 est-elle importée ? */
    public static function ready(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'invoices', 'work_ref');
    }

    /** Un client dont la fiche a été vidée (ses tickets restent dans Finances). */
    public static function isErased(?string $email): bool
    {
        return str_ends_with((string) $email, self::GONE_DOMAIN);
    }

    // ------------------------------------------------------------------
    // Fenêtres de confirmation
    // ------------------------------------------------------------------

    /**
     * Ce que la fenêtre « Supprimer … ? » affiche.
     *
     * @return array{title:string, sub:string, points:list<string>, locks:list<array{0:string,1:string}>, notes:list<string>,
     *               checks:list<array{0:string,1:string,2:string}>, following:int, button:string,
     *               block:?array{title:string, text:string, fix:string, fix_label:string}}|null null : n'existe plus
     */
    public function bookingCard(int $bookingId): ?array
    {
        // Remise d'un tapis : ce rendez-vous n'existe que par sa commande.
        if (($order = $this->rugOrderBilledBy($bookingId)) !== null) {
            return $this->rugCard($order);
        }
        $b = $this->db->selectOne(
            'SELECT b.*, c.first_name, c.last_name, c.company_name FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE b.id = :b',
            ['b' => $bookingId],
        );
        if ($b === null) {
            return null;
        }
        $name = self::name($b);
        $jobs = $this->db->select(
            'SELECT j.status, j.scheduled_start, t.first_name AS tech FROM jobs j LEFT JOIN technicians t ON t.id = j.technician_id WHERE j.booking_id = :b ORDER BY j.scheduled_start IS NULL, j.scheduled_start, j.id',
            ['b' => $bookingId],
        );
        $when = $jobs !== [] ? self::when($jobs[0]['scheduled_start']) : '';
        $state = match ($b['status']) {
            'completed' => 'terminée',
            'cancelled' => 'annulée',
            default => '',
        };
        $card = $this->card(
            'Supprimer la prestation ' . self::of($name) . ' ?',
            implode(' · ', array_filter([$this->services($bookingId), $when !== '' ? $when : 'date à fixer', $state])),
        );
        if (($block = $this->blocked([$bookingId])) !== null) {
            return ['sub' => 'Prestation ' . self::of($name) . ($when !== '' ? ' · ' . $when : ''), 'block' => $block] + $card;
        }

        $card['points'][] = 'Le rendez-vous, ses photos, ses notes et ses messages disparaissent pour de bon.';
        foreach ($this->visitOrders($bookingId) as $o) {
            if ((int) $o['held'] === 0) {
                $card['points'][] = 'Les tapis à emporter pendant ce rendez-vous : leur commande est supprimée aussi.';
            } else {
                $card['notes'][] = 'Les tapis déjà pris pendant ce rendez-vous restent dans « Tapis ».';
            }
        }
        $back = (int) $this->db->scalar("SELECT COALESCE(-SUM(delta), 0) FROM subscription_ledger WHERE booking_id = :b AND kind = 'passage'", ['b' => $bookingId]);
        if ($back > 0) {
            $card['notes'][] = 'L\'abonnement récupère ' . $back . ' nettoyage' . ($back > 1 ? 's' : '') . '.';
        }
        $card['locks'] = $this->docLock([$bookingId]);

        $tech = '';
        foreach ($jobs as $j) {
            if ($j['tech'] !== null && in_array($j['status'], ['en_route', 'in_progress'], true)) {
                $card['notes'][] = $j['tech'] . ($j['status'] === 'en_route' ? ' est en route' : ' est sur place') . ' en ce moment : appelez d\'abord.';
            } elseif ($j['tech'] !== null && $j['status'] === 'scheduled' && $j['scheduled_start'] > Clock::nowUtc()->format('Y-m-d H:i:s')) {
                $tech = (string) $j['tech'];
            }
        }
        $card['notes'][] = 'Le client n\'est pas prévenu.' . ($tech !== '' ? ' ' . $tech . ' voit le rendez-vous retiré de son agenda.' : '');

        if (count($jobs) > 1) {
            $card['notes'][] = 'Les ' . count($jobs) . ' rendez-vous de cette commande partent ensemble.';
        }
        $card['following'] = count($this->followingOf($bookingId));

        $origin = $this->db->selectOne('SELECT id FROM requests WHERE booking_id = :b LIMIT 1', ['b' => $bookingId]);
        if ($origin !== null) {
            $card['checks'][] = ['with_request', 'Supprimer aussi la demande d\'origine', 'Sinon elle revient dans « Demandes », date à fixer'];
        }
        if ($this->onlyThing((int) $b['customer_id'], $bookingId, $origin !== null ? (int) $origin['id'] : null)) {
            $card['checks'][] = ['with_customer', 'Supprimer aussi la fiche ' . self::of($name), 'Aucune autre prestation à son nom'];
        }

        return $card;
    }

    /** @return array<string, mixed>|null */
    public function customerCard(int $customerId): ?array
    {
        $c = $this->db->selectOne('SELECT * FROM customers WHERE id = :c AND anonymized_at IS NULL', ['c' => $customerId]);
        if ($c === null) {
            return null;
        }
        $name = self::name($c);
        $since = Clock::toDisplay(new \DateTimeImmutable((string) $c['created_at'], new \DateTimeZone('UTC')));
        $card = $this->card(
            'Supprimer ' . $name . ' et tout son dossier ?',
            'Client depuis ' . trim(strstr(substr((string) strstr(DateFmt::long($since), ' '), 1), ' ') ?: ''),
        );
        $card['button'] = 'Tout supprimer';

        $held = (int) $this->db->scalar(
            'SELECT COUNT(*) FROM rugs r JOIN rug_orders o ON o.id = r.order_id WHERE o.customer_id = :c AND r.status IN ' . self::HELD,
            ['c' => $customerId],
        );
        $bookings = $this->ids('SELECT id FROM bookings WHERE customer_id = :x', $customerId);
        $block = $held > 0 ? $this->heldBlock($held, 'le client se supprime avec le reste') : $this->blocked($bookings, true);
        if ($block !== null) {
            return ['sub' => 'Fiche ' . self::of($name), 'block' => $block] + $card;
        }

        $n = fn (string $sql): int => (int) $this->db->scalar($sql, ['c' => $customerId]);
        // La facturation d'un tapis passe par une commande : comptée avec les tapis.
        $visits = $n('SELECT COUNT(*) FROM bookings b WHERE b.customer_id = :c AND NOT EXISTS (SELECT 1 FROM rug_orders o WHERE o.booking_id = b.id)');
        $next = $this->db->select(
            "SELECT j.scheduled_start FROM jobs j JOIN bookings b ON b.id = j.booking_id
              WHERE b.customer_id = :c AND j.status IN ('scheduled', 'en_route', 'in_progress') AND j.scheduled_start > :n ORDER BY j.scheduled_start",
            ['c' => $customerId, 'n' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        );
        $first = $next !== [] ? self::when($next[0]['scheduled_start']) : '';
        if ($visits > 0) {
            $card['points'][] = $visits . ' prestation' . ($visits > 1 ? 's' : '') . ($next === [] ? '' : ', dont ' . count($next) . ' à venir'
                . (count($next) > 1 ? ' (la prochaine ' : ' (') . $first . ')');
        }
        $requests = $n('SELECT COUNT(*) FROM requests WHERE customer_id = :c');
        $quotes = $n('SELECT COUNT(*) FROM quotes q JOIN requests r ON r.id = q.request_id WHERE r.customer_id = :c');
        if ($requests > 0) {
            $card['points'][] = $requests . ' demande' . ($requests > 1 ? 's' : '') . ($quotes > 0 ? ', devis compris' : '');
        }
        if (($rugs = $n('SELECT COUNT(*) FROM rug_orders WHERE customer_id = :c')) > 0) {
            $card['points'][] = $rugs . ' commande' . ($rugs > 1 ? 's' : '') . ' de tapis';
        }
        $subs = $this->db->select('SELECT label, status FROM subscriptions WHERE customer_id = :c', ['c' => $customerId]);
        if ($subs !== []) {
            $live = count(array_filter($subs, static fn (array $s): bool => $s['status'] === 'active'));
            $card['points'][] = count($subs) . ' abonnement' . (count($subs) > 1 ? 's' : '') . ($live > 0 ? ', dont ' . $live . ' en cours' : '');
        }
        $card['points'][] = 'Adresses, notes, photos et messages';
        if ($this->brevo !== null && $this->brevo->enabled() && !BrevoSync::isDemoEmail((string) $c['email'])) {
            $card['points'][] = 'Son contact dans Brevo';
        }

        $docs = $this->db->select('SELECT number, invoice_type FROM invoices WHERE customer_id = :c AND number IS NOT NULL ORDER BY id', ['c' => $customerId]);
        if ($docs !== []) {
            $card['locks'][] = [self::docsTitle($docs), 'Avec le nom et l\'adresse imprimés dessus, comme la loi le demande.'];
        }
        $card['notes'][] = 'Le client n\'est pas prévenu.' . ($next === [] ? '' : ' Pour le prévenir, annulez d\'abord '
            . (count($next) > 1 ? 'ses rendez-vous à venir.' : 'le rendez-vous du ' . preg_replace('/^\S+ | à .*$/u', '', $first) . '.'));

        return $card;
    }

    /** @return array<string, mixed>|null */
    public function requestCard(int $requestId): ?array
    {
        $r = $this->db->selectOne(
            'SELECT r.*, c.id IS NULL AS customer_gone, c.first_name, c.last_name, c.company_name FROM requests r LEFT JOIN customers c ON c.id = r.customer_id WHERE r.id = :r',
            ['r' => $requestId],
        );
        if ($r === null) {
            return null;
        }
        $name = self::name($r);
        $msg = $r['kind'] === 'message';
        $card = $this->card(
            'Supprimer ' . ($msg ? 'le message ' : 'la demande ') . self::of($name) . ' ?',
            $r['title'] . ' · ' . ($msg ? 'reçu' : 'reçue') . ' le ' . self::day((string) $r['created_at']),
        );
        $sent = $this->db->scalar("SELECT 1 FROM quotes WHERE request_id = :r AND sent_at IS NOT NULL LIMIT 1", ['r' => $requestId]) !== null;
        $card['points'][] = $msg
            ? 'Le message et vos réponses disparaissent pour de bon.'
            : 'La demande, ses photos, le devis et les messages disparaissent pour de bon.';
        if ($sent) {
            $card['points'][] = 'Le lien du devis envoyé au client ne fonctionne plus.';
        }
        if ($r['booking_id'] !== null) {
            $card['notes'][] = 'La prestation créée depuis cette demande n\'est pas supprimée.';
        }
        $card['notes'][] = 'Le client n\'est pas prévenu.';
        if (!$r['customer_gone'] && $this->onlyThing((int) $r['customer_id'], null, $requestId)) {
            $card['checks'][] = ['with_customer', 'Supprimer aussi la fiche ' . self::of($name), 'Rien d\'autre à son nom'];
        }

        return $card;
    }

    /** @return array<string, mixed>|null */
    public function rugCard(int $orderId): ?array
    {
        $o = $this->db->selectOne(
            "SELECT o.*, c.first_name, c.last_name, c.company_name,
                    (SELECT COUNT(*) FROM rugs r WHERE r.order_id = o.id AND r.status <> 'cancelled') AS rugs,
                    (SELECT COUNT(*) FROM rugs r WHERE r.order_id = o.id AND r.status IN " . self::HELD . ") AS held
               FROM rug_orders o JOIN customers c ON c.id = o.customer_id WHERE o.id = :o",
            ['o' => $orderId],
        );
        if ($o === null) {
            return null;
        }
        $name = self::name($o);
        $rugs = (int) $o['rugs'];
        $count = $rugs > 0 ? $rugs . ' tapis · ' : '';
        $card = $this->card('Supprimer la commande ' . self::of($name) . ' ?', $count . 'reçue le ' . self::day((string) $o['created_at']));
        $bill = $o['booking_id'] !== null ? [(int) $o['booking_id']] : [];
        $block = (int) $o['held'] > 0 ? $this->heldBlock((int) $o['held'], 'la commande se supprime comme une demande') : $this->blocked($bill);
        if ($block !== null) {
            return ['sub' => 'Commande ' . self::of($name) . ' · ' . $rugs . ' tapis', 'block' => $block] + $card;
        }
        $card['points'][] = 'La commande, ses photos, ses prix et ses messages disparaissent pour de bon.';
        $card['points'][] = 'Le lien envoyé au client ne fonctionne plus.';
        $card['locks'] = $this->docLock($bill);
        $stop = $this->db->scalar(
            "SELECT MIN(t.tour_date) FROM rug_tour_stops s JOIN rug_tours t ON t.id = s.tour_id WHERE s.order_id = :o AND s.status = 'planned'",
            ['o' => $orderId],
        );
        if ($stop !== null) {
            $card['notes'][] = 'Son passage du ' . DateFmt::long((string) $stop, false) . ' est retiré de la tournée.';
        }
        if (!empty($o['visit_booking_id'])) {
            $card['notes'][] = 'Le rendez-vous à domicile n\'est pas supprimé.';
        }
        $card['notes'][] = 'Le client n\'est pas prévenu.';

        return $card;
    }

    // ------------------------------------------------------------------
    // Suppressions
    // ------------------------------------------------------------------

    /**
     * @param list<int> $following autres rendez-vous de la série à supprimer avec
     * @throws \DomainException suppression refusée (argent sans document, tapis chez nous)
     */
    public function eraseBooking(int $bookingId, array $following = [], bool $withRequest = false, bool $withCustomer = false): void
    {
        if (($order = $this->rugOrderBilledBy($bookingId)) !== null) {
            $this->eraseRugOrder($order);

            return;
        }
        $customerId = (int) ($this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $bookingId]) ?? 0);
        if ($customerId === 0) {
            return;
        }
        $origin = $this->db->scalar('SELECT id FROM requests WHERE booking_id = :b LIMIT 1', ['b' => $bookingId]);
        // La case n'est proposée que si rien d'autre n'est à son nom : revérifié ici.
        if ($withCustomer && $following === [] && $this->onlyThing($customerId, $bookingId, $origin !== null ? (int) $origin : null)) {
            $this->eraseCustomer($customerId);

            return;
        }
        $this->run(function () use ($bookingId, $following, $withRequest): void {
            $series = $this->db->scalar('SELECT series_id FROM bookings WHERE id = :b', ['b' => $bookingId]);
            if ($series !== null && $following !== []) {
                // La tâche planifiée ne doit pas rajouter de dates.
                $this->db->run("UPDATE booking_series SET status = 'cancelled' WHERE id = :s", ['s' => (int) $series]);
            }
            foreach ([$bookingId, ...$following] as $id) {
                $this->purgeBooking($id, $withRequest);
            }
        });
        // Dernière visite, montant total… : la fiche Brevo suit.
        if ($this->brevo !== null && $this->brevo->enabled()) {
            $this->brevo->enqueueContact($customerId);
        }
    }

    /** @throws \DomainException */
    public function eraseRequest(int $requestId, bool $withCustomer = false): void
    {
        $customerId = (int) ($this->db->scalar('SELECT customer_id FROM requests WHERE id = :r', ['r' => $requestId]) ?? 0);
        if ($withCustomer && $customerId > 0 && $this->onlyThing($customerId, null, $requestId)) {
            $this->eraseCustomer($customerId);

            return;
        }
        $this->run(fn () => $this->purgeRequest($requestId));
    }

    /** @throws \DomainException */
    public function eraseRugOrder(int $orderId): void
    {
        $this->run(fn () => $this->purgeRugOrder($orderId));
    }

    /** @throws \DomainException */
    public function eraseCustomer(int $customerId): void
    {
        $email = '';
        $this->run(function () use ($customerId, &$email): void {
            $c = $this->db->selectOne('SELECT id, email, phone FROM customers WHERE id = :c AND anonymized_at IS NULL FOR UPDATE', ['c' => $customerId]);
            if ($c === null) {
                return;
            }
            $email = $this->purgeCustomer($customerId, (string) $c['email']);
        });
        if ($email !== '') {
            $this->brevo?->enqueueDelete($email);
        }
    }

    /** Base d'abord, tout ou rien ; puis les fichiers et les tournées. */
    private function run(callable $work): void
    {
        if (!self::ready($this->db)) {
            throw new \DomainException('Importez d\'abord le fichier 038_suppression.sql dans phpMyAdmin.');
        }
        $this->files = $this->toursTouched = [];
        $this->db->transaction(function () use ($work): void {
            $work();
            // Les codes promo utilisés ici redeviennent disponibles.
            if (CouponService::enabled($this->db)) {
                (new CouponService($this->db))->refreshCounts();
            }
        });
        foreach ($this->files as $f) {
            self::removeUpload($f);
        }
        foreach (array_unique($this->toursTouched) as $tour) {
            try {
                $this->tours?->optimize($tour, false);
            } catch (\Throwable) {
                // L'ordre de passage se recalcule aussi à l'ouverture de la tournée.
            }
        }
    }

    private function purgeBooking(int $id, bool $withRequest = false): void
    {
        $b = $this->db->selectOne('SELECT id, customer_id, series_id, series_date, source_cart_id FROM bookings WHERE id = :b FOR UPDATE', ['b' => $id]);
        if ($b === null) {
            return;
        }
        if (($block = $this->blocked([$id])) !== null) {
            throw new \DomainException($block['title'] . '. ' . $block['text']);
        }
        $this->keepDocuments($id);

        if (SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id')) {
            foreach ($this->visitOrders($id) as $o) {
                if ((int) $o['held'] === 0) {
                    $this->purgeRugOrder((int) $o['id']);
                }
            }
            $this->db->run('UPDATE rug_orders SET visit_booking_id = NULL WHERE visit_booking_id = :b', ['b' => $id]);
        }
        $this->db->run('UPDATE rug_orders SET booking_id = NULL WHERE booking_id = :b', ['b' => $id]);

        foreach ($this->ids('SELECT id FROM requests WHERE booking_id = :x', $id) as $r) {
            if ($withRequest) {
                $this->purgeRequest($r);
            } else {
                $this->db->run("UPDATE requests SET booking_id = NULL, status = IF(status = 'scheduled', 'to_schedule', status) WHERE id = :r", ['r' => $r]);
            }
        }
        foreach ($this->ids('SELECT DISTINCT subscription_id FROM subscription_ledger WHERE booking_id = :x', $id) as $s) {
            $this->db->run('DELETE FROM subscription_ledger WHERE booking_id = :b AND subscription_id = :s', ['b' => $id, 's' => $s]);
            $this->db->run(
                "UPDATE subscriptions SET status = 'active' WHERE id = :s AND status = 'finished'
                    AND (SELECT COALESCE(SUM(delta), 0) FROM subscription_ledger WHERE subscription_id = :s2) > 0",
                ['s' => $s, 's2' => $s],
            );
        }

        $jobs = $this->ids('SELECT id FROM jobs WHERE booking_id = :x', $id);
        foreach ($this->db->select('SELECT file_path FROM booking_photos WHERE booking_id = :b', ['b' => $id]) as $p) {
            $this->files[] = (string) $p['file_path'];
        }
        foreach ($this->ids('SELECT id FROM customer_followups WHERE booking_id = :x', $id) as $f) {
            $this->db->run('DELETE FROM notifications_log WHERE followup_id = :f', ['f' => $f]);
        }
        foreach (['notifications_log', 'customer_followups', 'short_links', 'consents'] as $t) {
            $this->db->run("DELETE FROM {$t} WHERE booking_id = :b", ['b' => $id]);
        }
        $this->db->run('DELETE FROM coupon_redemptions WHERE booking_id = :b', ['b' => $id]);
        $this->forget("entity_type = 'booking' AND entity_id = :id", $id);
        $tags = ['commande-' . $id, 'souci-' . $id];
        $urls = [];
        foreach ($jobs as $j) {
            $this->forget("entity_type = 'job' AND entity_id = :id", $j);
            $tags[] = 'rdv-' . $j;
            array_push($urls, '/admin/job/' . $j, '/tech/job/' . $j);
        }
        $this->forgetNews($tags, $urls);

        // Lignes, options, interventions, réponses, photos, historique,
        // satisfaction : en cascade. Les heures pointées restent.
        $this->db->run('DELETE FROM bookings WHERE id = :b', ['b' => $id]);
        if ($b['source_cart_id'] !== null) {
            $this->purgeCart((int) $b['source_cart_id']);
        }
        if ($b['series_id'] !== null) {
            $this->afterSeriesDate((int) $b['series_id'], $b['series_date'] !== null ? (string) $b['series_date'] : null);
        }
    }

    /** Une date de la série vient d'être effacée. */
    private function afterSeriesDate(int $seriesId, ?string $date): void
    {
        if ($this->db->scalar('SELECT 1 FROM bookings WHERE series_id = :s LIMIT 1', ['s' => $seriesId]) === null) {
            $this->db->run('DELETE FROM notifications_log WHERE series_id = :s', ['s' => $seriesId]);
            $this->db->run('DELETE FROM booking_series WHERE id = :s', ['s' => $seriesId]);

            return;
        }
        if ($date !== null) {
            // « Sans fin » : cette date ne doit pas être recréée.
            $this->db->run('UPDATE booking_series SET dates_until = GREATEST(COALESCE(dates_until, :d), :d2) WHERE id = :s', ['d' => $date, 'd2' => $date, 's' => $seriesId]);
        }
    }

    private function purgeRugOrder(int $id): void
    {
        $o = $this->db->selectOne('SELECT id, booking_id FROM rug_orders WHERE id = :o FOR UPDATE', ['o' => $id]);
        if ($o === null) {
            return;
        }
        $held = (int) $this->db->scalar('SELECT COUNT(*) FROM rugs WHERE order_id = :o AND status IN ' . self::HELD, ['o' => $id]);
        if ($held > 0) {
            $block = $this->heldBlock($held, 'la commande se supprime comme une demande');
            throw new \DomainException($block['title'] . '. ' . $block['text']);
        }
        foreach ($this->db->select(
            'SELECT p.path FROM rug_photos p JOIN rugs r ON r.id = p.rug_id WHERE r.order_id = :o',
            ['o' => $id],
        ) as $p) {
            $this->files[] = (string) $p['path'];
        }
        array_push($this->toursTouched, ...$this->ids("SELECT DISTINCT tour_id FROM rug_tour_stops WHERE order_id = :x AND status = 'planned'", $id));
        $this->db->run('DELETE p FROM rug_photos p JOIN rugs r ON r.id = p.rug_id WHERE r.order_id = :o', ['o' => $id]);
        foreach (['rug_tour_stops' => 'order_id', 'rug_events' => 'order_id', 'rugs' => 'order_id', 'notifications_log' => 'rug_order_id', 'coupon_redemptions' => 'rug_order_id'] as $t => $col) {
            $this->db->run("DELETE FROM {$t} WHERE {$col} = :o", ['o' => $id]);
        }
        $this->db->run("DELETE FROM short_links WHERE kind = 'rug' AND ref_id = :o", ['o' => $id]);
        $this->forget("entity_type = 'rug_order' AND entity_id = :id", $id);
        $this->forgetNews(['tapis-' . $id], ['/admin/tapis/commande/' . $id]);
        $this->db->run('DELETE FROM rug_orders WHERE id = :o', ['o' => $id]);
        if ($o['booking_id'] !== null) {
            $this->purgeBooking((int) $o['booking_id']);
        }
    }

    private function purgeRequest(int $id): void
    {
        foreach ($this->db->select('SELECT path FROM request_photos WHERE request_id = :r', ['r' => $id]) as $p) {
            $this->files[] = (string) $p['path'];
        }
        $this->db->run("DELETE FROM short_links WHERE kind = 'quote' AND ref_id IN (SELECT id FROM quotes WHERE request_id = :r)", ['r' => $id]);
        $this->db->run('DELETE FROM quote_lines WHERE quote_id IN (SELECT id FROM quotes WHERE request_id = :r)', ['r' => $id]);
        foreach (['quotes', 'request_photos', 'request_events', 'notifications_log'] as $t) {
            $this->db->run("DELETE FROM {$t} WHERE request_id = :r", ['r' => $id]);
        }
        $this->forget("entity_type = 'request' AND entity_id = :id", $id);
        $this->forgetNews(['demande-' . $id], ['/admin/demande/' . $id]);
        $this->db->run('DELETE FROM requests WHERE id = :r', ['r' => $id]);
    }

    /** @return string l'adresse à effacer aussi chez Brevo ('' : gardée par une autre fiche) */
    private function purgeCustomer(int $id, string $email): string
    {
        foreach ($this->ids('SELECT id FROM rug_orders WHERE customer_id = :x', $id) as $o) {
            $this->purgeRugOrder($o);
        }
        foreach ($this->ids('SELECT id FROM bookings WHERE customer_id = :x', $id) as $b) {
            $this->purgeBooking($b, true);
        }
        foreach ($this->ids('SELECT id FROM requests WHERE customer_id = :x', $id) as $r) {
            $this->purgeRequest($r);
        }
        foreach ($this->ids('SELECT id FROM booking_series WHERE customer_id = :x', $id) as $s) {
            $this->db->run('DELETE FROM notifications_log WHERE series_id = :s', ['s' => $s]);
            $this->db->run('DELETE FROM booking_series WHERE id = :s', ['s' => $s]);
        }
        foreach ($this->ids('SELECT id FROM subscriptions WHERE customer_id = :x', $id) as $s) {
            $this->db->run('DELETE FROM notifications_log WHERE subscription_id = :s', ['s' => $s]);
            $this->db->run('DELETE FROM subscription_ledger WHERE subscription_id = :s', ['s' => $s]);
            $this->db->run('UPDATE subscriptions SET renewed_to_id = NULL WHERE renewed_to_id = :s', ['s' => $s]);
            $this->db->run('DELETE FROM subscriptions WHERE id = :s', ['s' => $s]);
            $this->forgetNews(['abonnement-' . $s], ['/admin/abonnement/' . $s, '/admin/abonnements/' . $s]);
        }

        // Partagée avec une autre fiche (doublon) : ses paniers et ses messages
        // ne sont peut-être pas à lui.
        $shared = $this->db->scalar('SELECT 1 FROM customers WHERE email = :e AND id <> :c AND anonymized_at IS NULL LIMIT 1', ['e' => $email, 'c' => $id]) !== null;
        foreach ($this->ids('SELECT id FROM customer_followups WHERE customer_id = :x', $id) as $f) {
            $this->db->run('DELETE FROM notifications_log WHERE followup_id = :f', ['f' => $f]);
        }
        $carts = $this->ids('SELECT id FROM carts WHERE customer_id = :x', $id);
        if (!$shared) {
            $carts = array_merge($carts, array_map('intval', array_column($this->db->select('SELECT id FROM carts WHERE email = :e', ['e' => $email]), 'id')));
            $this->db->run('DELETE FROM notifications_log WHERE recipient = :e', ['e' => $email]);
            $this->db->run('DELETE FROM coupon_redemptions WHERE email = :e', ['e' => $email]);
            $this->db->run('DELETE FROM brevo_sync_queue WHERE email = :e', ['e' => $email]);
        }
        foreach (array_unique($carts) as $cart) {
            $this->purgeCart($cart);
        }
        foreach (['customer_followups', 'brevo_rebook_signals', 'coupon_redemptions', 'brevo_sync_queue', 'short_links', 'consents', 'customer_notes'] as $t) {
            $this->db->run("DELETE FROM {$t} WHERE customer_id = :c", ['c' => $id]);
        }
        if (SchemaStatus::hasColumn($this->db, 'launch_recipients', 'status')) {
            $this->db->run('DELETE FROM notifications_log WHERE customer_id = :c', ['c' => $id]);
            $this->db->run('DELETE FROM launch_recipients WHERE customer_id = :c', ['c' => $id]);
        }
        if (SchemaStatus::hasColumn($this->db, 'customer_distinct', 'customer_a_id')) {
            $this->db->run('DELETE FROM customer_distinct WHERE customer_a_id = :a OR customer_b_id = :b', ['a' => $id, 'b' => $id]);
        }
        $this->forget("entity_type = 'customer' AND entity_id = :id", $id);
        $this->forgetNews(['client-' . $id], ['/admin/client/' . $id]);

        // Documents : brouillons effacés, numérotés gardés avec le nom et
        // l'adresse qu'ils portent (l'adresse e-mail, pas imprimée, s'efface).
        $this->db->run('DELETE FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id = :c AND number IS NULL)', ['c' => $id]);
        $this->db->run('DELETE FROM invoices WHERE customer_id = :c AND number IS NULL', ['c' => $id]);
        $kept = $this->ids('SELECT id FROM invoices WHERE customer_id = :x', $id);
        foreach ($kept as $i) {
            $this->freeze($i);
            $this->db->run('UPDATE invoices SET bill_email = NULL WHERE id = :i', ['i' => $i]);
        }
        $this->db->run('UPDATE customers SET billing_address_id = NULL WHERE id = :c', ['c' => $id]);
        if (SchemaStatus::hasColumn($this->db, 'travel_fixes', 'from_key')) {
            foreach ($this->ids('SELECT id FROM addresses WHERE customer_id = :x', $id) as $a) {
                $this->db->run('DELETE FROM travel_fixes WHERE from_key = :a OR to_key = :b', ['a' => 'a' . $a, 'b' => 'a' . $a]);
            }
        }
        $this->db->run('DELETE FROM addresses WHERE customer_id = :c', ['c' => $id]);
        if ($kept === []) {
            $this->db->run('DELETE FROM customers WHERE id = :c', ['c' => $id]);
        } else {
            // La facture pointe vers une fiche : elle reste, vide.
            $this->db->run(
                "UPDATE customers SET first_name = NULL, last_name = NULL, company_name = NULL, vat_number = NULL, billing_email = NULL,
                        email = CONCAT('supprime-', id, :d), email_status = NULL, unsubscribed_at = NULL, phone = NULL, segment = NULL,
                        anonymized_at = created_at, updated_at = created_at WHERE id = :c",
                ['d' => self::GONE_DOMAIN, 'c' => $id],
            );
        }

        return $shared ? '' : $email;
    }

    // ------------------------------------------------------------------
    // Documents et argent
    // ------------------------------------------------------------------

    /**
     * Avant d'effacer la commande : ses documents numérotés gardent ce qu'ils
     * lisaient chez elle, et son paiement suit le document en vigueur.
     */
    private function keepDocuments(int $bookingId): void
    {
        $current = $this->db->scalar(
            'SELECT id FROM invoices WHERE booking_id = :b AND number IS NOT NULL AND ' . InvoiceService::ISSUED . ' ORDER BY id DESC LIMIT 1',
            ['b' => $bookingId],
        );
        foreach ($this->ids('SELECT id FROM invoices WHERE booking_id = :x AND number IS NOT NULL', $bookingId) as $i) {
            $this->freeze($i);
        }
        if ($current !== null) {
            $this->db->run(
                "UPDATE payments SET invoice_id = :i, booking_id = NULL, updated_at = updated_at WHERE booking_id = :b AND status IN ('paid', 'pending')",
                ['i' => (int) $current, 'b' => $bookingId],
            );
            // « Corrigé par … le … » suit le paiement.
            $this->db->run(
                "UPDATE audit_log SET entity_type = 'invoice', entity_id = :i WHERE entity_type = 'booking' AND entity_id = :b AND action = :a",
                ['i' => (int) $current, 'b' => $bookingId, 'a' => PaymentCorrection::ACTION],
            );
        }
        $this->db->run('DELETE FROM payments WHERE booking_id = :b', ['b' => $bookingId]);
        $this->db->run('DELETE FROM invoices WHERE booking_id = :b AND number IS NULL', ['b' => $bookingId]);
        $this->db->run('UPDATE invoices SET booking_id = NULL, updated_at = updated_at WHERE booking_id = :b', ['b' => $bookingId]);
    }

    /** Recopie sur la facture ce que le PDF lisait ailleurs. */
    private function freeze(int $invoiceId): void
    {
        $d = $this->pdf->data($invoiceId);
        if ($d === null) {
            return;
        }
        $i = $d['invoice'];
        $set = [];
        if (trim((string) ($i['bill_name'] ?? '')) === '') {
            $set = [
                'bill_name' => (string) $d['customer_name'] !== '' ? $d['customer_name'] : 'Client',
                'bill_contact' => (string) $d['customer_contact'] !== '' ? $d['customer_contact'] : null,
                'bill_vat' => trim((string) ($d['customer']['vat_number'] ?? '')) ?: null,
                'bill_address' => $d['address_lines'] !== [] ? implode("\n", $d['address_lines']) : null,
            ];
        }
        if ($i['service_on'] === null && $d['service_date'] !== null) {
            $set['service_on'] = (string) $d['service_date'];
        }
        if ($i['work_ref'] === null && $d['reference'] !== '') {
            $set['work_ref'] = $d['reference'];
        }
        if ($set !== []) {
            $this->db->run(
                'UPDATE invoices SET ' . implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($set))) . ', updated_at = updated_at WHERE id = :id',
                $set + ['id' => $invoiceId],
            );
        }
    }

    /**
     * De l'argent reçu sans document numéroté en vigueur : on ne supprime pas.
     *
     * @param list<int> $bookings
     * @return array{title:string, text:string, fix:string, fix_label:string}|null
     */
    private function blocked(array $bookings, bool $whichOne = false): ?array
    {
        if (!self::ready($this->db)) {
            return ['title' => 'Il manque une mise à jour de la base', 'text' => 'Importez d\'abord le fichier 038_suppression.sql dans phpMyAdmin.', 'fix' => '', 'fix_label' => ''];
        }
        foreach ($bookings as $id) {
            $p = $this->db->selectOne(
                "SELECT p.amount_cents, p.method, b.reference,
                        (SELECT MIN(j.id) FROM jobs j WHERE j.booking_id = b.id) AS job_id,
                        (SELECT MIN(j.scheduled_start) FROM jobs j WHERE j.booking_id = b.id) AS at,
                        EXISTS (SELECT 1 FROM invoices d WHERE d.booking_id = b.id AND d.status = 'draft') AS draft
                   FROM payments p JOIN bookings b ON b.id = p.booking_id
                  WHERE p.booking_id = :b AND p.status = 'paid' AND p.amount_cents > 0
                    AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.booking_id = b.id AND i.number IS NOT NULL AND " . InvoiceService::ISSUED . ')
                  ORDER BY p.id DESC LIMIT 1',
                ['b' => $id],
            );
            // Reprises de l'ancien outil et démonstration : facturées ailleurs, ou jamais.
            if ($p === null || preg_match('/^(' . preg_quote(InvoiceService::HISTORY_PREFIX, '/') . '|KN-DEMO-)/', (string) $p['reference']) === 1) {
                continue;
            }
            $how = ['qr' => ' par QR code', 'transfer' => ' par virement', 'cash' => ' en cash', 'invoice' => ' sur facture', 'bancontact' => ' par Bancontact', 'card' => ' par carte'][(string) $p['method']] ?? '';

            return [
                'title' => Ui::eur((int) $p['amount_cents']) . ' notés reçus' . $how . ((int) $p['draft'] === 1 ? ', facture encore en brouillon' : ', sans ticket ni facture'),
                'text' => ($whichOne && $p['at'] !== null ? 'Prestation du ' . preg_replace('/ à .*$/u', '', self::when($p['at'])) . '. ' : '')
                    . 'L\'argent reçu doit avoir son document. ' . ((int) $p['draft'] === 1 ? 'Émettez la facture, ou corrigez le paiement s\'il' : 'S\'il')
                    . ' n\'a pas été reçu' . ((int) $p['draft'] === 1 ? '' : ', corrigez le paiement') . ' : la suppression sera possible.',
                'fix' => $p['job_id'] !== null ? (string) (int) $p['job_id'] : '',
                'fix_label' => $whichOne ? 'Voir la prestation' : 'Corriger le paiement',
            ];
        }

        return null;
    }

    /** @return array{title:string, text:string, fix:string, fix_label:string} */
    private function heldBlock(int $n, string $then): array
    {
        return [
            'title' => $n . ' tapis ' . ($n > 1 ? 'sont encore chez vous' : 'est encore chez vous'),
            'text' => ($n > 1 ? 'Rendez-les' : 'Rendez-le') . ' d\'abord, sinon plus personne ne saura à qui ' . ($n > 1 ? 'ils sont' : 'il est') . '. Sans tapis chez vous, ' . $then . '.',
            'fix' => '', 'fix_label' => '',
        ];
    }

    /**
     * @param list<int> $bookings
     * @return list<array{0:string, 1:string}>
     */
    private function docLock(array $bookings): array
    {
        $docs = [];
        foreach ($bookings as $b) {
            array_push($docs, ...$this->db->select('SELECT number, invoice_type FROM invoices WHERE booking_id = :b AND number IS NOT NULL ORDER BY id', ['b' => $b]));
        }

        return $docs === [] ? [] : [[self::docsTitle($docs), self::LOCK_TEXT]];
    }

    /** @param list<array<string, mixed>> $docs « Le ticket T2027-00029 reste dans Finances » */
    private static function docsTitle(array $docs): string
    {
        $words = ['simplified' => ['Le ticket', 'ticket'], 'full' => ['La facture', 'facture'], 'credit_note' => ['La note de crédit', 'note']];
        if (count($docs) === 1) {
            return $words[(string) $docs[0]['invoice_type']][0] . ' ' . $docs[0]['number'] . ' reste dans Finances';
        }
        $types = array_count_values(array_column($docs, 'invoice_type'));
        $parts = [];
        foreach (['simplified' => 'ticket', 'full' => 'facture', 'credit_note' => 'note'] as $t => $w) {
            if (isset($types[$t])) {
                $parts[] = $types[$t] . ' ' . $w . ($types[$t] > 1 ? 's' : '') . ($t === 'credit_note' ? ' de crédit' : '');
            }
        }
        $last = array_pop($parts);

        return ($parts !== [] ? implode(', ', $parts) . ' et ' : '') . $last . ' restent dans Finances';
    }

    // ------------------------------------------------------------------
    // Petits outils
    // ------------------------------------------------------------------

    /** Rien d'autre à son nom que cette prestation et cette demande ? */
    private function onlyThing(int $customerId, ?int $bookingId, ?int $requestId): bool
    {
        $skip = array_map(static fn (array $o): int => (int) $o['id'], $bookingId !== null ? array_filter($this->visitOrders($bookingId), static fn (array $o): bool => (int) $o['held'] === 0) : []);
        $rugs = array_diff($this->ids('SELECT id FROM rug_orders WHERE customer_id = :x', $customerId), $skip);

        return $rugs === []
            && $this->db->scalar('SELECT 1 FROM bookings WHERE customer_id = :c AND id <> :b LIMIT 1', ['c' => $customerId, 'b' => (int) $bookingId]) === null
            && $this->db->scalar('SELECT 1 FROM requests WHERE customer_id = :c AND id <> :r LIMIT 1', ['c' => $customerId, 'r' => (int) $requestId]) === null
            && $this->db->scalar('SELECT 1 FROM subscriptions WHERE customer_id = :c LIMIT 1', ['c' => $customerId]) === null;
    }

    /** @return list<array<string, mixed>> commandes de tapis qui partent pendant ce rendez-vous (held : tapis déjà pris) */
    private function visitOrders(int $bookingId): array
    {
        return SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id') ? $this->db->select(
            "SELECT o.id, (SELECT COUNT(*) FROM rugs r WHERE r.order_id = o.id AND r.status NOT IN ('to_collect', 'cancelled')) AS held
               FROM rug_orders o WHERE o.visit_booking_id = :b",
            ['b' => $bookingId],
        ) : [];
    }

    /**
     * Série : les dates d'après celle-ci, annulées comprises. Un rendez-vous
     * terminé se supprime à part.
     *
     * @return list<int>
     */
    public function followingOf(int $bookingId): array
    {
        if (!SchemaStatus::hasColumn($this->db, 'bookings', 'series_id')) {
            return [];
        }

        return $this->ids(
            "SELECT o.id FROM bookings b JOIN bookings o ON o.series_id = b.series_id AND o.id <> b.id
              WHERE b.id = :x AND o.status <> 'completed'
                AND COALESCE((SELECT MIN(scheduled_start) FROM jobs WHERE booking_id = o.id), o.series_date)
                  > COALESCE((SELECT MIN(scheduled_start) FROM jobs WHERE booking_id = b.id), b.series_date)
              ORDER BY o.series_date, o.id",
            $bookingId,
        );
    }

    private function rugOrderBilledBy(int $bookingId): ?int
    {
        $o = $this->db->scalar('SELECT id FROM rug_orders WHERE booking_id = :b LIMIT 1', ['b' => $bookingId]);

        return $o !== null ? (int) $o : null;
    }

    private function purgeCart(int $id): void
    {
        $this->db->run('DELETE FROM notifications_log WHERE cart_id = :c', ['c' => $id]);
        $this->db->run('DELETE FROM carts WHERE id = :c', ['c' => $id]);
    }

    private function forget(string $where, int $id): void
    {
        $this->db->run('DELETE FROM audit_log WHERE ' . $where, ['id' => $id]);
    }

    /**
     * Notifications du téléphone et de la cloche.
     *
     * @param list<string> $tags
     * @param list<string> $urls pages qui n'existent plus
     */
    private function forgetNews(array $tags, array $urls): void
    {
        $tables = array_merge(PushDevices::enabled($this->db) ? ['push_queue'] : [], Bell::enabled($this->db) ? ['user_news'] : []);
        foreach ($tables as $t) {
            foreach ($tags as $tag) {
                $this->db->run("DELETE FROM {$t} WHERE tag = :t", ['t' => $tag]);
            }
            foreach ($urls as $url) {
                $this->db->run("DELETE FROM {$t} WHERE url REGEXP :u", ['u' => '^' . $url . '([^0-9]|$)']);
            }
        }
    }

    /** @return list<int> */
    private function ids(string $sql, int $id): array
    {
        return array_map(static fn (array $r): int => (int) reset($r), $this->db->select($sql, ['x' => $id]));
    }

    /** @return array<string, mixed> */
    private function card(string $title, string $sub): array
    {
        return ['title' => $title, 'sub' => $sub, 'points' => [], 'locks' => [], 'notes' => [], 'checks' => [], 'following' => 0, 'button' => 'Supprimer définitivement', 'block' => null];
    }

    private function services(int $bookingId): string
    {
        return mb_strimwidth((string) ($this->db->scalar("SELECT GROUP_CONCAT(label_snapshot ORDER BY id SEPARATOR ' + ') FROM booking_items WHERE booking_id = :b", ['b' => $bookingId]) ?? ''), 0, 70, '…');
    }

    /** @param array<string, mixed> $c */
    public static function name(array $c): string
    {
        $company = trim((string) ($c['company_name'] ?? ''));
        $person = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));

        return $company !== '' ? $company : ($person !== '' ? $person : 'ce client');
    }

    /** « de Nina », « d'Emma ». */
    public static function of(string $name): string
    {
        return (preg_match('/^[aeiouyàâäéèêëîïôöùûü]/iu', $name) === 1 ? 'd\'' : 'de ') . $name;
    }

    /** « lundi 11 janvier à 10:00 » (l'année si ce n'est pas la nôtre). */
    public static function when(mixed $utc): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }
        $d = Clock::toDisplay(new \DateTimeImmutable((string) $utc, new \DateTimeZone('UTC')));

        return DateFmt::long($d, $d->format('Y') !== Clock::toDisplay(Clock::nowUtc())->format('Y')) . ' à ' . $d->format('H:i');
    }

    /** « 8 janvier » */
    private static function day(string $utc): string
    {
        return (string) preg_replace('/^\S+ | à .*$/u', '', self::when($utc));
    }

    /** Fichier d'upload (chemin relatif à storage/uploads) ; rien hors de ce dossier. */
    private static function removeUpload(string $rel): void
    {
        $root = realpath(dirname(__DIR__, 2) . '/storage/uploads');
        if ($root === false || $rel === '' || str_contains($rel, '..')) {
            return;
        }
        $full = realpath($root . '/' . ltrim($rel, '/'));
        if ($full !== false && str_starts_with($full, $root . DIRECTORY_SEPARATOR) && is_file($full)) {
            @unlink($full);
        }
    }
}

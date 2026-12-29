<?php

declare(strict_types=1);

namespace Keepnew\Request;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Customer\BillingProfile;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\ImageUpload;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Demandes reçues hors du formulaire de réservation : devis du site
 * (caravane, polissage…), simulateur terrasse (prix connu, date à fixer),
 * « être rappelé », et demandes notées au téléphone.
 *
 * Parcours : nouvelle → devis envoyé → accepté → prestation créée (date fixée
 * au téléphone, dans le planning habituel). Une terrasse ou un rappel passe
 * directement de « nouvelle » à « prestation créée ».
 */
final class RequestService
{
    public const KINDS = [
        'quote' => 'Devis',
        'terrace' => 'Terrasse',
        'callback' => 'Être rappelé',
        'message' => 'Message',
    ];

    public const STATUSES = [
        'new' => 'Nouvelle',
        'quote_sent' => 'Devis envoyé',
        'accepted' => 'Devis accepté',
        'to_schedule' => 'À planifier',
        'scheduled' => 'Prestation créée',
        'refused' => 'Refusé',
        'no_answer' => 'Sans réponse',
        'closed' => 'Classée',
        'handled' => 'Traité',
        'archived' => 'Archivé',
    ];

    /** Statuts qu'on choisit à la main pour un message. */
    public const MESSAGE_STATUSES = ['new' => 'À traiter', 'handled' => 'Traité', 'archived' => 'Archivé'];

    /** Onglets de la liste : statuts regroupés. */
    public const TABS = [
        'todo' => ['new', 'accepted', 'to_schedule'],
        'sent' => ['quote_sent'],
        'scheduled' => ['scheduled'],
        'closed' => ['refused', 'no_answer', 'closed', 'handled', 'archived'],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly BookingService $bookings,
        private readonly BookingEditService $edits,
        private readonly ?ImageUpload $uploads = null,
        private readonly ?\Keepnew\Push\OfficeNews $news = null,
    ) {
    }

    /** La migration 023 est-elle importée ? */
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'requests', 'id');
    }

    /** La migration 024 (messages du formulaire de contact) est-elle importée ? */
    public static function messagesEnabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'requests', 'last_reply');
    }

    // --- Lecture ---------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->selectOne(
            'SELECT r.*, c.first_name, c.last_name, c.company_name, c.email, c.phone, c.vat_number, c.type AS customer_type,
                    s.name AS service_name,
                    a.street, a.number, a.postal_code, a.city AS address_city
               FROM requests r
               JOIN customers c ON c.id = r.customer_id
               LEFT JOIN services s ON s.id = r.service_id
               LEFT JOIN addresses a ON a.id = r.address_id
              WHERE r.id = :id',
            ['id' => $id],
        );
    }

    /**
     * Liste d'un onglet, la plus ancienne demande à traiter en premier.
     * Une demande dont la fiche client n'existe plus reste dans la liste
     * (customer_gone) : sinon elle serait comptée sans être visible.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $tab, string $kind = '', string $q = ''): array
    {
        $statuses = self::TABS[$tab] ?? self::TABS['todo'];
        $in = "'" . implode("','", $statuses) . "'";
        $where = ["r.status IN ({$in})"];
        $params = [];
        if (isset(self::KINDS[$kind])) {
            $where[] = 'r.kind = :k';
            $params['k'] = $kind;
        }
        if ($q !== '') {
            $where[] = '(r.title LIKE :q OR c.last_name LIKE :q OR c.first_name LIKE :q OR c.company_name LIKE :q OR c.email LIKE :q OR c.phone LIKE :q)';
            $params['q'] = '%' . $q . '%';
        }
        $order = $tab === 'todo' ? 'r.created_at ASC' : 'r.updated_at DESC';

        return $this->db->select(
            'SELECT r.*, c.id IS NULL AS customer_gone, c.first_name, c.last_name, c.company_name, c.phone, c.email,
                    a.city AS address_city,
                    q.id AS quote_id, q.number AS quote_number, q.status AS quote_status, q.total_cents AS quote_total,
                    q.sent_at, q.reminded1_at, q.reminded2_at, q.viewed_at, q.views, q.valid_until, q.question_at
               FROM requests r
               LEFT JOIN customers c ON c.id = r.customer_id
               LEFT JOIN addresses a ON a.id = r.address_id
               LEFT JOIN quotes q ON q.id = (SELECT MAX(q2.id) FROM quotes q2 WHERE q2.request_id = r.id)
              WHERE ' . implode(' AND ', $where) . "
              ORDER BY {$order} LIMIT 300",
            $params,
        );
    }

    /** @return array<string, int> nombre de demandes par onglet */
    public function counts(): array
    {
        $byStatus = [];
        foreach ($this->db->select('SELECT status, COUNT(*) AS n FROM requests GROUP BY status') as $r) {
            $byStatus[(string) $r['status']] = (int) $r['n'];
        }
        $out = [];
        foreach (self::TABS as $tab => $statuses) {
            $out[$tab] = array_sum(array_map(static fn (string $s): int => $byStatus[$s] ?? 0, $statuses));
        }

        return $out;
    }

    /** Badge du menu : demandes qui attendent une action de l'équipe. */
    public function todoCount(): int
    {
        if (!self::enabled($this->db)) {
            return 0;
        }

        return (int) $this->db->scalar("SELECT COUNT(*) FROM requests WHERE status IN ('new','accepted','to_schedule')");
    }

    /** @return list<array<string, mixed>> */
    public function events(int $requestId): array
    {
        return $this->db->select(
            'SELECT e.*, u.first_name AS user_name FROM request_events e LEFT JOIN users u ON u.id = e.created_by
              WHERE e.request_id = :r ORDER BY e.id',
            ['r' => $requestId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function photos(int $requestId): array
    {
        return $this->db->select('SELECT id, path FROM request_photos WHERE request_id = :r ORDER BY id', ['r' => $requestId]);
    }

    /** @return array<string, mixed>|null */
    public function photo(int $photoId): ?array
    {
        return $this->db->selectOne('SELECT * FROM request_photos WHERE id = :id', ['id' => $photoId]);
    }

    /**
     * Détails structurés envoyés par le site : [[libellé, valeur], …].
     *
     * @param array<string, mixed> $request
     * @return list<array{0: string, 1: string}>
     */
    public static function details(array $request): array
    {
        $raw = json_decode((string) ($request['details'] ?? ''), true);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $k => $row) {
            if (is_array($row) && isset($row[0])) {
                $out[] = [(string) $row[0], (string) ($row[1] ?? '')];
            } elseif (is_string($k) && is_scalar($row)) {
                $out[] = [$k, (string) $row];
            }
        }

        return $out;
    }

    /** Autres demandes et prestations du même client (« Client connu »). */
    public function customerHistory(int $customerId, int $exceptRequestId): array
    {
        $bookings = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM bookings WHERE customer_id = :c AND status IN ('confirmed','completed')",
            ['c' => $customerId],
        );
        $last = $this->db->selectOne(
            "SELECT b.id, b.reference, MAX(j.scheduled_start) AS last_at
               FROM bookings b JOIN jobs j ON j.booking_id = b.id
              WHERE b.customer_id = :c AND j.status = 'completed'
              GROUP BY b.id, b.reference ORDER BY last_at DESC LIMIT 1",
            ['c' => $customerId],
        );
        $requests = (int) $this->db->scalar(
            'SELECT COUNT(*) FROM requests WHERE customer_id = :c AND id <> :r',
            ['c' => $customerId, 'r' => $exceptRequestId],
        );

        return ['bookings' => $bookings, 'last' => $last, 'requests' => $requests];
    }

    // --- Réception -------------------------------------------------------------

    /**
     * Nouvelle demande (site ou téléphone).
     *
     * @param array<string, mixed> $in kind, service_id, title, message, details (liste),
     *        estimate_cents, source, source_page, customer{first_name, last_name,
     *        company_name, vat_number, email, phone}, address{street, number,
     *        postal_code, city} (facultative), city, customer_id (admin)
     * @param list<string> $photoFiles fichiers locaux à joindre (déjà sur disque)
     */
    public function create(array $in, ?int $userId = null, array $photoFiles = []): int
    {
        $kind = isset(self::KINDS[$in['kind'] ?? '']) ? (string) $in['kind'] : 'quote';
        if ($kind === 'message' && !self::messagesEnabled($this->db)) {
            throw new \RuntimeException('Importez la migration 024_demandes_messages.sql pour recevoir les messages.');
        }
        $errors = [];
        $title = trim((string) ($in['title'] ?? ''));
        $serviceId = (int) ($in['service_id'] ?? 0) ?: null;
        if ($serviceId !== null && $this->db->scalar('SELECT id FROM services WHERE id = :id', ['id' => $serviceId]) === null) {
            $serviceId = null;
        }
        if ($title === '' && $serviceId !== null) {
            $title = (string) $this->db->scalar('SELECT name FROM services WHERE id = :id', ['id' => $serviceId]);
        }
        if ($title === '') {
            $title = match ($kind) {
                'callback' => 'Être rappelé(e)',
                'terrace' => 'Nettoyage de terrasse',
                'message' => 'Message depuis le site',
                default => 'Demande de devis',
            };
        }

        $customerId = (int) ($in['customer_id'] ?? 0);
        $c = array_map(static fn ($v): string => trim((string) $v), (array) ($in['customer'] ?? []));
        if ($customerId > 0) {
            if ($this->db->scalar('SELECT id FROM customers WHERE id = :id AND anonymized_at IS NULL', ['id' => $customerId]) === null) {
                $errors['customer'] = 'Client introuvable.';
            }
        } else {
            if (($c['first_name'] ?? '') === '' && ($c['last_name'] ?? '') === '' && ($c['company_name'] ?? '') === '') {
                $errors['customer.last_name'] = 'Indiquez au moins le nom.';
            }
            if (($c['email'] ?? '') === '' && ($c['phone'] ?? '') === '') {
                $errors['customer.phone'] = 'Indiquez un téléphone ou un e-mail.';
            }
            if (($c['email'] ?? '') !== '' && filter_var($c['email'], FILTER_VALIDATE_EMAIL) === false) {
                $errors['customer.email'] = 'Cette adresse e-mail semble incorrecte.';
            }
            if (($c['vat_number'] ?? '') !== '') {
                $vat = BillingProfile::normalizeVat($c['vat_number']);
                if ($vat === null) {
                    $errors['customer.vat_number'] = 'N° de TVA invalide (format BE0123.456.789).';
                } else {
                    $c['vat_number'] = $vat;
                }
            }
        }
        $addr = array_map(static fn ($v): string => trim((string) $v), (array) ($in['address'] ?? []));
        $hasAddress = ($addr['street'] ?? '') !== '' && ($addr['postal_code'] ?? '') !== '';
        if ($errors !== []) {
            throw new ValidationException($errors, (string) reset($errors));
        }

        $details = [];
        foreach ((array) ($in['details'] ?? []) as $k => $row) {
            if (is_array($row) && isset($row[0]) && trim((string) $row[0]) !== '') {
                $details[] = [mb_substr(trim((string) $row[0]), 0, 80), mb_substr(trim((string) ($row[1] ?? '')), 0, 500)];
            } elseif (is_string($k) && is_scalar($row) && trim((string) $row) !== '') {
                $details[] = [mb_substr($k, 0, 80), mb_substr(trim((string) $row), 0, 500)];
            }
        }

        $id = $this->db->transaction(function (Database $db) use ($in, $kind, $title, $serviceId, $customerId, $c, $addr, $hasAddress, $details, $userId): int {
            if ($customerId <= 0) {
                $customerId = $this->findOrCreateCustomer($db, $c);
            }
            $addressId = null;
            if ($hasAddress) {
                $addressId = $this->findOrCreateAddress($db, $customerId, $addr);
            } elseif ((int) ($in['address_id'] ?? 0) > 0) {
                $addressId = (int) ($db->scalar('SELECT id FROM addresses WHERE id = :a AND customer_id = :c', ['a' => (int) $in['address_id'], 'c' => $customerId]) ?: 0) ?: null;
            }
            $source = in_array($in['source'] ?? 'site', ['site', 'phone'], true) ? (string) ($in['source'] ?? 'site') : 'site';
            $estimate = isset($in['estimate_cents']) && (int) $in['estimate_cents'] > 0 ? (int) $in['estimate_cents'] : null;

            $pricing = self::cleanPricing($in['pricing'] ?? null);
            $id = $db->insert('requests', ($pricing !== null && QuoteService::v2($db) ? ['pricing' => $pricing] : []) + [
                'kind' => $kind,
                'service_id' => $serviceId,
                'customer_id' => $customerId,
                'address_id' => $addressId,
                'city' => $addressId === null ? (mb_substr(trim(trim((string) ($addr['postal_code'] ?? '')) . ' ' . trim((string) ($in['city'] ?? $addr['city'] ?? ''))), 0, 120) ?: null) : null,
                'title' => mb_substr($title, 0, 190),
                'status' => 'new',
                'message' => trim((string) ($in['message'] ?? '')) ?: null,
                'details' => $details !== [] ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
                'estimate_cents' => $estimate,
                'source' => $source,
                'source_page' => mb_substr(trim((string) ($in['source_page'] ?? '')), 0, 255) ?: null,
                'created_by' => $userId,
            ]);
            $db->insert('request_events', [
                'request_id' => $id,
                'kind' => 'received',
                'note' => $kind === 'message' ? 'Message reçu depuis le formulaire de contact' : ($source === 'phone' ? 'Demande notée au téléphone' : 'Demande reçue depuis le site'),
                'created_by' => $userId,
            ]);

            return $id;
        });

        foreach (array_slice($photoFiles, 0, 5) as $file) {
            $this->attachPhotoFile($id, $file);
        }
        if ($userId === null) {
            $this->news?->asked($id); // arrivée du site, pas notée par le bureau
        }

        return $id;
    }

    /**
     * Photo envoyée par le site (fichier temporaire) : ré-encodée, stockée
     * hors du site public.
     */
    public function attachPhotoFile(int $requestId, string $tmpPath): bool
    {
        if ($this->uploads === null || !is_file($tmpPath)) {
            return false;
        }
        try {
            $path = $this->uploads->store([
                'name' => basename($tmpPath), 'type' => '', 'tmp_name' => $tmpPath,
                'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($tmpPath),
            ], 'requests');
        } catch (\RuntimeException) {
            return false;
        }
        $this->db->insert('request_photos', ['request_id' => $requestId, 'path' => $path]);

        return true;
    }

    // --- Actions de l'équipe ---------------------------------------------------

    public function addEvent(int $requestId, string $kind, string $note, ?int $userId = null): void
    {
        $this->db->insert('request_events', [
            'request_id' => $requestId,
            'kind' => mb_substr($kind, 0, 40),
            'note' => mb_substr($note, 0, 500) ?: null,
            'created_by' => $userId,
        ]);
        $this->db->run('UPDATE requests SET updated_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $requestId]);
    }

    public function setStatus(int $requestId, string $status): void
    {
        if (!isset(self::STATUSES[$status])) {
            return;
        }
        $this->db->run('UPDATE requests SET status = :s WHERE id = :id', ['s' => $status, 'id' => $requestId]);
    }

    public function setNote(int $requestId, string $note): void
    {
        $this->db->run('UPDATE requests SET internal_note = :n WHERE id = :id', ['n' => trim($note) ?: null, 'id' => $requestId]);
    }

    /** « Classer sans suite » (motif facultatif). */
    public function close(int $requestId, string $reason, ?int $userId): void
    {
        $this->db->run(
            "UPDATE requests SET status = 'closed', closed_reason = :r WHERE id = :id",
            ['r' => mb_substr(trim($reason), 0, 255) ?: null, 'id' => $requestId],
        );
        $this->db->run("UPDATE quotes SET status = 'expired' WHERE request_id = :r AND status IN ('draft','sent')", ['r' => $requestId]);
        $this->addEvent($requestId, 'closed', 'Classée sans suite' . (trim($reason) !== '' ? ' : ' . trim($reason) : ''), $userId);
    }

    // --- Messages (formulaire de contact) --------------------------------------

    /**
     * Enregistre la réponse à envoyer au client (le texte part dans l'e-mail
     * « Demande : réponse de l'équipe ») et la note dans le suivi.
     */
    public function saveReply(int $requestId, string $body, ?int $userId): void
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '') {
            throw new ValidationException(['reply' => 'Écrivez la réponse.'], 'Écrivez la réponse avant de l\'envoyer.');
        }
        $this->db->run('UPDATE requests SET last_reply = :b WHERE id = :id', ['b' => mb_substr($body, 0, 10000), 'id' => $requestId]);
        $this->addEvent($requestId, 'reply', 'Réponse envoyée : « ' . mb_substr(preg_replace('/\s+/', ' ', $body) ?? '', 0, 160) . (mb_strlen($body) > 160 ? '…' : '') . ' »', $userId);
    }

    /** À traiter, Traité ou Archivé (messages). */
    public function setMessageStatus(int $requestId, string $status, ?int $userId): void
    {
        if (!isset(self::MESSAGE_STATUSES[$status])) {
            return;
        }
        $this->setStatus($requestId, $status);
        $this->addEvent($requestId, 'status', 'Statut : ' . self::MESSAGE_STATUSES[$status], $userId);
    }

    /**
     * Le message devient une demande de devis : même client, même texte, le
     * brouillon de devis se prépare ensuite sur la fiche.
     */
    public function convertToQuote(int $requestId, ?int $userId): void
    {
        $this->db->run(
            "UPDATE requests SET kind = 'quote', status = 'new' WHERE id = :id AND kind = 'message'",
            ['id' => $requestId],
        );
        $this->addEvent($requestId, 'converted', 'Message transformé en demande de devis', $userId);
    }

    /** Rouvre une demande classée, refusée ou sans réponse. */
    public function reopen(int $requestId, ?int $userId): void
    {
        $this->db->run("UPDATE requests SET status = 'new', closed_reason = NULL WHERE id = :id", ['id' => $requestId]);
        $this->addEvent($requestId, 'reopened', 'Demande rouverte', $userId);
    }

    /** Appel noté (« Appelé, pas de réponse », « RDV fixé au téléphone »…). */
    public function logCall(int $requestId, string $note, ?int $userId): void
    {
        $this->addEvent($requestId, 'call', 'Appel : ' . (trim($note) !== '' ? trim($note) : 'noté'), $userId);
    }

    /**
     * Crée la prestation (date à fixer) à partir de la demande : les lignes
     * du devis accepté, ou le prix du simulateur pour une terrasse. La date
     * se fixe ensuite au téléphone, depuis la fiche prestation.
     *
     * @param array<string, mixed>|null $quote devis accepté (avec lines)
     * @return array{booking_id: int, job_id: int}
     */
    public function schedule(int $requestId, int $serviceId, ?array $quote, ?int $userId, array $newAddress = []): array
    {
        $req = $this->find($requestId);
        if ($req === null) {
            throw new NotFoundException('Demande introuvable.');
        }
        if (!empty($req['booking_id'])) {
            $job = (int) $this->db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => (int) $req['booking_id']]);

            return ['booking_id' => (int) $req['booking_id'], 'job_id' => $job];
        }
        if ($serviceId <= 0) {
            throw new ValidationException(['service_id' => 'Choisissez la prestation du catalogue.'], 'Choisissez la prestation du catalogue.');
        }
        // Mode selon ce que le service propose : à domicile de préférence, atelier sinon.
        $modes = array_map('strval', array_column($this->db->select(
            'SELECT mode FROM service_delivery_modes WHERE service_id = :s AND is_active = 1',
            ['s' => $serviceId],
        ), 'mode'));
        $newAddress = array_map(static fn ($v): string => trim((string) $v), $newAddress);
        $hasAddress = $req['address_id'] !== null;
        $onsite = in_array('onsite', $modes, true) || $modes === [];
        $workshop = in_array('workshop', $modes, true);
        if ($onsite && ($hasAddress || ($newAddress['street'] ?? '') !== '' || !$workshop)) {
            $mode = 'onsite';
        } else {
            $mode = 'workshop';
        }
        if ($mode === 'onsite' && !$hasAddress && ($newAddress['street'] ?? '') === '') {
            throw new ValidationException(['street' => 'Indiquez la rue du lieu de prestation.'], 'Indiquez la rue du lieu de prestation pour créer la prestation à domicile.');
        }
        $created = $this->bookings->createByAdmin(
            (int) $req['customer_id'],
            [],
            $mode,
            $hasAddress ? (int) $req['address_id'] : null,
            $mode === 'onsite' && !$hasAddress ? $newAddress : [],
            [['service_id' => $serviceId, 'quantity' => 1]],
        );
        $bookingId = (int) $created['booking_id'];
        $jobId = (int) $created['job_id'];
        $catalogLine = (int) $this->db->scalar('SELECT MIN(id) FROM booking_items WHERE booking_id = :b', ['b' => $bookingId]);
        $vatBp = (int) ($this->db->scalar('SELECT vat_rate_bp FROM bookings WHERE id = :b', ['b' => $bookingId]) ?: 2100);

        // Le prix convenu remplace celui du catalogue.
        $lines = [];
        if ($quote !== null) {
            $ht = !empty($quote['prices_ht']);
            foreach (QuoteService::chosenLines($quote) as $l) {
                // Les lignes sont en TVAC, sauf sur un devis HTVA (pros).
                $unit = (int) $l['unit_price_cents'];
                $unit = $ht ? Money::addVat($unit, $vatBp) : $unit;
                $qty = (float) $l['quantity'];
                // Une prestation compte des unités entières : 42,5 m² devient une ligne à son total.
                $lines[] = floor($qty) === $qty && $qty >= 1
                    ? [(string) $l['label'], $unit, (int) $qty]
                    : [(string) $l['label'] . ' (' . QuoteService::qty($qty) . ')', (int) round($unit * $qty), 1];
            }
            $lines = self::foldDiscounts($lines);
        } elseif ((int) ($req['estimate_cents'] ?? 0) > 0) {
            $lines[] = [(string) $req['title'], (int) $req['estimate_cents'], 1];
        }
        $duration = $quote !== null ? (int) $quote['duration_min'] : 0;
        foreach ($lines as $i => [$label, $unitTvac, $qty]) {
            $this->edits->addCustomLine(
                $bookingId,
                $jobId,
                $label,
                Money::removeVat($unitTvac, $vatBp),
                $qty,
                $i === 0 && $duration > 0 ? (int) ceil($duration / $qty) : 0,
            );
        }
        if ($lines !== [] && $catalogLine > 0) {
            $this->edits->removeLine($bookingId, $catalogLine);
        }

        $this->db->run(
            "UPDATE requests r JOIN bookings b ON b.id = :b
                SET r.booking_id = b.id, r.status = 'scheduled', r.address_id = COALESCE(r.address_id, b.address_id)
              WHERE r.id = :id",
            ['b' => $bookingId, 'id' => $requestId],
        );
        $ref = (string) $this->db->scalar('SELECT reference FROM bookings WHERE id = :b', ['b' => $bookingId]);
        $this->addEvent($requestId, 'scheduled', 'Prestation ' . $ref . ' créée, date à fixer', $userId);
        $this->db->insert('booking_status_history', [
            'booking_id' => $bookingId, 'new_status' => 'pending',
            'note' => 'Créée depuis la demande n° ' . $requestId . ($quote !== null && !empty($quote['number']) ? ' (devis ' . $quote['number'] . ')' : ''),
        ]);

        return ['booking_id' => $bookingId, 'job_id' => $jobId];
    }

    /**
     * Une prestation n'a pas de ligne négative : les remises du devis sont
     * déduites de la ligne la plus chère, qui passe à son total net.
     *
     * @param list<array{0:string, 1:int, 2:int}> $lines [libellé, prix TVAC, quantité]
     * @return list<array{0:string, 1:int, 2:int}>
     */
    public static function foldDiscounts(array $lines): array
    {
        $minus = 0;
        $kept = [];
        foreach ($lines as $l) {
            if ($l[1] < 0) {
                $minus += $l[1] * $l[2];
            } else {
                $kept[] = $l;
            }
        }
        if ($minus === 0 || $kept === []) {
            return $kept;
        }
        $best = 0;
        foreach ($kept as $i => $l) {
            if ($l[1] * $l[2] > $kept[$best][1] * $kept[$best][2]) {
                $best = $i;
            }
        }
        [$label, $unit, $qty] = $kept[$best];
        $kept[$best] = [$label . ($qty > 1 ? ' × ' . $qty : '') . ', remise déduite', max(0, $unit * $qty + $minus), 1];

        return $kept;
    }

    /**
     * Chiffrage envoyé par le site (calculateur flotte), nettoyé : véhicules
     * (libellé, nombre, prix HTVA par passage), passages par mois, durée en
     * mois, remises. JSON prêt à enregistrer, ou null.
     */
    public static function cleanPricing(mixed $raw): ?string
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw) || ($raw['type'] ?? '') !== 'fleet') {
            return null;
        }
        $vehicles = [];
        foreach (array_slice((array) ($raw['vehicles'] ?? []), 0, 12) as $v) {
            if (!is_array($v)) {
                continue;
            }
            $qty = max(0, min(500, (int) ($v['qty'] ?? 0)));
            $unit = max(0, min(1_000_000, (int) ($v['unit_cents'] ?? 0)));
            $label = mb_substr(trim((string) ($v['label'] ?? '')), 0, 80);
            if ($qty > 0 && $label !== '') {
                $vehicles[] = ['label' => $label, 'qty' => $qty, 'unit_cents' => $unit];
            }
        }
        if ($vehicles === []) {
            return null;
        }
        $pct = static fn ($v): float => max(0.0, min(90.0, round((float) $v, 2)));

        return (string) json_encode([
            'type' => 'fleet',
            'vehicles' => $vehicles,
            'per_month' => max(1, min(31, (int) ($raw['per_month'] ?? 1))),
            'freq_label' => mb_substr(trim((string) ($raw['freq_label'] ?? '')), 0, 80),
            'months' => max(1, min(60, (int) ($raw['months'] ?? 12))),
            'eng_label' => mb_substr(trim((string) ($raw['eng_label'] ?? '')), 0, 80),
            'eng_pct' => $pct($raw['eng_pct'] ?? 0),
            'fleet_pct' => $pct($raw['fleet_pct'] ?? 0),
            'fleet_threshold' => max(0, min(500, (int) ($raw['fleet_threshold'] ?? 0))),
        ], JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed>|null chiffrage du site décodé */
    public static function pricing(array $r): ?array
    {
        $p = json_decode((string) ($r['pricing'] ?? ''), true);

        return is_array($p) && ($p['type'] ?? '') === 'fleet' && !empty($p['vehicles']) ? $p : null;
    }

    // --- Libellés ----------------------------------------------------------------

    /** @param array<string, mixed> $r */
    public static function customerName(array $r): string
    {
        $name = trim(((string) ($r['first_name'] ?? '')) . ' ' . ((string) ($r['last_name'] ?? '')));
        $co = trim((string) ($r['company_name'] ?? ''));

        return $co !== '' ? ($name !== '' ? $co . ' (' . $name . ')' : $co) : ($name !== '' ? $name : 'Client');
    }

    /** @param array<string, mixed> $r */
    public static function place(array $r): string
    {
        if (!empty($r['street'])) {
            return trim(trim($r['street'] . ' ' . ($r['number'] ?? '')) . ', ' . ($r['postal_code'] ?? '') . ' ' . ($r['address_city'] ?? ''), ', ');
        }

        return (string) ($r['address_city'] ?? $r['city'] ?? '');
    }

    /** « il y a 2 h », « hier », « 12/05 ». */
    public static function ago(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }
        $then = new \DateTimeImmutable($utc . ' UTC');
        $diff = Clock::nowUtc()->getTimestamp() - $then->getTimestamp();
        if ($diff < 3600) {
            return 'il y a ' . max(1, intdiv($diff, 60)) . ' min';
        }
        if ($diff < 86400) {
            return 'il y a ' . intdiv($diff, 3600) . ' h';
        }
        $days = intdiv($diff, 86400);
        if ($days === 1) {
            return 'hier';
        }
        if ($days < 7) {
            return 'il y a ' . $days . ' jours';
        }

        return DateFmt::eu(Clock::toDisplay($then)->format('Y-m-d'));
    }

    // --- Interne -----------------------------------------------------------------

    /** @param array<string, string> $c */
    public function findOrCreateCustomer(Database $db, array $c): int
    {
        $email = mb_strtolower(trim((string) ($c['email'] ?? '')));
        if ($email !== '') {
            $existing = $db->selectOne('SELECT id, phone FROM customers WHERE email = :e AND anonymized_at IS NULL', ['e' => $email]);
            if ($existing !== null) {
                // Téléphone donné : complète la fiche s'il manquait.
                if (($c['phone'] ?? '') !== '' && trim((string) $existing['phone']) === '') {
                    $db->run('UPDATE customers SET phone = :p WHERE id = :id', ['p' => $c['phone'], 'id' => (int) $existing['id']]);
                }
                if (($c['vat_number'] ?? '') !== '' || ($c['company_name'] ?? '') !== '') {
                    $db->run(
                        "UPDATE customers SET type = 'b2b',
                                company_name = COALESCE(NULLIF(company_name, ''), :co),
                                vat_number = COALESCE(NULLIF(vat_number, ''), :vat)
                          WHERE id = :id",
                        ['co' => ($c['company_name'] ?? '') ?: null, 'vat' => ($c['vat_number'] ?? '') ?: null, 'id' => (int) $existing['id']],
                    );
                }

                return (int) $existing['id'];
            }
        } elseif (($c['phone'] ?? '') !== '') {
            // Sans e-mail (demande au téléphone) : même numéro, même client.
            $digits = preg_replace('/\D+/', '', (string) $c['phone']);
            $tail = substr((string) $digits, -6);
            $rows = strlen($tail) === 6
                ? $db->select('SELECT id, phone FROM customers WHERE phone LIKE :t AND anonymized_at IS NULL', ['t' => '%' . implode('%', str_split($tail)) . '%'])
                : [];
            foreach ($rows as $row) {
                if (strlen((string) $digits) >= 8 && substr((string) preg_replace('/\D+/', '', (string) $row['phone']), -9) === substr((string) $digits, -9)) {
                    return (int) $row['id'];
                }
            }
        }
        $b2b = ($c['company_name'] ?? '') !== '' || ($c['vat_number'] ?? '') !== '';

        return $db->insert('customers', [
            'type' => $b2b ? 'b2b' : 'b2c',
            'first_name' => ($c['first_name'] ?? '') ?: null,
            'last_name' => ($c['last_name'] ?? '') ?: null,
            'company_name' => ($c['company_name'] ?? '') ?: null,
            'vat_number' => ($c['vat_number'] ?? '') ?: null,
            'email' => $email,
            'phone' => ($c['phone'] ?? '') ?: null,
        ]);
    }

    /** @param array<string, string> $a */
    public function findOrCreateAddress(Database $db, int $customerId, array $a): int
    {
        $existing = $db->scalar(
            'SELECT id FROM addresses WHERE customer_id = :c AND street = :s AND COALESCE(number, \'\') = :n AND postal_code = :p LIMIT 1',
            ['c' => $customerId, 's' => $a['street'], 'n' => $a['number'] ?? '', 'p' => $a['postal_code']],
        );
        if ($existing !== null) {
            return (int) $existing;
        }

        return $db->insert('addresses', [
            'customer_id' => $customerId,
            'street' => mb_substr($a['street'], 0, 190),
            'number' => ($a['number'] ?? '') ?: null,
            'postal_code' => mb_substr($a['postal_code'], 0, 10),
            'city' => mb_substr($a['city'] ?? '', 0, 120),
        ]);
    }
}

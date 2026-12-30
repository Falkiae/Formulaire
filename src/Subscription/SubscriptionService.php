<?php

declare(strict_types=1);

namespace Keepnew\Subscription;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\Utilities;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Customer\BillingProfile;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Abonnements de nettoyage auto prépayés.
 *
 *  - 1 voiture = 1 nettoyage. Le SOLDE est la somme des mouvements de
 *    subscription_ledger : achat (+24), reprise de l'ancien outil, passage
 *    réalisé (−2), correction à la main.
 *  - Chaque PASSAGE est un rendez-vous normal (bookings + jobs, à 0 €) relié
 *    à l'abonnement : planning, app technicien, rappels, page « Gérer mon
 *    rendez-vous » fonctionnent tels quels.
 *  - Rien n'est décompté à la réservation : seulement quand le passage est
 *    terminé, avec le nombre de voitures réellement nettoyées. Un passage
 *    annulé à temps ne coûte donc rien et peut être replanifié.
 *  - Voitures au-delà du solde : facturées au prix normal (ligne « hors
 *    abonnement » sur le passage, qui suit alors le circuit habituel :
 *    paiement, brouillon de facture).
 *  - Pas de date de fin obligatoire : l'abonnement court jusqu'au dernier
 *    nettoyage (date limite facultative).
 */
final class SubscriptionService
{
    public const RHYTHMS = [
        'weekly' => 'Toutes les semaines',
        'biweekly' => 'Toutes les 2 semaines',
        'monthly_nth' => 'Tous les mois, même jour de la semaine',
        'monthly_day' => 'Tous les mois, même date',
    ];

    /** Modifiable par le client jusqu'à 48 h avant un passage. */
    public const CLIENT_WINDOW_HOURS = 48;

    private const UPCOMING = "('unscheduled','scheduled','en_route','in_progress')";

    public function __construct(
        private readonly Database $db,
        private readonly CatalogRepository $catalog,
        private readonly BookingEditService $edits,
    ) {
        $this->utilities = new Utilities($db);
    }

    private readonly Utilities $utilities;

    /** La migration 021 est-elle importée ? */
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'bookings', 'subscription_id');
    }

    // --- Lecture ---------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->selectOne('SELECT * FROM subscriptions WHERE id = :id', ['id' => $id]);
    }

    /** @return array<string, mixed>|null */
    public function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }

        return $this->db->selectOne("SELECT * FROM subscriptions WHERE manage_token = :t AND status <> 'cancelled'", ['t' => $token]);
    }

    public function balance(int $id): int
    {
        return (int) $this->db->scalar('SELECT COALESCE(SUM(delta), 0) FROM subscription_ledger WHERE subscription_id = :s', ['s' => $id]);
    }

    /**
     * Tout ce qu'il faut pour la fiche, l'espace client et les e-mails.
     *
     * @return array<string, mixed>
     */
    public function summary(int $id): array
    {
        $sub = $this->find($id);
        if ($sub === null) {
            throw new NotFoundException('Abonnement introuvable.');
        }
        $ledger = $this->db->select(
            'SELECT l.*, b.reference, u.first_name AS user_name
               FROM subscription_ledger l
               LEFT JOIN bookings b ON b.id = l.booking_id
               LEFT JOIN users u ON u.id = l.created_by
              WHERE l.subscription_id = :s ORDER BY l.id DESC',
            ['s' => $id],
        );
        $balance = 0;
        $credited = 0;
        $bonus = 0;
        $used = 0;
        foreach ($ledger as $l) {
            $d = (int) $l['delta'];
            $balance += $d;
            if ($d > 0) {
                $credited += $d;
                if ($l['kind'] === 'adjustment') {
                    $bonus += $d;
                }
            } else {
                $used -= $d;
            }
        }
        $passages = $this->passages($id);
        $plannedCars = 0;
        $next = null;
        foreach ($passages as $p) {
            if ($p['upcoming']) {
                $plannedCars += $p['cars'];
                if ($next === null && $p['start'] !== null) {
                    $next = $p;
                }
            }
        }
        $customer = $this->db->selectOne('SELECT * FROM customers WHERE id = :id', ['id' => (int) $sub['customer_id']]) ?? [];
        $address = $sub['address_id'] !== null
            ? $this->db->selectOne('SELECT * FROM addresses WHERE id = :id', ['id' => (int) $sub['address_id']])
            : null;
        $tech = $sub['technician_id'] !== null
            ? $this->db->selectOne('SELECT id, first_name, last_name FROM technicians WHERE id = :id', ['id' => (int) $sub['technician_id']])
            : null;
        $invoice = $sub['invoice_id'] !== null
            ? $this->db->selectOne('SELECT id, number, status, total_cents FROM invoices WHERE id = :id', ['id' => (int) $sub['invoice_id']])
            : null;

        return [
            'sub' => $sub,
            'customer' => $customer,
            'customer_name' => self::customerName($customer),
            'address' => $address,
            'address_line' => $address !== null ? self::addressLine($address) : '',
            'technician' => $tech,
            'invoice' => $invoice,
            'ledger' => $ledger,
            'balance' => $balance,
            'credited' => $credited,
            'purchased' => $credited - $bonus,
            'bonus' => $bonus,
            'used' => $used,
            'planned_cars' => $plannedCars,
            // Nettoyages payés qui n'ont encore aucune date.
            'to_plan' => max(0, $balance - $plannedCars),
            // Voitures prévues au-delà du solde (seront facturées en plus).
            'over_planned' => max(0, $plannedCars - $balance),
            'passages' => $passages,
            'next' => $next,
            'threshold' => $this->lowThreshold(),
        ];
    }

    /**
     * Passages de l'abonnement, du plus ancien au plus récent.
     *
     * @return list<array<string, mixed>>
     */
    public function passages(int $id): array
    {
        $rows = $this->db->select(
            "SELECT b.id AS booking_id, b.reference, b.status AS booking_status, b.manage_token, b.total_cents,
                    j.id AS job_id, j.status, j.scheduled_start, j.arrival_from, j.arrival_to, j.technician_id,
                    t.first_name AS tech_first, t.last_name AS tech_last,
                    (SELECT COALESCE(SUM(bi.quantity), 0) FROM booking_items bi WHERE bi.booking_id = b.id) AS cars,
                    (SELECT COALESCE(-SUM(l.delta), 0) FROM subscription_ledger l WHERE l.booking_id = b.id AND l.kind = 'passage') AS debited
               FROM bookings b
               JOIN jobs j ON j.booking_id = b.id
               LEFT JOIN technicians t ON t.id = j.technician_id
              WHERE b.subscription_id = :s
              ORDER BY j.scheduled_start IS NULL, j.scheduled_start, b.id",
            ['s' => $id],
        );
        $out = [];
        foreach ($rows as $r) {
            $start = $r['scheduled_start'] !== null ? new \DateTimeImmutable((string) $r['scheduled_start'], new \DateTimeZone('UTC')) : null;
            $from = $r['arrival_from'] !== null ? new \DateTimeImmutable((string) $r['arrival_from'], new \DateTimeZone('UTC')) : $start;
            $to = $r['arrival_to'] !== null ? new \DateTimeImmutable((string) $r['arrival_to'], new \DateTimeZone('UTC')) : null;
            $upcoming = in_array($r['status'], ['unscheduled', 'scheduled', 'en_route', 'in_progress'], true) && $r['booking_status'] !== 'cancelled';
            $out[] = [
                'booking_id' => (int) $r['booking_id'],
                'job_id' => (int) $r['job_id'],
                'reference' => $r['reference'],
                'manage_token' => $r['manage_token'],
                'status' => $r['status'],
                'cars' => (int) $r['cars'],
                'debited' => (int) $r['debited'],
                'extra_cents' => (int) $r['total_cents'],
                'start' => $start,
                'date_label' => $start !== null ? DateFmt::long(Clock::toDisplay($start)) : 'Date à choisir',
                'short_date' => $start !== null ? self::shortDay($start) : '',
                'window' => $from !== null ? Clock::format($from, 'H:i') . ($to !== null ? '–' . Clock::format($to, 'H:i') : '') : '',
                'technician' => trim((string) ($r['tech_first'] ?? '')),
                'technician_id' => $r['technician_id'] !== null ? (int) $r['technician_id'] : null,
                'upcoming' => $upcoming,
                // Le client peut encore changer : plus de 48 h avant.
                'client_editable' => $upcoming && ($start === null || $start->getTimestamp() - Clock::nowUtc()->getTimestamp() > self::CLIENT_WINDOW_HOURS * 3600),
            ];
        }

        return $out;
    }

    /**
     * Liste admin : abonnements actifs d'abord, solde et prochain passage.
     *
     * @return list<array<string, mixed>>
     */
    public function all(string $filter = 'active', string $q = ''): array
    {
        $where = match ($filter) {
            'finished' => "s.status = 'finished'",
            'cancelled' => "s.status = 'cancelled'",
            'all' => '1 = 1',
            default => "s.status = 'active'",
        };
        $params = [];
        if (trim($q) !== '') {
            $where .= " AND (c.company_name LIKE :q OR c.first_name LIKE :q OR c.last_name LIKE :q OR c.email LIKE :q OR s.label LIKE :q)";
            $params['q'] = '%' . trim($q) . '%';
        }

        return $this->db->select(
            "SELECT s.*, c.first_name, c.last_name, c.company_name, c.email,
                    (SELECT COALESCE(SUM(l.delta), 0) FROM subscription_ledger l WHERE l.subscription_id = s.id) AS balance,
                    (SELECT MIN(j.scheduled_start) FROM jobs j JOIN bookings b ON b.id = j.booking_id
                      WHERE b.subscription_id = s.id AND j.status IN " . self::UPCOMING . " AND j.scheduled_start >= UTC_TIMESTAMP()) AS next_start,
                    (SELECT COALESCE(SUM(bi.quantity), 0) FROM booking_items bi JOIN bookings b ON b.id = bi.booking_id
                       JOIN jobs j ON j.id = bi.job_id
                      WHERE b.subscription_id = s.id AND b.status <> 'cancelled' AND j.status IN " . self::UPCOMING . ") AS planned_cars
               FROM subscriptions s JOIN customers c ON c.id = s.customer_id
              WHERE {$where}
              ORDER BY s.status = 'active' DESC, next_start IS NULL, next_start, s.id DESC
              LIMIT 300",
            $params,
        );
    }

    /** @return list<array<string, mixed>> abonnements d'un client */
    public function forCustomer(int $customerId): array
    {
        if (!self::enabled($this->db)) {
            return [];
        }
        return $this->db->select(
            'SELECT s.*, (SELECT COALESCE(SUM(l.delta), 0) FROM subscription_ledger l WHERE l.subscription_id = s.id) AS balance
               FROM subscriptions s WHERE s.customer_id = :c ORDER BY s.id DESC',
            ['c' => $customerId],
        );
    }

    /**
     * Abonnement d'une commande (passage), ou null.
     *
     * @return array<string, mixed>|null
     */
    public function forBooking(int $bookingId): ?array
    {
        if (!self::enabled($this->db)) {
            return null;
        }
        $id = $this->db->scalar('SELECT subscription_id FROM bookings WHERE id = :id', ['id' => $bookingId]);

        return $id !== null ? $this->find((int) $id) : null;
    }

    // --- Création --------------------------------------------------------------

    /**
     * Dates des passages, en heure locale (Y-m-d), à partir de la première.
     *
     * @return list<string>
     */
    public static function dates(string $rhythm, string $firstDate, int $count, ?string $limitDate = null): array
    {
        $tz = new \DateTimeZone('Europe/Brussels');
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $firstDate, $tz);
        if ($first === false || $count < 1) {
            return [];
        }
        $limit = $limitDate !== null && $limitDate !== '' ? \DateTimeImmutable::createFromFormat('!Y-m-d', $limitDate, $tz) : false;
        $nth = (int) ceil((int) $first->format('j') / 7); // 2ᵉ mercredi…
        $lastWeekday = (int) $first->format('j') + 7 > (int) $first->format('t'); // dernier mercredi du mois
        $weekday = strtolower($first->format('l'));
        $out = [];
        for ($i = 0; $i < min($count, 200); $i++) {
            $d = match ($rhythm) {
                'weekly' => $first->modify('+' . $i . ' weeks'),
                'biweekly' => $first->modify('+' . (2 * $i) . ' weeks'),
                'monthly_day' => self::sameDayOfMonth($first, $i),
                default => self::nthWeekday($first->modify('first day of this month')->modify('+' . $i . ' months'), $weekday, $nth, $lastWeekday),
            };
            if ($limit !== false && $d > $limit) {
                break;
            }
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    public static function sameDayOfMonth(\DateTimeImmutable $first, int $i): \DateTimeImmutable
    {
        $month = $first->modify('first day of this month')->modify('+' . $i . ' months');
        $day = min((int) $first->format('j'), (int) $month->format('t'));

        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day);
    }

    public static function nthWeekday(\DateTimeImmutable $monthStart, string $weekday, int $nth, bool $last): \DateTimeImmutable
    {
        if ($last || $nth >= 5) {
            return $monthStart->modify('last ' . $weekday . ' of this month');
        }
        $d = $monthStart->modify('first ' . $weekday . ' of this month');

        return $d->modify('+' . ($nth - 1) . ' weeks');
    }

    /**
     * Prépare les passages : pour chaque date, le technicien libre (celui
     * choisi s'il travaille ce jour-là et n'est ni en congé ni déjà pris, sinon
     * un autre), ou le jour suivant si personne n'est libre.
     *
     * @param list<string> $dates Y-m-d locales
     * @return list<array{date:string, start_utc:string, tech_id:?int, tech_name:string, note:string, moved_from:?string}>
     */
    public function plan(array $dates, string $arrivalFrom, int $durationMin, ?int $preferredTech, ?int $ignoreBookingId = null): array
    {
        $techs = $this->db->select('SELECT id, first_name FROM technicians WHERE is_active = 1 ORDER BY first_name');
        $names = array_column($techs, 'first_name', 'id');
        $order = array_map('intval', array_column($techs, 'id'));
        if ($preferredTech !== null && in_array($preferredTech, $order, true)) {
            $order = array_values(array_unique([$preferredTech, ...$order]));
        }
        $out = [];
        $taken = []; // passages déjà retenus dans ce plan : [tech][start]
        foreach ($dates as $date) {
            $picked = null;
            for ($shift = 0; $shift <= 6 && $picked === null; $shift++) {
                $day = (new \DateTimeImmutable($date . ' 12:00', new \DateTimeZone('Europe/Brussels')))->modify('+' . $shift . ' days')->format('Y-m-d');
                $start = Clock::fromDisplay($day . ' ' . substr($arrivalFrom, 0, 5));
                $end = $start->modify('+' . max(15, $durationMin) . ' minutes');
                foreach ($order as $techId) {
                    if (isset($taken[$techId][$start->format('Y-m-d H:i')])) {
                        continue;
                    }
                    $why = $this->unavailableReason($techId, $start, $end, $ignoreBookingId);
                    if ($why === null) {
                        $picked = [$day, $start, $techId];
                        break;
                    }
                    if ($techId === $preferredTech && $shift === 0) {
                        $prefWhy = $why;
                    }
                }
            }
            if ($picked === null) {
                // Personne de libre sur 7 jours : la date reste, sans technicien.
                $start = Clock::fromDisplay($date . ' ' . substr($arrivalFrom, 0, 5));
                $out[] = ['date' => $date, 'start_utc' => $start->format('Y-m-d H:i:s'), 'tech_id' => null, 'tech_name' => '', 'note' => 'Aucun technicien libre : à attribuer', 'moved_from' => null];
                continue;
            }
            [$day, $start, $techId] = $picked;
            $taken[$techId][$start->format('Y-m-d H:i')] = true;
            $note = '';
            if ($day !== $date) {
                $note = DateFmt::long(new \DateTimeImmutable($date)) . ' déjà complet';
            } elseif ($preferredTech !== null && $techId !== $preferredTech) {
                $note = ($names[$preferredTech] ?? 'Technicien') . ' ' . (($prefWhy ?? '') !== '' ? $prefWhy : 'indisponible');
            }
            $out[] = [
                'date' => $day,
                'start_utc' => $start->format('Y-m-d H:i:s'),
                'tech_id' => $techId,
                'tech_name' => (string) ($names[$techId] ?? ''),
                'note' => $note,
                'moved_from' => $day !== $date ? $date : null,
            ];
            unset($prefWhy);
        }

        return $out;
    }

    /** Pourquoi ce technicien ne peut pas prendre ce créneau (null = libre). */
    public function unavailableReason(int $techId, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc, ?int $ignoreBookingId = null, string $mode = 'onsite', array $ignoreBookings = []): ?string
    {
        $off = $this->db->scalar(
            'SELECT 1 FROM technician_time_off WHERE technician_id = :t AND starts_at < :e AND ends_at > :s LIMIT 1',
            ['t' => $techId, 's' => $startUtc->format('Y-m-d H:i:s'), 'e' => $endUtc->format('Y-m-d H:i:s')],
        );
        if ($off !== null) {
            return 'en congé';
        }
        $localStart = Clock::toDisplay($startUtc);
        $localEnd = Clock::toDisplay($endUtc);
        $works = $this->db->scalar(
            "SELECT 1 FROM technician_availability
              WHERE technician_id = :t AND weekday = :w AND mode IN (:m, 'both')
                AND start_time <= :s AND end_time >= :e
                AND (valid_from IS NULL OR valid_from <= :d) AND (valid_until IS NULL OR valid_until >= :d)
              LIMIT 1",
            ['t' => $techId, 'm' => $mode === 'workshop' ? 'workshop' : 'onsite', 'w' => (int) $localStart->format('w'), 's' => $localStart->format('H:i:s'), 'e' => $localEnd->format('H:i:s'), 'd' => $localStart->format('Y-m-d')],
        );
        if ($works === null) {
            return 'ne travaille pas à cette heure';
        }
        if ($ignoreBookingId !== null) {
            $ignoreBookings[] = $ignoreBookingId;
        }
        $ignore = implode(',', array_map('intval', $ignoreBookings));
        $busy = $this->db->scalar(
            "SELECT 1 FROM jobs WHERE technician_id = :t AND status NOT IN ('cancelled')
                AND scheduled_start IS NOT NULL AND scheduled_end IS NOT NULL
                AND scheduled_start < :e AND scheduled_end > :s" . ($ignore !== '' ? " AND booking_id NOT IN ({$ignore})" : '') . ' LIMIT 1',
            ['t' => $techId, 's' => $startUtc->format('Y-m-d H:i:s'), 'e' => $endUtc->format('Y-m-d H:i:s')],
        );

        return $busy !== null ? 'déjà pris' : null;
    }

    /**
     * Durée d'un nettoyage (une voiture) et prix normal HTVA, du catalogue.
     *
     * @return array{0:int, 1:int, 2:string} prix HTVA, durée (min), libellé
     */
    public function unit(int $serviceId, ?int $variantId): array
    {
        [$price, $duration, $label] = $this->edits->catalogUnit($serviceId, $variantId, 'onsite');

        return [$price, max(15, $duration), $label];
    }

    /**
     * Valide la saisie de création (ou de renouvellement).
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed> valeurs propres
     * @throws ValidationException
     */
    public function validate(array $in): array
    {
        $errors = [];
        $kind = ($in['kind'] ?? 'new') === 'reprise' ? 'reprise' : 'new';
        $customerId = (int) ($in['customer_id'] ?? 0);
        if ($customerId <= 0 || $this->db->scalar('SELECT 1 FROM customers WHERE id = :id AND anonymized_at IS NULL', ['id' => $customerId]) === null) {
            $errors['customer_id'] = 'Choisissez le client (ou créez-le d\'abord dans Clients).';
        }
        $addressId = (int) ($in['address_id'] ?? 0);
        if ($customerId > 0 && ($addressId <= 0 || $this->db->scalar('SELECT 1 FROM addresses WHERE id = :id AND customer_id = :c', ['id' => $addressId, 'c' => $customerId]) === null)) {
            $errors['address_id'] = 'Choisissez l\'adresse des passages.';
        }
        $serviceId = (int) ($in['service_id'] ?? 0);
        $variantId = (int) ($in['variant_id'] ?? 0) ?: null;
        $label = '';
        $unitDuration = 60;
        try {
            [, $unitDuration, $label] = $this->unit($serviceId, $variantId);
        } catch (\Throwable) {
            $errors['service_id'] = 'Choisissez la prestation incluse (proposée à domicile).';
        }
        $total = (int) ($in['total_cleanings'] ?? 0);
        if ($total < 1 || $total > 999) {
            $errors['total_cleanings'] = 'Indiquez le nombre de nettoyages (1 à 999).';
        }
        $priceRaw = str_replace([' ', '€', ','], ['', '', '.'], (string) ($in['price'] ?? ''));
        $price = $priceRaw !== '' && is_numeric($priceRaw) ? (int) round((float) $priceRaw * 100) : -1;
        if ($kind === 'new' && ($price <= 0 || $price > 10_000_000)) {
            $errors['price'] = 'Indiquez le prix total TVAC de l\'abonnement.';
        }
        $used = $kind === 'reprise' ? max(0, (int) ($in['used_before'] ?? 0)) : 0;
        if ($kind === 'reprise' && $used >= max(1, $total)) {
            $errors['used_before'] = 'Il doit rester au moins un nettoyage.';
        }
        $start = (string) ($in['start_date'] ?? '');
        if (\DateTimeImmutable::createFromFormat('!Y-m-d', $start) === false) {
            $errors['start_date'] = 'Indiquez la date de début.';
        }
        $limit = trim((string) ($in['limit_date'] ?? ''));
        if ($limit !== '' && (\DateTimeImmutable::createFromFormat('!Y-m-d', $limit) === false || $limit < $start)) {
            $errors['limit_date'] = 'La date limite doit suivre le début (ou rester vide).';
        }
        $rhythm = array_key_exists((string) ($in['rhythm'] ?? ''), self::RHYTHMS) ? (string) $in['rhythm'] : 'monthly_nth';
        $cars = max(1, min(50, (int) ($in['cars_per_passage'] ?? 1)));
        $from = preg_match('/^\d{1,2}:\d{2}$/', (string) ($in['arrival_from'] ?? '')) ? (string) $in['arrival_from'] : '08:30';
        $to = preg_match('/^\d{1,2}:\d{2}$/', (string) ($in['arrival_to'] ?? '')) ? (string) $in['arrival_to'] : '';
        if ($to === '' || strcmp(str_pad($to, 5, '0', STR_PAD_LEFT), str_pad($from, 5, '0', STR_PAD_LEFT)) <= 0) {
            $to = (new \DateTimeImmutable('2000-01-01 ' . $from))->modify('+60 minutes')->format('H:i');
        }
        // Véhicule à domicile : pas de passage sans eau ni électricité.
        $utilities = $this->utilities->serviceNeeds($serviceId);
        if ($utilities && ($in['utilities'] ?? '') !== 'yes') {
            $errors['utilities'] = ($in['utilities'] ?? '') === 'no'
                ? 'Sans eau ni électricité, pas de passage à domicile : l\'abonnement ne peut pas être créé.'
                : 'Demandez au client s\'il peut fournir l\'eau et l\'électricité.';
        }
        $techId = (int) ($in['technician_id'] ?? 0) ?: null;
        $firstDate = (string) ($in['first_date'] ?? $start);
        if (\DateTimeImmutable::createFromFormat('!Y-m-d', $firstDate) === false) {
            $firstDate = $start;
        }
        $balance = $total - $used;
        $passages = (int) ($in['passages'] ?? 0);
        if ($passages <= 0) {
            $passages = (int) ceil(max(0, $balance) / $cars);
        }
        if ($errors !== []) {
            throw new ValidationException($errors, (string) reset($errors));
        }

        return [
            'kind' => $kind, 'customer_id' => $customerId, 'address_id' => $addressId,
            'service_id' => $serviceId, 'variant_id' => $variantId, 'label' => $label,
            'total_cleanings' => $total, 'price_cents' => max(0, $price), 'used_before' => $used,
            'start_date' => $start, 'limit_date' => $limit !== '' ? $limit : null,
            'rhythm' => $rhythm, 'cars_per_passage' => $cars, 'arrival_from' => $from, 'arrival_to' => $to,
            'technician_id' => $techId, 'first_date' => $firstDate, 'passages' => min(200, $passages),
            'balance' => $balance, 'unit_duration' => $unitDuration, 'utilities' => $utilities,
            'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 2000),
        ];
    }

    /**
     * Crée l'abonnement, son solde, ses passages et (nouvel abonnement) son
     * brouillon de facture.
     *
     * @param array<string, mixed> $v valeurs de validate()
     * @param list<array{date:string, start_utc:string, tech_id:?int}> $plan passages retenus
     */
    public function create(array $v, array $plan, ?int $userId, ?int $renewsId = null): int
    {
        return $this->db->transaction(function (Database $db) use ($v, $plan, $userId, $renewsId): int {
            $id = $db->insert('subscriptions', [
                'customer_id' => $v['customer_id'],
                'address_id' => $v['address_id'],
                'service_id' => $v['service_id'],
                'variant_id' => $v['variant_id'],
                'label' => $v['label'],
                'kind' => $v['kind'],
                'total_cleanings' => $v['total_cleanings'],
                'price_cents' => $v['price_cents'],
                'start_date' => $v['start_date'],
                'limit_date' => $v['limit_date'],
                'status' => 'active',
                'manage_token' => bin2hex(random_bytes(24)),
                'rhythm' => $v['rhythm'],
                'cars_per_passage' => $v['cars_per_passage'],
                'arrival_from' => $v['arrival_from'] . ':00',
                'arrival_to' => $v['arrival_to'] . ':00',
                'technician_id' => $v['technician_id'],
                'note' => $v['note'] !== '' ? $v['note'] : null,
                'created_by' => $userId,
            ]);
            if ($v['kind'] === 'reprise') {
                $db->insert('subscription_ledger', ['subscription_id' => $id, 'delta' => $v['total_cleanings'], 'kind' => 'reprise', 'note' => 'Reprise de l\'ancien outil', 'created_by' => $userId]);
                if ($v['used_before'] > 0) {
                    $db->insert('subscription_ledger', ['subscription_id' => $id, 'delta' => -$v['used_before'], 'kind' => 'reprise', 'note' => 'Déjà utilisés avant la reprise', 'created_by' => $userId]);
                }
            } else {
                $db->insert('subscription_ledger', ['subscription_id' => $id, 'delta' => $v['total_cleanings'], 'kind' => 'purchase', 'note' => 'Achat', 'created_by' => $userId]);
            }

            if (!empty($v['utilities'])) {
                $this->utilities->confirmAll('subscriptions', $id);
            }
            $sub = $db->selectOne('SELECT * FROM subscriptions WHERE id = :id', ['id' => $id]) ?? [];
            $left = (int) $v['balance'];
            foreach ($plan as $p) {
                if ($left <= 0) {
                    break;
                }
                $cars = min((int) $v['cars_per_passage'], $left);
                $this->insertPassage($db, $sub, $cars, $p['start_utc'], $p['tech_id'] ?? null);
                $left -= $cars;
            }

            if ($v['kind'] === 'new' && $v['price_cents'] > 0) {
                $invoiceId = $this->draftInvoice($db, $sub);
                $db->run('UPDATE subscriptions SET invoice_id = :i WHERE id = :id', ['i' => $invoiceId, 'id' => $id]);
            }
            if ($renewsId !== null) {
                $db->run('UPDATE subscriptions SET renewed_to_id = :n WHERE id = :id', ['n' => $id, 'id' => $renewsId]);
            }

            return $id;
        });
    }

    /**
     * Brouillon de facture de l'abonnement : une ligne, le prix total TVAC.
     *
     * @param array<string, mixed> $sub
     */
    private function draftInvoice(Database $db, array $sub): int
    {
        $customer = $db->selectOne('SELECT * FROM customers WHERE id = :id', ['id' => (int) $sub['customer_id']]) ?? [];
        $addrId = $customer['billing_address_id'] ?? $sub['address_id'];
        $address = $addrId !== null ? $db->selectOne('SELECT * FROM addresses WHERE id = :id', ['id' => (int) $addrId]) : null;
        $isCompany = trim((string) ($customer['company_name'] ?? '')) !== '' || trim((string) ($customer['vat_number'] ?? '')) !== '';
        $person = trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? ''));
        $rate = 2100;
        $total = (int) $sub['price_cents'];
        $net = Money::netForTvac($total, $rate);
        $qty = (int) $sub['total_cleanings'];
        $id = $db->insert('invoices', [
            'booking_id' => null,
            'customer_id' => (int) $sub['customer_id'],
            'number' => null,
            'series' => '',
            'invoice_type' => 'full',
            'status' => 'draft',
            'vat_rate_bp' => $rate,
            'subtotal_cents' => $net,
            'vat_cents' => $total - $net,
            'total_cents' => $total,
            'bill_name' => $isCompany && trim((string) $customer['company_name']) !== '' ? trim((string) $customer['company_name']) : ($person !== '' ? $person : 'Client'),
            'bill_contact' => $isCompany && $person !== '' ? $person : null,
            'bill_vat' => $isCompany && trim((string) ($customer['vat_number'] ?? '')) !== '' ? BillingProfile::normalizeVat((string) $customer['vat_number']) : null,
            'bill_address' => $address !== null ? self::addressLine($address, "\n") : null,
            'bill_email' => trim((string) ($customer['billing_email'] ?? '')) !== '' ? trim((string) $customer['billing_email']) : ($customer['email'] ?? null),
            'bill_company' => $isCompany ? 1 : 0,
            'bill_full' => 1,
        ]);
        $unit = intdiv($net, max(1, $qty));
        $lines = [['description' => 'Abonnement ' . $qty . ' × ' . $sub['label'], 'quantity' => $qty, 'unit_price_cents' => $unit, 'line_total_cents' => $unit * $qty]];
        if ($unit * $qty !== $net) {
            $lines = [['description' => 'Abonnement ' . $qty . ' nettoyages · ' . $sub['label'], 'quantity' => 1, 'unit_price_cents' => $net, 'line_total_cents' => $net]];
        }
        foreach ($lines as $i => $l) {
            $db->insert('invoice_lines', $l + ['invoice_id' => $id, 'vat_rate_bp' => $rate, 'sort_order' => $i]);
        }

        return $id;
    }

    /**
     * Crée un passage : commande à 0 €, une ligne « (abonnement) » de N
     * voitures, un rendez-vous à domicile. Sans date : en attente du choix du
     * client (lien de prise de rendez-vous).
     *
     * @param array<string, mixed> $sub
     */
    private function insertPassage(Database $db, array $sub, int $cars, ?string $startUtc, ?int $techId): int
    {
        [, $unitDuration, $label] = $this->unit((int) $sub['service_id'], $sub['variant_id'] !== null ? (int) $sub['variant_id'] : null);
        $active = $unitDuration * $cars;
        $terms = $db->scalar('SELECT id FROM terms_versions WHERE is_current = 1 LIMIT 1');
        $status = $startUtc !== null ? 'confirmed' : 'pending';
        // Eau et électricité : la réponse vaut pour tout l'abonnement.
        $answer = ($sub['utilities_at'] ?? null) !== null ? ['utilities_at' => $sub['utilities_at'], 'utilities_by' => 'office'] : [];
        $bookingId = $db->insert('bookings', $answer + [
            'reference' => 'TMP-' . bin2hex(random_bytes(6)),
            'customer_id' => (int) $sub['customer_id'],
            'subscription_id' => (int) $sub['id'],
            'address_id' => $sub['address_id'],
            'booking_mode' => 'instant',
            'status' => $status,
            'payment_status' => 'not_required',
            'subtotal_cents' => 0,
            'discount_cents' => 0,
            'travel_surcharge_cents' => 0,
            'vat_cents' => 0,
            'total_cents' => 0,
            'vat_rate_bp' => 2100,
            'terms_version_id' => $terms !== null ? (int) $terms : null,
            'total_duration_min' => $active,
            'manage_token' => bin2hex(random_bytes(24)),
            'source' => json_encode(['origin' => 'abonnement']),
        ]);
        $db->run('UPDATE bookings SET reference = :r WHERE id = :id', ['r' => sprintf('KN-%d-%06d', (int) Clock::nowUtc()->format('Y'), $bookingId), 'id' => $bookingId]);

        $end = $arrivalTo = null;
        if ($startUtc !== null) {
            $s = new \DateTimeImmutable($startUtc, new \DateTimeZone('UTC'));
            $end = $s->modify('+' . $active . ' minutes')->format('Y-m-d H:i:s');
            $arrivalTo = $s->modify('+' . $this->windowMinutes($sub) . ' minutes')->format('Y-m-d H:i:s');
        }
        $jobId = $db->insert('jobs', [
            'booking_id' => $bookingId,
            'mode' => 'onsite',
            'technician_id' => $techId,
            'address_id' => $sub['address_id'],
            'scheduled_start' => $startUtc,
            'scheduled_end' => $end,
            'arrival_from' => $startUtc,
            'arrival_to' => $arrivalTo,
            'active_duration_min' => $active,
            'occupancy_duration_min' => $active,
            'status' => $startUtc !== null ? 'scheduled' : 'unscheduled',
        ]);
        $db->insert('booking_items', [
            'booking_id' => $bookingId,
            'job_id' => $jobId,
            'service_id' => (int) $sub['service_id'],
            'variant_id' => $sub['variant_id'],
            'mode' => 'onsite',
            'quantity' => $cars,
            'unit_price_cents' => 0,
            'unit_duration_min' => $unitDuration,
            'line_total_cents' => 0,
            'label_snapshot' => $label . ' (abonnement)',
            'config_snapshot' => json_encode(['mode' => 'onsite', 'source' => 'abonnement'], JSON_UNESCAPED_UNICODE),
        ]);
        $db->insert('booking_status_history', [
            'booking_id' => $bookingId, 'job_id' => $jobId, 'new_status' => $status,
            'note' => 'Passage d\'abonnement (' . $cars . ' voiture' . ($cars > 1 ? 's' : '') . ')',
        ]);

        return $bookingId;
    }

    /** @param array<string, mixed> $sub */
    private function windowMinutes(array $sub): int
    {
        if (!empty($sub['arrival_from']) && !empty($sub['arrival_to'])) {
            $m = (int) ((strtotime('2000-01-01 ' . $sub['arrival_to']) - strtotime('2000-01-01 ' . $sub['arrival_from'])) / 60);
            if ($m > 0) {
                return $m;
            }
        }

        return 60;
    }

    // --- Vie de l'abonnement --------------------------------------------------

    /**
     * Ajoute des passages (admin « Planifier des passages »).
     *
     * @param list<array{date:string, start_utc:string, tech_id:?int}> $plan
     * @return list<int> commandes créées
     */
    public function addPassages(int $id, array $plan, int $cars): array
    {
        $sub = $this->find($id);
        if ($sub === null || $sub['status'] === 'cancelled') {
            throw new NotFoundException('Abonnement introuvable.');
        }
        if ($this->utilities->subscriptionWaiting($sub)) {
            throw new HttpException(422, Utilities::refusal());
        }

        return $this->db->transaction(function (Database $db) use ($sub, $plan, $cars): array {
            $ids = [];
            foreach ($plan as $p) {
                $ids[] = $this->insertPassage($db, $sub, max(1, $cars), $p['start_utc'], $p['tech_id'] ?? null);
            }
            if ($sub['status'] === 'finished' && $ids !== []) {
                $db->run("UPDATE subscriptions SET status = 'active' WHERE id = :id", ['id' => (int) $sub['id']]);
            }

            return $ids;
        });
    }

    /**
     * Le client choisit lui-même la date d'un nettoyage pas encore planifié :
     * un passage sans date, puis le calendrier de choix habituel.
     *
     * @return string jeton de la commande (lien /rdv/{token}/choisir)
     */
    public function planByClient(int $id, int $cars): string
    {
        $s = $this->summary($id);
        $cars = max(1, min($cars, (int) $s['to_plan']));
        if ((int) $s['to_plan'] < 1) {
            throw new \DomainException('Tous vos nettoyages ont déjà une date.');
        }
        // Un passage sans date déjà ouvert : on le réutilise.
        $open = $this->db->selectOne(
            "SELECT b.manage_token FROM bookings b JOIN jobs j ON j.booking_id = b.id
              WHERE b.subscription_id = :s AND b.status = 'pending' AND j.status = 'unscheduled' LIMIT 1",
            ['s' => $id],
        );
        if ($open !== null) {
            return (string) $open['manage_token'];
        }
        $sub = $s['sub'];

        return (string) $this->db->transaction(function (Database $db) use ($sub, $cars): string {
            $bookingId = $this->insertPassage($db, $sub, $cars, null, null);

            return (string) $db->scalar('SELECT manage_token FROM bookings WHERE id = :id', ['id' => $bookingId]);
        });
    }

    /**
     * Change le nombre de voitures d'un passage à venir (client ou admin).
     *
     * @return string|null erreur à afficher
     */
    public function setPassageCars(int $bookingId, int $cars, bool $byClient = false): ?string
    {
        $sub = $this->forBooking($bookingId);
        if ($sub === null) {
            return 'Passage introuvable.';
        }
        $passage = null;
        foreach ($this->passages((int) $sub['id']) as $p) {
            if ($p['booking_id'] === $bookingId) {
                $passage = $p;
            }
        }
        if ($passage === null || !$passage['upcoming']) {
            return 'Ce passage n\'est plus modifiable.';
        }
        if ($byClient && !$passage['client_editable']) {
            return 'Ce passage a lieu dans moins de 48 h : appelez-nous pour le modifier.';
        }
        $cars = max(1, min(50, $cars));
        if ($byClient) {
            $s = $this->summary((int) $sub['id']);
            $free = (int) $s['balance'] - ((int) $s['planned_cars'] - $passage['cars']);
            if ($cars > $free) {
                return 'Il vous reste ' . max(0, $free) . ' nettoyage' . ($free > 1 ? 's' : '') . ' disponible' . ($free > 1 ? 's' : '') . ' pour ce passage. Pour plus de voitures, contactez-nous.';
            }
        }
        $item = $this->db->selectOne(
            "SELECT id FROM booking_items WHERE booking_id = :b AND unit_price_cents = 0 ORDER BY id LIMIT 1",
            ['b' => $bookingId],
        );
        if ($item === null) {
            return 'Passage introuvable.';
        }
        $this->edits->updateLine($bookingId, (int) $item['id'], 0, $cars);

        return null;
    }

    /**
     * Fin d'un passage : décompte les voitures nettoyées dans la limite du
     * solde ; les voitures en plus passent en ligne « hors abonnement » au
     * prix normal (la commande suit alors le circuit habituel). À appeler
     * AVANT de marquer le rendez-vous terminé.
     *
     * $outside : voitures lavées hors abonnement alors que le solde suffisait.
     *
     * @return array{included:int, extra:int, balance_before:int, balance_after:int, extra_cents:int}
     */
    public function recordPassage(int $bookingId, int $carsDone, ?int $userId, int $outside = 0): array
    {
        $sub = $this->forBooking($bookingId);
        if ($sub === null) {
            throw new NotFoundException('Passage introuvable.');
        }
        $already = (int) $this->db->scalar(
            "SELECT COALESCE(-SUM(delta), 0) FROM subscription_ledger WHERE booking_id = :b AND kind = 'passage'",
            ['b' => $bookingId],
        );
        $balance = $this->balance((int) $sub['id']);
        if ($already > 0) {
            // Déjà décompté (double clic) : rien ne bouge.
            return ['included' => $already, 'extra' => 0, 'balance_before' => $balance + $already, 'balance_after' => $balance, 'extra_cents' => 0];
        }
        $carsDone = max(0, min(50, $carsDone));
        $included = min($carsDone, max(0, $balance));
        $extra = $carsDone - $included + max(0, min(50, $outside));

        $items = $this->db->select('SELECT * FROM booking_items WHERE booking_id = :b ORDER BY id', ['b' => $bookingId]);
        $main = null;
        foreach ($items as $it) {
            if ((int) $it['unit_price_cents'] === 0 && $main === null) {
                $main = $it;
            }
        }
        if ($main !== null && $included > 0 && (int) $main['quantity'] !== $included) {
            $this->edits->updateLine($bookingId, (int) $main['id'], 0, $included);
        }
        if ($extra > 0) {
            $jobId = (int) $this->db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => $bookingId]);
            $itemId = $this->edits->addCatalogLine($bookingId, $jobId, (int) $sub['service_id'], $sub['variant_id'] !== null ? (int) $sub['variant_id'] : null, $extra);
            $this->db->run(
                'UPDATE booking_items SET label_snapshot = CONCAT(label_snapshot, :s) WHERE id = :id',
                ['s' => ' (hors abonnement)', 'id' => $itemId],
            );
            if ($included === 0 && $main !== null) {
                // Plus aucun nettoyage inclus : la ligne à 0 € disparaît.
                $this->edits->removeLine($bookingId, (int) $main['id']);
            }
            $this->db->run("UPDATE bookings SET payment_status = 'pending' WHERE id = :id AND payment_status = 'not_required'", ['id' => $bookingId]);
        }
        if ($included > 0) {
            $this->db->insert('subscription_ledger', [
                'subscription_id' => (int) $sub['id'], 'booking_id' => $bookingId, 'delta' => -$included,
                'kind' => 'passage', 'note' => $included . ' voiture' . ($included > 1 ? 's' : ''), 'created_by' => $userId,
            ]);
        }

        return [
            'included' => $included,
            'extra' => $extra,
            'balance_before' => $balance,
            'balance_after' => $balance - $included,
            'extra_cents' => (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :id', ['id' => $bookingId]),
        ];
    }

    /**
     * Après la fin d'un passage : l'abonnement est-il épuisé ?
     *
     * @return array{low:bool, finished:bool} e-mails à envoyer
     */
    public function afterPassage(int $id): array
    {
        $s = $this->summary($id);
        $sub = $s['sub'];
        $low = false;
        $finished = false;
        if ($sub['low_notified_at'] === null && $sub['renewal_requested_at'] === null && $s['balance'] > 0 && $s['balance'] <= $s['threshold']) {
            $this->db->run('UPDATE subscriptions SET low_notified_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $id]);
            $low = true;
        }
        $hasUpcoming = array_filter($s['passages'], static fn (array $p): bool => $p['upcoming']) !== [];
        if ($s['balance'] <= 0 && !$hasUpcoming && $sub['status'] === 'active') {
            $this->db->run("UPDATE subscriptions SET status = 'finished' WHERE id = :id", ['id' => $id]);
            if ($sub['ended_notified_at'] === null) {
                $this->db->run('UPDATE subscriptions SET ended_notified_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $id]);
                $finished = true;
            }
        }

        return ['low' => $low, 'finished' => $finished];
    }

    /**
     * Passage terminé (déjà décompté par recordPassage, rendez-vous marqué
     * terminé) : décompte au client, « plus que N » une fois, fin.
     */
    public function notifyAfterPassage(\Keepnew\Notification\NotificationService $notifications, int $bookingId): void
    {
        $sub = $this->forBooking($bookingId);
        if ($sub === null) {
            return;
        }
        $id = (int) $sub['id'];
        $flags = $this->afterPassage($id);
        try {
            $notifications->triggerSubscription(\Keepnew\Notification\NotificationService::SUB_USAGE, $id, $bookingId);
            if ($flags['low']) {
                $notifications->triggerSubscription(\Keepnew\Notification\NotificationService::SUB_LOW, $id);
            }
            if ($flags['finished']) {
                $notifications->triggerSubscription(\Keepnew\Notification\NotificationService::SUB_ENDED, $id);
            }
        } catch (\Throwable) {
            // Un e-mail raté ne doit pas bloquer la clôture du passage.
        }
    }

    /** Correction du solde à la main (geste commercial, erreur…). */
    public function adjust(int $id, int $delta, string $note, ?int $userId): ?string
    {
        if ($delta === 0 || abs($delta) > 999) {
            return 'Indiquez un nombre de nettoyages à ajouter (+) ou retirer (−).';
        }
        $note = mb_substr(trim($note), 0, 255);
        if ($note === '') {
            return 'Indiquez la raison (elle reste dans l\'historique).';
        }
        if ($this->balance($id) + $delta < 0) {
            return 'Le solde ne peut pas devenir négatif.';
        }
        $this->db->insert('subscription_ledger', ['subscription_id' => $id, 'delta' => $delta, 'kind' => 'adjustment', 'note' => $note, 'created_by' => $userId]);
        if ($delta > 0) {
            $this->db->run("UPDATE subscriptions SET status = 'active' WHERE id = :id AND status = 'finished'", ['id' => $id]);
        }

        return null;
    }

    /**
     * Pour l'écran de fin d'un passage (admin et app technicien) : solde,
     * voitures prévues, prix normal d'une voiture en plus (HTVA).
     *
     * @return array{id:int, label:string, balance:int, planned:int, unit_ht:int, debited:int}|null
     */
    public function passageInfo(int $bookingId): ?array
    {
        $sub = $this->forBooking($bookingId);
        if ($sub === null) {
            return null;
        }
        $planned = (int) $this->db->scalar(
            'SELECT COALESCE(SUM(quantity), 0) FROM booking_items WHERE booking_id = :b AND unit_price_cents = 0',
            ['b' => $bookingId],
        );
        $debited = (int) $this->db->scalar(
            "SELECT COALESCE(-SUM(delta), 0) FROM subscription_ledger WHERE booking_id = :b AND kind = 'passage'",
            ['b' => $bookingId],
        );
        [$price] = $this->unit((int) $sub['service_id'], $sub['variant_id'] !== null ? (int) $sub['variant_id'] : null);

        return [
            'id' => (int) $sub['id'],
            'label' => (string) $sub['label'],
            'balance' => $this->balance((int) $sub['id']),
            'planned' => max(1, $planned),
            'unit_ht' => (int) $price,
            'debited' => $debited,
        ];
    }

    /** Le client demande à renouveler (bouton de l'e-mail ou de son espace). */
    public function requestRenewal(int $id): bool
    {
        return $this->db->run(
            'UPDATE subscriptions SET renewal_requested_at = UTC_TIMESTAMP() WHERE id = :id AND renewal_requested_at IS NULL AND renewed_to_id IS NULL',
            ['id' => $id],
        ) > 0;
    }

    /**
     * Arrête l'abonnement : les passages à venir sont annulés. Le solde reste
     * visible dans l'historique.
     *
     * @return list<int> commandes annulées
     */
    public function stop(int $id, ?int $userId): array
    {
        $bookings = array_map('intval', array_column($this->db->select(
            "SELECT DISTINCT b.id FROM bookings b JOIN jobs j ON j.booking_id = b.id
              WHERE b.subscription_id = :s AND b.status IN ('pending', 'confirmed') AND j.status IN ('unscheduled', 'scheduled')",
            ['s' => $id],
        ), 'id'));
        $this->db->transaction(function (Database $db) use ($id, $bookings, $userId): void {
            foreach ($bookings as $b) {
                $db->run("UPDATE jobs SET status = 'cancelled' WHERE booking_id = :b AND status IN ('unscheduled', 'scheduled')", ['b' => $b]);
                $db->run("UPDATE bookings SET status = 'cancelled' WHERE id = :b", ['b' => $b]);
                $db->insert('booking_status_history', ['booking_id' => $b, 'new_status' => 'cancelled', 'changed_by' => $userId, 'note' => 'Abonnement arrêté']);
            }
            $db->run("UPDATE subscriptions SET status = 'cancelled' WHERE id = :id", ['id' => $id]);
        });

        return $bookings;
    }

    /** Demandes de renouvellement et abonnements presque épuisés (Accueil). */
    public function tasks(): array
    {
        if (!self::enabled($this->db)) {
            return ['renewals' => [], 'unplanned' => []];
        }
        $renewals = $this->db->select(
            "SELECT s.id, s.label, s.renewal_requested_at, c.first_name, c.last_name, c.company_name
               FROM subscriptions s JOIN customers c ON c.id = s.customer_id
              WHERE s.renewal_requested_at IS NOT NULL AND s.renewed_to_id IS NULL AND s.status <> 'cancelled'
              ORDER BY s.renewal_requested_at",
        );

        return ['renewals' => $renewals];
    }

    public function lowThreshold(): int
    {
        $v = $this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'subscription.low_threshold'");

        return max(0, (int) ($v ?? 4));
    }

    // --- Mise en forme ---------------------------------------------------------

    /** @param array<string, mixed> $customer */
    public static function customerName(array $customer): string
    {
        $company = trim((string) ($customer['company_name'] ?? ''));
        $person = trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? ''));

        return $company !== '' ? $company : ($person !== '' ? $person : 'Client');
    }

    /** @param array<string, mixed> $a */
    public static function addressLine(array $a, string $sep = ', '): string
    {
        return trim(trim(($a['street'] ?? '') . ' ' . ($a['number'] ?? '')) . (!empty($a['box']) ? ' bte ' . $a['box'] : ''))
            . $sep . trim(($a['postal_code'] ?? '') . ' ' . ($a['city'] ?? ''));
    }

    /** « Mer. 12 mai » */
    public static function shortDay(\DateTimeImmutable $utc): string
    {
        $l = Clock::toDisplay($utc);
        $days = ['Dim.', 'Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.'];
        $months = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

        return $days[(int) $l->format('w')] . ' ' . $l->format('j') . ' ' . $months[(int) $l->format('n') - 1];
    }

    public static function cleanings(int $n): string
    {
        return $n . ' nettoyage' . (abs($n) > 1 ? 's' : '');
    }

    public static function cars(int $n): string
    {
        return $n . ' voiture' . ($n > 1 ? 's' : '');
    }
}

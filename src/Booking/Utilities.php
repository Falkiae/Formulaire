<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Eau et électricité : à domicile, un véhicule ne se nettoie pas sans un
 * robinet et une prise. Aucune date ne se pose tant que la réponse n'est pas
 * « Oui », ni en ligne, ni au bureau.
 *
 * Quels services : `services.needs_utilities` (Services → Lieu et équipe).
 * La réponse vit sur la commande (`bookings.utilities_at`, vide = pas de
 * réponse) ; une série ou un abonnement la garde pour toutes ses dates.
 * Rien ici ne s'applique à l'atelier.
 */
final class Utilities
{
    /** Raison donnée par le technicien sur place (« Client absent ou problème »). */
    public const REASON = 'Pas d\'eau ou pas d\'électricité';

    /** Textes montrés au client, modifiables sur la fiche d'un service. */
    public const TEXTS = [
        'question' => 'Pouvez-vous nous fournir l\'eau et l\'électricité ?',
        'help' => 'C\'est indispensable pour nettoyer un véhicule à domicile. Nous apportons tout le reste.',
        'no' => 'Sans eau ni électricité, nous ne pouvons pas nettoyer votre véhicule chez vous. À l\'atelier, tout est prévu.',
        'prep' => 'Un robinet et une prise électrique près du véhicule.',
    ];

    /**
     * Une ligne qui demande l'eau et l'électricité : service du catalogue
     * coché, ou prestation sur mesure notée « C'est un véhicule »
     * (config_snapshot). Alias attendus : bi = booking_items, s = services (LEFT JOIN).
     */
    private const LINE = "(s.needs_utilities = 1 OR (bi.service_id IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(bi.config_snapshot, '$.utilities')) = '1'))";

    /** @var list<int>|null */
    private ?array $serviceIds = null;

    public function __construct(private readonly Database $db)
    {
    }

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'bookings', 'utilities_at') && SchemaStatus::hasColumn($db, 'services', 'needs_utilities');
    }

    private function on(): bool
    {
        return self::enabled($this->db);
    }

    // --- Textes -----------------------------------------------------------------------

    /** @return array{question:string, help:string, no:string, prep:string} */
    public function texts(): array
    {
        $texts = self::TEXTS;
        foreach ($this->db->select("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'utilities.%'") as $r) {
            $k = substr((string) $r['key'], strlen('utilities.'));
            if (isset($texts[$k]) && trim((string) $r['value']) !== '') {
                $texts[$k] = trim((string) $r['value']);
            }
        }

        return $texts;
    }

    /** @param array<string, mixed> $texts un texte vide revient au texte d'origine */
    public function saveTexts(array $texts): void
    {
        foreach (self::TEXTS as $k => $default) {
            if (!array_key_exists($k, $texts)) {
                continue;
            }
            $v = mb_substr(trim((string) $texts[$k]), 0, 400);
            $this->db->run(
                "INSERT INTO settings (`key`, `value`, value_type, `group`, label) VALUES (:k, :v, 'string', 'booking', :l)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
                ['k' => 'utilities.' . $k, 'v' => $v !== '' ? $v : $default, 'l' => 'Eau et électricité'],
            );
        }
    }

    // --- Faut-il la réponse ? ------------------------------------------------------------

    /** @return list<int> services qui demandent l'eau et l'électricité à domicile */
    public function serviceIds(): array
    {
        if (!$this->on()) {
            return [];
        }

        return $this->serviceIds ??= array_map('intval', array_column($this->db->select('SELECT id FROM services WHERE needs_utilities = 1'), 'id'));
    }

    public function serviceNeeds(int $serviceId): bool
    {
        return in_array($serviceId, $this->serviceIds(), true);
    }

    /** @param list<array<string, mixed>> $lines lignes de panier ou de saisie (service_id, mode ; `utilities` : véhicule sur mesure) */
    public function linesNeed(array $lines): bool
    {
        foreach ($lines as $l) {
            if (($l['mode'] ?? 'onsite') === 'onsite' && ((!empty($l['utilities']) && $this->on()) || $this->serviceNeeds((int) ($l['service_id'] ?? 0)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * La commande demande-t-elle l'eau et l'électricité ? $at = 'onsite' :
     * comme si elle se faisait à domicile (passage de l'atelier au domicile).
     */
    public function bookingNeeds(int $bookingId, ?string $at = null): bool
    {
        if (!$this->on() || $at === 'workshop') {
            return false;
        }

        return $this->db->scalar(
            'SELECT 1 FROM booking_items bi LEFT JOIN services s ON s.id = bi.service_id
              WHERE bi.booking_id = :b AND ' . self::LINE . ($at === null ? " AND bi.mode = 'onsite'" : '') . ' LIMIT 1',
            ['b' => $bookingId],
        ) !== null;
    }

    /** Réponse encore attendue : aucune date ne peut être posée à domicile. */
    public function waiting(int $bookingId, ?string $at = null): bool
    {
        return $this->bookingNeeds($bookingId, $at)
            && $this->db->scalar('SELECT utilities_at FROM bookings WHERE id = :b', ['b' => $bookingId]) === null;
    }

    /** Il en manque : signalé sur place par le technicien, à régler par le bureau. */
    public function missing(int $bookingId): bool
    {
        return $this->on() && $this->db->scalar('SELECT utilities_by FROM bookings WHERE id = :b', ['b' => $bookingId]) === 'missing';
    }

    /**
     * Série dont les dates demandent encore la réponse (commande type à
     * domicile, série sans « Oui »).
     *
     * @param array<string, mixed> $series ligne de booking_series
     */
    public function seriesWaiting(array $series): bool
    {
        if (!$this->on() || ($series['utilities_at'] ?? null) !== null) {
            return false;
        }
        $tpl = json_decode((string) $series['template'], true);

        return is_array($tpl) && $this->linesNeed(array_map(
            static fn (array $i): array => [
                'service_id' => (int) $i['service_id'], 'mode' => (string) $tpl['mode'],
                'utilities' => $i['service_id'] === null && self::flagged($i['config_snapshot'] ?? null),
            ],
            (array) ($tpl['items'] ?? []),
        ));
    }

    /** Prestation sur mesure notée « C'est un véhicule » (config_snapshot) ? */
    public static function flagged(?string $config): bool
    {
        return !empty((json_decode((string) $config, true) ?: [])['utilities']);
    }

    /** @param array<string, mixed> $sub ligne de subscriptions (toujours à domicile) */
    public function subscriptionWaiting(array $sub): bool
    {
        return $this->on() && ($sub['utilities_at'] ?? null) === null && $this->serviceNeeds((int) $sub['service_id']);
    }

    /** « Oui » donné pour toute une série ou tout un abonnement ($table). */
    public function confirmAll(string $table, int $id): void
    {
        $column = ['booking_series' => 'series_id', 'subscriptions' => 'subscription_id'][$table] ?? null;
        if ($column === null || !$this->on()) {
            return;
        }
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $this->db->run("UPDATE {$table} SET utilities_at = :n WHERE id = :id", ['n' => $now, 'id' => $id]);
        $this->confirmUpcoming($column, $id, $now, 'office');
    }

    public function assertReady(int $bookingId): void
    {
        if ($this->waiting($bookingId)) {
            throw new HttpException(422, self::refusal());
        }
    }

    public static function refusal(): string
    {
        return 'Pour un véhicule à domicile, confirmez d\'abord l\'eau et l\'électricité. Sans elles, le nettoyage se fait à l\'atelier.';
    }

    /**
     * Où en est la commande, pour la fiche.
     *
     * @return array{status:string, detail:string}|null null = rien à demander ;
     *                                                   status : yes, missing, unknown
     */
    public function state(int $bookingId): ?array
    {
        if (!$this->bookingNeeds($bookingId)) {
            return null;
        }
        $b = $this->db->selectOne('SELECT utilities_at, utilities_by, series_id, subscription_id FROM bookings WHERE id = :b', ['b' => $bookingId]);
        if (($b['utilities_at'] ?? null) === null) {
            return ['status' => ($b['utilities_by'] ?? '') === 'missing' ? 'missing' : 'unknown', 'detail' => ''];
        }

        return ['status' => 'yes', 'detail' => match ((string) $b['utilities_by']) {
            'client' => 'répondu par le client à la réservation',
            'tech' => 'constaté sur place par le technicien',
            default => !empty($b['subscription_id']) ? 'confirmé pour tout l\'abonnement'
                : (!empty($b['series_id']) ? 'confirmé pour toute la série' : 'confirmé par le bureau'),
        }];
    }

    // --- La réponse -----------------------------------------------------------------------

    /**
     * « Oui » : la date peut être posée. Une série ou un abonnement la garde
     * pour toutes ses dates à venir (sauf constat fait sur place).
     *
     * @param string $by client, office ou tech
     */
    public function confirm(int $bookingId, string $by): void
    {
        if (!$this->on()) {
            return;
        }
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $this->db->run('UPDATE bookings SET utilities_at = :n, utilities_by = :w WHERE id = :b', ['n' => $now, 'w' => $by, 'b' => $bookingId]);
        if ($by === 'tech') {
            return;
        }
        $b = $this->db->selectOne('SELECT series_id, subscription_id FROM bookings WHERE id = :b', ['b' => $bookingId]) ?? [];
        foreach (['series_id' => 'booking_series', 'subscription_id' => 'subscriptions'] as $column => $table) {
            if (empty($b[$column])) {
                continue;
            }
            $this->db->run("UPDATE {$table} SET utilities_at = COALESCE(utilities_at, :n) WHERE id = :id", ['n' => $now, 'id' => (int) $b[$column]]);
            $this->confirmUpcoming($column, (int) $b[$column], $now, $by);
        }
    }

    private function confirmUpcoming(string $column, int $id, string $now, string $by): void
    {
        $this->db->run(
            "UPDATE bookings b SET b.utilities_at = :n, b.utilities_by = :w
              WHERE b.{$column} = :id AND b.utilities_at IS NULL AND b.utilities_by IS NULL AND b.status IN ('pending','confirmed')
                AND EXISTS (SELECT 1 FROM booking_items bi LEFT JOIN services s ON s.id = bi.service_id
                             WHERE bi.booking_id = b.id AND bi.mode = 'onsite' AND " . self::LINE . ")",
            ['n' => $now, 'w' => $by, 'id' => $id],
        );
    }

    /** Il en manque finalement (constaté par le technicien). */
    public function markMissing(int $bookingId): void
    {
        if ($this->on()) {
            $this->db->run("UPDATE bookings SET utilities_at = NULL, utilities_by = 'missing' WHERE id = :b", ['b' => $bookingId]);
        }
    }

    /** À l'atelier : la réponse ne sert plus. Un retour à domicile la redemande. */
    public function forget(int $bookingId): void
    {
        if ($this->on()) {
            $this->db->run('UPDATE bookings SET utilities_at = NULL, utilities_by = NULL WHERE id = :b', ['b' => $bookingId]);
        }
    }

    /** « Celui-ci et les suivants » : la série suit la réponse de ce rendez-vous. @param list<int> $following */
    public function copyTo(int $bookingId, int $seriesId, array $following): void
    {
        if (!$this->on()) {
            return;
        }
        $b = $this->db->selectOne('SELECT utilities_at, utilities_by FROM bookings WHERE id = :b', ['b' => $bookingId]) ?? ['utilities_at' => null, 'utilities_by' => null];
        $this->db->run('UPDATE booking_series SET utilities_at = :a WHERE id = :s', ['a' => $b['utilities_at'], 's' => $seriesId]);
        if ($following !== []) {
            $this->db->run(
                'UPDATE bookings SET utilities_at = :a, utilities_by = :w WHERE id IN (' . implode(',', array_map('intval', $following)) . ')',
                ['a' => $b['utilities_at'], 'w' => $b['utilities_by']],
            );
        }
    }

    // --- Démarrage : rendez-vous pris avant la règle ----------------------------------------

    /**
     * Rendez-vous à domicile à venir sans réponse : à vérifier une fois. Une
     * série ou un abonnement ne compte que pour un.
     *
     * @return list<array{booking_id:int, job_id:int, name:string, phone:string, start:string, city:string, label:string, count:int}>
     */
    public function toCheck(): array
    {
        if (!$this->on()) {
            return [];
        }
        $rows = [];
        foreach ($this->db->select(
            "SELECT b.id AS booking_id, b.series_id, b.subscription_id, MIN(j.id) AS job_id, MIN(j.scheduled_start) AS start,
                    MIN(a.city) AS city, c.first_name, c.last_name, c.company_name, c.phone, MIN(bi.label_snapshot) AS label
               FROM bookings b
               JOIN jobs j ON j.booking_id = b.id AND j.status = 'scheduled' AND j.mode = 'onsite' AND j.scheduled_start >= :now
               JOIN booking_items bi ON bi.booking_id = b.id AND bi.mode = 'onsite'
               LEFT JOIN services s ON s.id = bi.service_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN addresses a ON a.id = j.address_id
              WHERE b.utilities_at IS NULL AND b.status = 'confirmed' AND " . self::LINE . "
              GROUP BY b.id, b.series_id, b.subscription_id, c.first_name, c.last_name, c.company_name, c.phone
              ORDER BY start, b.id",
            ['now' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        ) as $r) {
            $key = !empty($r['series_id']) ? 's' . $r['series_id'] : (!empty($r['subscription_id']) ? 'a' . $r['subscription_id'] : 'b' . $r['booking_id']);
            if (isset($rows[$key])) {
                $rows[$key]['count']++;
                continue;
            }
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $rows[$key] = [
                'booking_id' => (int) $r['booking_id'],
                'job_id' => (int) $r['job_id'],
                'name' => $name !== '' ? $name : (string) $r['company_name'],
                'phone' => trim((string) $r['phone']),
                'start' => (string) $r['start'],
                'city' => (string) $r['city'],
                'label' => (string) $r['label'],
                'count' => 1,
            ];
        }

        return array_values($rows);
    }
}

<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Availability\AvailabilityEngine;
use Keepnew\Availability\AvailabilityRepository;
use Keepnew\Availability\AvailabilityService;
use Keepnew\Availability\EngineConfig;
use Keepnew\Availability\JobDraft;
use Keepnew\Availability\TimeSlot;
use Keepnew\Availability\ZoneResolver;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\GeoProviderInterface;
use Keepnew\Support\Clock;

/**
 * Créneaux réellement disponibles pour la REPLANIFICATION d'un job déjà
 * planifié (tous techniciens éligibles confondus), pour le sélecteur de
 * créneaux du panneau job. Construit sur les mêmes briques bas niveau que le
 * moteur de disponibilité public (AvailabilityEngine, pur, réutilisé tel
 * quel). La durée/compétences du job sont reconstruites via
 * AvailabilityService::splitIntoJobs() — la même mécanique catalogue que le
 * tunnel public — plutôt que figées sur les colonnes stockées au moment de
 * la réservation initiale, avec repli sur ces colonnes stockées si le
 * catalogue a changé depuis (ex. mode retiré du service) et empêche de
 * reconstruire la ligne : une replanification ne doit jamais échouer à
 * cause d'un changement de configuration ultérieur.
 *
 * Le sélecteur peut aussi rechercher des créneaux pour l'AUTRE mode que celui
 * actuel du job (bascule Domicile/Atelier) : `$targetMode`/`$addressId`
 * permettent de simuler « et si ce job était en {mode} » sans rien modifier
 * en base — seule la confirmation finale (DispatchService::reschedule(), à la
 * soumission du formulaire) écrit réellement le changement.
 */
final class RescheduleAvailabilityService
{
    public function __construct(
        private readonly Database $db,
        private readonly AvailabilityRepository $repo,
        private readonly CatalogRepository $catalog,
        private readonly ZoneResolver $zoneResolver,
        private readonly GeoProviderInterface $geo,
        private readonly AvailabilityService $availability,
    ) {
    }

    /**
     * Dates d'un mois ayant au moins un créneau réellement libre (pour griser
     * les jours impossibles du mini-calendrier). Une invocation légère du
     * moteur par jour, plafonnée à 1 créneau (on ne veut savoir que "oui/non").
     *
     * @param int|null $technicianId seulement les créneaux de ce technicien (app)
     * @return list<string> dates "Y-m-d"
     */
    public function datesWithSlots(int $jobId, string $monthYm, ?string $targetMode = null, ?int $addressId = null, ?int $technicianId = null): array
    {
        $job = $this->loadJob($jobId, $targetMode, $addressId, $technicianId);
        if ($job === null) {
            return [];
        }

        $tz = new \DateTimeZone(Clock::DISPLAY_TZ);
        $first = new \DateTimeImmutable($monthYm . '-01', $tz);
        $last = $first->modify('last day of this month');
        $config = $this->config(maxSlotsPerJob: 1);

        $dates = [];
        $cursor = $first;
        while ($cursor <= $last) {
            $dateStr = $cursor->format('Y-m-d');
            $from = $cursor->setTime(0, 0);
            $to = $cursor->setTime(23, 59);
            if ($this->computeSlots($job, $from, $to, $config) !== []) {
                $dates[] = $dateStr;
            }
            $cursor = $cursor->modify('+1 day');
        }

        return $dates;
    }

    /**
     * Créneaux libres d'un jour donné, groupés par heure avec la liste des
     * techniciens réellement disponibles à chacun.
     *
     * @param int|null $technicianId seulement les créneaux de ce technicien (app)
     * @return array<string, list<array{id:int, name:string, bay_id:?int}>> "H:i" => [{id,name,bay_id}, ...]
     */
    public function slotsForDate(int $jobId, string $date, ?string $targetMode = null, ?int $addressId = null, ?int $technicianId = null): array
    {
        $job = $this->loadJob($jobId, $targetMode, $addressId, $technicianId);
        if ($job === null) {
            return [];
        }

        $tz = new \DateTimeZone(Clock::DISPLAY_TZ);
        $day = new \DateTimeImmutable($date, $tz);
        $from = $day->setTime(0, 0);
        $to = $day->setTime(23, 59);
        $config = $this->config(maxSlotsPerJob: 200);

        $slots = $this->computeSlots($job, $from, $to, $config);
        $techNames = $this->technicianNames();

        $grouped = [];
        foreach ($slots as $slot) {
            $time = Clock::format($slot->start, 'H:i');
            $techId = $slot->technicianId;
            $grouped[$time][$techId] = ['id' => $techId, 'name' => $techNames[$techId] ?? ('#' . $techId), 'bay_id' => $slot->bayId];
        }
        foreach ($grouped as $time => $techs) {
            $grouped[$time] = array_values($techs);
        }
        ksort($grouped);

        return $grouped;
    }

    /**
     * Créneaux proposés AU CLIENT pour une prestation préparée dans l'admin
     * (lien « choisissez votre rendez-vous ») : mêmes règles que le formulaire
     * public (délai minimum, horizon, une proposition par heure de départ).
     *
     * @return list<TimeSlot>
     */
    public function clientSlots(int $jobId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $job = $this->loadJob($jobId);
        if ($job === null) {
            return [];
        }

        return $this->computeSlots($job, $from, $to, $this->availability->publicEngineConfig());
    }

    /**
     * @return array{id:int, draft:JobDraft, mode:string, locationId:?int, point:?GeoPoint, technicianId:?int}|null
     */
    private function loadJob(int $jobId, ?string $targetMode = null, ?int $addressId = null, ?int $technicianId = null): ?array
    {
        $job = $this->db->selectOne(
            'SELECT j.mode, j.technician_id, j.active_duration_min, j.occupancy_duration_min, j.location_id,
                    b.customer_id, a.lat, a.lng, a.postal_code
             FROM jobs j
             JOIN bookings b ON b.id = j.booking_id
             LEFT JOIN addresses a ON a.id = j.address_id
             WHERE j.id = :id',
            ['id' => $jobId],
        );
        if ($job === null) {
            return null;
        }

        $storedMode = (string) $job['mode'];
        $mode = in_array($targetMode, ['onsite', 'workshop'], true) ? $targetMode : $storedMode;
        $switchingMode = $mode !== $storedMode;

        if ($mode === 'onsite') {
            $addressRow = null;
            if ($addressId !== null && $addressId > 0) {
                $addressRow = $this->db->selectOne(
                    'SELECT lat, lng, postal_code FROM addresses WHERE id = :id AND customer_id = :cid',
                    ['id' => $addressId, 'cid' => (int) $job['customer_id']],
                );
            }
            if ($addressRow === null && !$switchingMode) {
                $addressRow = $job; // adresse déjà chargée du job (mode inchangé)
            }
            if ($addressRow === null) {
                // Changement vers domicile sans adresse fournie : première adresse du client.
                $addressRow = $this->db->selectOne(
                    'SELECT lat, lng, postal_code FROM addresses WHERE customer_id = :cid ORDER BY id LIMIT 1',
                    ['cid' => (int) $job['customer_id']],
                );
            }
            $point = $addressRow !== null
                ? new GeoPoint(
                    $addressRow['lat'] !== null ? (float) $addressRow['lat'] : null,
                    $addressRow['lng'] !== null ? (float) $addressRow['lng'] : null,
                    $addressRow['postal_code'],
                )
                : null;
        } else {
            $point = null;
        }

        $locationId = $switchingMode && $mode === 'workshop'
            ? $this->repo->defaultWorkshopLocationId()
            : ($job['location_id'] !== null ? (int) $job['location_id'] : null);

        // Client sans adresse du tout en ciblant le domicile : aucun créneau
        // possible, plutôt qu'une erreur (cohérent avec le refus déjà en
        // place à la soumission dans JobController::updateSchedule()).
        if ($mode === 'onsite' && $point === null) {
            return null;
        }

        $draft = $this->buildDraft($jobId, $mode, $point, (int) $job['active_duration_min'], (int) $job['occupancy_duration_min']);
        if (!$switchingMode && (int) $job['active_duration_min'] > 0) {
            // La durée du rendez-vous lui-même (le bureau a pu la changer),
            // pas celle du catalogue : c'est elle qui sera vérifiée.
            $active = (int) $job['active_duration_min'];
            $draft = new JobDraft($draft->mode, $active, max($active, (int) $job['occupancy_duration_min']), $draft->requiredSkillIds, $draft->point);
        }
        if ($technicianId !== null && (int) $job['technician_id'] === $technicianId) {
            // Il a déjà ce rendez-vous : le bureau le lui a confié, avec ou
            // sans la compétence dans sa fiche. Seule la date change.
            $draft = new JobDraft($draft->mode, $draft->activeDurationMin, $draft->occupancyDurationMin, [], $draft->point);
        }

        return [
            'id' => $jobId,
            'draft' => $draft,
            'mode' => $mode,
            'locationId' => $locationId,
            'point' => $point,
            'technicianId' => $technicianId,
        ];
    }

    /**
     * Reconstruit le JobDraft via AvailabilityService::splitIntoJobs() — même
     * mécanique catalogue/variantes/extras que le tunnel public — à partir des
     * lignes réellement réservées (booking_items + extras). Repli sur les
     * durées/compétences figées en base si cette reconstruction échoue (ex. un
     * mode a été retiré du service depuis la réservation, Phase N) : une
     * replanification d'un job déjà accepté ne doit jamais échouer à cause
     * d'un changement de configuration ultérieur.
     */
    private function buildDraft(int $jobId, string $mode, ?GeoPoint $point, int $fallbackActive, int $fallbackOccupancy): JobDraft
    {
        $rows = $this->db->select(
            "SELECT bi.id, bi.service_id, bi.mode, bi.variant_id, bi.quantity, bi.unit_duration_min,
                    GROUP_CONCAT(bie.extra_id) AS extra_ids
             FROM booking_items bi
             LEFT JOIN booking_item_extras bie ON bie.booking_item_id = bi.id
             WHERE bi.job_id = :j
             GROUP BY bi.id",
            ['j' => $jobId],
        );

        // Prestations sur mesure : leur durée s'ajoute, aucune compétence requise.
        $own = 0;
        foreach ($rows as $k => $r) {
            if ($r['service_id'] === null) {
                $own += (int) $r['unit_duration_min'] * max(1, (int) $r['quantity']);
                unset($rows[$k]);
            }
        }
        if ($rows === [] && $own > 0) {
            return new JobDraft($mode, $own, $own, [], $point);
        }

        // Le mode de chaque ligne est forcé au mode CIBLÉ (pas le mode
        // d'origine stocké sur booking_items) : en cas de bascule de mode
        // dans le sélecteur, on veut le prix/la durée/les compétences du
        // catalogue pour le NOUVEAU mode, comme le fait déjà
        // DispatchService::reschedule() à la soumission (recomputeDurations).
        $lines = array_map(static fn (array $r): array => [
            'service_id' => (int) $r['service_id'],
            'mode' => $mode,
            'variant_id' => $r['variant_id'] !== null ? (int) $r['variant_id'] : null,
            'extra_ids' => $r['extra_ids'] !== null ? array_map('intval', explode(',', (string) $r['extra_ids'])) : [],
            'quantity' => (int) $r['quantity'],
        ], array_values($rows));

        try {
            $jobs = $this->availability->splitIntoJobs($lines, $point);
            $draft = $jobs[$mode] ?? null;
            if ($draft !== null) {
                return $own === 0 ? $draft : new JobDraft($mode, $draft->activeDurationMin + $own, $draft->occupancyDurationMin + $own, $draft->requiredSkillIds, $point);
            }
        } catch (\InvalidArgumentException) {
            // Catalogue changé depuis la réservation (mode/variante/extra retiré) : repli ci-dessous.
        }

        $skillIds = [];
        foreach (array_unique(array_column($lines, 'service_id')) as $serviceId) {
            foreach ($this->catalog->serviceSkillIds($serviceId) as $skillId) {
                if (!in_array($skillId, $skillIds, true)) {
                    $skillIds[] = $skillId;
                }
            }
        }

        return new JobDraft($mode, $fallbackActive, $fallbackOccupancy, $skillIds, $point);
    }

    /**
     * @param array{id:int, draft:JobDraft, mode:string, locationId:?int, point:?GeoPoint, technicianId:?int} $job
     * @return list<TimeSlot>
     */
    private function computeSlots(array $job, \DateTimeImmutable $from, \DateTimeImmutable $to, EngineConfig $config): array
    {
        $engine = new AvailabilityEngine($config, $this->geo);
        $only = static fn (array $contexts): array => $job['technicianId'] === null ? $contexts
            : array_values(array_filter($contexts, static fn ($ctx): bool => $ctx->technicianId === $job['technicianId']));

        if ($job['mode'] === 'workshop') {
            if ($job['locationId'] === null) {
                return [];
            }

            // NB: on exclut le job lui-même (dernier paramètre) — sinon il se
            // bloquerait sur son propre créneau actuel.
            $contexts = $only($this->repo->technicianContexts($from, $to, 'workshop', $job['id'], $job['locationId']));
            $bays = $this->repo->bayContexts($job['locationId'], $from, $to, $job['id']);

            return $engine->workshopSlots($job['draft'], $contexts, $bays, $from, $to, Clock::nowUtc(), $this->repo->locationPoint($job['locationId']));
        }

        $contexts = $only($this->repo->technicianContexts($from, $to, 'onsite', $job['id']));

        // Filtrage par zone si l'adresse résout à une zone connue — repli
        // volontairement permissif si le filtrage ne laisse plus AUCUN
        // technicien candidat (adresse hors zone connue, ou zone valide mais
        // plus aucun technicien actif n'y est assigné depuis la réservation
        // initiale) : on ne doit jamais bloquer la replanification d'un job
        // déjà accepté à cause d'un changement de configuration entre-temps.
        if ($job['point'] !== null) {
            $zone = $this->zoneResolver->resolve($job['point'], $this->repo->zones());
            if ($zone->inZone && $zone->matchedZoneIds !== []) {
                $filtered = array_values(array_filter(
                    $contexts,
                    fn ($ctx): bool => array_intersect($this->repo->technicianZoneIds($ctx->technicianId), $zone->matchedZoneIds) !== [],
                ));
                if ($filtered !== []) {
                    $contexts = $filtered;
                }
            }
        }

        return $engine->onsiteSlots($job['draft'], $contexts, $from, $to, Clock::nowUtc());
    }

    /**
     * @return array<int, string>
     */
    private function technicianNames(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT id, first_name, last_name FROM technicians WHERE is_active = 1') as $t) {
            $out[(int) $t['id']] = trim($t['first_name'] . ' ' . $t['last_name']);
        }

        return $out;
    }

    private function config(int $maxSlotsPerJob): EngineConfig
    {
        $s = [];
        foreach ($this->db->select("SELECT `key`, `value` FROM settings WHERE `group` = 'availability'") as $row) {
            $s[$row['key']] = $row['value'];
        }

        return new EngineConfig(
            slotStepMin: (int) ($s['availability.slot_step_min'] ?? 30),
            minLeadHours: 0, // replanification interne : pas de délai minimum imposé à l'admin
            horizonDays: (int) ($s['availability.horizon_days'] ?? 90),
            setupBufferMin: (int) ($s['availability.setup_buffer_min'] ?? 15),
            maxJobDurationMin: (int) ($s['availability.max_job_duration_min'] ?? 360),
            maxSlotsPerJob: $maxSlotsPerJob,
        );
    }
}

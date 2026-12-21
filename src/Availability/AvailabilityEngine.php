<?php

declare(strict_types=1);

namespace Keepnew\Availability;

use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\GeoProviderInterface;
use Keepnew\Support\Clock;

/**
 * Moteur de disponibilité — cœur du système.
 *
 * Pur (aucun accès base) : reçoit des contextes déjà construits (fenêtres UTC,
 * blocs occupés) et produit des créneaux réservables. La construction des
 * contextes depuis la base est le rôle d'AvailabilityRepository.
 *
 * Deux branches :
 *  - DOMICILE : filtrage compétences, génération de créneaux, et surtout
 *    CONTRÔLE DU TEMPS DE TRAJET entre le job précédent et le job suivant du
 *    technicien (le créneau est rejeté si trajet + job dépasse le gap).
 *  - ATELIER : la ressource limitante est le POSTE (bay) autant que le
 *    technicien ; un créneau n'est proposé que si un poste ET un technicien
 *    compétent sont libres simultanément. Sortie = dépôt + reprise estimée.
 *
 * Tout est raisonné en UTC (robuste au changement d'heure d'été).
 */
final class AvailabilityEngine
{
    /** Écart de route en dessous duquel on préfère le technicien le moins chargé. */
    private const DETOUR_TOLERANCE_MIN = 10;

    /** @var array<string, ?int> */
    private array $routeMemo = [];

    public function __construct(
        private readonly EngineConfig $config,
        private readonly GeoProviderInterface $geo,
    ) {
    }

    /**
     * Branche DOMICILE : créneaux avec contrôle de trajet.
     *
     * @param list<TechnicianContext> $technicians  Déjà filtrés par zone
     * @return list<TimeSlot>
     */
    public function onsiteSlots(
        JobDraft $job,
        array $technicians,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
        \DateTimeImmutable $nowUtc,
    ): array {
        $minBookable = $nowUtc->modify("+{$this->config->minLeadHours} hours");
        $horizon = $nowUtc->modify("+{$this->config->horizonDays} days");
        if ($toDate > $horizon) {
            $toDate = $horizon;
        }

        // Bloc occupé par le technicien = travail actif + buffer setup/rangement.
        $blockMin = $job->activeDurationMin + $this->config->setupBufferMin;
        $slots = [];

        foreach ($this->eachLocalDate($fromDate, $toDate) as $dateStr) {
            // Une heure de départ = un seul créneau, confié au technicien qui
            // ajoute le moins de route (voir better()). Clé : timestamp.
            /** @var array<int, array{slot: TimeSlot, detour: ?int, load: int, rank: int}> $best */
            $best = [];
            $rank = 0;
            foreach ($this->techniciansForDate($technicians, $dateStr) as $tech) {
                $rank++;
                if (!$tech->hasSkills($job->requiredSkillIds)) {
                    continue;
                }
                // Limite de jobs/jour/technicien (les holds ne comptent pas).
                if (count($tech->busy($dateStr)) >= $tech->maxJobsPerDay) {
                    continue;
                }

                foreach ($tech->windows($dateStr) as $window) {
                    $busy = $tech->busy($dateStr);
                    foreach ($this->gridStarts($window, $blockMin, $minBookable, $fromDate, $toDate) as $start) {
                        $blockEnd = $start->modify("+{$blockMin} minutes");
                        $candidate = new Interval($start, $blockEnd);

                        if ($this->overlapsAny($candidate, $busy)) {
                            continue;
                        }

                        [$prev, $next] = $this->neighbours($candidate, $busy);

                        // Trajet depuis le job précédent (0 si premier job du jour).
                        $travelIn = $prev !== null && $prev->point !== null && $job->point !== null
                            ? $this->travelMinutes($prev->point, $job->point)
                            : 0;
                        if ($prev !== null && $prev->interval->end->modify("+{$travelIn} minutes") > $start) {
                            continue;
                        }

                        // Trajet vers le job suivant (0 si dernier job du jour).
                        $travelOut = $next !== null && $next->point !== null && $job->point !== null
                            ? $this->travelMinutes($job->point, $next->point)
                            : 0;
                        if ($next !== null && $blockEnd->modify("+{$travelOut} minutes") > $next->interval->start) {
                            continue;
                        }

                        $slot = new TimeSlot(
                            start: $start,
                            end: $start->modify("+{$job->activeDurationMin} minutes"),
                            technicianId: $tech->technicianId,
                            mode: 'onsite',
                            travelInMin: $prev !== null ? $travelIn : null,
                            travelOutMin: $next !== null ? $travelOut : null,
                        );

                        if ($this->config->oneSlotPerStart) {
                            $entry = [
                                'slot' => $slot,
                                'detour' => $this->detourMinutes($tech, $job, $prev, $next),
                                'load' => count($busy),
                                'rank' => $rank,
                            ];
                            $ts = $start->getTimestamp();
                            if (!isset($best[$ts]) || $this->better($entry, $best[$ts])) {
                                $best[$ts] = $entry;
                            }
                            continue;
                        }

                        $slots[] = $slot;
                        if (count($slots) >= $this->config->maxSlotsPerJob) {
                            return $this->sortSlots($slots);
                        }
                    }
                }
            }

            if ($best !== []) {
                ksort($best);
                foreach ($best as $winner) {
                    $slots[] = $winner['slot'];
                    if (count($slots) >= $this->config->maxSlotsPerJob) {
                        return $this->sortSlots($slots);
                    }
                }
            }
        }

        return $this->sortSlots($slots);
    }

    /**
     * Minutes de route qu'ajoute ce rendez-vous à la journée du technicien :
     * départ (rendez-vous précédent, sinon son point de départ) → client →
     * arrivée (rendez-vous suivant, sinon son point de départ), moins le
     * trajet direct départ → arrivée. Null si on ne peut pas le savoir
     * (adresse du client ou point de départ inconnus).
     */
    private function detourMinutes(TechnicianContext $tech, JobDraft $job, ?BusyBlock $prev, ?BusyBlock $next): ?int
    {
        $from = $prev?->point ?? $tech->homePoint;
        $to = $next?->point ?? $tech->homePoint;
        if ($job->point === null || !$this->locatable($job->point) || !$this->locatable($from) || !$this->locatable($to)) {
            return null;
        }
        $in = $this->routeMinutes($from, $job->point);
        $out = $this->routeMinutes($job->point, $to);
        if ($in === null || $out === null) {
            return null;
        }
        $direct = $prev === null && $next === null ? 0 : ($this->routeMinutes($from, $to) ?? 0);

        return max(0, $in + $out - $direct);
    }

    /**
     * Le candidat $a passe-t-il devant $b pour la même heure ? D'abord le
     * moins de route ajoutée ; à 10 minutes près, le moins chargé du jour ;
     * puis le moins de route ; enfin l'ordre d'origine. Un technicien dont on
     * ne connaît pas le trajet passe après ceux dont on le connaît.
     *
     * @param array{detour: ?int, load: int, rank: int} $a
     * @param array{detour: ?int, load: int, rank: int} $b
     */
    private function better(array $a, array $b): bool
    {
        if (($a['detour'] === null) !== ($b['detour'] === null)) {
            return $a['detour'] !== null;
        }
        if ($a['detour'] !== null && abs($a['detour'] - $b['detour']) > self::DETOUR_TOLERANCE_MIN) {
            return $a['detour'] < $b['detour'];
        }

        return [$a['load'], $a['detour'] ?? 0, $a['rank']] < [$b['load'], $b['detour'] ?? 0, $b['rank']];
    }

    private function locatable(GeoPoint $p): bool
    {
        return $p->hasCoordinates() || ($p->postal !== null && $p->postal !== '');
    }

    /** Trajet en minutes, mémorisé le temps de la recherche ; null si inconnu. */
    private function routeMinutes(GeoPoint $from, GeoPoint $to): ?int
    {
        $key = $from->lat . ',' . $from->lng . ',' . $from->postal . '>' . $to->lat . ',' . $to->lng . ',' . $to->postal;
        if (!array_key_exists($key, $this->routeMemo)) {
            $seconds = $this->geo->travelSeconds($from, $to);
            $this->routeMemo[$key] = $seconds === null ? null : (int) ceil($seconds / 60);
        }

        return $this->routeMemo[$key];
    }

    /**
     * Branche ATELIER : poste + technicien compétent libres simultanément.
     *
     * @param list<TechnicianContext> $technicians
     * @param list<BayContext> $bays
     * @return list<TimeSlot>
     */
    public function workshopSlots(
        JobDraft $job,
        array $technicians,
        array $bays,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
        \DateTimeImmutable $nowUtc,
        ?GeoPoint $workshopPoint = null,
    ): array {
        $minBookable = $nowUtc->modify("+{$this->config->minLeadHours} hours");
        $horizon = $nowUtc->modify("+{$this->config->horizonDays} days");
        if ($toDate > $horizon) {
            $toDate = $horizon;
        }

        $active = $job->activeDurationMin;
        // Immobilisation du poste (séchage) : au moins la durée active.
        $occupancy = max($job->occupancyDurationMin, $active);
        $slots = [];

        foreach ($this->eachLocalDate($fromDate, $toDate) as $dateStr) {
            $seen = [];
            foreach ($this->techniciansForDate($technicians, $dateStr) as $tech) {
                if (!$tech->hasSkills($job->requiredSkillIds)) {
                    continue;
                }
                foreach ($tech->windows($dateStr) as $window) {
                    $techBusy = $tech->busy($dateStr);
                    foreach ($this->gridStarts($window, $occupancy, $minBookable, $fromDate, $toDate) as $start) {
                        $techBlock = new Interval($start, $start->modify("+{$active} minutes"));
                        $bayBlock = new Interval($start, $start->modify("+{$occupancy} minutes"));

                        // Le technicien doit être libre pendant le travail actif.
                        if ($this->overlapsAny($techBlock, $techBusy)) {
                            continue;
                        }

                        // Journée mixte route + atelier : il doit avoir le
                        // temps de revenir d'un client, puis de repartir chez
                        // le suivant (0 entre deux jobs à l'atelier).
                        [$prev, $next] = $this->neighbours($techBlock, $techBusy);
                        if ($workshopPoint !== null) {
                            if ($prev !== null && $prev->point !== null
                                && $prev->interval->end->modify('+' . $this->travelMinutes($prev->point, $workshopPoint) . ' minutes') > $start) {
                                continue;
                            }
                            if ($next !== null && $next->point !== null
                                && $techBlock->end->modify('+' . $this->travelMinutes($workshopPoint, $next->point) . ' minutes') > $next->interval->start) {
                                continue;
                            }
                        }

                        // Il faut un poste libre pendant toute l'immobilisation.
                        $bayId = $this->firstFreeBay($bays, $bayBlock, $dateStr);
                        if ($bayId === null) {
                            continue;
                        }

                        if ($this->config->oneSlotPerStart) {
                            if (isset($seen[$start->getTimestamp()])) {
                                continue;
                            }
                            $seen[$start->getTimestamp()] = true;
                        }

                        $slots[] = new TimeSlot(
                            start: $start,
                            end: $start->modify("+{$active} minutes"),
                            technicianId: $tech->technicianId,
                            mode: 'workshop',
                            bayId: $bayId,
                            pickupAt: $bayBlock->end,
                        );

                        if (count($slots) >= $this->config->maxSlotsPerJob) {
                            return $this->sortSlots($slots);
                        }
                    }
                }
            }
        }

        return $this->sortSlots($slots);
    }

    // --- Helpers ---------------------------------------------------------------

    /**
     * Points de départ candidats sur la grille (pas configurable), alignés sur
     * le début de la fenêtre, tels que [start, start+durationMin] tienne dans la
     * fenêtre et que start respecte le délai minimum de réservation.
     *
     * @return \Generator<\DateTimeImmutable>
     */
    private function gridStarts(
        Interval $window,
        int $durationMin,
        \DateTimeImmutable $minBookable,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): \Generator {
        $step = $this->config->slotStepMin;
        $cursor = $window->start;

        while (true) {
            $end = $cursor->modify("+{$durationMin} minutes");
            if ($end > $window->end) {
                break;
            }
            // Bornes de la fenêtre demandée : eachLocalDate() parcourt des
            // journées entières, si bien que le jour où tombe $toDate (le 1er
            // du mois suivant, pour un calendrier mensuel) était proposé en
            // entier — ses créneaux s'ajoutaient au « 1er » du mois affiché.
            if ($cursor >= $minBookable && $cursor >= $fromDate && $cursor < $toDate) {
                yield $cursor;
            }
            $cursor = $cursor->modify("+{$step} minutes");
        }
    }

    /**
     * @param list<BusyBlock> $busy
     */
    private function overlapsAny(Interval $candidate, array $busy): bool
    {
        foreach ($busy as $block) {
            if ($candidate->overlaps($block->interval)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bloc occupé juste avant et juste après le candidat (sans chevauchement).
     *
     * @param list<BusyBlock> $busy
     * @return array{0:?BusyBlock, 1:?BusyBlock}
     */
    private function neighbours(Interval $candidate, array $busy): array
    {
        $prev = null;
        $next = null;
        foreach ($busy as $block) {
            if ($block->interval->end <= $candidate->start) {
                if ($prev === null || $block->interval->end > $prev->interval->end) {
                    $prev = $block;
                }
            } elseif ($block->interval->start >= $candidate->end) {
                if ($next === null || $block->interval->start < $next->interval->start) {
                    $next = $block;
                }
            }
        }

        return [$prev, $next];
    }

    /**
     * @param list<BayContext> $bays
     */
    private function firstFreeBay(array $bays, Interval $bayBlock, string $dateStr): ?int
    {
        foreach ($bays as $bay) {
            $free = true;
            foreach ($bay->busy($dateStr) as $busyInterval) {
                if ($bayBlock->overlaps($busyInterval)) {
                    $free = false;
                    break;
                }
            }
            if ($free) {
                return $bay->bayId;
            }
        }

        return null;
    }

    private function travelMinutes(GeoPoint $from, GeoPoint $to): int
    {
        $seconds = $this->geo->travelSeconds($from, $to);

        return $seconds === null ? 0 : (int) ceil($seconds / 60);
    }

    /**
     * @param list<TimeSlot> $slots
     * @return list<TimeSlot>
     */
    /**
     * En mode « un créneau par heure », les techniciens les moins chargés ce
     * jour-là passent en premier : ils gagnent les égalités (voir better()).
     * Sinon, ordre d'origine.
     *
     * @param list<TechnicianContext> $technicians
     * @return list<TechnicianContext>
     */
    private function techniciansForDate(array $technicians, string $dateStr): array
    {
        if (!$this->config->oneSlotPerStart) {
            return $technicians;
        }
        $indexed = [];
        foreach ($technicians as $i => $t) {
            $indexed[] = [count($t->busy($dateStr)), $i, $t];
        }
        usort($indexed, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $x): TechnicianContext => $x[2], $indexed);
    }

    private function sortSlots(array $slots): array
    {
        usort($slots, static fn (TimeSlot $a, TimeSlot $b): int => $a->start <=> $b->start);

        return $slots;
    }

    /**
     * Itère les dates locales (Europe/Brussels) entre deux instants UTC.
     *
     * @return \Generator<string>
     */
    private function eachLocalDate(\DateTimeImmutable $fromUtc, \DateTimeImmutable $toUtc): \Generator
    {
        $tz = new \DateTimeZone(Clock::DISPLAY_TZ);
        $current = $fromUtc->setTimezone($tz)->setTime(0, 0);
        $last = $toUtc->setTimezone($tz)->setTime(0, 0);

        while ($current <= $last) {
            yield $current->format('Y-m-d');
            $current = $current->modify('+1 day');
        }
    }
}

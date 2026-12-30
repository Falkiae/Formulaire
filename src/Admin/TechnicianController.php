<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Technician\Leave;
use Keepnew\Technician\TechnicianRepository;
use Keepnew\Technician\WorkMode;
use Keepnew\Travel\TravelMonth;
use Keepnew\Travel\TravelProfiles;
use Keepnew\Travel\TravelRates;
use Keepnew\Travel\TravelWorkbook;

/**
 * Administration des techniciens : fiche, compétences, disponibilités
 * récurrentes et absences. Alimente les tables lues par le moteur de
 * disponibilité (src/Availability).
 */
final class TechnicianController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly TechnicianRepository $techs,
        private readonly TeamService $team,
        private readonly Leave $leave,
        private readonly ?NominatimGeocoder $geocoder = null,
        private readonly ?TravelProfiles $profiles = null,
        private readonly ?TravelRates $rates = null,
        private readonly ?Database $db = null,
    ) {
    }

    /**
     * GET /admin/techniciens — l'équipe : semaine de chacun et cartes.
     */
    public function index(Request $request): Response
    {
        $week = $request->string('semaine');
        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $week) !== 1) {
            $week = $today;
        }
        $monday = TeamService::mondayOf($week);

        return $this->view->render('admin/technicians/index', [
            'overview' => $this->team->overview($monday),
            'counts' => $this->team->counts(),
            'monday' => $monday,
            'today' => $today,
            'flash' => $this->session->pullFlash('tech_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * GET /admin/techniciens/nouveau — formulaire de création.
     */
    public function createForm(Request $request): Response
    {
        return $this->renderForm(null);
    }

    /**
     * POST /admin/techniciens — création (fiche, horaires, compétences, zones).
     */
    public function create(Request $request): Response
    {
        $error = $this->validate($request);
        if ($error !== null) {
            $this->session->flash('tech_error', $error);

            return Response::redirect('/admin/techniciens/nouveau');
        }

        $data = $this->fromRequest($request, null);
        $id = $this->techs->create($data);
        $this->saveRelations($id, $request);
        $this->saveTravel($id, $request, $data, null);
        $this->session->flash('tech_ok', 'Technicien ajouté. Il apparaît maintenant dans le planning.');

        return Response::redirect('/admin/techniciens/' . $id);
    }

    /**
     * GET /admin/techniciens/{id} — fiche éditable + sous-ressources.
     */
    public function edit(Request $request): Response
    {
        $tech = $this->requireTech($request);

        return $this->renderForm($tech);
    }

    /**
     * POST /admin/techniciens/{id} — enregistre toute la fiche d'un coup :
     * coordonnées, horaires habituels, compétences et zones.
     */
    public function update(Request $request): Response
    {
        $tech = $this->requireTech($request);
        $id = (int) $tech['id'];
        $error = $this->validate($request);
        if ($error !== null) {
            $this->session->flash('tech_error', $error);

            return Response::redirect('/admin/techniciens/' . $id);
        }

        $data = $this->fromRequest($request, $tech);
        $this->techs->update($id, $data);
        $this->saveRelations($id, $request);
        $this->saveTravel($id, $request, $data, $tech);
        $this->session->flash('tech_ok', 'Fiche enregistrée.');

        return Response::redirect('/admin/techniciens/' . $id);
    }

    /**
     * POST /admin/techniciens/{id}/supprimer — supprime si jamais assigné à
     * un job, sinon désactive pour préserver l'historique.
     */
    public function delete(Request $request): Response
    {
        $tech = $this->requireTech($request);
        $result = $this->techs->deleteOrDeactivateTechnician((int) $tech['id']);
        $this->session->flash(
            'tech_ok',
            $result === 'deleted' ? 'Technicien supprimé.' : 'Technicien désactivé (des rendez-vous lui sont associés).',
        );

        return Response::redirect('/admin/techniciens');
    }

    /**
     * POST /admin/techniciens/{id}/competences — synchronise les skills.
     */
    public function syncSkills(Request $request): Response
    {
        $tech = $this->requireTech($request);
        $skillIds = array_map('intval', $request->array('skills'));
        $this->techs->syncSkills((int) $tech['id'], $skillIds);
        $this->session->flash('tech_ok', 'Compétences mises à jour.');

        return Response::redirect('/admin/techniciens/' . (int) $tech['id']);
    }

    /**
     * POST /admin/techniciens/{id}/disponibilite — ajoute une plage récurrente.
     */
    public function addAvailability(Request $request): Response
    {
        $tech = $this->requireTech($request);
        $weekday = $request->int('weekday');
        $start = $request->string('start_time');
        $end = $request->string('end_time');

        $validFrom = $request->string('valid_from');
        $validUntil = $request->string('valid_until');
        if ($weekday < 0 || $weekday > 6 || $start === '' || $end === '' || $start >= $end) {
            $this->session->flash('tech_error', 'Plage invalide : vérifiez le jour et l\'ordre des heures.');

            return Response::redirect('/admin/techniciens/' . (int) $tech['id'] . '#conges');
        }
        if ($validFrom !== '' && $validUntil !== '' && $validUntil < $validFrom) {
            $this->session->flash('tech_error', 'Horaire temporaire : la date de fin doit suivre la date de début.');

            return Response::redirect('/admin/techniciens/' . (int) $tech['id'] . '#conges');
        }

        $this->techs->addAvailability((int) $tech['id'], [
            'weekday' => $weekday,
            'start_time' => $start,
            'end_time' => $end,
            'mode' => WorkMode::normalize($request->string('mode')),
            'location_id' => $request->int('location_id') ?: ($this->workshopFor($request) ?? 0),
            'valid_from' => $validFrom,
            'valid_until' => $validUntil,
        ]);
        $this->session->flash('tech_ok', 'Horaire temporaire ajouté.');

        return Response::redirect('/admin/techniciens/' . (int) $tech['id'] . '#conges');
    }

    /**
     * POST /admin/techniciens/{id}/disponibilite/{availId}/supprimer
     */
    public function deleteAvailability(Request $request): Response
    {
        $tech = $this->requireTech($request);
        $this->techs->deleteAvailability((int) $request->attribute('availId'), (int) $tech['id']);
        $this->session->flash('tech_ok', 'Disponibilité supprimée.');

        return Response::redirect('/admin/techniciens/' . (int) $tech['id']);
    }

    /**
     * POST /admin/techniciens/{id}/absence — congé en jours entiers (du … au …
     * inclus, heure belge). Prévient si des rendez-vous tombent dedans.
     */
    public function addTimeOff(Request $request): Response
    {
        $tech = $this->requireTech($request);
        $id = (int) $tech['id'];
        $from = $request->string('off_from');
        $to = $request->string('off_to') !== '' ? $request->string('off_to') : $from;
        $error = $this->leave->add($id, $from, $to, $request->string('reason'));
        if ($error !== null) {
            $this->session->flash('tech_error', 'Congé non enregistré : ' . $error);

            return Response::redirect('/admin/techniciens/' . $id . '#conges');
        }

        $endExclusive = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
        $conflicts = $this->team->jobsDuring(
            $id,
            Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s'),
            Clock::fromDisplay($endExclusive . ' 00:00:00')->format('Y-m-d H:i:s'),
        );
        $period = $from === $to ? 'le ' . DateFmt::long($from, false) : 'du ' . DateFmt::long($from, false) . ' au ' . DateFmt::long($to, false);
        $this->session->flash('tech_ok', 'Congé enregistré ' . $period . '. Aucun rendez-vous ne lui sera proposé pendant ces dates.');
        if ($conflicts > 0) {
            $this->session->flash('tech_warn', $conflicts === 1
                ? '1 rendez-vous est déjà planifié pendant ce congé : il est marqué « À confier » dans le planning.'
                : $conflicts . ' rendez-vous sont déjà planifiés pendant ce congé : ils sont marqués « À confier » dans le planning.');
        }

        return Response::redirect('/admin/techniciens/' . $id . '#conges');
    }

    /**
     * POST /admin/techniciens/{id}/absence/{offId}/supprimer
     */
    public function deleteTimeOff(Request $request): Response
    {
        $tech = $this->requireTech($request);
        $this->techs->deleteTimeOff((int) $request->attribute('offId'), (int) $tech['id']);
        $this->session->flash('tech_ok', 'Congé retiré.');

        return Response::redirect('/admin/techniciens/' . (int) $tech['id'] . '#conges');
    }

    /**
     * POST /admin/techniciens/{id}/zones — synchronise les zones couvertes.
     */
    public function syncZones(Request $request): Response
    {
        $tech = $this->requireTech($request);
        $zoneIds = array_map('intval', $request->array('zones'));
        $this->techs->syncZones((int) $tech['id'], $zoneIds);
        $this->session->flash('tech_ok', 'Zones mises à jour.');

        return Response::redirect('/admin/techniciens/' . (int) $tech['id']);
    }

    // --- Catalogue des compétences (skills) ------------------------------------

    /**
     * GET /admin/competences — catalogue des compétences.
     */
    public function skillsIndex(Request $request): Response
    {
        return $this->view->render('admin/skills', [
            'csrf' => $this->csrf->field(),
            'skills' => $this->techs->skillsWithUsage(),
            'flash' => $this->session->pullFlash('skill_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * POST /admin/competences — création d'une compétence.
     */
    public function createSkill(Request $request): Response
    {
        $label = $request->string('label');
        $code = $request->string('code') !== '' ? $request->string('code') : $this->techs->uniqueSkillCode($label);
        if ($label === '') {
            $this->session->flash('skill_ok', 'Indiquez le nom de la compétence.');

            return Response::redirect('/admin/competences');
        }

        $this->techs->createSkill($code, $label);
        $this->session->flash('skill_ok', 'Compétence « ' . $label . ' » ajoutée. Cochez-la sur les techniciens et les services concernés.');

        return Response::redirect('/admin/competences');
    }

    /**
     * POST /admin/competences/{id} — mise à jour d'une compétence.
     */
    public function updateSkill(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $current = null;
        foreach ($this->techs->allSkills() as $sk) {
            if ((int) $sk['id'] === $id) {
                $current = $sk;
            }
        }
        if ($current === null || $request->string('label') === '') {
            $this->session->flash('skill_ok', 'Le nom de la compétence ne peut pas être vide.');

            return Response::redirect('/admin/competences');
        }
        $this->techs->updateSkill(
            $id,
            $request->string('code') !== '' ? $request->string('code') : (string) $current['code'],
            $request->string('label'),
        );
        $this->session->flash('skill_ok', 'Compétence enregistrée.');

        return Response::redirect('/admin/competences');
    }

    /**
     * POST /admin/competences/{id}/supprimer — suppression (bloquée si
     * utilisée par un technicien ou une prestation).
     */
    public function deleteSkill(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $deleted = $this->techs->deleteSkill($id);
        $this->session->flash(
            'skill_ok',
            $deleted ? 'Compétence supprimée.' : 'Compétence utilisée par des techniciens ou prestations, suppression impossible.',
        );

        return Response::redirect('/admin/competences');
    }

    // --- Helpers ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function requireTech(Request $request): array
    {
        $tech = $this->techs->find((int) $request->attribute('id'));
        if ($tech === null) {
            throw new NotFoundException('Technicien introuvable.');
        }

        return $tech;
    }

    /**
     * Contrôle toute la saisie avant d'écrire quoi que ce soit.
     */
    private function validate(Request $request): ?string
    {
        if ($request->string('first_name') === '' || $request->string('last_name') === '') {
            return 'Le prénom et le nom sont obligatoires.';
        }
        $postal = $request->string('home_postal');
        if ($postal !== '' && preg_match('/^\d{4}$/', $postal) !== 1) {
            return 'Le code postal du point de départ doit compter 4 chiffres.';
        }
        if ($this->hasTravel($request)) {
            $a = $this->homeFromRequest($request);
            $id = (int) $request->attribute('id');
            if ($a['street'] . $a['number'] === '') {
                if ($id > 0 && $this->profiles?->home($id) !== null) {
                    return 'Son domicile ne peut pas rester vide : ses trajets partent de là.';
                }
            } elseif ($a['street'] === '' || $a['number'] === '' || $a['postal'] === '' || $a['city'] === '') {
                return 'Domicile : indiquez la rue, le numéro, le code postal et la commune.';
            }
            $since = $request->string('home_since');
            if ($since !== '' && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1 || $since > Clock::toDisplay(Clock::nowUtc())->format('Y-m-d'))) {
                return 'Domicile : la date du déménagement ne peut pas être dans le futur.';
            }
        }
        $schedule = $this->scheduleFromRequest($request);
        if (is_string($schedule)) {
            return $schedule;
        }

        return null;
    }

    /** Le formulaire montrait-il l'adresse complète du domicile (migration 042) ? */
    private function hasTravel(Request $request): bool
    {
        return $request->has('home_street') && $this->travelEnabled();
    }

    private function travelEnabled(): bool
    {
        return $this->profiles !== null && $this->db !== null && TravelMonth::enabled($this->db);
    }

    /** @return array{street:string, number:string, postal:string, city:string} */
    private function homeFromRequest(Request $request): array
    {
        return [
            'street' => mb_substr($request->string('home_street'), 0, 190), 'number' => mb_substr($request->string('home_number'), 0, 20),
            'postal' => $request->string('home_postal'), 'city' => mb_substr($request->string('home_city'), 0, 120),
        ];
    }

    /**
     * Domicile exact et indemnités de trajet. Le planning part du même point,
     * dès que l'adresse est trouvée sur la carte.
     *
     * @param array<string, mixed> $data fiche déjà enregistrée
     * @param array<string, mixed>|null $before fiche avant l'enregistrement
     */
    private function saveTravel(int $id, Request $request, array $data, ?array $before): void
    {
        if (!$this->hasTravel($request) || $this->profiles === null) {
            return;
        }
        // Une position corrigée à la main prime sur la recherche.
        [$lat, $lng] = [str_replace(',', '.', $request->string('home_lat')), str_replace(',', '.', $request->string('home_lng'))];
        $moved = is_numeric($lat) && is_numeric($lng)
            && (abs((float) $lat - (float) ($before['home_lat'] ?? 0)) > 0.0000005 || abs((float) $lng - (float) ($before['home_lng'] ?? 0)) > 0.0000005);
        $home = $this->profiles->saveHome($id, $this->homeFromRequest($request), $request->string('home_since'), $moved ? [(float) $lat, (float) $lng] : null);
        if ($home !== null && $home['lat'] !== null) {
            $this->techs->update($id, ['home_lat' => (string) $home['lat'], 'home_lng' => (string) $home['lng']] + $data);
        }

        // Ce qui touche à la paie reste aux administrateurs.
        if (!$request->has('travel_shown') || $this->session->get('user_role') !== 'admin') {
            return;
        }
        $now = $this->profiles->setting($id);
        $paid = $request->bool('travel_paid');
        $role = $paid ? ($request->string('travel_role') === 'passenger' ? 'passenger' : 'driver') : $now['role'];
        if ($paid !== $now['paid'] || $role !== $now['role']) {
            $from = $request->string('travel_from');
            $this->profiles->saveSetting($id, $paid, $role, preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $from) === 1 ? $from : '');
        }
    }

    /** @return array<string, string> mois proposés pour un changement : six en arrière, le suivant */
    private function monthChoices(): array
    {
        $out = [];
        $m = new \DateTimeImmutable(Clock::toDisplay(Clock::nowUtc())->format('Y-m') . '-01');
        for ($i = 1; $i >= -6; $i--) {
            $k = $m->modify(sprintf('%+d months', $i))->format('Y-m');
            $out[$k] = 'Dès ' . mb_strtolower(TravelWorkbook::monthName($k));
        }

        return $out;
    }

    /**
     * Semaine type saisie : jours cochés, une à trois plages par jour, chacune
     * « Route », « Atelier » ou « Route ou atelier ».
     *
     * @return array<int, list<array{0:string,1:string,2:string}>>|string message d'erreur
     */
    private function scheduleFromRequest(Request $request): array|string
    {
        $names = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 0 => 'dimanche'];
        $raw = $request->array('days');
        $out = [];
        foreach ($names as $weekday => $name) {
            $day = $raw[$weekday] ?? null;
            if (!is_array($day) || empty($day['on'])) {
                continue;
            }
            $starts = array_values((array) ($day['start'] ?? []));
            $ends = array_values((array) ($day['end'] ?? []));
            $modes = array_values((array) ($day['mode'] ?? []));
            $ranges = [];
            foreach ($starts as $i => $start) {
                $start = trim((string) $start);
                $end = trim((string) ($ends[$i] ?? ''));
                if ($start === '' && $end === '') {
                    continue;
                }
                if (preg_match('/^\d{2}:\d{2}$/', $start) !== 1 || preg_match('/^\d{2}:\d{2}$/', $end) !== 1 || $start >= $end) {
                    return "Horaires du {$name} : l'heure de fin doit suivre l'heure de début.";
                }
                $ranges[] = [$start, $end, WorkMode::normalize((string) ($modes[$i] ?? WorkMode::ONSITE))];
            }
            if ($ranges === []) {
                return "Horaires du {$name} : indiquez ses heures, ou décochez le jour.";
            }
            if (count($ranges) > 3) {
                return "Horaires du {$name} : 3 plages au plus.";
            }
            usort($ranges, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
            for ($i = 1, $n = count($ranges); $i < $n; $i++) {
                if ($ranges[$i][0] < $ranges[$i - 1][1]) {
                    return "Horaires du {$name} : deux plages se chevauchent.";
                }
            }
            $out[$weekday] = $ranges;
        }

        return $out;
    }

    /**
     * Atelier des plages « Atelier » et « Route ou atelier » : celui choisi,
     * ou le seul atelier actif.
     */
    private function workshopFor(Request $request): ?int
    {
        $ids = array_map(static fn (array $l): int => (int) $l['id'], $this->techs->activeLocations());
        $chosen = $request->int('work_location');
        if (in_array($chosen, $ids, true)) {
            return $chosen;
        }

        return $ids[0] ?? null;
    }

    /**
     * Horaires, compétences et zones (la fiche elle-même est déjà écrite).
     */
    private function saveRelations(int $id, Request $request): void
    {
        $schedule = $this->scheduleFromRequest($request);
        if (is_array($schedule)) {
            $this->techs->replaceWeeklySchedule($id, $schedule, $this->workshopFor($request));
        }
        $this->techs->syncSkills($id, array_map('intval', $request->array('skills')));
        $this->techs->syncZones($id, array_map('intval', $request->array('zones')));
    }

    /**
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    private function fromRequest(Request $request, ?array $current): array
    {
        $postal = $request->string('home_postal');
        $lat = $request->string('home_lat');
        $lng = $request->string('home_lng');
        // Nouveau point de départ sans coordonnées saisies : on les cherche
        // nous-mêmes (centre de la localité), pour le calcul des trajets.
        $postalChanged = $current === null || (string) ($current['home_postal'] ?? '') !== $postal;
        $coordsUntouched = $current !== null
            && $lat === (string) ($current['home_lat'] ?? '') && $lng === (string) ($current['home_lng'] ?? '');
        if ($postal !== '' && $postalChanged && ($lat === '' || $coordsUntouched) && $this->geocoder !== null) {
            $city = (string) ($this->techs->localityName($postal) ?? '');
            $point = $this->geocoder->geocode($city !== '' ? $city : $postal, '', $postal, $city);
            if ($point !== null) {
                $lat = (string) $point['lat'];
                $lng = (string) $point['lng'];
            } else {
                $lat = $lng = ''; // l'ancienne position serait fausse : le planning part du code postal
            }
        }

        return [
            'user_id' => $request->int('user_id'),
            'first_name' => $request->string('first_name'),
            'last_name' => $request->string('last_name'),
            'phone' => $request->string('phone'),
            'email' => $request->string('email'),
            'home_lat' => $lat,
            'home_lng' => $lng,
            'home_postal' => $postal,
            'max_jobs_per_day' => $request->int('max_jobs_per_day', 6),
            'weekly_hours' => $request->has('weekly_hours') ? ($request->string('weekly_hours') !== '' ? $request->string('weekly_hours') : '37') : null,
            'is_active' => $current === null ? true : $request->bool('is_active'),
            // Absents du formulaire tant que la migration 032 n'est pas passée.
            'sees_team' => $request->has('can_move') ? $request->bool('sees_team') : null,
            'can_move' => $request->has('can_move') ? $request->string('can_move') : null,
        ];
    }

    /**
     * @param array<string, mixed>|null $tech
     */
    private function renderForm(?array $tech): Response
    {
        $techId = $tech !== null ? (int) $tech['id'] : 0;
        $availability = $techId > 0 ? $this->techs->availabilityFor($techId) : [];

        // Semaine type : plages sans dates, regroupées par jour.
        $weekly = [];
        $temporary = [];
        $locationVotes = [];
        foreach ($availability as $a) {
            if ($a['valid_from'] !== null || $a['valid_until'] !== null) {
                $temporary[] = $a;
                continue;
            }
            $weekly[(int) $a['weekday']][] = [substr((string) $a['start_time'], 0, 5), substr((string) $a['end_time'], 0, 5), WorkMode::of($a)];
            $loc = (int) ($a['location_id'] ?? 0);
            if ($loc > 0) {
                $locationVotes[$loc] = ($locationVotes[$loc] ?? 0) + 1;
            }
        }
        if ($tech === null) {
            foreach ([1, 2, 3, 4, 5] as $d) {
                $weekly[$d] = [['08:00', '17:00', WorkMode::ONSITE]];
            }
        }
        arsort($locationVotes);
        $workLocation = (int) (array_key_first($locationVotes) ?? 0);

        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $offs = $techId > 0 ? array_reverse($this->techs->timeOffFor($techId)) : [];

        return $this->view->render('admin/technicians/edit', [
            'csrf' => $this->csrf->field(),
            'tech' => $tech,
            'skills' => $this->techs->allSkills(),
            'tech_skill_ids' => $techId > 0 ? $this->techs->skillIdsFor($techId) : [],
            'zones' => $this->techs->activeZones(),
            'tech_zone_ids' => $techId > 0 ? $this->techs->zoneIdsFor($techId) : [],
            'weekly' => $weekly,
            'temporary' => $temporary,
            'work_location' => $workLocation,
            'time_off' => array_values(array_filter($offs, static fn (array $o): bool => (string) $o['ends_at'] > $now)),
            'past_time_off' => array_values(array_reverse(array_filter($offs, static fn (array $o): bool => (string) $o['ends_at'] <= $now))),
            'locations' => $this->techs->activeLocations(),
            'linkable_users' => $this->techs->linkableUsers($techId > 0 ? $techId : null),
            'travel' => $this->travelEnabled() && $this->profiles !== null ? [
                'home' => $techId > 0 ? $this->profiles->home($techId) : null,
                'setting' => $this->profiles->setting($techId),
                'rates' => $this->rates?->forMonth(Clock::toDisplay(Clock::nowUtc())->format('Y-m')),
                'months' => $this->monthChoices(),
                'this_month' => Clock::toDisplay(Clock::nowUtc())->format('Y-m'),
                'today' => Clock::toDisplay(Clock::nowUtc())->format('Y-m-d'),
                'admin' => $this->session->get('user_role') === 'admin',
            ] : null,
            'locality' => $tech !== null && (string) ($tech['home_postal'] ?? '') !== '' ? $this->techs->localityName((string) $tech['home_postal']) : null,
            'error' => $this->session->pullFlash('tech_error'),
            'warn' => $this->session->pullFlash('tech_warn'),
            'flash' => $this->session->pullFlash('tech_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Geo\AddressCheck;
use Keepnew\Support\Clock;
use Keepnew\Travel\RoadDistances;
use Keepnew\Travel\TravelMonth;
use Keepnew\Travel\TravelRates;
use Keepnew\Travel\TravelWorkbook;

/**
 * Trajets du mois (indemnités de mobilité, CP 121) : kilomètres des chantiers
 * faits, corrections à la main, fichier Excel pour la paie, tarifs. Réservé aux
 * administrateurs.
 */
final class TravelController
{
    /** Après un échec du service de distances, on ne le rappelle pas tout de suite. */
    private const PAUSE_SECONDS = 60;

    /** Visé → Liège : sert à vérifier une nouvelle clé. */
    private const CHECK = [[50.7375, 5.6990], [50.6451, 5.5736]];

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly TravelMonth $travel,
        private readonly TravelRates $rates,
        private readonly RoadDistances $roads,
        private readonly ?AddressCheck $addresses = null,
    ) {
    }

    /** GET /admin/trajets?mois=AAAA-MM&technicien=ID&jour=AAAA-MM-JJ */
    public function index(Request $request): Response
    {
        if (!TravelMonth::enabled($this->db)) {
            return $this->missing();
        }
        $now = $this->thisMonth();
        $month = min(self::month($request->string('mois')) ?? $now, $now);
        $data = $this->load($month);

        $ready = array_values(array_filter($data['techs'], static fn (array $t): bool => $t['has_home']));
        $asked = $request->int('technicien');
        $tech = null;
        foreach ($ready as $t) {
            if ($t['id'] === $asked || ($asked === 0 && $tech === null && $t['days'] !== [])) {
                $tech = $t;
            }
        }
        $tech ??= $ready[0] ?? null;

        return $this->view->render('admin/travel/index', [
            'csrf' => $this->csrf->field(),
            'month' => $month,
            'month_name' => TravelWorkbook::monthName($month),
            'is_current' => $month === $now,
            'problem' => $data['problem'],
            'left' => $data['left'],
            'rates' => $data['rates'],
            'techs' => $data['techs'],
            'tech' => $tech,
            'day' => $tech['days'][$request->string('jour')] ?? null,
            'flash' => $this->session->pullFlash('travel_ok'),
            'error' => $this->session->pullFlash('travel_error'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** POST /admin/trajets/kilometres — corrige un trajet, ou remet le calcul. */
    public function fix(Request $request): Response
    {
        $date = $request->string('jour');
        $month = self::month(substr($date, 0, 7));
        $techId = $request->int('technicien');
        if ($month === null || !TravelMonth::enabled($this->db)) {
            return Response::redirect('/admin/trajets');
        }
        $back = '/admin/trajets?' . http_build_query(['mois' => $month, 'technicien' => $techId, 'jour' => $date]);

        $leg = null;
        foreach ($this->travel->month($month, false)['techs'] as $t) {
            foreach ($t['id'] === $techId ? ($t['days'][$date]['legs'] ?? []) : [] as $l) {
                if ($l['from'] === $request->string('de') && $l['to'] === $request->string('vers')) {
                    $leg = $l;
                }
            }
        }
        if ($leg === null) {
            $this->session->flash('travel_error', 'Ce trajet a changé entre-temps : vérifiez la journée.');

            return Response::redirect($back);
        }
        $km10 = null;
        if (!$request->has('reset')) {
            $raw = str_replace([' ', ','], ['', '.'], $request->string('km'));
            if (preg_match('/^\d{1,3}(\.\d+)?$/', $raw) !== 1) {
                $this->session->flash('travel_error', 'Indiquez les kilomètres en chiffres, par exemple 12,5.');

                return Response::redirect($back);
            }
            $km10 = (int) round((float) $raw * 10);
        }
        $this->travel->fix($techId, $date, $leg['from'], $leg['to'], $km10 === $leg['auto'] ? null : $km10, $this->session->userId());
        $this->session->flash('travel_ok', $km10 === null || $km10 === $leg['auto'] ? 'Calcul remis.' : 'Kilomètres enregistrés.');

        return Response::redirect($back);
    }

    /** GET /admin/trajets/export?mois=AAAA-MM */
    public function export(Request $request): Response
    {
        $month = self::month($request->string('mois'));
        if ($month === null || !TravelMonth::enabled($this->db)) {
            return Response::redirect('/admin/trajets');
        }

        return Response::html(TravelWorkbook::build($this->load($month)))
            ->withHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->withHeader('Content-Disposition', 'attachment; filename="Keepnew-trajets-' . $month . '.xlsx"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** GET /admin/reglages/trajets */
    public function settingsForm(Request $request): Response
    {
        if (!TravelMonth::enabled($this->db)) {
            return $this->missing();
        }
        $all = $this->rates->all();

        return $this->view->render('admin/travel/settings', [
            'csrf' => $this->csrf->field(),
            'rates' => $all,
            'current' => $this->session->pullFlash('travel_old') ?? self::shown($all[count($all) - 1]),
            'months' => $this->monthChoices($all[count($all) - 1]['valid_from']),
            // Jamais une date passée d'office : elle changerait des mois déjà payés.
            'from' => $this->session->pullFlash('travel_from') ?? max($this->thisMonth() . '-01', $all[count($all) - 1]['valid_from']),
            'has_key' => $this->roads->apiKey() !== '',
            'key_hint' => $this->roads->keyHint(),
            'flash' => $this->session->pullFlash('travel_ok'),
            'error' => $this->session->pullFlash('travel_error'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** POST /admin/reglages/trajets — tarifs valables à partir d'un 1er du mois. */
    public function saveSettings(Request $request): Response
    {
        if (!TravelMonth::enabled($this->db)) {
            return Response::redirect('/admin/reglages/trajets');
        }
        $from = self::month(substr($request->string('from'), 0, 7));
        $values = [];
        foreach (['driver' => 4, 'passenger' => 4, 'between' => 4, 'min_cents' => 2] as $k => $decimals) {
            $raw = str_replace([' ', '€', ','], ['', '', '.'], $request->string($k));
            if (preg_match('/^\d{1,2}(\.\d{1,' . $decimals . '})?$/', $raw) !== 1) {
                $this->session->flash('travel_error', $decimals === 4 ? 'Un tarif par km s\'écrit avec 4 décimales au plus, par exemple 0,1929.' : 'Le minimum s\'écrit en euros, par exemple 2,19.');
                $this->session->flash('travel_old', array_map(static fn (string $f): string => $request->string($f), array_combine($f = ['driver', 'passenger', 'between', 'min_cents'], $f)));
                $this->session->flash('travel_from', $from !== null ? $from . '-01' : null);

                return Response::redirect('/admin/reglages/trajets');
            }
            $values[$k] = (int) round((float) $raw * 10 ** $decimals);
        }
        if ($from === null) {
            $this->session->flash('travel_error', 'Choisissez à partir de quand ces tarifs valent.');

            return Response::redirect('/admin/reglages/trajets');
        }
        $this->rates->save($from . '-01', $values['driver'], $values['passenger'], $values['between'], $values['min_cents']);
        $this->session->flash('travel_ok', 'Tarifs enregistrés, valables à partir du 1er ' . mb_strtolower(TravelWorkbook::monthName($from)) . '.');

        return Response::redirect('/admin/reglages/trajets');
    }

    /** POST /admin/reglages/trajets/supprimer — retire des tarifs encodés par erreur. */
    public function deleteRates(Request $request): Response
    {
        if (TravelMonth::enabled($this->db) && $this->rates->delete($request->string('from'))) {
            $this->session->flash('travel_ok', 'Tarifs retirés.');
        }

        return Response::redirect('/admin/reglages/trajets');
    }

    /** POST /admin/reglages/trajets/cle — enregistre la clé et l'essaie aussitôt. */
    public function saveKey(Request $request): Response
    {
        // Champ vide : la clé déjà enregistrée est essayée de nouveau.
        $key = RoadDistances::clean($request->string('ors_key'));
        if (TravelMonth::enabled($this->db) && ($key !== '' || $this->roads->apiKey() !== '')) {
            if (RoadDistances::masked($key !== '' ? $key : $this->roads->apiKey())) {
                $this->session->flash('travel_error', 'Cette clé contient des astérisques : c\'est sa version masquée. Sur account.heigit.org, utilisez le bouton de copie à côté de la clé, puis collez-la ici.');

                return Response::redirect('/admin/reglages/trajets#cle');
            }
            if ($key !== '') {
                $this->roads->saveKey($key);
            }
            $this->session->forget('travel_pause');
            $problem = $this->roads->check(self::CHECK);
            if ($problem === null) {
                $this->session->flash('travel_ok', ($key !== '' ? 'Clé enregistrée. ' : '') . 'La clé fonctionne : les distances sont calculées par la route.');
            } else {
                $this->session->flash('travel_error', ($key !== '' ? 'Clé enregistrée, mais l\'essai a échoué. ' : '') . RoadDistances::explain($problem)
                    . ($problem === 'refused' && strlen($this->roads->apiKey()) < 50 ? ' Elle est très courte (' . $this->roads->keyHint() . ') : elle n\'a sans doute pas été copiée en entier.' : '')
                    . ($this->roads->answer() !== '' ? ' Sa réponse : ' . $this->roads->answer() : ''));
            }
        }

        return Response::redirect('/admin/reglages/trajets#cle');
    }

    /** @return array<string, mixed> le mois, en demandant ce qui manque sauf juste après un échec */
    private function load(string $month): array
    {
        $this->addresses?->run(); // des kilomètres payés ne partent pas d'une adresse mal placée
        $pause = (array) $this->session->get('travel_pause', []);
        $paused = ($pause['until'] ?? 0) > time();
        $lost = (array) $this->session->get('travel_lost', []);
        $data = $this->travel->month($month, !$paused, $lost);
        if ($paused) {
            $data['problem'] = $data['left'] > 0 ? (string) $pause['problem'] : null;

            return $data;
        }
        if ($this->travel->notFound() !== []) {
            $this->session->set('travel_lost', array_slice(array_merge($lost, $this->travel->notFound()), -200));
        }
        if (!in_array($data['problem'], [null, 'no_key'], true)) {
            $this->session->set('travel_pause', ['problem' => $data['problem'], 'until' => time() + self::PAUSE_SECONDS]);
        }

        return $data;
    }

    /**
     * @param array{driver:int, passenger:int, between:int, min_cents:int} $r
     * @return array<string, string>
     */
    private static function shown(array $r): array
    {
        return [
            'driver' => TravelRates::text($r['driver']), 'passenger' => TravelRates::text($r['passenger']),
            'between' => TravelRates::text($r['between']), 'min_cents' => number_format($r['min_cents'] / 100, 2, ',', ''),
        ];
    }

    /** @return array<string, string> 1ers du mois proposés : un an en arrière, un an en avant */
    private function monthChoices(string $also): array
    {
        $out = [];
        $m = new \DateTimeImmutable($this->thisMonth() . '-01');
        for ($i = -12; $i <= 12; $i++) {
            $d = $m->modify(sprintf('%+d months', $i))->format('Y-m-d');
            $out[$d] = '1er ' . mb_strtolower(TravelWorkbook::monthName($d));
        }
        $out[$also] ??= '1er ' . mb_strtolower(TravelWorkbook::monthName($also));
        ksort($out);

        return $out;
    }

    private function thisMonth(): string
    {
        return Clock::toDisplay(Clock::nowUtc())->format('Y-m');
    }

    private static function month(string $s): ?string
    {
        return preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $s) === 1 ? $s : null;
    }

    private function missing(): Response
    {
        return $this->view->render('admin/timeclock/missing', [
            'title' => 'Trajets',
            'file' => '042_trajets.sql',
            'what' => 'les trajets du mois',
            'user_name' => $this->session->get('user_name'),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugTourService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Technician\Leave;
use Keepnew\Technician\TimeBlocks;

/**
 * Congés et temps bloqué vus du planning : les noter sans quitter la page, et
 * confier à quelqu'un les rendez-vous qui tombent dans un congé. Réponses JSON,
 * pour les fenêtres de admin-leave.js.
 */
final class LeaveController
{
    private const DAYS = [1 => 'Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.', 'Dim.'];

    public function __construct(
        private readonly Session $session,
        private readonly Database $db,
        private readonly Leave $leave,
        private readonly EntrustService $entrust,
        private readonly RugTourService $tours,
        private readonly TimeBlocks $blocks,
    ) {
    }

    /** GET /admin/dispatch/conge?technicians=1,2&from=&to= : ce qui tombe pendant ce congé. */
    public function planned(Request $request): Response
    {
        $from = $request->string('from');
        $to = $request->string('to') ?: $from;
        if (!Leave::isDate($from) || !Leave::isDate($to) || $to < $from) {
            return Response::json(['planned' => []]);
        }
        $sameMonth = substr($from, 0, 7) === substr($to, 0, 7);
        $list = [];
        $team = $this->team(explode(',', $request->string('technicians')));
        foreach ($team as $t) {
            foreach ($this->leave->planned((int) $t['id'], max($from, Clock::format(Clock::nowUtc(), 'Y-m-d')), $to) as $p) {
                $list[] = [
                    'at' => $p['date'] . $p['time'],
                    'when' => self::day($p['date'], $sameMonth) . ', ' . $p['time'],
                    'who' => $p['who'] . (count($team) > 1 ? ' (' . $t['first_name'] . ')' : ''), 'where' => $p['where'], 'kind' => $p['kind'],
                ];
            }
        }
        usort($list, static fn (array $a, array $b): int => strcmp($a['at'], $b['at']));

        return Response::json(['planned' => $list])->withHeader('Cache-Control', 'no-store');
    }

    /** POST /admin/dispatch/conge : note le congé, pour une ou plusieurs personnes. */
    public function store(Request $request): Response
    {
        $team = $this->team($request->array('technicians'));
        if ($team === []) {
            return Response::json(['ok' => false, 'text' => 'Choisissez qui est en congé.'], 422);
        }
        $from = $request->string('from');
        $to = $request->string('to') ?: $from;
        $done = [];
        $error = null;
        foreach ($team as $t) {
            $why = $this->leave->add((int) $t['id'], $from, $to, $request->string('reason'));
            if ($why === null) {
                $done[] = $t;
            } else {
                $error ??= $why;
            }
        }
        // À plusieurs, un congé déjà noté pour l'un n'empêche pas les autres.
        if ($done === []) {
            return Response::json(['ok' => false, 'text' => 'Congé non enregistré : ' . $error], 422);
        }
        // Les tournées tapis sans client de ces jours-là attendent quelqu'un d'autre.
        if (RugService::enabled($this->db)) {
            $this->tours->syncWithRules();
        }
        $kinds = [];
        foreach ($done as $t) {
            foreach ($this->leave->planned((int) $t['id'], max($from, Clock::format(Clock::nowUtc(), 'Y-m-d')), $to) as $p) {
                $kinds[$p['kind']] = ($kinds[$p['kind']] ?? 0) + 1;
            }
        }
        $left = Leave::countText($kinds['job'] ?? 0, $kinds['tour'] ?? 0);

        return Response::json(['ok' => true, 'text' => 'Congé enregistré pour ' . TimeBlocks::names(array_column($done, 'first_name')) . ', '
            . ($from === $to ? DateFmt::long($from, false) : 'du ' . DateFmt::long($from, false) . ' au ' . DateFmt::long($to, false)) . '.'
            . ($left !== '' ? ' À confier à quelqu\'un : ' . $left . '.' : '')]);
    }

    /** GET /admin/dispatch/bloque?techs=1,2&on=&from=&to=&rhythm=&days=&until= : déjà prévu à ces moments-là. */
    public function blockPlanned(Request $request): Response
    {
        return Response::json(['planned' => array_map(static fn (array $p): array => [
            'when' => self::day($p['date'], false) . ', ' . $p['time'],
            'day' => DateFmt::long($p['date'], false),
        ] + $p, $this->blocks->planned([
            'techs' => explode(',', $request->string('techs')), 'title' => '-', 'on' => $request->string('on'),
            'from' => $request->string('from'), 'to' => $request->string('to'), 'rhythm' => $request->string('rhythm'),
            'days' => explode(',', $request->string('days')), 'until' => $request->string('until'),
        ]))])->withHeader('Cache-Control', 'no-store');
    }

    /** POST /admin/dispatch/bloque { techs, title, on, from, to, rhythm, days, until } */
    public function block(Request $request): Response
    {
        return $this->saved(fn (): array => $this->blocks->create(self::blockInput($request), $this->session->userId()));
    }

    /** POST /admin/dispatch/bloque/{id} { date, only, + les mêmes champs } */
    public function blockUpdate(Request $request): Response
    {
        return $this->saved(fn (): array => $this->blocks->update(
            (int) $request->attribute('id'),
            $request->string('date'),
            $request->bool('only'),
            self::blockInput($request),
            $this->session->userId(),
        ));
    }

    /** POST /admin/dispatch/bloque/{id}/supprimer { date, only } */
    public function blockDelete(Request $request): Response
    {
        return $this->saved(fn (): array => $this->blocks->delete((int) $request->attribute('id'), $request->string('date'), $request->bool('only')));
    }

    /** @param callable():array{ok:bool, text:string} $do */
    private function saved(callable $do): Response
    {
        if (!TimeBlocks::enabled($this->db)) {
            return Response::json(['ok' => false, 'text' => 'Importez d\'abord la mise à jour 046 de la base de données.'], 409);
        }
        $r = $do();

        return Response::json($r, $r['ok'] ? 200 : 422);
    }

    /** @return array<string, mixed> */
    private static function blockInput(Request $request): array
    {
        return [
            'techs' => $request->array('techs'), 'title' => $request->string('title'), 'on' => $request->string('on'),
            'from' => $request->string('from'), 'to' => $request->string('to'), 'rhythm' => $request->string('rhythm') ?: 'once',
            'days' => $request->array('days'), 'until' => $request->string('until'),
        ];
    }

    /**
     * @param array<int, mixed> $ids
     * @return list<array{id:int, first_name:string}>
     */
    private function team(array $ids): array
    {
        $ids = array_filter(array_map('intval', $ids));

        return $ids === [] ? [] : $this->db->select(
            'SELECT id, first_name FROM technicians WHERE is_active = 1 AND id IN (' . implode(',', $ids) . ') ORDER BY first_name, last_name',
        );
    }

    private static function day(string $date, bool $short): string
    {
        $d = new \DateTimeImmutable($date);

        return self::DAYS[(int) $d->format('N')] . ' ' . $d->format($short ? 'j' : 'd/m');
    }

    /** GET /admin/dispatch/confier/{id} : qui peut reprendre ce rendez-vous. */
    public function options(Request $request): Response
    {
        $o = $this->entrust->options((int) $request->attribute('id'));

        return $o === null
            ? Response::json(['error' => 'Ce rendez-vous a déjà commencé ou a changé. Rechargez la page.'], 404)
            : Response::json($o)->withHeader('Cache-Control', 'no-store');
    }

    /** POST /admin/dispatch/confier/{id} { technician_id, time } */
    public function entrust(Request $request): Response
    {
        $r = $this->entrust->entrust((int) $request->attribute('id'), $request->int('technician_id'), $request->string('time'), $this->session->userId());

        return Response::json($r, $r['ok'] ? 200 : 409);
    }
}

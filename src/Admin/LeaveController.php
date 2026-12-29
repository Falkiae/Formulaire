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

/**
 * Congés vus du planning : noter un congé sans quitter la page, et confier à
 * quelqu'un les rendez-vous qui tombent dedans. Réponses JSON, pour les
 * fenêtres de admin-leave.js.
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
    ) {
    }

    /** GET /admin/dispatch/conge?technician_id=&from=&to= : ce qui tombe pendant ce congé. */
    public function planned(Request $request): Response
    {
        $from = $request->string('from');
        $to = $request->string('to') ?: $from;
        if (!Leave::isDate($from) || !Leave::isDate($to) || $to < $from) {
            return Response::json(['planned' => []]);
        }
        $sameMonth = substr($from, 0, 7) === substr($to, 0, 7);
        $list = array_map(static function (array $p) use ($sameMonth): array {
            $d = new \DateTimeImmutable($p['date']);

            return [
                'when' => self::DAYS[(int) $d->format('N')] . ' ' . $d->format($sameMonth ? 'j' : 'd/m') . ', ' . $p['time'],
                'who' => $p['who'], 'where' => $p['where'], 'kind' => $p['kind'],
            ];
        }, $this->leave->planned($request->int('technician_id'), max($from, Clock::format(Clock::nowUtc(), 'Y-m-d')), $to));

        return Response::json(['planned' => $list])->withHeader('Cache-Control', 'no-store');
    }

    /** POST /admin/dispatch/conge : note le congé. */
    public function store(Request $request): Response
    {
        $tech = $this->db->selectOne('SELECT id, first_name FROM technicians WHERE id = :id AND is_active = 1', ['id' => $request->int('technician_id')]);
        if ($tech === null) {
            return Response::json(['ok' => false, 'text' => 'Choisissez qui est en congé.'], 422);
        }
        $from = $request->string('from');
        $to = $request->string('to') ?: $from;
        $error = $this->leave->add((int) $tech['id'], $from, $to, $request->string('reason'));
        if ($error !== null) {
            return Response::json(['ok' => false, 'text' => 'Congé non enregistré : ' . $error], 422);
        }
        // Les tournées tapis sans client de ces jours-là attendent quelqu'un d'autre.
        if (RugService::enabled($this->db)) {
            $this->tours->syncWithRules();
        }
        $kinds = array_count_values(array_column($this->leave->planned((int) $tech['id'], max($from, Clock::format(Clock::nowUtc(), 'Y-m-d')), $to), 'kind'));
        $left = Leave::countText($kinds['job'] ?? 0, $kinds['tour'] ?? 0);

        return Response::json(['ok' => true, 'text' => 'Congé enregistré pour ' . $tech['first_name'] . ', '
            . ($from === $to ? DateFmt::long($from, false) : 'du ' . DateFmt::long($from, false) . ' au ' . DateFmt::long($to, false)) . '.'
            . ($left !== '' ? ' À confier à quelqu\'un : ' . $left . '.' : '')]);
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

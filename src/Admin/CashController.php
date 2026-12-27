<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Cash\CashService;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Support\DateFmt;
use Keepnew\Support\ImageUpload;

/**
 * Finances → Cash : qui a combien de cash, mois par mois, et les mouvements
 * que le bureau note (dépôt en banque, remise, fond de base, dépense,
 * correction). Voir CashService.
 */
final class CashController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly CashService $cash,
        private readonly ImageUpload $uploads,
    ) {
    }

    /** GET /admin/cash?mois=AAAA-MM */
    public function index(Request $request): Response
    {
        if (!CashService::enabled($this->db)) {
            return $this->render('admin/cash/index', ['state' => 'migration']);
        }
        $setup = $this->cash->startDate() === null || $request->bool('demarrage');

        return $this->render('admin/cash/index', [
            'state' => $setup ? 'start' : 'ready',
            'started' => $this->cash->startDate(),
            'opening' => $setup ? $this->db->select("SELECT technician_id, amount_cents, float_cents FROM cash_movements WHERE kind = 'opening' AND cancelled_at IS NULL") : [],
            'm' => $setup ? null : $this->cash->month($request->string('mois')),
        ]);
    }

    /** GET /admin/cash/{holder} : un ouvrier, ou « bureau ». */
    public function show(Request $request): Response
    {
        if (!CashService::enabled($this->db) || $this->cash->startDate() === null) {
            return Response::redirect('/admin/cash');
        }
        $holder = $this->holder($request);

        return $this->render('admin/cash/show', [
            'holder' => $holder,
            'name' => $holder === CashService::OFFICE ? 'Bureau' : $this->cash->technicians()[$holder]['name'],
            'first' => $holder === CashService::OFFICE ? 'La caisse du bureau' : $this->cash->technicians()[$holder]['first'],
            'l' => $this->cash->ledger($holder, $request->string('mois')),
            'history' => $this->cash->history($holder),
        ]);
    }

    /** POST /admin/cash/demarrer */
    public function start(Request $request): Response
    {
        return $this->act('/admin/cash', '/admin/cash?demarrage=1', function () use ($request): string {
            $amounts = [];
            $cash = $request->array('cash');
            $float = $request->array('fond');
            foreach ([CashService::OFFICE, ...array_keys($this->cash->technicians())] as $holder) {
                $amounts[$holder] = [
                    'cash' => $this->amount((string) ($cash[$holder] ?? ''), true),
                    'float' => $this->amount((string) ($float[$holder] ?? ''), true),
                ];
            }
            $this->cash->start($request->string('date'), $amounts, $this->session->userId());

            return 'Le suivi du cash commence le ' . DateFmt::eu($request->string('date')) . '.';
        });
    }

    /** POST /admin/cash/seuil */
    public function threshold(Request $request): Response
    {
        return $this->act('/admin/cash', '/admin/cash', function () use ($request): string {
            $this->cash->setAlertCents($this->amount($request->string('amount')));

            return 'Alerte à partir de ' . CashService::eur($this->cash->alertCents()) . ' à remettre.';
        });
    }

    /** POST /admin/cash/mouvement */
    public function add(Request $request): Response
    {
        $back = $this->back($request);

        return $this->act($back, $back, function () use ($request): string {
            $kind = $request->string('kind');
            $amount = $this->amount($request->string('amount'));
            if ($kind === 'correction' && $request->string('sens') === 'moins') {
                $amount = -abs($amount);
            }
            $holder = $request->int('who');
            $receipt = null;
            $file = $request->file('receipt');
            if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $receipt = $this->uploads->store($file, 'cash');
                } catch (\RuntimeException $e) {
                    throw new \DomainException('Justificatif : ' . $e->getMessage() . ' Le mouvement n\'est pas enregistré.');
                }
            }
            $this->cash->add($kind, $holder, $request->string('date'), $amount, $request->string('note'), $receipt, $this->session->userId());

            return CashService::KINDS[$kind] . ' : ' . CashService::eur($amount) . '. ' . $this->nowHas($holder);
        });
    }

    /** POST /admin/cash/mouvement/{id}/annuler */
    public function cancel(Request $request): Response
    {
        $back = $this->back($request);

        return $this->act($back, $back, function () use ($request): string {
            if (!$this->cash->cancel((int) $request->attribute('id'), $this->session->userId())) {
                throw new \DomainException('Ce mouvement est déjà annulé, ou c\'est un montant de départ.');
            }

            return 'Mouvement annulé. Il reste visible, barré, et ne compte plus.';
        });
    }

    /** POST /admin/cash/{holder}/compter */
    public function count(Request $request): Response
    {
        $holder = $this->holder($request);
        $back = $this->back($request);

        return $this->act($back, $back, function () use ($request, $holder): string {
            $gap = $this->cash->count($holder, $this->amount($request->string('amount'), false, true), $request->string('note'), $this->session->userId());

            return $gap === 0 ? 'Caisse comptée : c\'est juste.' : 'Caisse comptée : écart de ' . CashService::eur($gap) . ', noté comme correction.';
        });
    }

    /** POST /admin/cash/{holder}/fond */
    public function setFloat(Request $request): Response
    {
        $holder = $this->holder($request);
        $back = $this->back($request);

        return $this->act($back, $back, function () use ($request, $holder): string {
            $cents = $this->amount($request->string('amount'), false, true);
            $this->cash->setFloat($holder, $cents, $this->session->userId());

            return 'Fond de base : ' . CashService::eur($cents) . '.';
        });
    }

    /** GET /admin/cash/justificatif/{id} : photo stockée hors webroot. */
    public function receipt(Request $request): Response
    {
        $m = CashService::enabled($this->db) ? $this->cash->movement((int) $request->attribute('id')) : null;
        $path = dirname(__DIR__, 2) . '/storage/uploads/' . (string) ($m['receipt_path'] ?? '');
        if ($m === null || empty($m['receipt_path']) || !is_file($path)) {
            throw new NotFoundException('Justificatif introuvable.');
        }

        return Response::html((string) file_get_contents($path))
            ->withHeader('Content-Type', 'image/jpeg')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** GET /admin/cash/export?mois=AAAA-MM[&qui=] : le mois, ligne par ligne. */
    public function export(Request $request): Response
    {
        if (!CashService::enabled($this->db) || $this->cash->startDate() === null) {
            return Response::redirect('/admin/cash');
        }
        $m = $this->cash->month($request->string('mois'));
        $holders = [];
        foreach ($m['rows'] as $r) {
            $holders[$r['id']] = $r['name'];
        }
        $holders[CashService::OFFICE] = 'Bureau';
        $only = $request->string('qui');
        if ($only !== '') {
            $id = $only === 'bureau' ? CashService::OFFICE : (int) $only;
            $holders = isset($holders[$id]) ? [$id => $holders[$id]] : $holders;
        }
        $num = static fn (int $c): string => number_format($c / 100, 2, ',', '');
        // Un tableur exécuterait une note qui commence par = + - ou @.
        $text = static fn (string $t): string => '"' . str_replace('"', '""', preg_match('/^[=+\-@\t\r]/', $t) === 1 ? "'" . $t : $t) . '"';
        $out = ["\u{FEFF}Caisse;Date;Mouvement;Détail;Montant;Solde;Annulé"];
        foreach ($holders as $id => $name) {
            $l = $this->cash->ledger($id, $m['month']);
            $out[] = implode(';', [$text($name), DateFmt::eu($l['from']), $text('Report'), $text(''), '', $num($l['report']), '']);
            foreach (array_reverse($l['lines']) as $e) {
                $out[] = implode(';', [$text($name), DateFmt::eu($e['date']), $text($e['label']), $text($e['detail']), $num($e['cents']), $num($e['balance']), $e['cancelled'] ? 'oui' : '']);
            }
        }

        return Response::html(implode("\r\n", $out) . "\r\n")
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="cash-' . $m['month'] . '.csv"');
    }

    // ---------------------------------------------------------------------

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data): Response
    {
        $balances = [];
        if (CashService::enabled($this->db)) {
            foreach ([CashService::OFFICE => ['first' => 'Le bureau']] + $this->cash->technicians() as $id => $t) {
                $b = $this->cash->balance($id);
                $f = $id === CashService::OFFICE ? 0 : $this->cash->floatOf($id);
                $balances[$id] = ['first' => $t['first'], 'balance' => $b, 'float' => $f, 'due' => $b - $f];
            }
        }

        return $this->view->render($view, $data + [
            'csrf' => $this->csrf->field(),
            'balances' => $balances,
            'alert' => $this->cash->alertCents(),
            'today' => $this->cash->today(),
            'flash' => $this->session->pullFlash('cash_ok'),
            'error' => $this->session->pullFlash('cash_error'),
        ]);
    }

    private function act(string $ok, string $ko, callable $do): Response
    {
        try {
            if (!CashService::enabled($this->db)) {
                throw new \DomainException('Importez d\'abord la migration 030 dans phpMyAdmin.');
            }
            $this->session->flash('cash_ok', $do());

            return Response::redirect($ok);
        } catch (\DomainException $e) {
            $this->session->flash('cash_error', $e->getMessage());

            return Response::redirect($ko);
        }
    }

    private function holder(Request $request): int
    {
        $raw = (string) $request->attribute('holder');
        if ($raw === 'bureau') {
            return CashService::OFFICE;
        }
        if (!CashService::enabled($this->db) || !ctype_digit($raw) || !isset($this->cash->technicians()[(int) $raw])) {
            throw new NotFoundException('Ouvrier introuvable.');
        }

        return (int) $raw;
    }

    private function back(Request $request): string
    {
        $back = $request->string('back');

        return preg_match('#^/admin/cash(/(bureau|\d+))?(\?mois=\d{4}-\d{2})?$#', $back) === 1 ? $back : '/admin/cash';
    }

    private function amount(string $raw, bool $emptyIsZero = false, bool $zeroOk = false): int
    {
        if (trim($raw) === '' && $emptyIsZero) {
            return 0;
        }
        $cents = CashService::parse($raw);
        if ($cents === null || $cents < 0 || ($cents === 0 && !$zeroOk && !$emptyIsZero)) {
            throw new \DomainException(trim($raw) === '' ? 'Indiquez un montant.' : 'Montant invalide : « ' . $raw . ' ».');
        }

        return $cents;
    }

    private function nowHas(int $holder): string
    {
        $b = CashService::eur($this->cash->balance($holder));

        return $holder === CashService::OFFICE ? 'Caisse du bureau : ' . $b . '.' : 'Cash de ' . $this->cash->technicians()[$holder]['first'] . ' : ' . $b . '.';
    }
}

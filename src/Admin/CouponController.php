<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Coupon\BookingCouponService;
use Keepnew\Coupon\CouponService;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\Money;

/**
 * Réglages → Facturation → Codes promo : liste, création, fiche (suivi,
 * export CSV) ; et « Appliquer un code promo » sur une prestation.
 */
final class CouponController
{
    private const FILTERS = ['actifs' => 'active', 'termines' => 'ended', 'tous' => 'all'];

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly CouponService $coupons,
        private readonly BookingCouponService $bookingCoupons,
        private readonly ?NotificationService $notifications = null,
    ) {
    }

    /** GET /admin/codes-promo */
    public function index(Request $request): Response
    {
        $tab = $request->string('filtre');
        if (!isset(self::FILTERS[$tab])) {
            $tab = 'actifs';
        }
        $counts = [];
        foreach (self::FILTERS as $key => $filter) {
            $counts[$key] = count($this->coupons->list($filter));
        }

        return $this->view->render('admin/coupons/index', [
            'csrf' => $this->csrf->field(),
            'tab' => $tab,
            'counts' => $counts,
            'coupons' => $this->coupons->list(self::FILTERS[$tab]),
            'user_name' => $this->session->get('user_name'),
            'flash' => $this->session->pullFlash('coupon_ok'),
        ]);
    }

    /** GET /admin/codes-promo/nouveau */
    public function createForm(Request $request): Response
    {
        return $this->form(null, [
            'code' => '', 'label' => '', 'discount_type' => 'percent', 'value' => '', 'min_order' => '',
            'scope' => 'all', 'category_ids' => [], 'starts_on' => '', 'ends_on' => '',
            'max_redemptions' => '', 'per_customer_limit' => '1', 'channel' => 'all', 'is_active' => '1',
        ], []);
    }

    /** GET /admin/codes-promo/{id}/modifier */
    public function edit(Request $request): Response
    {
        $c = $this->coupon($request);
        $percent = (string) $c['discount_type'] === 'percent';

        return $this->form((int) $c['id'], [
            'code' => (string) $c['code'],
            'label' => (string) ($c['label'] ?? ''),
            'discount_type' => $percent ? 'percent' : 'fixed',
            'value' => self::number((int) $c['discount_value']),
            'min_order' => (int) $c['min_order_cents'] > 0 ? self::number((int) $c['min_order_cents']) : '',
            'scope' => $c['category_ids'] === [] ? 'all' : 'categories',
            'category_ids' => $c['category_ids'],
            'starts_on' => CouponService::localDate($c['starts_at']),
            'ends_on' => CouponService::localDate($c['ends_at']),
            'max_redemptions' => $c['max_redemptions'] !== null ? (string) $c['max_redemptions'] : '',
            'per_customer_limit' => $c['per_customer_limit'] !== null ? (string) $c['per_customer_limit'] : '',
            'channel' => (string) $c['channel'],
            'is_active' => (string) $c['is_active'],
        ], []);
    }

    /** POST /admin/codes-promo et /admin/codes-promo/{id} */
    public function save(Request $request): Response
    {
        $id = $request->attribute('id') !== null ? (int) $request->attribute('id') : null;
        $in = [
            'code' => $request->string('code'),
            'label' => $request->string('label'),
            'discount_type' => $request->string('discount_type'),
            'value' => $request->string('value'),
            'min_order' => $request->string('min_order'),
            'scope' => $request->string('scope'),
            'category_ids' => array_map('intval', $request->array('category_ids')),
            'starts_on' => $request->string('starts_on'),
            'ends_on' => $request->string('ends_on'),
            'max_redemptions' => $request->string('max_redemptions'),
            'per_customer_limit' => $request->string('per_customer_limit'),
            'channel' => $request->string('channel'),
            'is_active' => $id === null ? '1' : $request->string('is_active'),
        ];
        try {
            $saved = $this->coupons->save($id, $in);
        } catch (ValidationException $e) {
            return $this->form($id, $in, $e->errors(), 422);
        }
        $this->session->flash('coupon_ok', $id === null ? 'Code ' . CouponService::normalize($in['code']) . ' créé.' : 'Code enregistré.');

        return Response::redirect('/admin/codes-promo/' . $saved);
    }

    /** GET /admin/codes-promo/{id} */
    public function show(Request $request): Response
    {
        $c = $this->coupon($request);
        $list = array_values(array_filter($this->coupons->list('all'), static fn (array $r): bool => (int) $r['id'] === (int) $c['id']));

        return $this->view->render('admin/coupons/show', [
            'csrf' => $this->csrf->field(),
            'coupon' => $list[0] ?? $c + ['status' => $this->coupons->status($c), 'scope_label' => 'Tous les services', 'winback' => false],
            'stats' => $this->coupons->stats((int) $c['id']),
            'uses' => $this->coupons->uses((int) $c['id']),
            'user_name' => $this->session->get('user_name'),
            'flash' => $this->session->pullFlash('coupon_ok'),
        ]);
    }

    /** POST /admin/codes-promo/{id}/activer — active ou désactive. */
    public function toggle(Request $request): Response
    {
        $c = $this->coupon($request);
        $on = (int) $c['is_active'] !== 1;
        $this->coupons->setActive((int) $c['id'], $on);
        $this->session->flash('coupon_ok', $on ? 'Code réactivé.' : 'Code désactivé : il ne marche plus, ni dans le formulaire ni dans l\'admin.');

        return Response::redirect('/admin/codes-promo/' . (int) $c['id']);
    }

    /** GET /admin/codes-promo/{id}/export */
    public function export(Request $request): Response
    {
        $c = $this->coupon($request);

        return Response::html($this->coupons->csv((int) $c['id']))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="code-' . strtolower((string) $c['code']) . '.csv"');
    }

    // --- Sur une prestation -----------------------------------------------------

    /** POST /admin/job/{id}/code-promo/apercu — JSON pour la fenêtre. */
    public function preview(Request $request): Response
    {
        $bookingId = $this->bookingOfJob($request);
        try {
            $p = $this->bookingCoupons->preview($bookingId, $request->string('code'));
        } catch (HttpException $e) {
            return Response::json(['ok' => false, 'reason' => $e->getMessage(), 'forceable' => false, 'lines' => []]);
        }
        $c = $p['coupon'];

        return Response::json([
            'ok' => $p['ok'],
            'reason' => $p['reason'],
            'forceable' => $p['forceable'] && $p['coupon_cents'] > 0,
            'code' => $c !== null ? (string) $c['code'] : null,
            'info' => $p['info'],
            'lines' => array_map(static fn (array $l): array => $l + ['amount' => Money::format($l['cents'])], $p['lines']),
            'coupon' => Money::format($p['coupon_cents']),
            'old_total' => Money::format($p['old_total']),
            'new_total' => Money::format($p['new_total']),
            'has_rugs' => $p['rug_order_id'] !== null,
        ]);
    }

    /** POST /admin/job/{id}/code-promo */
    public function apply(Request $request): Response
    {
        $jobId = (int) $request->attribute('id');
        $bookingId = $this->bookingOfJob($request);
        try {
            if ($request->string('action') === 'retirer') {
                $this->bookingCoupons->remove($bookingId, $this->session->userId());
                $this->session->flash('job_ok', 'Code promo retiré : le montant et le brouillon de facture sont mis à jour.');
            } else {
                $p = $this->bookingCoupons->apply($bookingId, $request->string('code'), $request->string('force') === '1', $this->session->userId());
                $msg = 'Code ' . $p['coupon']['code'] . ' appliqué (−' . Money::format($p['coupon_cents']) . ').';
                if ($request->string('resend') === '1' && $this->notifications !== null) {
                    $this->notifications->trigger('booking_confirmed', $bookingId, true);
                    $msg .= ' La confirmation avec le nouveau prix est renvoyée au client.';
                }
                $this->session->flash('job_ok', $msg);
            }
        } catch (HttpException $e) {
            $this->session->flash('job_error', $e->getMessage());
        }

        return Response::redirect('/admin/job/' . $jobId);
    }

    // ---------------------------------------------------------------------------

    private function form(?int $id, array $old, array $errors, int $status = 200): Response
    {
        $usesCount = $id !== null ? $this->coupons->stats($id)['uses'] : 0;

        return $this->view->render('admin/coupons/edit', [
            'csrf' => $this->csrf->field(),
            'id' => $id,
            'old' => $old,
            'errors' => $errors,
            'categories' => $this->coupons->categories(),
            'uses_count' => $usesCount,
            'user_name' => $this->session->get('user_name'),
        ])->withStatus($status);
    }

    /** @return array<string, mixed> */
    private function coupon(Request $request): array
    {
        $c = $this->coupons->find((int) $request->attribute('id'));
        if ($c === null) {
            throw new NotFoundException('Code introuvable.');
        }

        return $c;
    }

    private function bookingOfJob(Request $request): int
    {
        $id = $this->bookingCoupons->bookingOfJob((int) $request->attribute('id'));
        if ($id === null) {
            throw new NotFoundException('Prestation introuvable.');
        }

        return $id;
    }

    /** 1500 → « 15 », 1250 → « 12,50 ». */
    private static function number(int $cents): string
    {
        return $cents % 100 === 0 ? (string) intdiv($cents, 100) : number_format($cents / 100, 2, ',', '');
    }
}

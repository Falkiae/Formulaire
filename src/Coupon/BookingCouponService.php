<?php

declare(strict_types=1);

namespace Keepnew\Coupon;

use Keepnew\Booking\BookingEditService;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Rug\RugService;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Code promo appliqué depuis l'admin sur une prestation déjà réservée
 * (client qui a réservé par téléphone, geste commercial).
 *
 * Mêmes règles que dans le formulaire : le code s'ajoute après la remise
 * « prestations suivantes », ne porte que sur les services cochés, et la
 * commande minimum se juge sur toute la commande. Les tapis emportés pendant
 * le passage (commande liée) en profitent aussi s'ils sont concernés.
 *
 * Montants : les lignes de la prestation sont HTVA, les tapis TVAC.
 */
final class BookingCouponService
{
    public function __construct(
        private readonly Database $db,
        private readonly CouponService $coupons,
        private readonly BookingEditService $edits,
        private readonly ?RugService $rugs = null,
    ) {
    }

    /**
     * Ce que donnerait le code, sans rien enregistrer.
     *
     * @return array{
     *   ok: bool, reason: ?string, forceable: bool, coupon: ?array,
     *   lines: list<array{label:string, cents:int, kind:string}>,
     *   coupon_cents: int, old_total: int, new_total: int, info: string,
     *   booking_coupon_ht: int, rug_coupon: int, rug_order_id: ?int, cumul_ht: int
     * }
     */
    public function preview(int $bookingId, string $code): array
    {
        $booking = $this->booking($bookingId);
        $vat = (int) $booking['vat_rate_bp'];
        $coupon = $this->coupons->findByCode($code);
        $rug = $this->rugOrder($bookingId);

        $items = $this->db->select(
            'SELECT bi.line_total_cents, bi.label_snapshot, s.category_id
               FROM booking_items bi LEFT JOIN services s ON s.id = bi.service_id
              WHERE bi.booking_id = :b ORDER BY bi.id',
            ['b' => $bookingId],
        );
        $subtotal = array_sum(array_map(static fn (array $i): int => (int) $i['line_total_cents'], $items));
        $cumul = max(0, (int) $booking['discount_cents'] - (int) ($booking['coupon_discount_cents'] ?? 0));
        $rugBase = $rug !== null ? (int) $rug['total_cents'] + (int) ($rug['coupon_discount_cents'] ?? 0) : 0;
        $rugCategory = $rug !== null ? $this->rugCategoryId() : null;

        $categories = [];
        foreach ($items as $i) {
            if ($i['category_id'] !== null) {
                $categories[] = (int) $i['category_id'];
            }
        }
        if ($rug !== null && $rugCategory !== null) {
            $categories[] = $rugCategory;
        }

        // Lignes montrées dans la fenêtre (TVAC).
        $lines = [];
        foreach ($items as $i) {
            $lines[] = ['label' => (string) ($i['label_snapshot'] ?? 'Prestation'), 'cents' => Money::addVat((int) $i['line_total_cents'], $vat), 'kind' => 'line'];
        }
        if ($cumul > 0) {
            $lines[] = ['label' => 'Remise prestations suivantes', 'cents' => -Money::discountTvac($cumul, $vat), 'kind' => 'discount'];
        }
        if ($rug !== null) {
            $lines[] = ['label' => 'Tapis, payés au retour', 'cents' => $rugBase, 'kind' => 'rug'];
        }
        $oldTotal = (int) $booking['total_cents'] + ($rug !== null ? (int) $rug['total_cents'] : 0);

        $result = [
            'ok' => false, 'reason' => null, 'forceable' => false, 'coupon' => $coupon,
            'lines' => $lines, 'coupon_cents' => 0, 'old_total' => $oldTotal, 'new_total' => $oldTotal,
            'info' => '', 'booking_coupon_ht' => 0, 'rug_coupon' => 0,
            'rug_order_id' => $rug !== null ? (int) $rug['id'] : null, 'cumul_ht' => $cumul,
        ];
        if ($coupon === null) {
            $result['reason'] = 'Ce code n\'existe pas.';

            return $result;
        }

        // Base concernée : lignes des catégories du code (nettes de la remise
        // cumul, au prorata), et les tapis s'ils sont concernés.
        $codeCats = array_map('intval', (array) $coupon['category_ids']);
        $eligibleHt = 0;
        foreach ($items as $i) {
            if ($codeCats === [] || in_array((int) ($i['category_id'] ?? 0), $codeCats, true)) {
                $line = (int) $i['line_total_cents'];
                $eligibleHt += $subtotal > 0 ? $line - intdiv($cumul * $line, $subtotal) : $line;
            }
        }
        $eligibleRug = ($rug !== null && ($codeCats === [] || ($rugCategory !== null && in_array($rugCategory, $codeCats, true)))) ? $rugBase : 0;
        if ($eligibleHt <= 0 && $eligibleRug <= 0) {
            $result['reason'] = 'Ce code n\'est valable que pour ' . $this->coupons->categoryLabel($codeCats) . ' : rien dans cette prestation n\'est concerné.';

            return $result;
        }

        $email = (string) ($this->db->scalar('SELECT email FROM customers WHERE id = :c', ['c' => (int) $booking['customer_id']]) ?? '');
        $reason = $this->coupons->refusal($coupon, 'admin', $email, $categories, $bookingId, $rug !== null ? (int) $rug['id'] : null);
        $orderTvac = Money::addVat(max(0, $subtotal - $cumul), $vat) + $rugBase;
        $reason ??= $this->coupons->minimumRefusal($coupon, $orderTvac);
        if ($reason !== null) {
            // Formulé pour le client : on le reformule pour l'admin.
            $reason = str_replace(['Vous avez déjà utilisé', 'Ce code n\'existe pas ou n\'est plus actif.'], ['Ce client a déjà utilisé', 'Ce code est désactivé.'], $reason);
        }

        // Calcul de la remise.
        if ((string) $coupon['discount_type'] === 'percent') {
            $bookingHt = Money::percentOf($eligibleHt, (int) $coupon['discount_value']);
            $rugCoupon = Money::percentOf($eligibleRug, (int) $coupon['discount_value']);
        } else {
            $eligibleTvac = Money::addVat($eligibleHt, $vat);
            $value = min((int) $coupon['discount_value'], $eligibleTvac + $eligibleRug);
            $bookingShare = $eligibleTvac + $eligibleRug > 0 ? intdiv($value * $eligibleTvac, $eligibleTvac + $eligibleRug) : 0;
            $bookingHt = min($eligibleHt, Money::removeVat($bookingShare, $vat));
            $rugCoupon = $value - $bookingShare;
        }
        $couponTvac = Money::discountTvac($bookingHt, $vat) + $rugCoupon;
        $newBooking = Money::totalsFromTvacLines([$subtotal, -($cumul + $bookingHt)], $vat)['total']
            + ((int) $booking['total_cents'] - Money::totalsFromTvacLines([$subtotal, -(int) $booking['discount_cents']], $vat)['total']);

        $lines[] = ['label' => 'Code ' . $coupon['code'] . ' · ' . CouponService::discountLabel($coupon) . ' sur ' . ($codeCats === [] ? 'tout' : $this->coupons->categoryLabel($codeCats)), 'cents' => -$couponTvac, 'kind' => 'coupon'];

        $max = $coupon['max_redemptions'] !== null ? (int) $coupon['max_redemptions'] : null;
        $info = CouponService::discountLabel($coupon) . ' sur ' . ($codeCats === [] ? 'tous les services' : $this->coupons->categoryLabel($codeCats))
            . ' · ' . (int) $coupon['redeemed_count'] . ' utilisation' . ((int) $coupon['redeemed_count'] > 1 ? 's' : '') . ($max !== null ? ' sur ' . $max : '');

        return array_merge($result, [
            'ok' => $reason === null,
            'reason' => $reason,
            'forceable' => $reason !== null,
            'lines' => $lines,
            'coupon_cents' => $couponTvac,
            'new_total' => $newBooking + ($rug !== null ? $rugBase - $rugCoupon : 0),
            'info' => $info,
            'booking_coupon_ht' => $bookingHt,
            'rug_coupon' => $rugCoupon,
        ]);
    }

    /**
     * Applique le code. Refusé (expiré, épuisé, déjà utilisé…) sauf si
     * `$force` : l'admin passe outre, c'est noté dans l'historique.
     *
     * @return array<string, mixed> l'aperçu appliqué
     */
    public function apply(int $bookingId, string $code, bool $force, ?int $userId): array
    {
        $p = $this->preview($bookingId, $code);
        $coupon = $p['coupon'];
        if ($coupon === null || $p['coupon_cents'] <= 0) {
            throw new HttpException(422, (string) ($p['reason'] ?? 'Ce code ne donne aucune remise sur cette prestation.'));
        }
        if (!$p['ok'] && !$force) {
            throw new HttpException(422, (string) $p['reason']);
        }
        $booking = $this->booking($bookingId);
        // Changement de code : l'ancien rend son utilisation.
        if ($booking['coupon_id'] !== null) {
            $this->coupons->releaseForBooking($bookingId);
        }

        $this->edits->setDiscount($bookingId, $p['cumul_ht'] + $p['booking_coupon_ht']);
        $this->db->run(
            'UPDATE bookings SET coupon_id = :c, coupon_discount_cents = :d WHERE id = :id',
            ['c' => (int) $coupon['id'], 'd' => $p['booking_coupon_ht'], 'id' => $bookingId],
        );
        if ($p['rug_order_id'] !== null) {
            $this->setRugCoupon($p['rug_order_id'], $p['rug_coupon'] > 0 ? $coupon : null, $p['rug_coupon']);
        }
        $this->coupons->redeem(
            (int) $coupon['id'], $bookingId, $p['rug_order_id'], (int) $booking['customer_id'],
            (string) ($this->db->scalar('SELECT email FROM customers WHERE id = :c', ['c' => (int) $booking['customer_id']]) ?? ''),
            $p['coupon_cents'], 'admin', !$p['ok'], $userId,
        );
        $this->history($bookingId, $userId, sprintf(
            'Code promo %s appliqué (%s)%s',
            (string) $coupon['code'],
            '−' . Money::format($p['coupon_cents']),
            $p['ok'] ? '' : ' — forcé : ' . rtrim((string) $p['reason'], '.'),
        ));

        return $p;
    }

    /** Retire le code de la prestation (et des tapis liés). */
    public function remove(int $bookingId, ?int $userId): void
    {
        $booking = $this->booking($bookingId);
        if ($booking['coupon_id'] === null && (int) ($booking['coupon_discount_cents'] ?? 0) === 0) {
            return;
        }
        $code = (string) ($this->db->scalar('SELECT code FROM coupons WHERE id = :id', ['id' => (int) $booking['coupon_id']]) ?? '');
        $cumul = max(0, (int) $booking['discount_cents'] - (int) $booking['coupon_discount_cents']);
        $this->edits->setDiscount($bookingId, $cumul);
        $this->db->run('UPDATE bookings SET coupon_id = NULL, coupon_discount_cents = 0 WHERE id = :id', ['id' => $bookingId]);
        $rug = $this->rugOrder($bookingId);
        if ($rug !== null && !empty($rug['coupon_id'])) {
            $this->setRugCoupon((int) $rug['id'], null, 0);
        }
        $this->coupons->releaseForBooking($bookingId);
        $this->history($bookingId, $userId, 'Code promo ' . ($code !== '' ? $code . ' ' : '') . 'retiré');
    }

    public function bookingOfJob(int $jobId): ?int
    {
        $v = $this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $jobId]);

        return $v !== null ? (int) $v : null;
    }

    /** Code posé sur la prestation (pour la fiche), ou null. */
    public function current(int $bookingId): ?array
    {
        return $this->db->selectOne(
            'SELECT c.id, c.code, c.discount_type, c.discount_value, b.coupon_discount_cents, b.vat_rate_bp
               FROM bookings b JOIN coupons c ON c.id = b.coupon_id WHERE b.id = :b',
            ['b' => $bookingId],
        );
    }

    /** @return array<string, mixed> */
    private function booking(int $bookingId): array
    {
        $booking = $this->edits->assertEditable($bookingId);
        if ((string) $booking['status'] === 'cancelled') {
            throw new HttpException(409, 'Cette prestation est annulée.');
        }

        return $booking;
    }

    /** Commande de tapis emportés pendant ce passage (pas annulée). */
    private function rugOrder(int $bookingId): ?array
    {
        if (!SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id')) {
            return null;
        }

        return $this->db->selectOne(
            "SELECT * FROM rug_orders WHERE visit_booking_id = :b AND status <> 'cancelled' ORDER BY id LIMIT 1",
            ['b' => $bookingId],
        );
    }

    private function rugCategoryId(): ?int
    {
        $v = $this->db->scalar("SELECT category_id FROM services WHERE kind = 'rug' ORDER BY is_active DESC, id LIMIT 1");

        return $v !== null ? (int) $v : null;
    }

    /** Pose (ou retire) le code sur la commande de tapis et recalcule son prix. */
    private function setRugCoupon(int $orderId, ?array $coupon, int $rugCouponTvac): void
    {
        $percent = $coupon !== null && (string) $coupon['discount_type'] === 'percent';
        $this->db->run(
            'UPDATE rug_orders SET coupon_id = :c, coupon_type = :t, coupon_value = :v WHERE id = :id',
            [
                'c' => $coupon !== null ? (int) $coupon['id'] : null,
                't' => $coupon !== null ? ($percent ? 'percent' : 'fixed') : null,
                'v' => $coupon !== null ? ($percent ? (int) $coupon['discount_value'] : $rugCouponTvac) : 0,
                'id' => $orderId,
            ],
        );
        if ($this->rugs !== null) {
            $this->rugs->recomputeTotal($orderId);
        }
    }

    private function history(int $bookingId, ?int $userId, string $note): void
    {
        $status = (string) ($this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? '');
        $this->db->insert('booking_status_history', [
            'booking_id' => $bookingId,
            'job_id' => null,
            'old_status' => $status,
            'new_status' => $status,
            'changed_by' => $userId,
            'note' => mb_substr($note, 0, 255),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Retouche d'une commande déjà passée, depuis le back-office : corriger un
 * prix, ajouter une prestation du catalogue ou sur mesure, gérer ses extras,
 * accorder une remise.
 *
 * Le devis initial est produit par CartPricer à partir du panier ; il n'est
 * plus rejouable ici (le panier est converti, les règles ont pu changer). Les
 * MONTANTS sont donc recalculés à partir des lignes réellement présentes, avec
 * exactement la même arithmétique que CartPricer :
 *
 *     total de ligne = (prix unitaire + extras de la ligne) × quantité
 *     total TVAC     = somme des TVAC (lignes, − remise, + déplacement)
 *     net, TVA       = déduits du total (Money::totalsFromTvacLines)
 *
 * Le taux de TVA reste celui figé sur la commande (`vat_rate_bp`) : une
 * commande passée sous un taux donné ne doit pas changer de taux parce qu'un
 * réglage a bougé depuis.
 *
 * Les DURÉES, elles, sont ajustées par DELTA et non recalculées : les lignes
 * issues du tunnel public sont enregistrées avec `unit_duration_min = 0`
 * (BookingService agrège les durées par mode au moment de créer les jobs, sans
 * les reporter sur les lignes). Un recalcul « somme des lignes » ramènerait
 * donc à zéro la durée des commandes existantes. On applique l'écart de chaque
 * opération, ce qui reste juste quelles que soient les données héritées.
 *
 * Deux verrous, volontairement stricts :
 *  - une commande FACTURÉE (facture émise) n'est plus modifiable (la
 *    numérotation est séquentielle et sans trou ; désynchroniser facture et
 *    commande créerait un écart comptable invisible). Un simple brouillon de
 *    facture ne bloque rien : il suit la commande ;
 *  - une commande ANNULÉE non plus.
 */
final class BookingEditService
{
    public function __construct(
        private readonly Database $db,
        private readonly CatalogRepository $catalog,
    ) {
        $this->utilities = new Utilities($db);
    }

    private readonly Utilities $utilities;

    /**
     * Vérifie qu'une commande est modifiable et la renvoie.
     *
     * @return array<string, mixed>
     */
    public function assertEditable(int $bookingId): array
    {
        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) {
            throw new NotFoundException('Commande introuvable.');
        }

        $invoice = $this->db->scalar(
            'SELECT number FROM invoices WHERE booking_id = :b AND ' . InvoiceService::ISSUED . ' LIMIT 1',
            ['b' => $bookingId],
        );
        if ($invoice !== null) {
            throw new HttpException(409, sprintf(
                'Cette commande est facturée (%s) : elle n\'est plus modifiable. Pour la corriger, annulez d\'abord la facture par une note de crédit (bloc Paiement · Facture → « Corriger la facture »).',
                (string) $invoice,
            ));
        }

        if ($booking['status'] === 'cancelled') {
            throw new HttpException(409, 'Cette commande est annulée : elle n\'est plus modifiable.');
        }

        return $booking;
    }

    /**
     * Corrige le prix unitaire et/ou la quantité d'une ligne. Les extras de la
     * ligne sont conservés et restent comptés dans son total. Une prestation
     * sur mesure change aussi de nom et de durée (null : inchangés).
     */
    public function updateLine(int $bookingId, int $itemId, int $unitPriceCents, int $quantity, ?string $label = null, ?int $durationMin = null): void
    {
        $this->assertEditable($bookingId);
        $item = $this->line($bookingId, $itemId);

        $quantity = max(1, $quantity);
        $unitPriceCents = max(0, $unitPriceCents);
        $own = $item['service_id'] === null;
        $label = $own && $label !== null ? trim($label) : (string) $item['label_snapshot'];
        if ($label === '') {
            throw new HttpException(422, 'Donnez un nom à la prestation sur mesure.');
        }
        $before = $this->lineMinutes($itemId);

        $this->db->run(
            'UPDATE booking_items SET unit_price_cents = :p, quantity = :q, label_snapshot = :l, unit_duration_min = :d WHERE id = :id',
            [
                'p' => $unitPriceCents, 'q' => $quantity, 'l' => $label,
                'd' => $own && $durationMin !== null ? max(0, $durationMin) : (int) $item['unit_duration_min'], 'id' => $itemId,
            ],
        );

        $this->refreshLineTotal($itemId);
        // La durée d'une ligne est multipliée par sa quantité : un changement de
        // quantité déplace donc la durée de l'intervention.
        $this->shiftDuration($bookingId, (int) $item['job_id'], $this->lineMinutes($itemId) - $before);
        $this->recomputeTotals($bookingId);
    }

    /**
     * Ajoute une prestation du catalogue, au tarif et à la durée du mode du
     * rendez-vous auquel elle est rattachée.
     */
    public function addCatalogLine(int $bookingId, int $jobId, int $serviceId, ?int $variantId, int $quantity): int
    {
        $this->assertEditable($bookingId);
        $job = $this->job($bookingId, $jobId);
        $mode = (string) $job['mode'];

        [$unitPrice, $unitDuration, $label, $variantId] = $this->catalogUnit($serviceId, $variantId, $mode);

        // Véhicule ajouté à un rendez-vous à domicile déjà fixé : l'eau et
        // l'électricité d'abord.
        if ($mode === 'onsite' && $this->utilities->serviceNeeds($serviceId)) {
            $this->assertUtilities($bookingId, $job);
        }

        $id = $this->insertLine($bookingId, $jobId, $mode, $serviceId, $variantId, $label, $unitPrice, $unitDuration, max(1, $quantity));
        $this->shiftDuration($bookingId, $jobId, $unitDuration * max(1, $quantity));
        $this->recomputeTotals($bookingId);

        return $id;
    }

    /**
     * Change la taille (variante) d'une ligne du catalogue : canapé 3 places
     * au lieu de 2, matelas 2 personnes au lieu de 1… Prix et durée repartent
     * du catalogue pour la nouvelle taille ; les extras de la ligne restent.
     *
     * @return bool la taille a changé
     */
    public function changeVariant(int $bookingId, int $itemId, int $variantId): bool
    {
        $this->assertEditable($bookingId);
        $item = $this->line($bookingId, $itemId);
        if ($item['service_id'] === null) {
            throw new HttpException(422, 'Une prestation sur mesure n\'a pas de taille.');
        }
        if ((int) ($item['variant_id'] ?? 0) === $variantId) {
            return false;
        }
        $variant = $this->catalog->findVariant($variantId);
        if ($variant === null || (int) $variant['service_id'] !== (int) $item['service_id']) {
            throw new HttpException(422, 'Cette taille n\'existe pas pour cette prestation.');
        }

        $oldOwn = $this->ownUnitDuration($item);
        [$price, $duration, $label] = $this->catalogUnit((int) $item['service_id'], $variantId, (string) $item['mode']);

        $this->db->run(
            'UPDATE booking_items SET variant_id = :v, unit_price_cents = :p, unit_duration_min = :d, label_snapshot = :l WHERE id = :id',
            ['v' => $variantId, 'p' => $price, 'd' => $duration, 'l' => $label, 'id' => $itemId],
        );
        $this->refreshLineTotal($itemId);
        $this->shiftDuration($bookingId, (int) $item['job_id'], ($duration - $oldOwn) * (int) $item['quantity']);
        $this->recomputeTotals($bookingId);

        return true;
    }

    /**
     * Prix, durée et libellé d'une unité du catalogue, pour un mode donné.
     * Même règle que PriceCalculator : un prix ou une durée forcés par la
     * variante REMPLACENT la base, un écart s'y ajoute.
     *
     * @return array{0:int, 1:int, 2:string, 3:?int} prix HTVA, durée, libellé, variante retenue
     */
    public function catalogUnit(int $serviceId, ?int $variantId, string $mode): array
    {
        $service = $this->catalog->findService($serviceId);
        if ($service === null) {
            throw new NotFoundException('Prestation inconnue.');
        }
        $modeRow = $this->catalog->serviceMode($serviceId, $mode);
        if ($modeRow === null) {
            throw new HttpException(422, sprintf(
                'La prestation « %s » n\'est pas proposée %s.',
                (string) $service['name'],
                $mode === 'onsite' ? 'à domicile' : 'en atelier',
            ));
        }

        $unitPrice = $modeRow['price_cents'] !== null ? (int) $modeRow['price_cents'] : (int) ($service['base_price_cents'] ?? 0);
        $unitDuration = $modeRow['active_duration_min'] !== null
            ? (int) $modeRow['active_duration_min']
            : (int) ($service['base_duration_min'] ?? 60);

        $label = (string) $service['name'];
        if ($variantId !== null) {
            $variant = $this->catalog->findVariant($variantId);
            if ($variant !== null && (int) $variant['service_id'] === $serviceId) {
                $unitPrice = $variant['price_override_cents'] !== null
                    ? (int) $variant['price_override_cents']
                    : $unitPrice + (int) $variant['price_delta_cents'];
                $unitDuration = $variant['duration_override_min'] !== null
                    ? (int) $variant['duration_override_min']
                    : $unitDuration + (int) $variant['duration_delta_min'];
                $label .= ' — ' . (string) $variant['label'];
            } else {
                $variantId = null;
            }
        }

        return [max(0, $unitPrice), max(0, $unitDuration), $label, $variantId];
    }

    /**
     * Ajoute une ligne libre (hors catalogue) : libellé, prix et durée saisis.
     * $utilities : c'est un véhicule, il faut l'eau et l'électricité à domicile.
     */
    public function addCustomLine(
        int $bookingId,
        int $jobId,
        string $label,
        int $unitPriceCents,
        int $quantity,
        int $durationMin,
        bool $utilities = false,
    ): int {
        $this->assertEditable($bookingId);
        $job = $this->job($bookingId, $jobId);

        $label = trim($label);
        if ($label === '') {
            throw new HttpException(422, 'Donnez un nom à la prestation sur mesure.');
        }
        $utilities = $utilities && $job['mode'] === 'onsite';
        if ($utilities) {
            $this->assertUtilities($bookingId, $job);
        }

        $quantity = max(1, $quantity);
        $durationMin = max(0, $durationMin);

        $id = $this->insertLine($bookingId, $jobId, (string) $job['mode'], null, null, $label, max(0, $unitPriceCents), $durationMin, $quantity, $utilities);
        $this->shiftDuration($bookingId, $jobId, $durationMin * $quantity);
        $this->recomputeTotals($bookingId);

        return $id;
    }

    /**
     * Retire une ligne (et ses extras, en cascade). La dernière n'est pas
     * supprimable : une commande sans prestation n'aurait plus de sens
     * (utiliser l'annulation).
     */
    public function removeLine(int $bookingId, int $itemId): void
    {
        $this->assertEditable($bookingId);
        $item = $this->line($bookingId, $itemId);

        $count = (int) $this->db->scalar('SELECT COUNT(*) FROM booking_items WHERE booking_id = :b', ['b' => $bookingId]);
        if ($count <= 1) {
            throw new HttpException(422, 'Une commande garde au moins une prestation : annulez-la plutôt que de la vider.');
        }

        $lost = $this->lineMinutes($itemId);

        $this->db->run('DELETE FROM booking_items WHERE id = :id', ['id' => $itemId]);
        $this->shiftDuration($bookingId, (int) $item['job_id'], -$lost);
        $this->recomputeTotals($bookingId);
    }

    /**
     * Rattache un extra à une ligne, au tarif du catalogue.
     *
     * Prix et durée sont FIGÉS à l'ajout (comme partout ailleurs) : le tarif
     * du catalogue peut bouger, celui de la commande passée ne doit pas.
     */
    public function addExtra(int $bookingId, int $itemId, int $extraId): void
    {
        $this->assertEditable($bookingId);
        $item = $this->line($bookingId, $itemId);

        $already = (int) $this->db->scalar(
            'SELECT COUNT(*) FROM booking_item_extras WHERE booking_item_id = :i AND extra_id = :e',
            ['i' => $itemId, 'e' => $extraId],
        );
        if ($already > 0) {
            throw new HttpException(422, 'Cet extra est déjà rattaché à la prestation.');
        }

        [$price, $duration, $label] = $this->extraPricing($item, $extraId);

        $this->db->insert('booking_item_extras', [
            'booking_item_id' => $itemId,
            'extra_id' => $extraId,
            'unit_price_cents' => $price,
            'unit_duration_min' => $duration,
            'label_snapshot' => $label,
        ]);

        $this->refreshLineTotal($itemId);
        $this->shiftDuration($bookingId, (int) $item['job_id'], $duration * (int) $item['quantity']);
        $this->recomputeTotals($bookingId);
    }

    /**
     * Retire un extra d'une ligne.
     */
    public function removeExtra(int $bookingId, int $itemId, int $extraRowId): void
    {
        $this->assertEditable($bookingId);
        $item = $this->line($bookingId, $itemId);

        $row = $this->db->selectOne(
            'SELECT * FROM booking_item_extras WHERE id = :id AND booking_item_id = :i',
            ['id' => $extraRowId, 'i' => $itemId],
        );
        if ($row === null) {
            throw new NotFoundException('Extra introuvable sur cette prestation.');
        }

        $this->db->run('DELETE FROM booking_item_extras WHERE id = :id', ['id' => $extraRowId]);

        $this->refreshLineTotal($itemId);
        $this->shiftDuration($bookingId, (int) $item['job_id'], -((int) $row['unit_duration_min'] * (int) $item['quantity']));
        $this->recomputeTotals($bookingId);
    }

    /**
     * Extras rattachables à une ligne : ceux du catalogue de la prestation
     * (tarif éventuellement surchargé pour ce service), ou tous les extras
     * actifs si la ligne est sur mesure. Les extras déjà posés sont exclus.
     *
     * @param array<string, mixed> $item
     * @return list<array<string, mixed>>
     */
    public function attachableExtras(array $item): array
    {
        $serviceId = $item['service_id'] !== null ? (int) $item['service_id'] : null;

        $available = $serviceId !== null
            ? $this->catalog->serviceExtras($serviceId)
            : $this->db->select(
                'SELECT id AS extra_id, label, default_price_cents AS eff_price_cents,
                        default_duration_min AS eff_duration_min
                   FROM extras WHERE is_active = 1 ORDER BY label',
            );

        $taken = array_map(
            static fn (array $r): int => (int) $r['extra_id'],
            $this->db->select('SELECT extra_id FROM booking_item_extras WHERE booking_item_id = :i', ['i' => (int) $item['id']]),
        );

        return array_values(array_filter(
            $available,
            static fn (array $x): bool => !in_array((int) $x['extra_id'], $taken, true),
        ));
    }

    /**
     * Extras posés sur une ligne.
     *
     * @return list<array<string, mixed>>
     */
    public function extrasOf(int $itemId): array
    {
        return $this->db->select(
            'SELECT id, extra_id, label_snapshot, unit_price_cents, unit_duration_min
               FROM booking_item_extras WHERE booking_item_id = :i ORDER BY id',
            ['i' => $itemId],
        );
    }

    /**
     * Fixe la remise de la commande, en centimes, sur le sous-total.
     * Écrase la remise existante (cumul/coupon d'origine comprise) : c'est le
     * montant que l'admin décide, pas un cumul implicite.
     */
    public function setDiscount(int $bookingId, int $discountCents): void
    {
        $this->assertEditable($bookingId);

        $subtotal = (int) $this->db->scalar(
            'SELECT COALESCE(SUM(line_total_cents), 0) FROM booking_items WHERE booking_id = :b',
            ['b' => $bookingId],
        );

        $this->db->run(
            'UPDATE bookings SET discount_cents = :d WHERE id = :id',
            ['d' => max(0, min($discountCents, $subtotal)), 'id' => $bookingId],
        );
        $this->recomputeTotals($bookingId);
    }

    /** Montant des prestations avant remise, TVA comprise (somme des prix affichés). */
    public function subtotalTvac(int $bookingId): int
    {
        $rate = (int) ($this->db->scalar('SELECT vat_rate_bp FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? 2100);

        return array_sum(array_map(
            static fn (array $i): int => Money::addVat((int) $i['line_total_cents'], $rate),
            $this->db->select('SELECT line_total_cents FROM booking_items WHERE booking_id = :b', ['b' => $bookingId]),
        ));
    }

    /**
     * Fixe la remise en prix client (TVAC). Elle remplace la précédente, sauf
     * avec `$onTop` : elle s'ajoute alors à la remise groupée déjà comptée
     * (création au bureau, où le total affiché la comprend).
     */
    public function setDiscountTvac(int $bookingId, int $tvacCents, bool $onTop = false): void
    {
        $b = $this->assertEditable($bookingId);
        $rate = (int) $b['vat_rate_bp'];
        $base = $onTop ? (int) $b['total_cents'] : $this->subtotalTvac($bookingId);
        $this->setDiscount($bookingId, $tvacCents > 0 && $tvacCents >= $base
            ? PHP_INT_MAX // offert : plafonné au sous-total
            : Money::removeVat(($onTop ? Money::discountTvac((int) $b['discount_cents'], $rate) : 0) + $tvacCents, $rate));
    }

    /**
     * Convertit un pourcentage (points de base) en remise sur le sous-total.
     */
    public function setDiscountPercent(int $bookingId, int $percentBp): void
    {
        $this->assertEditable($bookingId);

        $subtotal = (int) $this->db->scalar(
            'SELECT COALESCE(SUM(line_total_cents), 0) FROM booking_items WHERE booking_id = :b',
            ['b' => $bookingId],
        );

        $this->setDiscount($bookingId, Money::percentOf($subtotal, max(0, min(10000, $percentBp))));
    }

    /**
     * Vrai si le rendez-vous, après changement de durée, chevauche un autre
     * rendez-vous du même technicien. Signalé à l'admin sans rien bloquer :
     * allonger une prestation est légitime, c'est le planning qui doit suivre.
     */
    public function overlapsAnotherJob(int $jobId): bool
    {
        $job = $this->db->selectOne(
            'SELECT technician_id, scheduled_start, scheduled_end FROM jobs WHERE id = :id',
            ['id' => $jobId],
        );
        if ($job === null || $job['technician_id'] === null || $job['scheduled_start'] === null || $job['scheduled_end'] === null) {
            return false;
        }

        return (int) $this->db->scalar(
            "SELECT COUNT(*) FROM jobs
              WHERE id <> :id AND technician_id = :t
                AND status NOT IN ('cancelled')
                AND scheduled_start IS NOT NULL AND scheduled_end IS NOT NULL
                AND scheduled_start < :end AND scheduled_end > :start",
            [
                'id' => $jobId,
                't' => (int) $job['technician_id'],
                'start' => $job['scheduled_start'],
                'end' => $job['scheduled_end'],
            ],
        ) > 0;
    }

    // --- Pas d'eau ou pas d'électricité : passer à l'atelier -----------------------

    /**
     * Ce que devient la commande à l'atelier : son prix, et ce qui ne peut pas
     * y aller (un canapé se nettoie toujours à domicile).
     *
     * @return array{possible:bool, now_cents:int, then_cents:int, blocked:list<string>, reason:string}
     */
    public function workshopOffer(int $bookingId): array
    {
        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) {
            throw new NotFoundException('Commande introuvable.');
        }
        $offer = ['possible' => true, 'now_cents' => (int) $booking['total_cents'], 'then_cents' => (int) $booking['total_cents'], 'blocked' => [], 'reason' => ''];
        foreach ($this->db->select('SELECT service_id, label_snapshot FROM booking_items WHERE booking_id = :b ORDER BY id', ['b' => $bookingId]) as $it) {
            if ($it['service_id'] !== null && $this->catalog->serviceMode((int) $it['service_id'], 'workshop') === null) {
                $offer['blocked'][] = (string) $it['label_snapshot'];
            }
        }
        if (SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id')
            && $this->db->scalar("SELECT 1 FROM rug_orders WHERE visit_booking_id = :b AND status <> 'cancelled' LIMIT 1", ['b' => $bookingId]) !== null) {
            $offer['blocked'][] = 'Tapis à emporter';
        }
        if (!empty($booking['subscription_id'])) {
            $offer['reason'] = 'Les passages d\'un abonnement se font à domicile.';
        } elseif ($offer['blocked'] !== []) {
            $offer['reason'] = 'À faire à domicile : ' . implode(', ', $offer['blocked']) . '.';
        }
        if ($offer['reason'] !== '') {
            $offer['possible'] = false;

            return $offer;
        }
        $offer['then_cents'] = $this->repriced($booking, 'workshop')['total'];

        return $offer;
    }

    /**
     * Applique le tarif d'un lieu aux lignes encore au tarif du catalogue de
     * l'autre lieu. Un prix fixé à la main ne bouge pas ; la remise suit en
     * proportion (un code promo à montant fixe reste entier).
     */
    public function reprice(int $bookingId, string $mode): void
    {
        $booking = $this->assertEditable($bookingId);
        $new = $this->repriced($booking, $mode);
        foreach ($new['lines'] as $itemId => $unit) {
            $this->db->run('UPDATE booking_items SET unit_price_cents = :p WHERE id = :id', ['p' => $unit, 'id' => $itemId]);
            $this->refreshLineTotal($itemId);
        }
        $this->db->run('UPDATE bookings SET discount_cents = :d WHERE id = :id', ['d' => $new['discount'], 'id' => $bookingId]);
        $this->recomputeTotals($bookingId);
    }

    /**
     * Prestation sans date : passe à l'atelier (lieu, durée, prix). Une date
     * déjà fixée se change dans le planning, où l'atelier a ses propres heures.
     */
    public function moveUndatedToWorkshop(int $bookingId, ?int $userId = null): void
    {
        $offer = $this->workshopOffer($bookingId);
        if (!$offer['possible']) {
            throw new HttpException(422, $offer['reason']);
        }
        $this->db->transaction(function (Database $db) use ($bookingId, $userId): void {
            $job = $db->selectOne("SELECT * FROM jobs WHERE booking_id = :b AND mode = 'onsite' AND status = 'unscheduled' ORDER BY id LIMIT 1 FOR UPDATE", ['b' => $bookingId]);
            if ($job === null) {
                throw new HttpException(409, 'Ce rendez-vous a déjà une date : déplacez-le à l\'atelier.');
            }
            $before = $this->jobMinutes((int) $job['id'], 'onsite');
            $after = $this->jobMinutes((int) $job['id'], 'workshop');
            $active = max(0, (int) $job['active_duration_min'] + $after['active'] - $before['active']);
            $location = $db->scalar('SELECT id FROM locations WHERE is_active = 1 ORDER BY sort_order LIMIT 1');
            $db->run(
                "UPDATE jobs SET mode = 'workshop', location_id = :l, address_id = NULL, active_duration_min = :a, occupancy_duration_min = :o WHERE id = :id",
                ['l' => $location !== null ? (int) $location : null, 'a' => $active, 'o' => max($after['occupancy'], $active), 'id' => (int) $job['id']],
            );
            $db->run('UPDATE bookings SET total_duration_min = GREATEST(0, total_duration_min + :d) WHERE id = :id', ['d' => $active - (int) $job['active_duration_min'], 'id' => $bookingId]);
            $this->reprice($bookingId, 'workshop');
            $db->run("UPDATE booking_items SET mode = 'workshop' WHERE booking_id = :b", ['b' => $bookingId]);
            $this->utilities->forget($bookingId);
            $this->noteWorkshop($bookingId, $userId);
        });
    }

    /** Trace du passage à l'atelier dans l'historique de la commande. */
    public function noteWorkshop(int $bookingId, ?int $userId): void
    {
        $status = (string) $this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]);
        $this->db->insert('booking_status_history', [
            'booking_id' => $bookingId, 'old_status' => $status, 'new_status' => $status, 'changed_by' => $userId,
            'note' => 'Pas d\'eau ou pas d\'électricité : passée à l\'atelier, au prix de l\'atelier',
        ]);
    }

    /** @return array{active:int, occupancy:int} */
    private function jobMinutes(int $jobId, string $mode): array
    {
        $active = $occupancy = 0;
        foreach ($this->db->select('SELECT service_id, variant_id, quantity, unit_duration_min FROM booking_items WHERE job_id = :j', ['j' => $jobId]) as $it) {
            $q = max(1, (int) $it['quantity']);
            if ($it['service_id'] === null) {
                $minutes = (int) $it['unit_duration_min'] * $q;
                $slot = 0;
            } else {
                $minutes = $this->catalogUnit((int) $it['service_id'], $it['variant_id'] !== null ? (int) $it['variant_id'] : null, $mode)[1] * $q;
                $slot = (int) ($this->catalog->serviceMode((int) $it['service_id'], $mode)['occupancy_duration_min'] ?? 0);
            }
            $active += $minutes;
            $occupancy += max($slot, $minutes);
        }

        return ['active' => $active, 'occupancy' => $occupancy];
    }

    /** Prix d'une unité dans l'autre lieu, si elle est au tarif du catalogue ; sinon son prix, inchangé. */
    public function unitAt(int $serviceId, ?int $variantId, string $from, string $to, int $unit): int
    {
        try {
            return $this->catalogUnit($serviceId, $variantId, $from)[0] === $unit ? $this->catalogUnit($serviceId, $variantId, $to)[0] : $unit;
        } catch (HttpException | NotFoundException) {
            return $unit; // service retiré du catalogue
        }
    }

    /**
     * Commande type d'une série (SeriesService::snapshot) au tarif de l'autre lieu.
     *
     * @param array<string, mixed> $tpl
     * @return array<string, mixed>
     */
    public function templateAt(array $tpl, string $from, string $to): array
    {
        $before = $after = 0;
        foreach ($tpl['items'] as $k => $i) {
            $unit = $i['service_id'] !== null ? $this->unitAt((int) $i['service_id'], $i['variant_id'], $from, $to, (int) $i['unit_price_cents']) : (int) $i['unit_price_cents'];
            $extras = array_sum(array_map(static fn (array $x): int => (int) $x['unit_price_cents'], $i['extras']));
            $before += (int) $i['line_total_cents'];
            $tpl['items'][$k]['unit_price_cents'] = $unit;
            $tpl['items'][$k]['line_total_cents'] = ($unit + $extras) * (int) $i['quantity'];
            $after += $tpl['items'][$k]['line_total_cents'];
        }
        $tpl['discount_cents'] = $before > 0 ? min($after, (int) round((int) $tpl['discount_cents'] * $after / $before)) : 0;

        return $tpl;
    }

    /**
     * @param array<string, mixed> $booking
     * @return array{lines:array<int, int>, discount:int, total:int} prix unitaires qui changent (HTVA), remise, total TVAC
     */
    private function repriced(array $booking, string $mode): array
    {
        $changed = [];
        $totals = [];
        $before = $after = 0;
        foreach ($this->db->select('SELECT * FROM booking_items WHERE booking_id = :b ORDER BY id', ['b' => (int) $booking['id']]) as $it) {
            $unit = (int) $it['unit_price_cents'];
            if ($it['service_id'] !== null && $it['mode'] !== $mode) {
                $unit = $this->unitAt((int) $it['service_id'], $it['variant_id'] !== null ? (int) $it['variant_id'] : null, (string) $it['mode'], $mode, $unit);
                if ($unit !== (int) $it['unit_price_cents']) {
                    $changed[(int) $it['id']] = $unit;
                }
            }
            $extras = (int) $this->db->scalar('SELECT COALESCE(SUM(unit_price_cents), 0) FROM booking_item_extras WHERE booking_item_id = :i', ['i' => (int) $it['id']]);
            $line = ($unit + $extras) * (int) $it['quantity'];
            $totals[] = $line;
            $before += (int) $it['line_total_cents'];
            $after += $line;
        }
        // La part du code promo à montant fixe reste entière ; le reste de la
        // remise suit le nouveau sous-total.
        $discount = (int) $booking['discount_cents'];
        $fixed = 0;
        if (!empty($booking['coupon_id']) && $this->db->scalar('SELECT discount_type FROM coupons WHERE id = :c', ['c' => (int) $booking['coupon_id']]) !== 'percent') {
            $fixed = min($discount, (int) ($booking['coupon_discount_cents'] ?? 0));
        }
        $discount = min($after, $fixed + ($before > 0 ? (int) round(($discount - $fixed) * $after / $before) : 0));

        return [
            'lines' => $changed,
            'discount' => $discount,
            'total' => Money::orderTotals($totals, $discount, (int) $booking['travel_surcharge_cents'], (int) $booking['vat_rate_bp'])['total'],
        ];
    }

    // --- Interne ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function line(int $bookingId, int $itemId): array
    {
        $item = $this->db->selectOne(
            'SELECT * FROM booking_items WHERE id = :id AND booking_id = :b',
            ['id' => $itemId, 'b' => $bookingId],
        );
        if ($item === null) {
            throw new NotFoundException('Ligne introuvable.');
        }

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    private function job(int $bookingId, int $jobId): array
    {
        $job = $this->db->selectOne(
            'SELECT * FROM jobs WHERE id = :id AND booking_id = :b',
            ['id' => $jobId, 'b' => $bookingId],
        );
        if ($job === null) {
            throw new NotFoundException('Rendez-vous introuvable.');
        }

        return $job;
    }

    /**
     * Tarif d'un extra pour une ligne : surcharge du service si l'extra y est
     * rattaché, tarif par défaut de l'extra sinon (ligne sur mesure).
     *
     * @param array<string, mixed> $item
     * @return array{0:int, 1:int, 2:string}
     */
    private function extraPricing(array $item, int $extraId): array
    {
        if ($item['service_id'] !== null) {
            foreach ($this->catalog->serviceExtras((int) $item['service_id']) as $se) {
                if ((int) $se['extra_id'] === $extraId) {
                    return [(int) $se['eff_price_cents'], (int) $se['eff_duration_min'], (string) $se['label']];
                }
            }
        }

        $extra = $this->db->selectOne(
            'SELECT label, default_price_cents, default_duration_min FROM extras WHERE id = :id AND is_active = 1',
            ['id' => $extraId],
        );
        if ($extra === null) {
            throw new NotFoundException('Extra inconnu.');
        }

        return [(int) $extra['default_price_cents'], (int) $extra['default_duration_min'], (string) $extra['label']];
    }

    /**
     * Véhicule ajouté à un rendez-vous à domicile qui a déjà sa date : il faut
     * la réponse « Oui ».
     *
     * @param array<string, mixed> $job
     */
    private function assertUtilities(int $bookingId, array $job): void
    {
        if (Utilities::enabled($this->db) && in_array($job['status'], ['scheduled', 'en_route'], true)
            && $this->db->scalar('SELECT utilities_at FROM bookings WHERE id = :b', ['b' => $bookingId]) === null
            && !$this->utilities->bookingNeeds($bookingId)) {
            throw new HttpException(422, Utilities::refusal());
        }
    }

    private function insertLine(
        int $bookingId,
        int $jobId,
        string $mode,
        ?int $serviceId,
        ?int $variantId,
        string $label,
        int $unitPriceCents,
        int $unitDurationMin,
        int $quantity,
        bool $utilities = false,
    ): int {
        return $this->db->insert('booking_items', [
            'booking_id' => $bookingId,
            'job_id' => $jobId,
            'service_id' => $serviceId,
            'variant_id' => $variantId,
            'mode' => $mode,
            'quantity' => $quantity,
            'unit_price_cents' => $unitPriceCents,
            'unit_duration_min' => $unitDurationMin,
            'line_total_cents' => $unitPriceCents * $quantity,
            'label_snapshot' => $label,
            'config_snapshot' => json_encode(
                ['mode' => $mode, 'source' => $serviceId === null ? 'sur_mesure' : 'catalogue'] + ($utilities ? ['utilities' => 1] : []),
                JSON_UNESCAPED_UNICODE,
            ),
        ]);
    }

    /** Durée d'une ligne : la sienne et celle de ses extras, fois sa quantité. */
    public function lineMinutes(int $itemId): int
    {
        $item = $this->db->selectOne('SELECT * FROM booking_items WHERE id = :id', ['id' => $itemId]);
        $own = $item !== null ? $this->ownUnitDuration($item) : 0;
        $extras = (int) $this->db->scalar(
            'SELECT COALESCE(SUM(unit_duration_min), 0) FROM booking_item_extras WHERE booking_item_id = :i',
            ['i' => $itemId],
        );

        return ($own + $extras) * max(1, (int) ($item['quantity'] ?? 1));
    }

    /**
     * Durée propre d'une unité de la ligne (sans ses extras). Les lignes du
     * formulaire public sont enregistrées à 0 (la durée est portée par le
     * rendez-vous) : on prend alors celle du catalogue, sans quoi changer la
     * quantité ou la taille d'un canapé ne bougerait pas le planning.
     *
     * @param array<string, mixed> $item
     */
    private function ownUnitDuration(array $item): int
    {
        $own = (int) $item['unit_duration_min'];
        if ($own > 0 || $item['service_id'] === null) {
            return $own;
        }
        try {
            return $this->catalogUnit((int) $item['service_id'], $item['variant_id'] !== null ? (int) $item['variant_id'] : null, (string) $item['mode'])[1];
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Réaligne le total d'une ligne : (prix unitaire + extras) × quantité.
     * Même formule que BookingService à la création — les extras font partie
     * du prix de la ligne, les oublier les rendrait gratuits.
     */
    private function refreshLineTotal(int $itemId): void
    {
        $item = $this->db->selectOne('SELECT unit_price_cents, quantity FROM booking_items WHERE id = :id', ['id' => $itemId]);
        if ($item === null) {
            return;
        }
        $extras = (int) $this->db->scalar(
            'SELECT COALESCE(SUM(unit_price_cents), 0) FROM booking_item_extras WHERE booking_item_id = :i',
            ['i' => $itemId],
        );

        $this->db->run(
            'UPDATE booking_items SET line_total_cents = :t WHERE id = :id',
            ['t' => ((int) $item['unit_price_cents'] + $extras) * (int) $item['quantity'], 'id' => $itemId],
        );
    }

    /**
     * Applique un écart de durée au rendez-vous et à la commande, et décale la
     * fin planifiée. Sans cela, le moteur de disponibilité continuerait de
     * croire le technicien libre sur le temps ajouté.
     */
    private function shiftDuration(int $bookingId, int $jobId, int $deltaMin): void
    {
        if ($deltaMin === 0) {
            return;
        }

        $job = $this->db->selectOne(
            'SELECT mode, scheduled_start, active_duration_min, occupancy_duration_min FROM jobs WHERE id = :id',
            ['id' => $jobId],
        );
        if ($job === null) {
            return;
        }

        $active = max(0, (int) $job['active_duration_min'] + $deltaMin);
        // À l'atelier, l'immobilisation du poste ne descend jamais sous la
        // durée de travail effective (même règle que BookingService).
        $occupancy = $job['mode'] === 'workshop'
            ? max((int) $job['occupancy_duration_min'] + $deltaMin, $active)
            : $active;

        $end = null;
        if ($job['scheduled_start'] !== null) {
            $end = (new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC')))
                ->modify('+' . ($job['mode'] === 'workshop' ? $occupancy : $active) . ' minutes')
                ->format('Y-m-d H:i:s');
        }

        $this->db->run(
            'UPDATE jobs SET active_duration_min = :a, occupancy_duration_min = :o, scheduled_end = :e WHERE id = :id',
            ['a' => $active, 'o' => max(0, $occupancy), 'e' => $end, 'id' => $jobId],
        );
        $this->db->run(
            'UPDATE bookings SET total_duration_min = GREATEST(0, total_duration_min + :d) WHERE id = :id',
            ['d' => $deltaMin, 'id' => $bookingId],
        );
    }

    /**
     * Réaligne les totaux de la commande sur ses lignes.
     */
    private function recomputeTotals(int $bookingId): void
    {
        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) {
            return;
        }

        $lines = array_map('intval', array_column(
            $this->db->select('SELECT line_total_cents FROM booking_items WHERE booking_id = :b', ['b' => $bookingId]),
            'line_total_cents',
        ));
        $subtotal = array_sum($lines);

        // Une remise supérieure au sous-total après retrait d'une ligne serait
        // absurde : on la ramène au plafond.
        $discount = min((int) $booking['discount_cents'], $subtotal);
        // Total = somme des prix TVAC affichés (voir Money::totalsFromTvacLines).
        $totals = Money::orderTotals($lines, $discount, (int) $booking['travel_surcharge_cents'], (int) $booking['vat_rate_bp']);

        $this->db->run(
            'UPDATE bookings SET subtotal_cents = :s, discount_cents = :d, vat_cents = :v, total_cents = :t WHERE id = :id',
            ['s' => $subtotal, 'd' => $discount, 'v' => $totals['vat'], 't' => $totals['total'], 'id' => $bookingId],
        );
        // Brouillon de facture pas encore retouché : il suit la commande.
        (new InvoiceService($this->db))->syncDraft($bookingId);
    }
}

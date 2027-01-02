<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\Utilities;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * « Modifier la prestation » dans l'app technicien.
 *
 * Le technicien corrige la commande chez le client : taille du canapé,
 * nombre, options, prestation ajoutée ou retirée, ligne à prix libre. Tout
 * passe par BookingEditService, le même moteur que la fiche prestation de
 * l'admin : lignes, total, durée du rendez-vous, brouillon de facture et
 * chiffres suivent d'un seul coup.
 *
 * La première modification garde une photo de ce qui était prévu
 * (jobs.field_edit_before) : l'écran de fin montre l'ancien total barré et ce
 * qui a changé, le bureau le voit dans « À traiter ».
 */
final class FieldEditService
{
    public function __construct(
        private readonly Database $db,
        private readonly BookingEditService $edits,
        private readonly CatalogRepository $catalog,
    ) {
    }

    /** La migration 018 est-elle importée ? Sans elle, pas de photo « avant ». */
    public function tracked(): bool
    {
        return SchemaStatus::hasColumn($this->db, 'jobs', 'field_edit_before');
    }

    /**
     * Tout ce que l'écran « Modifier la prestation » affiche. Prix en
     * centimes HTVA : la vue et son script appliquent la TVA de la commande.
     *
     * @param array<string, mixed> $job ligne de TechController::loadJob
     * @return array<string, mixed>
     */
    public function screen(array $job): array
    {
        $jobId = (int) $job['id'];
        $mode = (string) $job['mode'];
        $booking = $this->db->selectOne(
            'SELECT vat_rate_bp, discount_cents, travel_surcharge_cents, total_cents FROM bookings WHERE id = :id',
            ['id' => (int) $job['booking_id']],
        ) ?? [];

        $items = [];
        foreach ($this->lines($jobId) as $it) {
            $serviceId = $it['service_id'] !== null ? (int) $it['service_id'] : null;
            $variants = [];
            if ($serviceId !== null) {
                foreach ($this->catalog->serviceVariants($serviceId) as $v) {
                    try {
                        $variants[] = ['id' => (int) $v['id'], 'label' => (string) $v['label'], 'price' => $this->edits->catalogUnit($serviceId, (int) $v['id'], $mode)[0]];
                    } catch (\Throwable) {
                        // Prestation plus proposée dans ce mode : la taille reste figée.
                    }
                }
                // La taille enregistrée peut avoir été désactivée depuis : elle
                // reste affichée, à son prix d'origine.
                if ($it['variant_id'] !== null && !in_array((int) $it['variant_id'], array_column($variants, 'id'), true)) {
                    array_unshift($variants, ['id' => (int) $it['variant_id'], 'label' => $this->variantLabel($it), 'price' => (int) $it['unit_price_cents']]);
                }
            }

            // Options : celles déjà posées (même retirées du catalogue depuis),
            // puis celles que le catalogue propose pour cette prestation.
            $extras = [];
            foreach ($this->edits->extrasOf((int) $it['id']) as $x) {
                $extras[(int) $x['extra_id']] = ['id' => (int) $x['extra_id'], 'label' => (string) $x['label_snapshot'], 'price' => (int) $x['unit_price_cents'], 'on' => true];
            }
            foreach ($this->edits->attachableExtras($it) as $x) {
                $extras[(int) $x['extra_id']] ??= ['id' => (int) $x['extra_id'], 'label' => (string) $x['label'], 'price' => (int) $x['eff_price_cents'], 'on' => false];
            }

            $items[] = [
                'id' => (int) $it['id'],
                'name' => $serviceId !== null ? $this->serviceName($serviceId, (string) $it['label_snapshot']) : (string) $it['label_snapshot'],
                'label' => (string) $it['label_snapshot'],
                'custom' => $serviceId === null,
                'variant_id' => $it['variant_id'] !== null ? (int) $it['variant_id'] : null,
                'variants' => count($variants) > 1 || ($variants !== [] && $it['variant_id'] === null) ? $variants : [],
                'unit_price' => (int) $it['unit_price_cents'],
                'qty' => (int) $it['quantity'],
                'extras' => array_values($extras),
                'line_total' => (int) $it['line_total_cents'],
            ];
        }

        $vat = (int) ($booking['vat_rate_bp'] ?? 2100);
        $shown = array_sum(array_map(static fn (array $i): int => Money::addVat($i['line_total'], $vat), $items))
            + Money::addVat((int) ($booking['travel_surcharge_cents'] ?? 0), $vat);

        // Remise TVAC telle que comptée dans le total : rien ne bouge d'un
        // centime tant que le technicien n'a rien changé.
        $discount = Money::discountTvac((int) ($booking['discount_cents'] ?? 0), $vat);
        $counted = $shown - (int) ($booking['total_cents'] ?? 0);
        if ($discount > 0 && abs($counted - $discount) <= 3) {
            $discount = $counted;
        }

        return [
            'items' => $items,
            'discount_tvac' => $discount,
            'catalog' => $this->catalogFor($mode),
            'vat_bp' => (int) ($booking['vat_rate_bp'] ?? 2100),
            'discount' => (int) ($booking['discount_cents'] ?? 0),
            'travel' => (int) ($booking['travel_surcharge_cents'] ?? 0),
            'total' => (int) ($booking['total_cents'] ?? 0),
            'before' => $this->before($job),
            'locked' => $this->lockReason((int) $job['booking_id']),
        ];
    }

    /**
     * Prestations que le technicien peut ajouter : celles du catalogue
     * proposées dans le mode du rendez-vous, à prix fixe (les prestations
     * « sur devis » passent par « Autre (prix libre) »).
     *
     * @return list<array<string, mixed>>
     */
    public function catalogFor(string $mode): array
    {
        $out = [];
        foreach ($this->catalog->allServices(true) as $s) {
            if ($s['booking_mode'] === 'request') {
                continue;
            }
            $sid = (int) $s['id'];
            try {
                [$base] = $this->edits->catalogUnit($sid, null, $mode);
            } catch (\Throwable) {
                continue; // Pas proposée dans ce mode.
            }
            $variants = [];
            foreach ($this->catalog->serviceVariants($sid) as $v) {
                $variants[] = ['id' => (int) $v['id'], 'label' => (string) $v['label'], 'price' => $this->edits->catalogUnit($sid, (int) $v['id'], $mode)[0], 'default' => (int) $v['is_default'] === 1];
            }
            $extras = array_map(
                static fn (array $x): array => ['id' => (int) $x['extra_id'], 'label' => (string) $x['label'], 'price' => (int) $x['eff_price_cents'], 'on' => false],
                $this->catalog->serviceExtras($sid),
            );
            $out[] = [
                'id' => $sid,
                'name' => (string) $s['name'],
                'category' => (string) ($s['category_name'] ?? ''),
                'price' => $variants !== [] ? min(array_column($variants, 'price')) : $base,
                'variants' => $variants,
                'extras' => $extras,
            ];
        }

        return $out;
    }

    /**
     * Applique en une fois ce que le technicien a choisi.
     *
     * Ordre : ajouts d'abord (une commande garde toujours une ligne), puis
     * taille, nombre et options des lignes existantes, puis retraits.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $input items[ID][variant|qty|extras[]|remove], add[n][...], custom[n][...]
     * @return array{changed:bool, before:int, after:int, summary:list<string>}
     */
    public function apply(array $job, array $input, int $userId, string $userName): array
    {
        $jobId = (int) $job['id'];
        $bookingId = (int) $job['booking_id'];
        $this->edits->assertEditable($bookingId);

        $snapshot = $this->snapshot($jobId, $bookingId);
        $vatBp = (int) $snapshot['vat_bp'];

        return $this->db->transaction(function () use ($job, $jobId, $bookingId, $input, $userId, $userName, $snapshot, $vatBp): array {
            $current = [];
            foreach ($this->lines($jobId) as $it) {
                $current[(int) $it['id']] = $it;
            }

            // 1. Prestations ajoutées depuis le catalogue.
            foreach ($this->rows($input['add'] ?? []) as $add) {
                $serviceId = (int) ($add['service_id'] ?? 0);
                if ($serviceId <= 0) {
                    continue;
                }
                $variantId = (int) ($add['variant'] ?? 0);
                // Véhicule ajouté sur place : le technicien a vu le robinet et la prise.
                $utilities = new Utilities($this->db);
                if (($job['mode'] ?? '') === 'onsite' && $utilities->serviceNeeds($serviceId)
                    && $this->db->scalar('SELECT utilities_at FROM bookings WHERE id = :b', ['b' => $bookingId]) === null) {
                    $utilities->confirm($bookingId, 'tech');
                }
                $newId = $this->edits->addCatalogLine($bookingId, $jobId, $serviceId, $variantId > 0 ? $variantId : null, $this->qty($add['qty'] ?? 1));
                foreach ($this->ids($add['extras'] ?? []) as $extraId) {
                    $this->edits->addExtra($bookingId, $newId, $extraId);
                }
            }

            // 2. Lignes à prix libre (« Autre »), prix saisi TVAC.
            foreach ($this->rows($input['custom'] ?? []) as $c) {
                $label = trim((string) ($c['label'] ?? ''));
                $price = $this->cents((string) ($c['price'] ?? ''));
                if ($label === '' && $price === null) {
                    continue;
                }
                if ($label === '') {
                    throw new HttpException(422, 'Donnez un nom à la prestation « Autre ».');
                }
                if ($price === null) {
                    throw new HttpException(422, sprintf('Indiquez le prix de « %s ».', $label));
                }
                $this->edits->addCustomLine($bookingId, $jobId, mb_substr($label, 0, 160), $this->tvacToHt($price, $vatBp), $this->qty($c['qty'] ?? 1), max(0, (int) ($c['minutes'] ?? 0)));
            }

            // 3. Lignes existantes : taille, nombre, options.
            $items = is_array($input['items'] ?? null) ? $input['items'] : [];
            $removed = [];
            foreach ($current as $itemId => $it) {
                $want = is_array($items[$itemId] ?? null) ? $items[$itemId] : null;
                if ($want === null) {
                    continue;
                }
                if (!empty($want['remove'])) {
                    $removed[] = $itemId;
                    continue;
                }
                $variant = (int) ($want['variant'] ?? 0);
                if ($variant > 0 && $it['service_id'] !== null && $variant !== (int) ($it['variant_id'] ?? 0)) {
                    $this->edits->changeVariant($bookingId, $itemId, $variant);
                }
                if (isset($want['qty'])) {
                    $qty = $this->qty($want['qty']);
                    if ($qty !== (int) $it['quantity']) {
                        $fresh = $this->db->selectOne('SELECT unit_price_cents FROM booking_items WHERE id = :id', ['id' => $itemId]);
                        $this->edits->updateLine($bookingId, $itemId, (int) ($fresh['unit_price_cents'] ?? $it['unit_price_cents']), $qty);
                    }
                }
                if (array_key_exists('extras_sent', $want)) {
                    $wanted = $this->ids($want['extras'] ?? []);
                    $have = [];
                    foreach ($this->edits->extrasOf($itemId) as $x) {
                        $have[(int) $x['extra_id']] = (int) $x['id'];
                    }
                    foreach ($have as $extraId => $rowId) {
                        if (!in_array($extraId, $wanted, true)) {
                            $this->edits->removeExtra($bookingId, $itemId, $rowId);
                        }
                    }
                    foreach ($wanted as $extraId) {
                        if (!isset($have[$extraId])) {
                            $this->edits->addExtra($bookingId, $itemId, $extraId);
                        }
                    }
                }
            }

            // 4. Retraits, en dernier.
            foreach ($removed as $itemId) {
                $this->edits->removeLine($bookingId, $itemId);
            }

            $after = $this->snapshot($jobId, $bookingId);
            $summary = $this->describe($snapshot, $after);
            if ($summary === []) {
                return ['changed' => false, 'before' => $snapshot['total'], 'after' => $after['total'], 'summary' => []];
            }

            $this->trace($job, $snapshot, $after, $summary, $userId, $userName);

            return ['changed' => true, 'before' => $snapshot['total'], 'after' => $after['total'], 'summary' => $summary];
        });
    }

    /**
     * Ce qui a changé depuis la première modification sur place, pour l'écran
     * de fin : ancien total, étiquette par ligne, lignes retirées. Null si la
     * prestation n'a pas été modifiée sur place.
     *
     * @param array<string, mixed> $job
     * @return array{total:int, tags:array<int, list<string>>, removed:list<array<string, mixed>>, at:?string}|null
     */
    public function changes(array $job): ?array
    {
        $before = $this->before($job);
        if ($before === null) {
            return null;
        }
        $was = [];
        foreach ($before['items'] as $b) {
            $was[(int) $b['id']] = $b;
        }

        $tags = [];
        $still = [];
        foreach ($this->lines((int) $job['id']) as $it) {
            $id = (int) $it['id'];
            $still[$id] = true;
            if (!isset($was[$id])) {
                $tags[$id] = ['ajouté'];
                continue;
            }
            $b = $was[$id];
            $t = [];
            if ((int) ($it['variant_id'] ?? 0) !== (int) ($b['variant_id'] ?? 0)) {
                $t[] = 'taille';
            }
            if ((int) $it['quantity'] !== (int) $b['qty']) {
                $t[] = 'nombre';
            }
            $extras = array_map('intval', array_column($this->edits->extrasOf($id), 'extra_id'));
            sort($extras);
            $old = array_map('intval', $b['extras'] ?? []);
            sort($old);
            if ($extras !== $old) {
                $t[] = 'options';
            }
            if ($t !== []) {
                $tags[$id] = $t;
            }
        }
        $removed = array_values(array_filter($before['items'], static fn (array $b): bool => !isset($still[(int) $b['id']])));

        return ['total' => (int) $before['total'], 'tags' => $tags, 'removed' => $removed, 'at' => $job['field_edited_at'] ?? null];
    }

    /** Pourquoi la commande n'est plus modifiable, ou null. */
    public function lockReason(int $bookingId): ?string
    {
        try {
            $this->edits->assertEditable($bookingId);
        } catch (HttpException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Photo « avant » enregistrée à la première modification, ou null.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>|null
     */
    private function before(array $job): ?array
    {
        $raw = $job['field_edit_before'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) && isset($data['items'], $data['total']) ? $data : null;
    }

    /**
     * Lignes, options et total de la commande, à un instant donné.
     *
     * @return array{total:int, vat_bp:int, items:list<array<string, mixed>>}
     */
    private function snapshot(int $jobId, int $bookingId): array
    {
        $booking = $this->db->selectOne('SELECT total_cents, vat_rate_bp FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? [];
        $items = [];
        foreach ($this->lines($jobId) as $it) {
            $extras = $this->edits->extrasOf((int) $it['id']);
            $items[] = [
                'id' => (int) $it['id'],
                'label' => (string) $it['label_snapshot'],
                'variant_id' => $it['variant_id'] !== null ? (int) $it['variant_id'] : null,
                'qty' => (int) $it['quantity'],
                'line_total' => (int) $it['line_total_cents'],
                'extras' => array_map(static fn (array $x): int => (int) $x['extra_id'], $extras),
                'extra_labels' => array_map(static fn (array $x): string => (string) $x['label_snapshot'], $extras),
            ];
        }

        return ['total' => (int) ($booking['total_cents'] ?? 0), 'vat_bp' => (int) ($booking['vat_rate_bp'] ?? 2100), 'items' => $items];
    }

    /**
     * Phrases courtes « avant → après », pour l'historique et le bureau.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return list<string>
     */
    private function describe(array $a, array $b): array
    {
        $old = [];
        foreach ($a['items'] as $it) {
            $old[$it['id']] = $it;
        }
        $out = [];
        $seen = [];
        foreach ($b['items'] as $it) {
            $seen[$it['id']] = true;
            $name = ($it['qty'] > 1 ? $it['qty'] . ' × ' : '') . $it['label'];
            if (!isset($old[$it['id']])) {
                $out[] = 'ajouté : ' . $name . ($it['extra_labels'] !== [] ? ' (+ ' . implode(', ', $it['extra_labels']) . ')' : '');
                continue;
            }
            $o = $old[$it['id']];
            if ($o['label'] !== $it['label']) {
                $out[] = $o['label'] . ' → ' . $it['label'];
            }
            if ($o['qty'] !== $it['qty']) {
                $out[] = $it['label'] . ' : ' . $o['qty'] . ' → ' . $it['qty'];
            }
            foreach (array_diff($it['extra_labels'], $o['extra_labels']) as $x) {
                $out[] = 'option ajoutée : ' . $x;
            }
            foreach (array_diff($o['extra_labels'], $it['extra_labels']) as $x) {
                $out[] = 'option retirée : ' . $x;
            }
        }
        foreach ($a['items'] as $it) {
            if (!isset($seen[$it['id']])) {
                $out[] = 'retiré : ' . ($it['qty'] > 1 ? $it['qty'] . ' × ' : '') . $it['label'];
            }
        }

        return $out;
    }

    /**
     * Garde la trace : photo « avant » (la première fois), historique de la
     * prestation et note sur la fiche client.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param list<string> $summary
     */
    private function trace(array $job, array $before, array $after, array $summary, int $userId, string $userName): void
    {
        $eur = static fn (int $c): string => str_replace(',00', '', number_format($c / 100, 2, ',', ' ')) . ' €';
        $jobId = (int) $job['id'];
        $bookingId = (int) $job['booking_id'];

        if ($this->tracked()) {
            $this->db->run(
                'UPDATE jobs SET field_edit_before = COALESCE(field_edit_before, :b), field_edited_at = :at, field_edited_by = :u WHERE id = :id',
                [
                    'b' => json_encode($before, JSON_UNESCAPED_UNICODE),
                    'at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
                    'u' => $userId > 0 ? $userId : null,
                    'id' => $jobId,
                ],
            );
        }

        $who = trim($userName) !== '' ? trim($userName) : 'le technicien';
        $totals = $before['total'] !== $after['total'] ? sprintf(' Total %s → %s.', $eur((int) $before['total']), $eur((int) $after['total'])) : '';
        $text = sprintf('Modifiée sur place par %s : %s.%s', $who, implode(' ; ', $summary), $totals);

        $this->db->insert('booking_status_history', [
            'booking_id' => $bookingId, 'job_id' => $jobId,
            'old_status' => $job['status'], 'new_status' => $job['status'],
            'changed_by' => $userId > 0 ? $userId : null,
            'note' => mb_substr($text, 0, 255),
        ]);
        $this->db->insert('customer_notes', [
            'customer_id' => (int) $job['customer_id'],
            'author_id' => $userId > 0 ? $userId : null,
            'body' => $job['reference'] . ' — ' . $text,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function lines(int $jobId): array
    {
        return $this->db->select('SELECT * FROM booking_items WHERE job_id = :j ORDER BY id', ['j' => $jobId]);
    }

    /** @param array<string, mixed> $it */
    private function variantLabel(array $it): string
    {
        $label = (string) $it['label_snapshot'];
        $pos = mb_strpos($label, ' — ');

        return $pos !== false ? mb_substr($label, $pos + 3) : $label;
    }

    private function serviceName(int $serviceId, string $fallback): string
    {
        $name = $this->db->scalar('SELECT name FROM services WHERE id = :id', ['id' => $serviceId]);

        return is_string($name) && $name !== '' ? $name : $fallback;
    }

    /**
     * @param mixed $rows
     * @return list<array<string, mixed>>
     */
    private function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * @param mixed $ids
     * @return list<int>
     */
    private function ids(mixed $ids): array
    {
        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
    }

    private function qty(mixed $q): int
    {
        return max(1, min(50, (int) $q));
    }

    /** « 45 », « 45,50 », « 45.5 € » → centimes, ou null. */
    private function cents(string $raw): ?int
    {
        $raw = str_replace([' ', "\u{a0}", '€', ','], ['', '', '', '.'], trim($raw));
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
        $c = (int) round((float) $raw * 100);

        return $c >= 0 && $c <= 10_000_000 ? $c : null;
    }

    /** Prix TVAC saisi → HTVA, pour que la commande retombe sur le même TVAC. */
    private function tvacToHt(int $tvac, int $vatBp): int
    {
        $ht = (int) round($tvac * 10000 / (10000 + $vatBp));
        // Arrondi : on ajuste d'un centime si le TVAC recalculé dévie.
        foreach ([0, 1, -1] as $d) {
            if ($ht + $d + Money::vat($ht + $d, $vatBp) === $tvac) {
                return $ht + $d;
            }
        }

        return $ht;
    }
}

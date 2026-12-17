<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Support\Clock;

/**
 * Panier persistant côté serveur (table `carts`), à token anonyme.
 *
 * Les prix/durées sont FIGÉS à l'ajout (snapshot), mais le devis affiché est
 * TOUJOURS recalculé par CartPricingService à partir du catalogue (source de
 * vérité). Un écart éventuel est ainsi détectable à la soumission finale.
 */
final class CartService
{
    /** Repli si le réglage `cart.expiry_days` est absent de la base. */
    private const EXPIRY_DAYS_DEFAULT = 7;

    public function __construct(
        private readonly Database $db,
        private readonly CatalogRepository $catalog,
        private readonly LineResolver $resolver,
        private readonly PriceCalculator $calculator,
        private readonly CartPricingService $pricing,
    ) {
    }

    /**
     * Crée un panier vide et renvoie son token.
     */
    /**
     * Durée de vie d'un panier, réglable depuis /admin/reglages. Le réglage
     * `cart.expiry_days` existait en base sans qu'aucun code ne le lise.
     */
    private function expiryDays(): int
    {
        $v = $this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'cart.expiry_days'");

        return max(1, min(90, (int) ($v ?? self::EXPIRY_DAYS_DEFAULT)));
    }

    public function create(): string
    {
        $token = bin2hex(random_bytes(20)); // 40 caractères
        $expires = Clock::nowUtc()->modify('+' . $this->expiryDays() . ' days')->format('Y-m-d H:i:s');

        $this->db->insert('carts', [
            'token' => $token,
            'status' => 'active',
            'expires_at' => $expires,
        ]);

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrFail(string $token): array
    {
        $cart = $this->db->selectOne(
            "SELECT * FROM carts WHERE token = :t AND status = 'active'
               AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
            ['t' => $token],
        );
        if ($cart === null) {
            throw new NotFoundException('Panier introuvable ou expiré.');
        }

        return $cart;
    }

    /**
     * Ajoute une prestation au panier (prix/durée figés au moment de l'ajout).
     *
     * @param list<int> $extraIds
     */
    public function addItem(string $token, int $serviceId, string $mode, ?int $variantId, array $extraIds, int $quantity): int
    {
        $cart = $this->getOrFail($token);
        $service = $this->catalog->findService($serviceId);
        if ($service === null) {
            throw new NotFoundException('Prestation inconnue.');
        }
        $this->assertSameMode((int) $cart['id'], $mode);

        // Résolution + calcul → snapshot de prix/durée et libellé.
        $input = $this->resolver->resolve($serviceId, $mode, $variantId, $extraIds, $quantity);
        $line = $this->calculator->calculateLine($input);

        $variantLabel = null;
        if ($variantId !== null) {
            $variant = $this->catalog->findVariant($variantId);
            $variantLabel = $variant['label'] ?? null;
        }

        return $this->db->transaction(function (Database $db) use ($cart, $serviceId, $mode, $variantId, $extraIds, $quantity, $line, $service, $variantLabel): int {
            $nextOrder = (int) $db->scalar('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM cart_items WHERE cart_id = :c', ['c' => (int) $cart['id']]);

            $itemId = $db->insert('cart_items', [
                'cart_id' => (int) $cart['id'],
                'service_id' => $serviceId,
                'variant_id' => $variantId,
                'mode' => $mode,
                'quantity' => $quantity,
                'unit_price_cents' => $line->unitPriceCents,
                'unit_duration_min' => $line->unitDurationMin,
                'label_snapshot' => $service['name'] . ($variantLabel !== null ? ' — ' . $variantLabel : ''),
                'config_snapshot' => json_encode([
                    'mode' => $mode,
                    'variant' => $variantLabel,
                ], JSON_UNESCAPED_UNICODE),
                'sort_order' => $nextOrder,
            ]);

            // Extras figés.
            $available = [];
            foreach ($this->catalog->serviceExtras($serviceId) as $se) {
                $available[(int) $se['extra_id']] = $se;
            }
            foreach ($extraIds as $extraId) {
                if (isset($available[$extraId])) {
                    $se = $available[$extraId];
                    $db->insert('cart_item_extras', [
                        'cart_item_id' => $itemId,
                        'extra_id' => $extraId,
                        'unit_price_cents' => (int) $se['eff_price_cents'],
                        'unit_duration_min' => (int) $se['eff_duration_min'],
                        'label_snapshot' => $se['label'],
                    ]);
                }
            }

            $this->touch($db, (int) $cart['id']);

            return $itemId;
        });
    }

    /**
     * Un panier ne mélange jamais domicile et atelier.
     *
     * Une commande donne lieu à UN rendez-vous, donc à un seul créneau : mêler
     * les deux modes produirait deux interventions à planifier séparément, ce
     * qui ne correspond à aucune réalité d'exploitation. Le tunnel public fait
     * déjà choisir le mode à la première étape et n'expose ensuite que les
     * prestations compatibles ; cette vérification ferme la porte côté serveur
     * (appel direct à POST /api/cart/{token}/items).
     */
    private function assertSameMode(int $cartId, string $mode): void
    {
        $existing = $this->db->scalar(
            'SELECT mode FROM cart_items WHERE cart_id = :c LIMIT 1',
            ['c' => $cartId],
        );

        if ($existing !== null && (string) $existing !== $mode) {
            throw new HttpException(
                422,
                'Une même commande ne peut pas mélanger une prestation à domicile et une prestation en atelier. '
                . 'Terminez cette commande, puis passez-en une seconde pour l\'autre formule.',
            );
        }
    }

    public function updateItemQuantity(string $token, int $itemId, int $quantity): void
    {
        $cart = $this->getOrFail($token);
        $this->db->run(
            'UPDATE cart_items SET quantity = :q WHERE id = :id AND cart_id = :c',
            ['q' => max(1, $quantity), 'id' => $itemId, 'c' => (int) $cart['id']],
        );
        $this->touch($this->db, (int) $cart['id']);
    }

    public function removeItem(string $token, int $itemId): void
    {
        $cart = $this->getOrFail($token);
        $this->db->run('DELETE FROM cart_items WHERE id = :id AND cart_id = :c', ['id' => $itemId, 'c' => (int) $cart['id']]);
        $this->touch($this->db, (int) $cart['id']);
    }

    /**
     * Applique un coupon (validé au calcul). Stocke le code sur le panier.
     */
    public function setCoupon(string $token, ?string $code): void
    {
        $cart = $this->getOrFail($token);
        $couponId = null;
        if ($code !== null && $code !== '') {
            $coupon = $this->db->selectOne('SELECT id FROM coupons WHERE code = :c AND is_active = 1', ['c' => $code]);
            $couponId = $coupon !== null ? (int) $coupon['id'] : null;
        }
        $this->db->run('UPDATE carts SET coupon_id = :cp WHERE id = :id', ['cp' => $couponId, 'id' => (int) $cart['id']]);
    }

    /**
     * Lignes du panier au format attendu par le moteur de prix / disponibilité.
     *
     * @return list<array<string, mixed>>
     */
    public function lines(string $token): array
    {
        $cart = $this->getOrFail($token);
        $items = $this->db->select('SELECT * FROM cart_items WHERE cart_id = :c ORDER BY sort_order', ['c' => (int) $cart['id']]);
        $lines = [];
        foreach ($items as $item) {
            $extraIds = array_map(
                static fn (array $r): int => (int) $r['extra_id'],
                $this->db->select('SELECT extra_id FROM cart_item_extras WHERE cart_item_id = :i', ['i' => (int) $item['id']]),
            );
            $lines[] = [
                'cart_item_id' => (int) $item['id'],
                'service_id' => (int) $item['service_id'],
                'mode' => $item['mode'],
                'variant_id' => $item['variant_id'] !== null ? (int) $item['variant_id'] : null,
                'extra_ids' => $extraIds,
                'quantity' => (int) $item['quantity'],
                'address_key' => $item['mode'], // regroupement cumul par mode
            ];
        }

        return $lines;
    }

    /**
     * Instantané complet du panier : lignes affichables + devis recalculé.
     *
     * @return array<string, mixed>
     */
    public function snapshot(string $token): array
    {
        $cart = $this->getOrFail($token);
        $lines = $this->lines($token);

        $couponCode = null;
        if ($cart['coupon_id'] !== null) {
            $couponCode = $this->db->scalar('SELECT code FROM coupons WHERE id = :id', ['id' => (int) $cart['coupon_id']]);
        }

        $items = $this->db->select(
            'SELECT ci.*, s.booking_mode FROM cart_items ci
             LEFT JOIN services s ON s.id = ci.service_id
             WHERE ci.cart_id = :c ORDER BY ci.sort_order',
            ['c' => (int) $cart['id']],
        );
        $displayItems = [];
        $requiresQuote = false;
        foreach ($items as $item) {
            $extras = $this->db->select('SELECT label_snapshot, unit_price_cents FROM cart_item_extras WHERE cart_item_id = :i', ['i' => (int) $item['id']]);
            $displayItems[] = [
                'id' => (int) $item['id'],
                'label' => $item['label_snapshot'],
                'mode' => $item['mode'],
                'quantity' => (int) $item['quantity'],
                'unit_price_cents' => (int) $item['unit_price_cents'],
                'unit_duration_min' => (int) $item['unit_duration_min'],
                'extras' => array_map(static fn (array $e): array => ['label' => $e['label_snapshot'], 'price_cents' => (int) $e['unit_price_cents']], $extras),
                'service_id' => (int) $item['service_id'],
                'booking_mode' => (string) ($item['booking_mode'] ?? 'instant'),
            ];
            if (($item['booking_mode'] ?? 'instant') === 'request') {
                $requiresQuote = true;
            }
        }

        $pricing = $lines !== []
            ? $this->pricing->format($this->pricing->price($lines, $couponCode !== null ? (string) $couponCode : null))
            : null;

        return [
            'token' => $token,
            'item_count' => count($displayItems),
            'items' => $displayItems,
            // Une seule prestation sur devis suffit à faire de la commande une
            // DEMANDE : un seul créneau est choisi par commande, et on ne peut
            // pas réserver ferme une date pour un travail dont le prix et la
            // durée restent à confirmer.
            'requires_quote' => $requiresQuote,
            'coupon_code' => $couponCode,
            'pricing' => $pricing,
        ];
    }

    /**
     * Coordonnées saisies à l'étape « Coordonnées », avant la fin de la
     * réservation : elles permettent UNE relance si le client s'arrête là
     * (NotificationService::remindAbandonedCarts()). Chaque saisie repousse
     * le délai de relance : on ne relance pas quelqu'un en train de taper.
     *
     * @return bool false si l'adresse e-mail n'est pas valide (rien n'est enregistré)
     */
    public function captureContact(string $token, string $email, string $firstName, string $phone, string $postal): bool
    {
        $email = mb_strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            return false;
        }
        $cart = $this->getOrFail($token);
        $postal = preg_match('/^\d{4}$/', trim($postal)) === 1 ? trim($postal) : null;
        $this->db->run(
            'UPDATE carts SET email = :e, first_name = :f, phone = :p, postal_code = COALESCE(:pc, postal_code),
                    contact_captured_at = UTC_TIMESTAMP()
              WHERE id = :id',
            [
                'e' => $email,
                'f' => mb_substr(trim($firstName), 0, 100) ?: null,
                'p' => mb_substr(trim($phone), 0, 40) ?: null,
                'pc' => $postal,
                'id' => (int) $cart['id'],
            ],
        );
        $this->touch($this->db, (int) $cart['id']);

        return true;
    }

    /** Durée de conservation des coordonnées d'un panier (RGPD). */
    public const CONTACT_RETENTION_DAYS = 7;

    /**
     * Efface les coordonnées laissées dans les paniers (e-mail, prénom,
     * téléphone) une fois qu'elles ne servent plus : 7 jours après la relance,
     * ou 7 jours après leur saisie si aucune relance n'est partie. C'est aussi
     * la durée de vie du lien de reprise. Une personne qui a réservé est
     * devenue cliente : ses coordonnées vivent dans sa fiche, la copie du
     * panier part de la même façon.
     *
     * Efface aussi l'adresse e-mail du journal des relances et les événements
     * Brevo restés en file pour un prospect.
     *
     * @return int nombre de paniers effacés
     */
    public function forgetStaleContacts(?\DateTimeImmutable $now = null): int
    {
        $now ??= Clock::nowUtc();
        $cutoff = $now->modify('-' . self::CONTACT_RETENTION_DAYS . ' days')->format('Y-m-d H:i:s');
        $ids = array_map('intval', array_column($this->db->select(
            'SELECT id FROM carts
              WHERE (email IS NOT NULL OR first_name IS NOT NULL OR phone IS NOT NULL)
                AND COALESCE(reminded_at, contact_captured_at, updated_at) < :cutoff
              LIMIT 500',
            ['cutoff' => $cutoff],
        ), 'id'));
        if ($ids === []) {
            return 0;
        }
        $in = implode(',', $ids);
        $this->db->run("UPDATE carts SET email = NULL, first_name = NULL, phone = NULL WHERE id IN ({$in})");
        $this->db->run(
            "UPDATE notifications_log SET recipient = 'effacé (RGPD)'
              WHERE cart_id IN ({$in}) AND booking_id IS NULL",
        );
        $this->db->run("DELETE FROM brevo_sync_queue WHERE kind = 'event' AND customer_id IS NULL");

        return count($ids);
    }

    /**
     * Ce qu'il faut au tunnel pour reprendre un panier depuis le lien de la
     * relance : le contenu, le code postal et les coordonnées déjà saisies.
     *
     * @return array<string, mixed>
     */
    public function resume(string $token): array
    {
        $cart = $this->getOrFail($token);

        return [
            'cart' => $this->snapshot($token),
            'postal_code' => $cart['postal_code'],
            'contact' => [
                'first_name' => (string) ($cart['first_name'] ?? ''),
                'email' => (string) ($cart['email'] ?? ''),
                'phone' => (string) ($cart['phone'] ?? ''),
            ],
        ];
    }

    /**
     * Activité sur le panier : la durée de vie (`cart.expiry_days`) repart de
     * maintenant. Un panier n'expire donc qu'après N jours sans y toucher.
     */
    private function touch(Database $db, int $cartId): void
    {
        $db->run(
            'UPDATE carts SET updated_at = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP() + INTERVAL :d DAY WHERE id = :id',
            ['id' => $cartId, 'd' => $this->expiryDays()],
        );
    }
}

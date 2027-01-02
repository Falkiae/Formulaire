<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Customer\BillingProfile;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Coupon\CouponService;
use Keepnew\Form\FormRepository;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Notification\ClientMute;
use Keepnew\Notification\NotificationService;
use Keepnew\Pricing\CartQuote;
use Keepnew\Push\OfficeNews;
use Keepnew\Rug\RugService;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Logique de commande : transforme un panier en réservation, découpe en jobs
 * (domicile / atelier), pose les créneaux sous verrou pessimiste, et gère le
 * cycle de vie (annulation, planification différée d'une prestation sans date).
 *
 * Pas de paiement au lancement : payment_status = not_required.
 */
final class BookingService
{
    public function __construct(
        private readonly Database $db,
        private readonly CartService $cart,
        private readonly CatalogRepository $catalog,
        private readonly CartPricingService $pricing,
        private readonly HoldService $holds,
        private readonly FormRepository $forms,
        private readonly NominatimGeocoder $geocoder,
        private readonly NotificationService $notifications,
    ) {
        $this->utilities = new Utilities($db);
    }

    private readonly Utilities $utilities;

    private ?RugService $rugService = null;

    /** @var (callable(): RugService)|null */
    private $rugResolver = null;

    /**
     * Tapis emportés pendant le rendez-vous (commande de tapis liée). Un
     * service ou une fonction qui le donne (résolu à l'usage : les tapis
     * dépendent eux-mêmes des réservations).
     *
     * @param RugService|(callable(): RugService) $rugs
     */
    public function setRugs(RugService|callable $rugs): void
    {
        if ($rugs instanceof RugService) {
            $this->rugService = $rugs;
        } else {
            $this->rugResolver = $rugs;
        }
    }

    private ?OfficeNews $news = null;

    /** Prévient le bureau de ce que fait un client en ligne. */
    public function setNews(OfficeNews $news): void
    {
        $this->news = $news;
    }

    private function rugs(): ?RugService
    {
        if ($this->rugService === null && $this->rugResolver !== null) {
            $this->rugService = ($this->rugResolver)();
        }

        return $this->rugService;
    }

    /**
     * Ligne « tapis » du panier (null s'il n'y en a pas) et autres lignes.
     *
     * @param list<array<string, mixed>> $lines
     * @return array{0: array<string, mixed>|null, 1: list<array<string, mixed>>}
     */
    private static function splitRugs(array $lines): array
    {
        $rug = null;
        $main = [];
        foreach ($lines as $l) {
            if (isset($l['rug_sizes'])) {
                $rug = $l;
            } else {
                $main[] = $l;
            }
        }

        return [$rug, $main];
    }

    /**
     * Code du panier encore valable pour ce client ? Sinon 422 avec la raison.
     *
     * @return array<string, mixed>|null
     */
    private function cartCoupon(array $cart, string $email, array $lines): ?array
    {
        if ($cart['coupon_id'] === null) {
            return null;
        }
        $coupons = new CouponService($this->db);
        $coupon = $coupons->find((int) $cart['coupon_id']);
        $categories = [];
        foreach ($lines as $l) {
            $c = $this->db->scalar('SELECT category_id FROM services WHERE id = :id', ['id' => (int) $l['service_id']]);
            if ($c !== null) {
                $categories[] = (int) $c;
            }
        }
        $reason = $coupons->refusal($coupon, 'form', $email, $categories);
        if ($reason !== null) {
            throw new HttpException(422, $reason . ' Retirez le code pour continuer.');
        }

        return $coupon;
    }

    /**
     * Panier « tapis seuls » : crée la commande de tapis (enlèvement sur une
     * tournée ou dépôt à l'atelier) au lieu d'un rendez-vous.
     *
     * @param array<string, mixed> $customer
     * @param array<string, mixed> $address
     * @param array<string, mixed> $handover {mode: home|atelier, tour_id?, slot?{date,from,to}}
     * @return array{rug_order_id:int, manage_token:string, total_cents:int}
     */
    public function createRugOrderFromCart(string $token, array $customer, array $address, array $handover, string $sourcePage = ''): array
    {
        $rugs = $this->rugs();
        if ($rugs === null || !RugService::enabled($this->db)) {
            throw new HttpException(503, 'Les demandes de tapis ne sont pas encore ouvertes.');
        }
        $cart = $this->cart->getOrFail($token);
        $lines = $this->cart->lines($token);
        [$rugLine, $mainLines] = self::splitRugs($lines);
        if ($rugLine === null || $mainLines !== []) {
            throw new HttpException(422, 'Ce panier ne contient pas que des tapis.');
        }
        $mode = ($handover['mode'] ?? 'home') === 'atelier' ? 'atelier' : 'home';
        $homeLines = $mode === 'home' ? [['mode' => 'onsite']] : [];
        self::assertCustomerAndAddress($customer, $address, $homeLines);
        $tourId = (int) ($handover['tour_id'] ?? 0);
        $slot = (array) ($handover['slot'] ?? []);
        if ($mode === 'home' && $tourId <= 0) {
            throw new ValidationException(['tour_id' => 'Choisissez un passage.'], 'Choisissez un passage.');
        }
        if ($mode === 'atelier' && ($slot['date'] ?? '') === '') {
            throw new ValidationException(['slot' => 'Choisissez un créneau de dépôt.'], 'Choisissez un créneau de dépôt.');
        }
        $email = trim((string) ($customer['email'] ?? ''));
        $coupon = $this->cartCoupon($cart, $email, $lines);
        $couponIn = [];
        if ($coupon !== null) {
            $sizes = array_map(static fn (array $r): array => [(int) $r[0], (int) $r[1]], (array) $rugLine['rug_sizes']);
            $base = $rugs->pricing()->order($sizes, $mode, $rugs->multiBp(), true);
            $min = (new CouponService($this->db))->minimumRefusal($coupon, (int) $base['total']);
            if ($min !== null) {
                throw new HttpException(422, $min . ' Retirez le code pour continuer.');
            }
            $couponIn = [
                'id' => (int) $coupon['id'],
                'type' => $coupon['discount_type'] === 'percent' ? 'percent' : 'fixed',
                'value' => (int) $coupon['discount_value'], // tapis seuls : tout le code porte sur eux (montant fixe TVAC)
                'email' => $email,
                'source' => 'form',
            ];
        }
        $rugList = array_map(static fn (array $r): array => ['length' => (int) $r[0], 'width' => (int) $r[1]], (array) $rugLine['rug_sizes']);
        $orderId = $rugs->create([
            'mode' => $mode,
            'customer' => [
                'first_name' => (string) ($customer['first_name'] ?? ''),
                'last_name' => (string) ($customer['last_name'] ?? ''),
                'email' => $email,
                'phone' => (string) ($customer['phone'] ?? ''),
                'company_name' => (string) ($customer['company_name'] ?? ''),
            ],
            'address' => $address,
            'rugs' => $rugList,
            'tour_id' => $mode === 'home' ? $tourId : 0,
            'slot' => $mode === 'atelier' ? $slot : [],
            'multi_skip_first' => 1,
            'coupon' => $couponIn,
            'notes' => (string) ($handover['notes'] ?? ''),
            'source' => 'site',
            'source_page' => $sourcePage !== '' ? $sourcePage : 'Formulaire de réservation',
        ]);
        $this->db->run("UPDATE carts SET status = 'converted' WHERE id = :id", ['id' => (int) $cart['id']]);
        $o = $rugs->find($orderId) ?? [];

        return [
            'rug_order_id' => $orderId,
            'manage_token' => (string) ($o['manage_token'] ?? ''),
            'total_cents' => (int) ($o['total_cents'] ?? 0),
        ];
    }

    /**
     * Crée une réservation à partir d'un panier et de créneaux choisis.
     *
     * @param array<string, mixed> $customer  email, first_name, last_name, phone, type, company_name, vat_number
     * @param array<string, mixed> $address   street, number, postal_code, city, lat, lng, access_notes
     * @param array{onsite?:array{technician_id:int,start_utc:string}, workshop?:array{technician_id:int,bay_id:int,start_utc:string}} $slots
     * @param array<string, mixed> $answers   réponses au formulaire (field_key => value)
     * @return array{reference:string, manage_token:string, booking_id:int, bookings:list<array<string, mixed>>}
     *         Une commande à deux lieux (canapé à domicile, véhicule à
     *         l'atelier) donne deux réservations : `bookings` les liste, la
     *         première est aussi à la racine.
     */
    public function createFromCart(string $token, array $customer, array $address, array $slots, array $answers = []): array
    {
        $cart = $this->cart->getOrFail($token);
        $lines = $this->cart->lines($token);
        if ($lines === []) {
            throw new HttpException(422, 'Le panier est vide.');
        }
        // Filet à la soumission : domicile et atelier ne se mélangent que pour
        // un véhicule passé à l'atelier faute d'eau ou d'électricité.
        $refusal = $this->cart->mixRefusal($token);
        if ($refusal !== null) {
            throw new HttpException(422, $refusal);
        }

        // Le serveur exige ce sans quoi la prestation ne peut pas avoir lieu.
        // Il ne validait jusqu'ici que le honeypot, le consentement et le
        // formulaire d'intake : une réservation à domicile sans rue passait, et
        // le technicien recevait un rendez-vous sans adresse.
        self::assertCustomerAndAddress($customer, $address, $lines);

        // Prestation sur devis : jamais de créneau ferme, même si on en reçoit
        // un. Le prix et la durée restent à confirmer, et une seule date est
        // choisie par commande — la commande entière devient une demande. Le
        // serveur décide, pas le widget.
        $isQuote = $this->requiresQuote($lines);
        if ($isQuote) {
            $slots = [];
        }

        // Véhicule à domicile : pas de réservation sans eau ni électricité.
        $utilities = ($cart['utilities_at'] ?? null) !== null;
        if (!$isQuote && !$utilities && $this->utilities->linesNeed($lines)) {
            throw new HttpException(422, Utilities::refusal());
        }

        // Tapis : emportés pendant le passage (commande de tapis liée, payée au
        // retour). Seuls dans le panier, ils passent par createRugOrderFromCart().
        [$rugLine, $mainLines] = self::splitRugs($lines);
        if ($rugLine !== null && $mainLines === []) {
            throw new HttpException(422, 'Choisissez comment nous confier vos tapis.');
        }
        if ($rugLine !== null && $isQuote) {
            throw new HttpException(422, 'Les tapis ne peuvent pas accompagner une demande de devis : réservez-les séparément.');
        }

        $coupon = $this->cartCoupon($cart, (string) ($customer['email'] ?? ''), $lines);
        $couponCode = $coupon !== null ? (string) $coupon['code'] : null;

        // Recalcul autoritatif à la soumission (revalidation).
        $quote = $this->pricing->price($lines, $couponCode);

        // Durées des jobs par mode (pour scheduled_end) : le technicien prend
        // quelques minutes de plus pour mesurer et charger les tapis.
        $jobDurations = $this->jobDurations($mainLines);
        if ($rugLine !== null && isset($jobDurations['onsite'])) {
            $extra = max(0, (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'rug.visit_extra_min'") ?? 10));
            $jobDurations['onsite']['active'] += $extra;
            $jobDurations['onsite']['occupancy'] += $extra;
        }
        $lines = $mainLines;

        // Géocodage de l'adresse (pour la carte admin) — hors transaction :
        // appel réseau, ne doit jamais retenir un verrou DB. Jamais bloquant
        // (repli sur "pas de coordonnées", la commande se crée quand même).
        if (($address['street'] ?? '') !== '' && !isset($address['lat'], $address['lng'])) {
            $coords = $this->geocoder->geocode(
                (string) ($address['street'] ?? ''),
                (string) ($address['number'] ?? ''),
                (string) ($address['postal_code'] ?? ''),
                (string) ($address['city'] ?? ''),
            );
            if ($coords !== null) {
                $address['lat'] = $coords['lat'];
                $address['lng'] = $coords['lng'];
            }
        }

        // Correspondance field_key => field_id du formulaire tel qu'affiché pour
        // ce panier (traçabilité de booking_answers.field_id, colonne jusqu'ici
        // jamais renseignée).
        $serviceIds = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['service_id'], $lines)));
        $form = $this->forms->publishedFormForServices($serviceIds);
        $fieldIdByKey = [];
        foreach ($form['fields'] ?? [] as $f) {
            $fieldIdByKey[$f['field_key']] = $f['id'];
        }

        // Une réservation par lieu, dans l'ordre domicile puis atelier.
        $parts = [];
        foreach (['onsite', 'workshop'] as $mode) {
            $own = array_values(array_filter($lines, static fn (array $l): bool => $l['mode'] === $mode));
            if ($own === []) {
                continue;
            }
            $parts[$mode] = [
                'lines' => $own,
                'quote' => $quote->place($mode),
                'slots' => array_intersect_key($slots, [$mode => true]),
                'durations' => array_intersect_key($jobDurations, [$mode => true]),
                'rugs' => $mode === 'onsite' ? $rugLine : null,
                'answers' => $answers,
            ];
        }
        $slots = array_intersect_key($slots, $parts);
        if (count($parts) > 1) {
            foreach ($parts as $mode => $part) {
                $parts[$mode]['answers'] = $this->answersFor($mode, $part['lines'], $answers);
            }
            if ($slots !== [] && count($slots) < count($parts)) {
                throw new HttpException(422, 'Choisissez un rendez-vous pour chaque lieu.');
            }
            if (count($slots) === 2 && self::sameTechnicianAtOnce($slots, $jobDurations)) {
                throw new HttpException(409, 'Vos deux rendez-vous se chevauchent. Choisissez une autre heure pour l\'un des deux.');
            }
        }

        $result = $this->db->transaction(function (Database $db) use ($cart, $parts, $customer, $address, $slots, $quote, $jobDurations, $fieldIdByKey, $isQuote, $coupon, $utilities): array {
            // 1. Verrou : vérifier que les créneaux choisis sont toujours libres.
            foreach (['onsite', 'workshop'] as $mode) {
                if (!isset($slots[$mode], $jobDurations[$mode])) {
                    continue;
                }
                $slot = $slots[$mode];
                $start = $slot['start_utc'];
                $end = (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))
                    ->modify('+' . $jobDurations[$mode]['active'] . ' minutes')->format('Y-m-d H:i:s');

                if (!$this->holds->technicianFree($db, (int) $slot['technician_id'], $start, $end)) {
                    throw new HttpException(409, 'Ce créneau vient d\'être réservé. Choisissez-en un autre.');
                }
                if ($mode === 'workshop' && isset($slot['bay_id'])) {
                    $bayEnd = (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))
                        ->modify('+' . $jobDurations['workshop']['occupancy'] . ' minutes')->format('Y-m-d H:i:s');
                    if (!$this->holds->bayFree($db, (int) $slot['bay_id'], $start, $bayEnd)) {
                        throw new HttpException(409, 'Ce créneau atelier vient d\'être réservé.');
                    }
                }
            }

            // 2. Client + adresse.
            $customerId = $this->findOrCreateCustomer($db, $customer);
            $addressId = null;
            if (isset($slots['onsite']) || ($address['street'] ?? '') !== '') {
                $addressId = $this->createAddress($db, $customerId, $address);
            }

            // 3. Une réservation par lieu.
            $created = [];
            foreach ($parts as $mode => $part) {
                $partCoupon = count($parts) > 1 && $part['quote']->couponDiscountCents === 0 ? null : $coupon;
                $created[] = ['mode' => $mode] + $this->createPart($db, $customer, $customerId, $addressId, (int) $cart['id'], $part, $fieldIdByKey, $isQuote, $partCoupon);
                if ($mode === 'onsite' && $utilities && $this->utilities->linesNeed($part['lines'])) {
                    $this->utilities->confirm($created[array_key_last($created)]['booking_id'], 'client');
                }
            }

            // Une seule utilisation du code promo par commande, rattachée au
            // rendez-vous qui en profite le plus.
            if ($coupon !== null && $quote->couponDiscountCents > 0) {
                $best = $created[0];
                foreach ($created as $c) {
                    if ($c['coupon_cents'] > $best['coupon_cents']) {
                        $best = $c;
                    }
                }
                (new CouponService($db))->redeem((int) $coupon['id'], $best['booking_id'], $best['rug_order_id'], $customerId, (string) ($customer['email'] ?? ''), Money::discountTvac($quote->couponDiscountCents, $quote->vatRateBp));
            }

            // 4. Conversion du panier + libération des holds.
            $db->run("UPDATE carts SET status = 'converted' WHERE id = :id", ['id' => (int) $cart['id']]);
            $this->holds->releaseForCart($db, (int) $cart['id']);

            $bookings = array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['mode', 'reference', 'manage_token', 'booking_id', 'total_cents'])), $created);

            return [
                'reference' => $bookings[0]['reference'],
                'manage_token' => $bookings[0]['manage_token'],
                'booking_id' => $bookings[0]['booking_id'],
                'bookings' => $bookings,
                // Ce qui a RÉELLEMENT été fait, et non ce qui a été demandé : un
                // créneau reçu pour une prestation sur devis est ignoré. Le
                // contrôleur s'en sert pour choisir les notifications.
                'scheduled' => $slots !== [],
                'is_quote' => $isQuote,
            ];
        });
        foreach ($result['bookings'] as $b) {
            $this->news?->booked($b['booking_id'], $isQuote);
        }

        return $result;
    }

    /**
     * Une réservation d'un panier : commande, lignes, rendez-vous, tapis
     * emportés, réponses et historique. Dans la transaction de l'appelant.
     *
     * @param array<string, mixed> $customer
     * @param array{lines:list<array<string, mixed>>, quote:CartQuote, slots:array<string, mixed>, durations:array<string, mixed>, rugs:?array<string, mixed>, answers:array<string, mixed>} $part
     * @param array<string, int> $fieldIdByKey
     * @param array<string, mixed>|null $coupon
     * @return array{booking_id:int, reference:string, manage_token:string, total_cents:int, coupon_cents:int, rug_order_id:?int}
     */
    private function createPart(Database $db, array $customer, int $customerId, ?int $addressId, int $cartId, array $part, array $fieldIdByKey, bool $isQuote, ?array $coupon): array
    {
        $quote = $part['quote'];
        $slots = $part['slots'];
        // Sans créneau choisi (demande de rappel depuis le tunnel quand aucune
        // disponibilité n'est trouvée), la commande est une DEMANDE, pas une
        // confirmation : les jobs sont créés `unscheduled` et le client posera
        // sa date via son lien de gestion.
        $status = $slots === [] ? 'pending' : 'confirmed';
        $bookingId = $this->insertBooking($db, $customerId, $addressId, $cartId, $quote, $status, $coupon !== null ? (int) $coupon['id'] : null);
        $this->insertItemsAndJobs($db, $bookingId, $addressId, $part['lines'], $slots, $part['durations']);

        // Tapis emportés pendant le passage, payés au retour au prix mesuré
        // (remise et part du code promo figées sur la commande).
        $rugOrderId = null;
        if ($part['rugs'] !== null && $this->rugs() !== null) {
            $rugCoupon = null;
            if ($coupon !== null && $quote->deferredCouponCents > 0) {
                $rugCoupon = ['id' => (int) $coupon['id'], 'type' => (string) $coupon['discount_type'],
                    'value' => (string) $coupon['discount_type'] === 'percent' ? (int) $coupon['discount_value'] : Money::discountTvac($quote->deferredCouponCents, $quote->vatRateBp)];
            }
            $rugOrderId = $this->rugs()->create([
                'customer_id' => $customerId,
                'address_id' => $addressId,
                'mode' => 'home',
                'rugs' => array_map(static fn (array $sz): array => ['length' => $sz[0], 'width' => $sz[1]], (array) $part['rugs']['rug_sizes']),
                'visit_booking_id' => $bookingId,
                'multi_skip_first' => 0,
                'coupon' => $rugCoupon,
                'source' => 'site',
            ], null, true);
        }

        $this->insertAnswers($db, $bookingId, $part['answers'], $fieldIdByKey);
        $db->insert('booking_status_history', [
            'booking_id' => $bookingId,
            'new_status' => $status,
            'note' => $isQuote
                ? 'Demande de devis depuis le tunnel (prix et date à confirmer)'
                : ($slots === []
                    ? 'Demande sans créneau depuis le tunnel (rappel à planifier)'
                    : 'Réservation créée depuis le tunnel'),
        ]);

        return [
            'booking_id' => $bookingId,
            'reference' => $this->reference($db, $bookingId),
            'manage_token' => (string) $db->scalar('SELECT manage_token FROM bookings WHERE id = :id', ['id' => $bookingId]),
            'total_cents' => $quote->dueNow()['total'],
            'coupon_cents' => $quote->couponDiscountCents,
            'rug_order_id' => $rugOrderId,
        ];
    }

    /**
     * Les deux créneaux choisis tombent-ils sur le même technicien en même temps ?
     *
     * @param array<string, array<string, mixed>> $slots
     * @param array<string, array<string, mixed>> $durations
     */
    private static function sameTechnicianAtOnce(array $slots, array $durations): bool
    {
        if ((int) $slots['onsite']['technician_id'] !== (int) $slots['workshop']['technician_id']) {
            return false;
        }
        $at = static fn (string $m): int => (new \DateTimeImmutable((string) $slots[$m]['start_utc'], new \DateTimeZone('UTC')))->getTimestamp();
        $end = static fn (string $m): int => $at($m) + 60 * (int) ($durations[$m]['active'] ?? 0);

        return $at('onsite') < $end('workshop') && $at('workshop') < $end('onsite');
    }

    /**
     * Commande à deux lieux : les réponses utiles à ce rendez-vous (questions
     * de ses prestations, sans celles du domicile pour l'atelier).
     *
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed> $answers
     * @return array<string, mixed>
     */
    private function answersFor(string $mode, array $lines, array $answers): array
    {
        $own = $this->forms->publishedFormForServices(array_values(array_unique(array_map(static fn (array $l): int => (int) $l['service_id'], $lines))));
        $all = $this->forms->publishedForm();
        $keep = $known = [];
        foreach ($all['fields'] ?? [] as $f) {
            $known[(string) $f['field_key']] = true;
        }
        foreach ($own['fields'] ?? [] as $f) {
            if ($mode === 'onsite' || empty($f['config']['onsite_only'])) {
                $keep[(string) $f['field_key']] = true;
            }
        }

        return array_filter($answers, static fn ($k): bool => isset($keep[$k]) || !isset($known[$k]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Crée une prestation SANS DATE (préconfigurée par un opérateur) : jobs en
     * statut « unscheduled ». Le client choisit ensuite son créneau via le lien
     * de gestion (schedule()).
     *
     * @param array<string, mixed> $customer
     * @param list<array<string, mixed>> $lines  service_id, mode, variant_id?, extra_ids?, quantity?
     * @return array{reference:string, manage_token:string, booking_id:int}
     */
    public function createDateless(array $customer, array $lines, array $address = []): array
    {
        if ($lines === []) {
            throw new HttpException(422, 'Aucune prestation fournie.');
        }
        self::assertSingleMode($lines);
        // Normalise l'address_key par mode.
        foreach ($lines as &$line) {
            $line['address_key'] = $line['mode'] ?? 'onsite';
        }
        unset($line);

        $quote = $this->pricing->price($lines);
        $jobDurations = $this->jobDurations($lines);

        return $this->db->transaction(function (Database $db) use ($customer, $lines, $address, $quote, $jobDurations): array {
            $customerId = $this->findOrCreateCustomer($db, $customer);
            $addressId = ($address['street'] ?? '') !== '' ? $this->createAddress($db, $customerId, $address) : null;

            $bookingId = $this->insertBooking($db, $customerId, $addressId, null, $quote, 'pending');
            $this->insertItemsAndJobs($db, $bookingId, $addressId, $lines, [], $jobDurations); // jobs unscheduled
            $db->insert('booking_status_history', [
                'booking_id' => $bookingId, 'new_status' => 'pending', 'note' => 'Prestation préconfigurée sans date',
            ]);

            $reference = $this->reference($db, $bookingId);
            $manageToken = (string) $db->scalar('SELECT manage_token FROM bookings WHERE id = :id', ['id' => $bookingId]);

            return ['reference' => $reference, 'manage_token' => $manageToken, 'booking_id' => $bookingId];
        });
    }

    /**
     * Prestation préparée dans l'admin (au téléphone, sur devis accepté…) :
     * client existant ou nouveau, adresse existante ou nouvelle, lignes du
     * catalogue. Elle naît SANS DATE (statut « pending », jobs
     * « unscheduled ») : l'équipe la planifie elle-même ou envoie au client
     * le lien qui lui fait choisir son créneau.
     *
     * @param array<string, mixed> $newCustomer first_name, last_name, email, phone, company_name, vat_number
     * @param array<string, mixed> $newAddress  street, number, postal_code, city, access_notes
     * @param list<array<string, mixed>> $lines du catalogue : service_id, variant_id?, extra_ids?, quantity? ;
     *                                          sur mesure : customLine()
     * @param array<string, string> $extraErrors
     * @return array{booking_id:int, job_id:int, reference:string, manage_token:string, customer_id:int, reused_customer:bool, total_cents:int}
     */
    public function createByAdmin(?int $customerId, array $newCustomer, string $mode, ?int $addressId, array $newAddress, array $lines, array $extraErrors = [], bool $notify = true): array
    {
        $mode = $mode === 'workshop' ? 'workshop' : 'onsite';
        // Erreurs constatées par l'appelant (ex. aucun moyen d'envoi coché) :
        // signalées en même temps que les autres, pas une à une.
        $errors = $extraErrors;

        $customer = null;
        if ($customerId !== null && $customerId > 0) {
            $customer = $this->db->selectOne('SELECT id, email FROM customers WHERE id = :id AND anonymized_at IS NULL', ['id' => $customerId]);
            if ($customer === null) {
                $errors['customer'] = 'Client introuvable.';
            }
        } else {
            $newCustomer = array_map(static fn ($v): string => trim((string) $v), $newCustomer);
            if (($newCustomer['first_name'] ?? '') === '' && ($newCustomer['last_name'] ?? '') === '' && ($newCustomer['company_name'] ?? '') === '') {
                $errors['customer.last_name'] = 'Indiquez au moins le nom du client.';
            }
            if (($newCustomer['email'] ?? '') === '' && ($newCustomer['phone'] ?? '') === '') {
                $errors['customer.email'] = 'Indiquez un e-mail ou un téléphone : sans eux, impossible d\'envoyer le lien ou la confirmation.';
            }
            if (($newCustomer['email'] ?? '') !== '' && filter_var($newCustomer['email'], FILTER_VALIDATE_EMAIL) === false) {
                $errors['customer.email'] = 'Cette adresse e-mail semble incorrecte.';
            }
            // Entreprise : société et/ou n° de TVA (contrôlé, clé incluse).
            if (($newCustomer['vat_number'] ?? '') !== '') {
                $vat = BillingProfile::normalizeVat($newCustomer['vat_number']);
                if ($vat === null) {
                    $errors['customer.vat_number'] = 'N° de TVA invalide. Format belge attendu : BE0123.456.789.';
                } else {
                    $newCustomer['vat_number'] = $vat;
                }
            }
            $newCustomer['type'] = ($newCustomer['company_name'] ?? '') !== '' || ($newCustomer['vat_number'] ?? '') !== '' ? 'b2b' : 'b2c';
            foreach (['company_name', 'vat_number'] as $k) {
                if (($newCustomer[$k] ?? '') === '') {
                    $newCustomer[$k] = null;
                }
            }
        }

        $address = null;
        if ($mode === 'onsite') {
            if ($addressId !== null && $addressId > 0) {
                $owner = $customer !== null ? (int) $customer['id'] : 0;
                $address = $this->db->selectOne('SELECT id FROM addresses WHERE id = :id AND customer_id = :c', ['id' => $addressId, 'c' => $owner]);
                if ($address === null) {
                    $errors['address'] = 'Adresse introuvable pour ce client.';
                }
            } else {
                $newAddress = array_map(static fn ($v): string => trim((string) $v), $newAddress);
                foreach (['street' => 'la rue', 'postal_code' => 'le code postal', 'city' => 'la localité'] as $k => $label) {
                    if (($newAddress[$k] ?? '') === '') {
                        $errors['address.' . $k] = 'Indiquez ' . $label . '.';
                    }
                }
            }
        }

        $clean = $custom = [];
        foreach ($lines as $line) {
            $own = self::customLine($line, $mode);
            if ($own !== null) {
                $problem = match (true) {
                    $own['label'] === '' => 'Donnez un nom à la prestation sur mesure.',
                    $own['minutes'] < 1 => 'Indiquez la durée de « ' . $own['label'] . ' ».',
                    default => null,
                };
                if ($problem !== null) {
                    $errors['lines'] = $problem;
                }
                $custom[] = $own;
                continue;
            }
            $serviceId = (int) ($line['service_id'] ?? 0);
            if ($serviceId <= 0) {
                continue;
            }
            $clean[] = [
                'service_id' => $serviceId,
                'mode' => $mode,
                'variant_id' => !empty($line['variant_id']) ? (int) $line['variant_id'] : null,
                'extra_ids' => array_values(array_map('intval', (array) ($line['extra_ids'] ?? []))),
                'quantity' => max(1, min(99, (int) ($line['quantity'] ?? 1))),
                'address_key' => $mode,
            ];
        }
        if ($clean === [] && $custom === []) {
            $errors['lines'] = 'Ajoutez au moins une prestation.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, (string) reset($errors));
        }

        try {
            $quote = $this->pricing->price($clean);
            // Les lignes sur mesure ajoutent leur durée ensuite.
            $jobDurations = $this->jobDurations($clean) + [$mode => ['active' => 0, 'occupancy' => 0, 'skills' => []]];
        } catch (\InvalidArgumentException $e) {
            throw new ValidationException(['lines' => $e->getMessage()], $e->getMessage());
        }

        if ($address === null && $mode === 'onsite') {
            $coords = $this->geocoder->geocode(
                (string) $newAddress['street'],
                (string) ($newAddress['number'] ?? ''),
                (string) $newAddress['postal_code'],
                (string) $newAddress['city'],
            );
            if ($coords !== null) {
                $newAddress['lat'] = $coords['lat'];
                $newAddress['lng'] = $coords['lng'];
            }
        }

        return $this->db->transaction(function (Database $db) use ($customer, $newCustomer, $mode, $address, $newAddress, $clean, $custom, $quote, $jobDurations, $notify): array {
            $reused = false;
            if ($customer !== null) {
                $cid = (int) $customer['id'];
            } else {
                $email = (string) ($newCustomer['email'] ?? '');
                $reused = $email !== '' && $db->scalar('SELECT id FROM customers WHERE email = :e', ['e' => $email]) !== null;
                $cid = $this->findOrCreateCustomer($db, $newCustomer + ['email' => '']);
                if ($reused && ($newCustomer['type'] ?? 'b2c') === 'b2b') {
                    // Client retrouvé par son e-mail : la société et le n° de
                    // TVA saisis complètent sa fiche, sans écraser l'existant.
                    $db->run(
                        "UPDATE customers SET type = 'b2b',
                                company_name = COALESCE(NULLIF(company_name, ''), :co),
                                vat_number = COALESCE(NULLIF(vat_number, ''), :vat)
                          WHERE id = :id",
                        ['co' => $newCustomer['company_name'], 'vat' => $newCustomer['vat_number'], 'id' => $cid],
                    );
                }
            }

            $addrId = null;
            if ($mode === 'onsite') {
                $addrId = $address !== null ? (int) $address['id'] : $this->createAddress($db, $cid, $newAddress);
            }

            $bookingId = $this->insertBooking($db, $cid, $addrId, null, $quote, 'pending');
            if (!$notify) {
                ClientMute::setBooking($db, $bookingId, false);
            }
            $this->insertItemsAndJobs($db, $bookingId, $addrId, $clean, [], $jobDurations);
            $jobId = (int) $db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => $bookingId]);
            $edits = new BookingEditService($db, $this->catalog);
            foreach ($custom as $own) {
                $edits->addCustomLine($bookingId, $jobId, $own['label'], Money::removeVat($own['price_tvac'], $quote->vatRateBp), $own['quantity'], $own['minutes'], $own['utilities']);
            }
            $db->insert('booking_status_history', [
                'booking_id' => $bookingId, 'new_status' => 'pending', 'note' => 'Prestation créée dans l\'admin (date à fixer)',
            ]);

            return [
                'booking_id' => $bookingId,
                'job_id' => $jobId,
                'reference' => $this->reference($db, $bookingId),
                'manage_token' => (string) $db->scalar('SELECT manage_token FROM bookings WHERE id = :id', ['id' => $bookingId]),
                'customer_id' => $cid,
                'reused_customer' => $reused,
                'total_cents' => (int) $db->scalar('SELECT total_cents FROM bookings WHERE id = :id', ['id' => $bookingId]),
            ];
        });
    }

    /**
     * Ce que le formulaire affiche quand le client ouvre son lien « choisissez
     * votre rendez-vous » : ses prestations, le total, et s'il lui reste une
     * date à choisir.
     *
     * @return array<string, mixed>
     */
    public function linkView(string $manageToken): array
    {
        $booking = $this->findByManageToken($manageToken);
        $bookingId = (int) $booking['id'];
        $customer = $this->db->selectOne('SELECT first_name, last_name, company_name FROM customers WHERE id = :id', ['id' => (int) $booking['customer_id']]);
        $vatBp = (int) $booking['vat_rate_bp'];
        $items = array_map(static fn (array $it): array => [
            'label' => (string) $it['label_snapshot'],
            'quantity' => (int) $it['quantity'],
            'total_cents' => \Keepnew\Support\Money::addVat((int) $it['line_total_cents'], $vatBp),
        ], $this->db->select('SELECT label_snapshot, quantity, line_total_cents FROM booking_items WHERE booking_id = :b ORDER BY id', ['b' => $bookingId]));

        $jobs = $this->db->select(
            "SELECT j.id, j.mode, j.status, j.scheduled_start, j.arrival_from, j.arrival_to, j.active_duration_min,
                    a.street, a.number, a.postal_code, a.city, l.name AS location_name, l.city AS location_city
               FROM jobs j
               LEFT JOIN addresses a ON a.id = j.address_id
               LEFT JOIN locations l ON l.id = j.location_id
              WHERE j.booking_id = :b AND j.status <> 'cancelled' ORDER BY j.id",
            ['b' => $bookingId],
        );
        $open = array_values(array_filter($jobs, static fn (array $j): bool => $j['status'] === 'unscheduled'));
        $job = $open[0] ?? ($jobs[0] ?? null);

        $place = '';
        if ($job !== null) {
            $place = $job['mode'] === 'workshop'
                ? trim('Atelier ' . ($job['location_city'] ?? ''))
                : trim(trim(($job['street'] ?? '') . ' ' . ($job['number'] ?? '')) . ', ' . ($job['postal_code'] ?? '') . ' ' . ($job['city'] ?? ''), ', ');
        }
        $scheduled = null;
        if ($job !== null && $job['scheduled_start'] !== null) {
            $scheduled = Clock::format(new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC')), 'd/m/Y H:i');
        }

        return [
            'reference' => $booking['reference'],
            'status' => $booking['status'],
            'first_name' => (string) ($customer['first_name'] ?? ''),
            'needs_slot' => $booking['status'] !== 'cancelled' && $open !== [],
            // Véhicule à domicile sans réponse : la question passe avant la date.
            'ask_utilities' => $booking['status'] !== 'cancelled' && $open !== [] && $this->utilities->waiting($bookingId),
            'job_id' => $job !== null ? (int) $job['id'] : null,
            'mode' => $job['mode'] ?? null,
            'place' => $place,
            'postal_code' => $job['postal_code'] ?? null,
            'duration_min' => $job !== null ? (int) $job['active_duration_min'] : 0,
            'scheduled_local' => $scheduled,
            'items' => $items,
            'total_cents' => (int) $booking['total_cents'],
            'total_formatted' => number_format((int) $booking['total_cents'] / 100, 2, ',', ' ') . ' €',
        ];
    }

    /**
     * Planifie les jobs d'une réservation via son token de gestion (le client
     * choisit ses créneaux sur une prestation sans date).
     *
     * @param array{onsite?:array{technician_id:int,start_utc:string}, workshop?:array{technician_id:int,bay_id:int,start_utc:string}} $slots
     */
    public function schedule(string $manageToken, array $slots): void
    {
        $booking = $this->findByManageToken($manageToken);
        $this->assertWithinSelfServiceWindow((int) $booking['id']);
        $previousStart = $this->nextAppointmentStart((int) $booking['id']);

        $this->db->transaction(function (Database $db) use ($booking, $slots): void {
            $jobs = $db->select('SELECT * FROM jobs WHERE booking_id = :b', ['b' => (int) $booking['id']]);
            foreach ($jobs as $job) {
                $mode = $job['mode'];
                if (!isset($slots[$mode])) {
                    continue;
                }
                // Première date d'un véhicule à domicile : l'eau et
                // l'électricité d'abord. (Un rendez-vous déjà fixé se déplace.)
                if ($mode === 'onsite' && $job['status'] === 'unscheduled') {
                    $this->utilities->assertReady((int) $booking['id']);
                }
                $slot = $slots[$mode];
                $active = (int) $job['active_duration_min'];
                $occupancy = max((int) $job['occupancy_duration_min'], $active);
                $start = $slot['start_utc'];
                $endActive = (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))->modify("+{$active} minutes")->format('Y-m-d H:i:s');

                // Exclut le job lui-même de son propre contrôle de conflit — une
                // replanification vers un créneau qui chevaucherait son ANCIEN
                // horaire actuel (ex. reprogrammer au même moment) ne doit
                // jamais se bloquer elle-même.
                if (!$this->holds->technicianFree($db, (int) $slot['technician_id'], $start, $endActive, (int) $job['id'])) {
                    throw new HttpException(409, 'Ce créneau vient d\'être réservé.');
                }

                $scheduledEnd = $mode === 'workshop'
                    ? (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))->modify("+{$occupancy} minutes")->format('Y-m-d H:i:s')
                    : $endActive;

                $db->run(
                    "UPDATE jobs SET status = 'scheduled', technician_id = :t, bay_id = :bay,
                            scheduled_start = :s, scheduled_end = :e,
                            arrival_from = :af, arrival_to = :at
                     WHERE id = :id",
                    [
                        't' => (int) $slot['technician_id'],
                        'bay' => $slot['bay_id'] ?? null,
                        's' => $start,
                        'e' => $scheduledEnd,
                        'af' => $start,
                        'at' => (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))->modify('+120 minutes')->format('Y-m-d H:i:s'),
                        'id' => (int) $job['id'],
                    ],
                );
            }

            $db->run("UPDATE bookings SET status = 'confirmed' WHERE id = :id", ['id' => (int) $booking['id']]);
            $db->insert('booking_status_history', [
                'booking_id' => (int) $booking['id'], 'old_status' => $booking['status'],
                'new_status' => 'confirmed', 'note' => 'Créneau choisi par le client',
            ]);
        });

        // Changement fait par le client lui-même : le message part tout de suite.
        $this->notifyScheduleChange((int) $booking['id'], (string) $booking['status'], $previousStart, true);
        $this->news?->changedByCustomer((int) $booking['id'], $previousStart === null ? 'pick' : 'move', $previousStart);
    }

    /**
     * À appeler après tout changement de planning fait depuis le back-office
     * (dispatch, fiche du rendez-vous). Aligne le statut de la commande sur ses
     * rendez-vous, puis prévient le client :
     *   - demande (devis, « être rappelé ») planifiée → « réservation confirmée » ;
     *   - rendez-vous confirmé dont l'horaire change → « rendez-vous déplacé ».
     * Un simple changement de technicien, à horaire égal, ne prévient personne.
     * Les rappels sont recalculés dans tous les cas.
     *
     * `$previousStart` : prochain horaire AVANT le changement
     * (nextAppointmentStart() lu par l'appelant).
     */
    public function afterScheduleChange(int $bookingId, ?string $previousStart, ?int $userId = null, bool $tell = true, bool $placeChanged = false): void
    {
        $statusBefore = (string) ($this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? '');
        $this->syncStatusFromJobs($bookingId, $userId);
        if (!$tell) {
            $this->notifications->reconcileReminders($bookingId); // les rappels suivent, sans message de changement

            return;
        }
        $this->notifyScheduleChange($bookingId, $statusBefore, $previousStart, false, $placeChanged);
    }

    /** Clés d'origine acceptées depuis le tunnel (tout le reste est ignoré). */
    private const SOURCE_KEYS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
        'gclid', 'fbclid', 'msclkid', 'landing', 'referrer', 'first_seen',
    ];

    /**
     * Trace de l'accord aux CGV (date, version, IP, navigateur) et origine de
     * la réservation (UTM, identifiants de clic, page d'arrivée).
     *
     * La table `consents` existait depuis le début, mais rien n'y écrivait :
     * en cas de litige, aucune preuve de l'acceptation des conditions. Après
     * la création de la commande, hors transaction : un échec ici ne doit
     * jamais faire perdre une réservation.
     *
     * @param array<string, mixed> $source
     */
    public function recordConsentAndOrigin(int $bookingId, array $source, string $ip, ?string $userAgent): void
    {
        try {
            $booking = $this->db->selectOne(
                'SELECT b.customer_id, tv.version FROM bookings b LEFT JOIN terms_versions tv ON tv.id = b.terms_version_id WHERE b.id = :id',
                ['id' => $bookingId],
            );
            if ($booking === null) {
                return;
            }
            $this->db->run(
                'INSERT INTO consents (customer_id, booking_id, consent_type, policy_version, granted, ip_address, user_agent, granted_at)
                 VALUES (:c, :b, \'terms\', :v, 1, INET6_ATON(:ip), :ua, UTC_TIMESTAMP())',
                [
                    'c' => (int) $booking['customer_id'],
                    'b' => $bookingId,
                    'v' => $booking['version'],
                    'ip' => filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null,
                    'ua' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
                ],
            );

            $clean = [];
            foreach (self::SOURCE_KEYS as $key) {
                $value = $source[$key] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $clean[$key] = mb_substr(trim($value), 0, 300);
                }
            }
            if ($clean !== []) {
                $this->db->run(
                    'UPDATE bookings SET source = :s WHERE id = :id',
                    ['s' => json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'id' => $bookingId],
                );
            }
        } catch (\Throwable) {
            // Volontairement silencieux : la réservation est faite.
        }
    }

    /**
     * Prochain horaire planifié d'une commande (UTC, 'Y-m-d H:i:s'), ou null.
     */
    public function nextAppointmentStart(int $bookingId): ?string
    {
        $start = $this->db->scalar(
            "SELECT MIN(scheduled_start) FROM jobs
              WHERE booking_id = :b AND scheduled_start IS NOT NULL AND status IN ('scheduled','en_route','in_progress')",
            ['b' => $bookingId],
        );

        return $start !== null ? (string) $start : null;
    }

    private function notifyScheduleChange(int $bookingId, string $statusBefore, ?string $previousStart, bool $byCustomer = false, bool $placeChanged = false): void
    {
        $statusAfter = (string) ($this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? '');
        $newStart = $this->nextAppointmentStart($bookingId);

        if ($statusBefore === 'pending' && $statusAfter === 'confirmed') {
            $this->notifications->trigger('booking_confirmed', $bookingId);
        } elseif ($statusAfter === 'confirmed' && $newStart !== null
            && ($placeChanged || ($previousStart !== null && $newStart !== $previousStart))) {
            $this->notifications->trigger(NotificationService::RESCHEDULED, $bookingId, $byCustomer);
        }
        $this->notifications->reconcileReminders($bookingId);
    }

    /**
     * Annulation via token de gestion (client).
     */
    public function cancel(string $manageToken, string $reason = ''): void
    {
        $booking = $this->findByManageToken($manageToken);
        $this->assertWithinSelfServiceWindow((int) $booking['id']);
        $reason = trim(mb_substr($reason, 0, 120));
        $previousStart = $this->nextAppointmentStart((int) $booking['id']);
        $this->cancelBookingRow($booking, null, 'Annulée par le client' . ($reason !== '' ? ' — raison : ' . $reason : ''));
        $this->news?->changedByCustomer((int) $booking['id'], 'cancel', $previousStart);
    }

    /**
     * Annulation depuis l'admin (fiche prestation → « Annuler toute la
     * commande »), même logique/cascade que l'annulation client.
     */
    public function cancelById(int $bookingId, ?int $userId, bool $notify = true, string $note = 'Annulée depuis l\'admin'): void
    {
        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) {
            throw new NotFoundException('Réservation introuvable.');
        }
        $this->cancelBookingRow($booking, $userId, $note, $notify);
    }

    /**
     * Garde-fou serveur (pas seulement visuel côté page client) : passé le
     * délai configuré avant le rendez-vous le plus proche de la commande, le
     * client ne peut plus modifier/annuler lui-même — protège aussi bien la
     * nouvelle page /rdv/{token} que l'API JSON existante
     * (POST /api/bookings/{token}/schedule|cancel), déjà appelées par les deux.
     * Aucune restriction si la commande n'a encore aucun rendez-vous planifié
     * (rien à comparer à un délai).
     */
    private function assertWithinSelfServiceWindow(int $bookingId): void
    {
        if (!$this->withinSelfServiceWindowFor($bookingId)) {
            throw new HttpException(403, 'Le délai de modification/annulation en ligne est dépassé pour cette réservation. Merci de nous contacter directement.');
        }
    }

    /**
     * Vrai si le client peut encore modifier/annuler lui-même cette
     * réservation (avant le délai configuré, ou aucun rendez-vous encore
     * planifié auquel comparer un délai). Utilisé par la page /rdv/{token}
     * pour savoir si les actions doivent être affichées.
     */
    public function withinSelfServiceWindow(string $manageToken): bool
    {
        return $this->withinSelfServiceWindowFor((int) $this->findByManageToken($manageToken)['id']);
    }

    private function withinSelfServiceWindowFor(int $bookingId): bool
    {
        $nearestStart = $this->db->scalar(
            "SELECT MIN(scheduled_start) FROM jobs
             WHERE booking_id = :b AND scheduled_start IS NOT NULL AND status NOT IN ('cancelled', 'completed')",
            ['b' => $bookingId],
        );
        if ($nearestStart === null) {
            return true;
        }

        $deadlineHours = (int) ($this->db->scalar(
            "SELECT `value` FROM settings WHERE `key` = 'booking.self_service_deadline_hours'",
        ) ?? 48);
        $cutoff = (new \DateTimeImmutable((string) $nearestStart, new \DateTimeZone('UTC')))
            ->modify("-{$deadlineHours} hours");

        return Clock::nowUtc() < $cutoff;
    }

    /**
     * @param array<string, mixed> $booking
     */
    private function cancelBookingRow(array $booking, ?int $userId, string $note, bool $notify = true): void
    {
        if (in_array($booking['status'], ['cancelled', 'completed'], true)) {
            throw new HttpException(409, 'Cette réservation ne peut plus être annulée.');
        }

        $this->db->transaction(function (Database $db) use ($booking, $userId, $note): void {
            $db->run("UPDATE bookings SET status = 'cancelled' WHERE id = :id", ['id' => (int) $booking['id']]);
            $db->run("UPDATE jobs SET status = 'cancelled' WHERE booking_id = :id AND status NOT IN ('completed')", ['id' => (int) $booking['id']]);
            $db->insert('booking_status_history', [
                'booking_id' => (int) $booking['id'], 'old_status' => $booking['status'],
                'new_status' => 'cancelled', 'changed_by' => $userId, 'note' => $note,
            ]);
        });

        // Notification ici et nulle part ailleurs : les trois chemins
        // d'annulation (back-office, page client /rdv/{token}, API JSON)
        // convergent tous vers cette méthode. La déclencher dans les
        // contrôleurs revenait à l'oublier dans deux d'entre eux — c'était le
        // cas. Après la transaction : un envoi ne doit jamais retenir un
        // verrou. NotificationService::trigger() n'échoue pas bruyamment (un
        // envoi raté est journalisé en 'failed'), l'annulation reste acquise.
        // « RDV annulé, on annule tout » : tapis qui devaient partir avec lui,
        // utilisation du code promo.
        if (RugService::enabled($this->db) && $this->rugs() !== null) {
            $this->rugs()->cancelForVisit((int) $booking['id'], $userId);
        }
        (new CouponService($this->db))->releaseForBooking((int) $booking['id']);
        // Série de rendez-vous arrêtée : un seul e-mail pour toutes les dates.
        if ($notify) {
            $this->notifications->trigger('booking_cancelled', (int) $booking['id']);
        }
        // Les rappels déjà programmés sont écartés tout de suite (le cron le
        // ferait aussi, et l'envoi lui-même revérifie, mais autant ne rien
        // laisser traîner dans la file).
        $this->notifications->reconcileReminders((int) $booking['id']);
    }

    /**
     * Aligne le statut de la commande sur celui de ses rendez-vous.
     *
     * `bookings.status` n'était écrit qu'à `confirmed` (à la réservation) et
     * `cancelled` (à l'annulation) : aucune commande n'atteignait jamais
     * `completed`, alors que les jobs y passent bien. La facturation
     * automatique du cron, qui cible `status = 'completed'`, ne trouvait donc
     * jamais rien, et les rapports comptaient faux.
     *
     * Règle, en ignorant les rendez-vous annulés :
     *  - tous terminés            → commande terminée
     *  - au moins un en cours     → commande en cours
     *  - sinon                    → commande confirmée
     *
     * Une commande annulée n'est jamais touchée : son annulation est une
     * décision, pas un état dérivé. Chaque changement laisse une trace dans
     * `booking_status_history` — c'est elle que le cron lit pour appliquer son
     * délai de grâce avant facturation.
     */
    public function syncStatusFromJobs(int $bookingId, ?int $userId = null): void
    {
        $booking = $this->db->selectOne('SELECT id, status FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null || $booking['status'] === 'cancelled') {
            return;
        }

        $statuses = array_map(
            static fn (array $r): string => (string) $r['status'],
            $this->db->select(
                "SELECT status FROM jobs WHERE booking_id = :b AND status <> 'cancelled'",
                ['b' => $bookingId],
            ),
        );

        if ($statuses === []) {
            return; // tous les rendez-vous annulés : l'annulation gère ce cas.
        }

        // Une demande dont aucun rendez-vous n'est encore planifié reste en
        // attente : la « confirmer » reviendrait à promettre une date au client
        // alors que personne n'en a posé.
        if (array_diff($statuses, ['unscheduled']) === []) {
            return;
        }

        // Pas de array_all()/array_any() : elles n'existent qu'à partir de
        // PHP 8.4, alors que le projet cible 8.2 (et l'hébergement est en 8.2).
        $remaining = array_values(array_diff($statuses, ['completed']));
        $inProgress = array_intersect($statuses, ['en_route', 'in_progress']) !== [];

        $target = match (true) {
            $remaining === [] => 'completed',
            $inProgress => 'in_progress',
            default => 'confirmed',
        };

        if ($target === $booking['status']) {
            return;
        }

        $this->db->transaction(function (Database $db) use ($bookingId, $booking, $target, $userId): void {
            $db->run('UPDATE bookings SET status = :s WHERE id = :id', ['s' => $target, 'id' => $bookingId]);
            $db->insert('booking_status_history', [
                'booking_id' => $bookingId,
                'old_status' => $booking['status'],
                'new_status' => $target,
                'changed_by' => $userId,
                'note' => 'Statut déduit des rendez-vous',
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function findByManageToken(string $manageToken): array
    {
        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE manage_token = :t', ['t' => $manageToken]);
        if ($booking === null) {
            throw new NotFoundException('Réservation introuvable.');
        }

        return $booking;
    }

    /**
     * Vue complète d'une réservation (pour le lien de gestion client).
     *
     * @return array<string, mixed>
     */
    public function view(string $manageToken): array
    {
        $booking = $this->findByManageToken($manageToken);
        $items = $this->db->select('SELECT label_snapshot, mode, quantity, line_total_cents FROM booking_items WHERE booking_id = :b', ['b' => (int) $booking['id']]);
        $jobs = $this->db->select('SELECT id, mode, status, scheduled_start, arrival_from, arrival_to FROM jobs WHERE booking_id = :b', ['b' => (int) $booking['id']]);

        return [
            'reference' => $booking['reference'],
            'status' => $booking['status'],
            'payment_status' => $booking['payment_status'],
            'total_cents' => (int) $booking['total_cents'],
            'items' => $items,
            'jobs' => array_map(static fn (array $j): array => [
                'id' => (int) $j['id'],
                'mode' => $j['mode'],
                'status' => $j['status'],
                'scheduled_local' => $j['scheduled_start'] !== null
                    ? Clock::format(new \DateTimeImmutable((string) $j['scheduled_start'], new \DateTimeZone('UTC')), 'd/m/Y H:i')
                    : null,
            ], $jobs),
        ];
    }

    // --- Helpers internes ------------------------------------------------------

    /**
     * Une commande porte un mode unique : domicile OU atelier, jamais les deux.
     *
     * Les jobs sont découpés par mode (insertItemsAndJobs) alors que le tunnel
     * ne fait choisir qu'un seul créneau : un panier mixte produirait un second
     * rendez-vous jamais planifié. La règle est donc structurelle, pas
     * cosmétique — c'est elle qui garantit « une commande = un rendez-vous ».
     *
     * @param list<array<string, mixed>> $lines
     */
    private static function assertSingleMode(array $lines): void
    {
        $modes = array_unique(array_map(static fn (array $l): string => (string) ($l['mode'] ?? 'onsite'), $lines));

        if (count($modes) > 1) {
            throw new HttpException(
                422,
                'Une même commande ne peut pas mélanger une prestation à domicile et une prestation en atelier. '
                . 'Terminez cette commande, puis passez-en une seconde pour l\'autre formule.',
            );
        }
    }

    /**
     * Exige les coordonnées et l'adresse sans lesquelles l'intervention ne
     * peut pas se faire.
     *
     * Les clés d'erreur sont préfixées `customer.` / `address.` : le widget
     * les utilise telles quelles pour afficher le message SOUS le champ fautif
     * (ValidationException → réponse 422 avec `fields`).
     *
     * Le téléphone est requis : tout le tunnel promet un SMS au départ du
     * technicien. L'e-mail est validé au format, car il porte aussi le lien de
     * gestion — seul moyen pour le client de replanifier ou d'annuler : une
     * faute de frappe lui coupe l'accès à sa propre réservation.
     *
     * @param array<string, mixed> $customer
     * @param array<string, mixed> $address
     * @param list<array<string, mixed>> $lines
     */
    private static function assertCustomerAndAddress(array $customer, array $address, array $lines): void
    {
        $value = static fn (array $bag, string $key): string => trim((string) ($bag[$key] ?? ''));
        $errors = [];

        foreach (['first_name' => 'Indiquez votre prénom.', 'last_name' => 'Indiquez votre nom.'] as $key => $message) {
            if ($value($customer, $key) === '') {
                $errors['customer.' . $key] = $message;
            }
        }

        $email = $value($customer, 'email');
        if ($email === '') {
            $errors['customer.email'] = 'Indiquez votre e-mail.';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['customer.email'] = 'Cette adresse e-mail semble incorrecte.';
        }

        // Au moins 8 chiffres : accepte les formats belges et internationaux
        // (espaces, points, barres, préfixe +) sans imposer une écriture.
        $phone = $value($customer, 'phone');
        if ($phone === '') {
            $errors['customer.phone'] = 'Indiquez un téléphone : le technicien vous prévient par SMS.';
        } elseif (strlen((string) preg_replace('/\D+/', '', $phone)) < 8) {
            $errors['customer.phone'] = 'Ce numéro semble incomplet.';
        }

        // Adresse exigée seulement si une prestation se fait à domicile.
        $hasOnsite = array_filter($lines, static fn (array $l): bool => ($l['mode'] ?? '') === 'onsite') !== [];
        if ($hasOnsite) {
            $required = [
                'street' => 'Indiquez la rue.',
                'number' => 'Indiquez le numéro.',
                'postal_code' => 'Indiquez le code postal.',
                'city' => 'Indiquez la ville.',
            ];
            foreach ($required as $key => $message) {
                if ($value($address, $key) === '') {
                    $errors['address.' . $key] = $message;
                }
            }
        }

        // Un lien dans le nom ou l'adresse serait repris dans nos e-mails et
        // SMS : technique classique d'hameçonnage par formulaire.
        $errors += \Keepnew\Security\AbuseGuard::linkErrors($customer, $address);

        if ($errors !== []) {
            throw new ValidationException($errors, 'Merci de corriger les champs signalés.');
        }
    }

    /**
     * Prestation sur mesure saisie au bureau : un nom, un prix TVA comprise et
     * une durée, pour cette commande seulement. Null pour une ligne du catalogue.
     *
     * @param array<string, mixed> $line custom, label, price_tvac_cents, duration_min, quantity?, utilities?
     * @return array{label:string, price_tvac:int, minutes:int, quantity:int, utilities:bool}|null
     */
    public static function customLine(array $line, string $mode): ?array
    {
        if (empty($line['custom'])) {
            return null;
        }

        return [
            'label' => mb_substr(trim((string) ($line['label'] ?? '')), 0, 160),
            'price_tvac' => max(0, (int) ($line['price_tvac_cents'] ?? 0)),
            'minutes' => max(0, min(24 * 60, (int) ($line['duration_min'] ?? 0))),
            'quantity' => max(1, min(99, (int) ($line['quantity'] ?? 1))),
            'utilities' => $mode === 'onsite' && !empty($line['utilities']),
        ];
    }

    /**
     * Durée et compétences d'une commande pas encore créée (aperçu des dates
     * d'un rendez-vous récurrent).
     *
     * @return array{mode:string, active:int, occupancy:int, location_id:?int, skills:list<int>}
     */
    public function workOf(array $lines, string $mode): array
    {
        $clean = [];
        $own = 0;
        foreach ($lines as $l) {
            $custom = self::customLine($l, $mode);
            if ($custom !== null) {
                $own += $custom['minutes'] * $custom['quantity'];
            } elseif ((int) ($l['service_id'] ?? 0) > 0) {
                $clean[] = [
                    'service_id' => (int) $l['service_id'], 'mode' => $mode,
                    'variant_id' => !empty($l['variant_id']) ? (int) $l['variant_id'] : null,
                    'quantity' => max(1, min(99, (int) ($l['quantity'] ?? 1))),
                ];
            }
        }
        $d = $this->jobDurations($clean)[$mode] ?? ['active' => $own > 0 ? 0 : 60, 'occupancy' => $own > 0 ? 0 : 60, 'skills' => []];
        $d['active'] += $own;
        $d['occupancy'] += $own;

        return ['mode' => $mode, 'location_id' => null, 'skills' => array_map('intval', $d['skills'])] + $d;
    }

    /**
     * Durées active/occupation par mode, agrégées depuis les lignes.
     *
     * @param list<array<string, mixed>> $lines
     * @return array<string, array{active:int, occupancy:int, skills:list<int>}>
     */
    private function jobDurations(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $mode = (string) $line['mode'];
            $serviceId = (int) $line['service_id'];
            $variantId = $line['variant_id'] ?? null;
            $modeRow = $this->catalog->serviceMode($serviceId, $mode);
            $service = $this->catalog->findService($serviceId);
            $active = $modeRow !== null && $modeRow['active_duration_min'] !== null
                ? (int) $modeRow['active_duration_min']
                : (int) ($service['base_duration_min'] ?? 60);
            if ($variantId !== null) {
                $variant = $this->catalog->findVariant((int) $variantId);
                // Une durée forcée REMPLACE la base, comme dans PriceCalculator
                // — qui sert au calcul des créneaux. Ici, elle était ignorée :
                // la disponibilité vérifiait 2 h libres pour un canapé 4 places,
                // mais le rendez-vous n'en bloquait qu'1 h 30, et la
                // demi-heure restante pouvait être revendue à un autre client.
                if ($variant !== null) {
                    $active = $variant['duration_override_min'] !== null
                        ? (int) $variant['duration_override_min']
                        : $active + (int) $variant['duration_delta_min'];
                }
            }
            $active *= max(1, (int) ($line['quantity'] ?? 1));
            $occupancy = $modeRow !== null && $modeRow['occupancy_duration_min'] !== null
                ? (int) $modeRow['occupancy_duration_min']
                : $active;

            $out[$mode] ??= ['active' => 0, 'occupancy' => 0, 'skills' => []];
            $out[$mode]['active'] += $active;
            $out[$mode]['occupancy'] += max($occupancy, $active);
            foreach ($this->catalog->serviceSkillIds($serviceId) as $sk) {
                if (!in_array($sk, $out[$mode]['skills'], true)) {
                    $out[$mode]['skills'][] = $sk;
                }
            }
        }

        return $out;
    }

    /**
     * Le panier contient-il une prestation sur devis (`booking_mode = request`) ?
     *
     * @param list<array<string, mixed>> $lines
     */
    public function requiresQuote(array $lines): bool
    {
        $ids = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['service_id'], $lines)));
        if ($ids === []) {
            return false;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));

        return (int) $this->db->scalar(
            "SELECT COUNT(*) FROM services WHERE booking_mode = 'request' AND id IN ({$in})",
            $ids,
        ) > 0;
    }

    /**
     * @param array<string, mixed> $customer
     */
    private function findOrCreateCustomer(Database $db, array $customer): int
    {
        $email = (string) ($customer['email'] ?? '');
        $existing = $email !== '' ? $db->selectOne('SELECT id FROM customers WHERE email = :e', ['e' => $email]) : null;
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        return $db->insert('customers', [
            'type' => ($customer['type'] ?? 'b2c') === 'b2b' ? 'b2b' : 'b2c',
            'first_name' => $customer['first_name'] ?? null,
            'last_name' => $customer['last_name'] ?? null,
            'company_name' => $customer['company_name'] ?? null,
            'vat_number' => $customer['vat_number'] ?? null,
            'email' => $email,
            'phone' => $customer['phone'] ?? null,
        ]);
    }

    /**
     * @param array<string, mixed> $address
     */
    private function createAddress(Database $db, int $customerId, array $address): int
    {
        return $db->insert('addresses', [
            'customer_id' => $customerId,
            'street' => $address['street'] ?? '',
            'number' => $address['number'] ?? null,
            'postal_code' => $address['postal_code'] ?? '',
            'city' => $address['city'] ?? '',
            'lat' => $address['lat'] ?? null,
            'lng' => $address['lng'] ?? null,
            'access_notes' => $address['access_notes'] ?? null,
        ]);
    }

    private function insertBooking(Database $db, int $customerId, ?int $addressId, ?int $cartId, CartQuote $quote, string $status, ?int $couponId = null): int
    {
        $terms = $db->scalar('SELECT id FROM terms_versions WHERE is_current = 1 LIMIT 1');
        // Montants dus au passage : sans les tapis, payés au retour.
        $due = $quote->dueNow();
        $couponCols = SchemaStatus::hasColumn($db, 'bookings', 'coupon_discount_cents')
            ? ['coupon_id' => $couponId, 'coupon_discount_cents' => $due['coupon']]
            : [];

        return $db->insert('bookings', $couponCols + [
            'reference' => 'TMP-' . bin2hex(random_bytes(6)),
            'customer_id' => $customerId,
            'address_id' => $addressId,
            'source_cart_id' => $cartId,
            'booking_mode' => 'instant',
            'status' => $status,
            'payment_status' => 'not_required',
            'subtotal_cents' => $due['subtotal'],
            'discount_cents' => $due['discount'],
            'travel_surcharge_cents' => $quote->travelSurchargeCents,
            'vat_cents' => $due['vat'],
            'total_cents' => $due['total'],
            'vat_rate_bp' => $quote->vatRateBp,
            'terms_version_id' => $terms !== null ? (int) $terms : null,
            'total_duration_min' => $quote->totalActiveDurationMin,
            'manage_token' => bin2hex(random_bytes(24)),
        ]);
    }

    /**
     * Crée les lignes de commande et les jobs (un par mode présent), et relie
     * chaque ligne à son job.
     *
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed> $slots
     * @param array<string, array{active:int, occupancy:int, skills:list<int>}> $jobDurations
     */
    private function insertItemsAndJobs(Database $db, int $bookingId, ?int $addressId, array $lines, array $slots, array $jobDurations): void
    {
        // Crée un job par mode.
        $jobIdByMode = [];
        foreach ($jobDurations as $mode => $dur) {
            $scheduled = $slots[$mode] ?? null;
            $start = $scheduled['start_utc'] ?? null;
            $active = $dur['active'];
            $occupancy = $mode === 'workshop' ? max($dur['occupancy'], $active) : $active;

            $scheduledStart = $start;
            $scheduledEnd = null;
            $arrivalFrom = null;
            $arrivalTo = null;
            if ($start !== null) {
                $startDt = new \DateTimeImmutable($start, new \DateTimeZone('UTC'));
                $scheduledEnd = $startDt->modify('+' . ($mode === 'workshop' ? $occupancy : $active) . ' minutes')->format('Y-m-d H:i:s');
                $arrivalFrom = $start;
                $arrivalTo = $startDt->modify('+120 minutes')->format('Y-m-d H:i:s');
            }

            $jobIdByMode[$mode] = $db->insert('jobs', [
                'booking_id' => $bookingId,
                'mode' => $mode,
                'location_id' => $mode === 'workshop' ? ($this->defaultWorkshopId($db)) : null,
                'bay_id' => $scheduled['bay_id'] ?? null,
                'technician_id' => $scheduled['technician_id'] ?? null,
                'address_id' => $mode === 'onsite' ? $addressId : null,
                'scheduled_start' => $scheduledStart,
                'scheduled_end' => $scheduledEnd,
                'arrival_from' => $arrivalFrom,
                'arrival_to' => $arrivalTo,
                'active_duration_min' => $active,
                'occupancy_duration_min' => $occupancy,
                'status' => $start !== null ? 'scheduled' : 'unscheduled',
            ]);
        }

        // Crée les lignes, reliées à leur job de mode.
        foreach ($lines as $line) {
            $mode = (string) $line['mode'];
            $serviceId = (int) $line['service_id'];
            $variantId = $line['variant_id'] ?? null;
            $quantity = max(1, (int) ($line['quantity'] ?? 1));
            $service = $this->catalog->findService($serviceId);
            $modeRow = $this->catalog->serviceMode($serviceId, $mode);
            $unitPrice = $modeRow !== null && $modeRow['price_cents'] !== null ? (int) $modeRow['price_cents'] : (int) ($service['base_price_cents'] ?? 0);
            $variantLabel = null;
            if ($variantId !== null) {
                $variant = $this->catalog->findVariant((int) $variantId);
                if ($variant !== null) {
                    $unitPrice += (int) $variant['price_delta_cents'];
                    $variantLabel = $variant['label'];
                }
            }
            $extraTotal = 0;
            $available = [];
            foreach ($this->catalog->serviceExtras($serviceId) as $se) {
                $available[(int) $se['extra_id']] = $se;
            }
            $itemId = $db->insert('booking_items', [
                'booking_id' => $bookingId,
                'job_id' => $jobIdByMode[$mode] ?? null,
                'service_id' => $serviceId,
                'variant_id' => $variantId,
                'mode' => $mode,
                'quantity' => $quantity,
                'unit_price_cents' => $unitPrice,
                'unit_duration_min' => 0,
                'line_total_cents' => 0, // renseigné après extras
                'label_snapshot' => ($service['name'] ?? 'Prestation') . ($variantLabel !== null ? ' — ' . $variantLabel : ''),
            ]);
            foreach ((array) ($line['extra_ids'] ?? []) as $extraId) {
                $extraId = (int) $extraId;
                if (isset($available[$extraId])) {
                    $se = $available[$extraId];
                    $extraTotal += (int) $se['eff_price_cents'];
                    $db->insert('booking_item_extras', [
                        'booking_item_id' => $itemId,
                        'extra_id' => $extraId,
                        'unit_price_cents' => (int) $se['eff_price_cents'],
                        'label_snapshot' => $se['label'],
                    ]);
                }
            }
            $db->run('UPDATE booking_items SET line_total_cents = :t WHERE id = :id', [
                't' => ($unitPrice + $extraTotal) * $quantity,
                'id' => $itemId,
            ]);
        }
    }

    private function defaultWorkshopId(Database $db): ?int
    {
        $id = $db->scalar('SELECT id FROM locations WHERE is_active = 1 ORDER BY sort_order LIMIT 1');

        return $id !== null ? (int) $id : null;
    }

    /**
     * @param array<string, mixed> $answers
     */
    /**
     * @param array<string, int> $fieldIdByKey
     */
    private function insertAnswers(Database $db, int $bookingId, array $answers, array $fieldIdByKey = []): void
    {
        foreach ($answers as $key => $value) {
            $db->insert('booking_answers', [
                'booking_id' => $bookingId,
                'field_id' => $fieldIdByKey[(string) $key] ?? null,
                'field_key' => (string) $key,
                'value_text' => is_scalar($value) ? (string) $value : null,
                'value_json' => is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : null,
            ]);
        }
    }

    private function reference(Database $db, int $bookingId): string
    {
        $year = (int) Clock::nowUtc()->format('Y');
        $reference = sprintf('KN-%d-%06d', $year, $bookingId);
        $db->run('UPDATE bookings SET reference = :r WHERE id = :id', ['r' => $reference, 'id' => $bookingId]);

        return $reference;
    }
}

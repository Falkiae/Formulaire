<?php

declare(strict_types=1);

namespace Keepnew\Security;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Support\Clock;

/**
 * Garde-fous contre l'usage abusif du formulaire public de réservation :
 *  - robots trop rapides (piège au temps sur l'âge du panier) ;
 *  - réservations en rafale (par adresse IP, par e-mail ou téléphone) ;
 *  - liens glissés dans le nom ou l'adresse (repris dans nos e-mails) ;
 *  - relances de panier répétées vers la même personne.
 *
 * Les compteurs utilisent la table `rate_limits` (seau + fenêtre d'une
 * heure) : pas de nouvelle table, et le ménage est fait par le cron.
 */
final class AbuseGuard
{
    /** Délai minimal entre la création du panier et l'envoi de la réservation. */
    public const MIN_CART_SECONDS = 20;
    /** Réservations en ligne au plus, sur 24 h, pour un même e-mail ou téléphone. */
    public const MAX_PER_CONTACT_DAY = 3;
    /** Réservations en ligne au plus, sur 24 h, depuis une même adresse IP. */
    public const MAX_PER_IP_DAY = 10;
    /** Une seule relance de panier par personne sur cette durée. */
    public const REMINDER_COOLDOWN_DAYS = 7;

    public const LINK_MESSAGE = 'Ce champ ne peut pas contenir de lien ni d\'adresse web.';
    public const LIMIT_MESSAGE = 'Vous avez déjà effectué plusieurs réservations aujourd\'hui. '
        . 'Pour en ajouter une, appelez-nous ou écrivez-nous : nous nous en occupons volontiers.';
    public const TOO_FAST_MESSAGE = 'Votre réservation est partie un peu trop vite. '
        . 'Vérifiez vos informations puis cliquez à nouveau sur le bouton dans quelques secondes.';

    /** Réglage : adresses IP et e-mails de test, un par ligne, sans plafond. */
    public const WHITELIST_KEY = 'security.test_whitelist';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Vrai si l'adresse IP ou l'e-mail figure dans la liste de test des
     * Réglages : ni délai minimum, ni plafond sur 24 h.
     */
    public function isTester(string $ip, string $email): bool
    {
        $raw = (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => self::WHITELIST_KEY]) ?? '');
        if (trim($raw) === '') {
            return false;
        }
        $email = mb_strtolower(trim($email));
        foreach (preg_split('/[\s,;]+/', mb_strtolower($raw)) ?: [] as $entry) {
            if ($entry !== '' && ($entry === $ip || ($email !== '' && $entry === $email))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vrai si le texte contient un lien ou une adresse web : « http:// »,
     * « www. », un lien façon [texte](adresse), une balise, ou un nom de
     * domaine courant (exemple.com, bit.ly…). Les domaines .be et .fr sont
     * laissés de côté : trop de faux positifs possibles dans une adresse.
     */
    public static function hasLink(?string $text): bool
    {
        $text = (string) $text;
        if ($text === '') {
            return false;
        }

        return preg_match(
            '~(?:https?:|ftp:)?//\S|\bwww\.|\]\s*\(|<\s*a[\s>]|\b[\p{L}0-9-]{2,}\.(?:com|net|org|info|biz|io|co|xyz|top|link|click|site|online|shop|store|app|ly|me|ru|cn|tk|ml|ga|cf|gq|live|club|vip|win|bid|loan|work|icu|cyou|buzz|rest|sbs|cfd)\b~iu',
            $text,
        ) === 1;
    }

    /**
     * Champs du client et de l'adresse qui contiennent un lien, clé
     * « customer.first_name » => message, prêts pour une ValidationException.
     *
     * @param array<string, mixed> $customer
     * @param array<string, mixed> $address
     * @return array<string, string>
     */
    public static function linkErrors(array $customer, array $address): array
    {
        $errors = [];
        foreach (['first_name', 'last_name', 'company_name'] as $key) {
            if (is_scalar($customer[$key] ?? null) && self::hasLink((string) $customer[$key])) {
                $errors['customer.' . $key] = self::LINK_MESSAGE;
            }
        }
        foreach (['street', 'number', 'box', 'city', 'line2'] as $key) {
            if (is_scalar($address[$key] ?? null) && self::hasLink((string) $address[$key])) {
                $errors['address.' . $key] = self::LINK_MESSAGE;
            }
        }

        return $errors;
    }

    /**
     * Refuse une réservation envoyée trop vite après la création du panier
     * (un humain met bien plus de 20 secondes à choisir et remplir).
     */
    public function assertNotTooFast(string $cartToken): void
    {
        // Calcul fait par la base (created_at et NOW() dans le même fuseau).
        $age = $cartToken === '' ? null : $this->db->scalar(
            'SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) FROM carts WHERE token = :t',
            ['t' => $cartToken],
        );
        if ($age === null || $age === false) {
            return; // panier inconnu : le service le refusera avec le bon message
        }
        if ((int) $age < self::MIN_CART_SECONDS) {
            throw new HttpException(429, self::TOO_FAST_MESSAGE);
        }
    }

    /**
     * Refuse une nouvelle réservation en ligne au-delà des plafonds sur 24 h :
     * par adresse IP, puis par e-mail ou téléphone du client.
     */
    public function assertBookingAllowed(string $ip, string $email, string $phone, ?\DateTimeImmutable $now = null): void
    {
        $now ??= Clock::nowUtc();
        if ($ip !== '' && $this->count('booking_ip:' . $ip, 24, $now) >= self::MAX_PER_IP_DAY) {
            throw new HttpException(429, self::LIMIT_MESSAGE);
        }
        if ($this->recentBookingsFor($email, $phone) >= self::MAX_PER_CONTACT_DAY) {
            throw new HttpException(429, self::LIMIT_MESSAGE);
        }
    }

    /** Note une réservation en ligne réussie pour cette adresse IP. */
    public function recordBooking(string $ip, ?\DateTimeImmutable $now = null): void
    {
        if ($ip !== '') {
            $this->hit('booking_ip:' . $ip, $now ?? Clock::nowUtc());
        }
    }

    /**
     * Vrai si cette personne (e-mail ou téléphone) a déjà reçu une relance de
     * panier dans les 7 derniers jours.
     */
    public function recentlyReminded(?string $email, ?string $phone, ?\DateTimeImmutable $now = null): bool
    {
        $now ??= Clock::nowUtc();
        foreach (self::contactKeys($email, $phone) as $key) {
            if ($this->count('cart_reminded:' . $key, 24 * self::REMINDER_COOLDOWN_DAYS, $now) > 0) {
                return true;
            }
        }

        return false;
    }

    /** Note qu'une relance de panier est partie vers cette personne. */
    public function markReminded(?string $email, ?string $phone, ?\DateTimeImmutable $now = null): void
    {
        $now ??= Clock::nowUtc();
        foreach (self::contactKeys($email, $phone) as $key) {
            $this->hit('cart_reminded:' . $key, $now);
        }
    }

    /** Efface les compteurs de plus de 8 jours (appelé par le cron). */
    public static function prune(Database $db, ?\DateTimeImmutable $now = null): int
    {
        $now ??= Clock::nowUtc();
        $before = (int) $db->scalar('SELECT COUNT(*) FROM rate_limits');
        $db->run(
            'DELETE FROM rate_limits WHERE window_start < :d',
            ['d' => $now->modify('-8 days')->format('Y-m-d H:i:s')],
        );

        return $before - (int) $db->scalar('SELECT COUNT(*) FROM rate_limits');
    }

    /**
     * Réservations et commandes de tapis passées en ligne sur 24 h par la
     * même personne (même e-mail, ou même numéro sur ses 9 derniers chiffres).
     */
    private function recentBookingsFor(string $email, string $phone): int
    {
        $email = mb_strtolower(trim($email));
        $digits = self::phoneKey($phone);
        if ($email === '' && $digits === null) {
            return 0;
        }
        $rows = array_merge(
            $this->db->select(
                'SELECT c.email, c.phone FROM bookings b JOIN customers c ON c.id = b.customer_id
                  WHERE b.source_cart_id IS NOT NULL AND b.created_at >= NOW() - INTERVAL 24 HOUR',
            ),
            $this->db->select(
                "SELECT c.email, c.phone FROM rug_orders r JOIN customers c ON c.id = r.customer_id
                  WHERE r.source = 'site' AND r.booking_id IS NULL AND r.created_at >= NOW() - INTERVAL 24 HOUR",
            ),
        );
        $n = 0;
        foreach ($rows as $row) {
            if (($email !== '' && mb_strtolower(trim((string) $row['email'])) === $email)
                || ($digits !== null && self::phoneKey((string) $row['phone']) === $digits)) {
                $n++;
            }
        }

        return $n;
    }

    /** @return list<string> empreintes (sans donnée en clair) de l'e-mail et du téléphone */
    private static function contactKeys(?string $email, ?string $phone): array
    {
        $keys = [];
        $email = mb_strtolower(trim((string) $email));
        if ($email !== '') {
            $keys[] = 'e' . substr(hash('sha256', 'kn|' . $email), 0, 40);
        }
        $digits = self::phoneKey((string) $phone);
        if ($digits !== null) {
            $keys[] = 'p' . substr(hash('sha256', 'kn|' . $digits), 0, 40);
        }

        return $keys;
    }

    /** 9 derniers chiffres du numéro (indépendant de +32, 0032 ou 0). */
    private static function phoneKey(string $phone): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        return strlen($digits) >= 8 ? substr($digits, -9) : null;
    }

    private function hit(string $bucket, \DateTimeImmutable $now): void
    {
        $this->db->run(
            'INSERT INTO rate_limits (bucket, hits, window_start) VALUES (:b, 1, :w)
             ON DUPLICATE KEY UPDATE hits = hits + 1',
            ['b' => mb_substr($bucket, 0, 120), 'w' => $now->format('Y-m-d H:00:00')],
        );
    }

    private function count(string $bucket, int $hours, \DateTimeImmutable $now): int
    {
        return (int) $this->db->scalar(
            'SELECT COALESCE(SUM(hits), 0) FROM rate_limits WHERE bucket = :b AND window_start >= :s',
            ['b' => mb_substr($bucket, 0, 120), 's' => $now->modify('-' . $hours . ' hours')->format('Y-m-d H:00:00')],
        );
    }
}

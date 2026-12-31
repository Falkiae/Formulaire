<?php

declare(strict_types=1);

namespace Keepnew\Funnel;

use Keepnew\Core\Database;
use Keepnew\Geo\PostalNames;
use Keepnew\Support\Clock;

/**
 * Note jusqu'où vont les visiteurs dans le formulaire (Finances → Parcours).
 *
 * Rien ne permet de retrouver quelqu'un : pas de cookie, pas de nom, pas
 * d'adresse IP, pas d'heure. La clé qui relie les étapes d'une même ouverture
 * vit dans la page et disparaît de la base le lendemain.
 *
 * Ces chiffres ne doivent jamais gêner une réservation : toute erreur est
 * avalée (table absente, base occupée…).
 */
final class FunnelRecorder
{
    /** Étapes du formulaire, dans l'ordre. 7 = confirmé, noté par le serveur seul. */
    public const STEPS = ['where' => 1, 'what' => 2, 'details' => 3, 'slot' => 4, 'contact' => 5, 'recap' => 6];
    public const DONE = 7;

    public const SOURCES = ['google-ads', 'google', 'meta', 'mails', 'autres', 'direct'];
    private const DEVICES = ['phone', 'desktop'];

    private const BOTS = '~bot|crawl|spider|slurp|headless|lighthouse|pagespeed|gtmetrix|pingdom|monitor|preview|facebookexternalhit|wget|curl|python|okhttp~i';

    public function __construct(private readonly Database $db)
    {
    }

    /** Robot, moteur de recherche ou outil de mesure : ce n'est pas un visiteur. */
    public static function isBot(?string $userAgent): bool
    {
        $agent = trim((string) $userAgent);

        return $agent === '' || preg_match(self::BOTS, $agent) === 1;
    }

    /**
     * Où en est cette ouverture du formulaire. Le formulaire n'envoie que ce
     * qu'il sait : une valeur absente garde ce qui était noté.
     *
     * @param array<string, mixed> $in
     */
    public function form(array $in, ?\DateTimeImmutable $now = null): void
    {
        $key = self::key($in['k'] ?? null);
        $step = self::STEPS[is_string($in['step'] ?? null) ? $in['step'] : ''] ?? null;
        if ($key === null || $step === null) {
            return;
        }
        $set = ['step' => $step];
        if (array_key_exists('out', $in)) {
            $postal = is_scalar($in['out']) ? (string) $in['out'] : '';
            // Un code qui n'existe pas est une faute de frappe, pas une demande.
            $set['out_postal'] = PostalNames::of($postal) !== null ? $postal : null;
        }
        foreach (['util' => 'no_utilities', 'cart' => 'in_cart', 'cerr' => 'contact_error', 'serr' => 'submit_error'] as $from => $column) {
            if (array_key_exists($from, $in)) {
                $set[$column] = (int) (bool) $in[$from];
            }
        }
        if (in_array($in['slots'] ?? null, ['some', 'none'], true)) {
            $set['slots'] = $in['slots'];
        }
        if (is_int($in['first'] ?? null) && $in['first'] >= 0 && $in['first'] <= 400) {
            $set['first_slot_days'] = $in['first'];
        }
        if (is_int($in['cat'] ?? null) && $in['cat'] > 0) {
            $set['category_id'] = $in['cat'];
        }

        $row = $set + [
            'visit_key' => $key,
            'day' => self::day($now),
            'device' => self::device($in['d'] ?? null),
            'source' => self::source($in['s'] ?? null),
            'page' => self::page($in['p'] ?? null),
        ];
        $update = [];
        foreach (array_keys($set) as $column) {
            $update[] = match ($column) {
                // On garde l'étape la plus loin, et le premier créneau proposé ;
                // un seul mois avec des créneaux suffit pour en avoir vu.
                'step' => 'step = GREATEST(step, VALUES(step))',
                'slots' => "slots = IF(slots = 'some', slots, VALUES(slots))",
                'first_slot_days' => 'first_slot_days = COALESCE(first_slot_days, VALUES(first_slot_days))',
                default => "{$column} = VALUES({$column})",
            };
        }
        $this->quietly(fn () => $this->db->run(
            'INSERT INTO funnel_visits (' . implode(', ', array_keys($row)) . ')
             VALUES (:' . implode(', :', array_keys($row)) . ')
             ON DUPLICATE KEY UPDATE ' . implode(', ', $update),
            $row,
        ));
    }

    /**
     * Une visite du site de plus.
     *
     * @param array<string, mixed> $in
     */
    public function visit(array $in, ?\DateTimeImmutable $now = null): void
    {
        $this->quietly(fn () => $this->db->run(
            'INSERT INTO site_visits (day, device, source, visits) VALUES (:day, :device, :source, 1)
             ON DUPLICATE KEY UPDATE visits = visits + 1',
            ['day' => self::day($now), 'device' => self::device($in['d'] ?? null), 'source' => self::source($in['s'] ?? null)],
        ));
    }

    /**
     * La réservation (ou la demande de devis) est faite. Seulement si cette
     * ouverture est connue : un membre de l'équipe ou un robot ne l'est pas.
     *
     * @param list<int> $bookingIds
     */
    public function booked(mixed $visitKey, array $bookingIds, bool $isQuote): void
    {
        $key = self::key($visitKey);
        if ($key === null || $bookingIds === []) {
            return;
        }
        $this->quietly(function () use ($key, $bookingIds, $isQuote): void {
            $in = implode(',', array_map('intval', $bookingIds));
            // Les tapis emportés pendant le rendez-vous se paient au retour :
            // ils font partie de ce que le client vient de réserver.
            $cents = (int) $this->db->scalar("SELECT COALESCE(SUM(total_cents), 0) FROM bookings WHERE id IN ({$in})")
                + (int) $this->db->scalar("SELECT COALESCE(SUM(total_cents), 0) FROM rug_orders WHERE visit_booking_id IN ({$in})");
            $this->finish($key, $isQuote ? 'quote' : 'booking', $cents);
        });
    }

    /** Commande de tapis seuls, enlevés en tournée ou déposés à l'atelier. */
    public function rugOrdered(mixed $visitKey, int $cents): void
    {
        $key = self::key($visitKey);
        if ($key !== null) {
            $this->quietly(fn () => $this->finish($key, 'booking', $cents));
        }
    }

    /** Le lendemain, plus rien ne relie une ligne à la page qui l'a envoyée. */
    public function forgetKeys(?\DateTimeImmutable $now = null): int
    {
        return $this->db->run(
            'UPDATE funnel_visits SET visit_key = NULL WHERE visit_key IS NOT NULL AND day < :d',
            ['d' => Clock::toDisplay($now ?? Clock::nowUtc())->modify('-1 day')->format('Y-m-d')],
        )->rowCount();
    }

    private function finish(string $key, string $outcome, int $cents): void
    {
        $this->db->run(
            'UPDATE funnel_visits SET step = ' . self::DONE . ', outcome = :o, total_cents = :c WHERE visit_key = :k',
            ['o' => $outcome, 'c' => $cents, 'k' => $key],
        );
    }

    private function quietly(callable $write): void
    {
        try {
            $write();
        } catch (\Throwable $e) {
            error_log('[parcours] ' . $e->getMessage());
        }
    }

    private static function day(?\DateTimeImmutable $now): string
    {
        return Clock::toDisplay($now ?? Clock::nowUtc())->format('Y-m-d');
    }

    private static function key(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-f0-9]{32}$/', $value) === 1 ? $value : null;
    }

    private static function device(mixed $value): string
    {
        return in_array($value, self::DEVICES, true) ? $value : 'desktop';
    }

    private static function source(mixed $value): string
    {
        return in_array($value, self::SOURCES, true) ? $value : 'direct';
    }

    private static function page(mixed $value): string
    {
        return is_string($value) && preg_match('~^/[a-z0-9/_-]{0,79}$~', $value) === 1 ? $value : '';
    }
}

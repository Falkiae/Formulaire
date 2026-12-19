<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Config;
use Keepnew\Core\Database;

/**
 * Liens courts des SMS : « rdv.keepnew.be/7KQ2M » au lieu d'une adresse de
 * plus de 80 caractères. Un SMS dépasse 160 caractères (et coûte double) dès
 * que le lien est long.
 *
 * Domaine : réglage `company.short_link_base` (ex. « rdv.keepnew.be », un
 * sous-domaine qui pointe vers l'application). Vide : l'adresse de
 * l'application suivie de « /r » (ex. « reservation.keepnew.be/r/7KQ2M »).
 *
 * Un même lien est réutilisé (même type, même commande, même client, même
 * code promo) : le client garde le même lien d'un message à l'autre.
 */
final class ShortLinks
{
    public const MANAGE = 'manage';
    public const REBOOK = 'rebook';
    public const UNSUBSCRIBE = 'unsubscribe';
    public const RUG = 'rug';

    /** Sans 0/O, 1/I/L : lisible à l'oral et sans confusion. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const LENGTH = 5;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {
    }

    public function code(string $kind, ?int $bookingId, ?int $customerId = null, ?string $coupon = null): string
    {
        $coupon = $coupon !== null && trim($coupon) !== '' ? trim($coupon) : null;
        $existing = $this->db->scalar(
            'SELECT code FROM short_links
              WHERE kind = :k AND booking_id <=> :b AND customer_id <=> :c AND coupon_code <=> :cp
              ORDER BY id LIMIT 1',
            ['k' => $kind, 'b' => $bookingId, 'c' => $customerId, 'cp' => $coupon],
        );
        if ($existing !== null) {
            return (string) $existing;
        }

        return $this->insertCode([
            'kind' => $kind,
            'booking_id' => $bookingId,
            'customer_id' => $customerId,
            'coupon_code' => $coupon,
        ]);
    }

    /** Lien court vers un autre objet que la réservation (commande tapis…). */
    public function refCode(string $kind, int $refId): string
    {
        $existing = $this->db->scalar(
            'SELECT code FROM short_links WHERE kind = :k AND ref_id = :r ORDER BY id LIMIT 1',
            ['k' => $kind, 'r' => $refId],
        );
        if ($existing !== null) {
            return (string) $existing;
        }

        return $this->insertCode(['kind' => $kind, 'ref_id' => $refId]);
    }

    /** @param array<string, mixed> $data */
    private function insertCode(array $data): string
    {
        for ($try = 0; $try < 20; $try++) {
            $code = '';
            for ($i = 0; $i < self::LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            try {
                $this->db->insert('short_links', ['code' => $code] + $data);

                return $code;
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                // Code déjà pris : on en tire un autre.
            }
        }
        throw new \RuntimeException('Impossible de créer un lien court.');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if (preg_match('/^[A-Z0-9]{4,12}$/', $code) !== 1) {
            return null;
        }
        $row = $this->db->selectOne('SELECT * FROM short_links WHERE code = :c', ['c' => $code]);
        if ($row !== null) {
            $this->db->run('UPDATE short_links SET hits = hits + 1 WHERE id = :id', ['id' => (int) $row['id']]);
        }

        return $row;
    }

    /** « rdv.keepnew.be/7KQ2M » : à écrire dans un SMS (sans https://). */
    public function display(string $code): string
    {
        return $this->base() . '/' . $code;
    }

    /** Adresse complète, pour un e-mail ou une redirection. */
    public function url(string $code): string
    {
        return $this->scheme() . '://' . $this->display($code);
    }

    public function base(): string
    {
        $custom = $this->customBase();
        if ($custom !== '') {
            return $custom;
        }
        $app = (string) $this->config->get('app.url', '');

        return rtrim((string) preg_replace('#^https?://#i', '', $app), '/') . '/r';
    }

    private function scheme(): string
    {
        if ($this->customBase() !== '') {
            return 'https';
        }

        return str_starts_with(strtolower((string) $this->config->get('app.url', '')), 'http://') ? 'http' : 'https';
    }

    private function customBase(): string
    {
        $value = (string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.short_link_base'") ?? '');

        return rtrim((string) preg_replace('#^https?://#i', '', trim($value)), '/');
    }
}

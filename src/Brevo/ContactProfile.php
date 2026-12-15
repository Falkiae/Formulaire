<?php

declare(strict_types=1);

namespace Keepnew\Brevo;

use Keepnew\Core\Database;
use Keepnew\Support\Phone;

/**
 * Fiche d'un client telle qu'envoyée à Brevo : identité, historique,
 * dernière prestation par catégorie, date de la prochaine relance.
 *
 * Tout est recalculé depuis la base à chaque envoi (jamais incrémenté) : une
 * fiche Brevo ne peut pas dériver de la réalité, et rejouer une
 * synchronisation est sans risque.
 *
 * Les champs « par catégorie » (DERNIER_CANAPE, DERNIER_MATELAS…) viennent du
 * code CRM de chaque catégorie (service_categories.crm_code) : c'est ce qui
 * permet un segment « matelas nettoyé il y a plus de 11 mois ».
 */
final class ContactProfile
{
    /** Champs fixes créés dans Brevo par setup() : nom => type Brevo. */
    public const ATTRIBUTES = [
        'KEEPNEW_ID' => 'text',
        'TYPE_CLIENT' => 'text',
        'SOCIETE' => 'text',
        'TVA' => 'text',
        'CODE_POSTAL' => 'text',
        'LOCALITE' => 'text',
        'PREMIERE_PRESTATION' => 'date',
        'DERNIERE_PRESTATION' => 'date',
        'PROCHAIN_RDV' => 'date',
        'DERNIERE_RESERVATION' => 'date',
        'NB_PRESTATIONS' => 'float',
        'CA_TOTAL' => 'float',
        'PANIER_MOYEN' => 'float',
        'DERNIERE_CATEGORIE' => 'text',
        'DERNIERE_FORMULE' => 'text',
        'DERNIER_MODE' => 'text',
        'STATUT_DERNIERE_COMMANDE' => 'text',
        'DEVIS_EN_ATTENTE' => 'boolean',
        'CODE_PROMO' => 'text',
        'SOURCE' => 'text',
        'AVIS_DEMANDE' => 'date',
        'PROCHAINE_RELANCE' => 'date',
    ];

    private const STATUS_LABELS = [
        'pending' => 'demande en attente', 'confirmed' => 'confirmée', 'in_progress' => 'en cours',
        'completed' => 'terminée', 'cancelled' => 'annulée', 'no_show' => 'client absent', 'draft' => 'brouillon',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Champs « dernière prestation » par catégorie : DERNIER_<CODE> => 'date'.
     *
     * @return array<string, string>
     */
    public function categoryAttributes(): array
    {
        $out = [];
        foreach ($this->categories() as $cat) {
            $out['DERNIER_' . $cat['code']] = 'date';
        }

        return $out;
    }

    /**
     * Code CRM de chaque catégorie (crm_code, ou dérivé du slug).
     *
     * @return array<int, array{id:int, code:string, name:string, rebook:?int}>
     */
    public function categories(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT id, slug, name, crm_code, rebook_after_days FROM service_categories ORDER BY sort_order, id') as $c) {
            $code = $c['crm_code'] !== null && $c['crm_code'] !== ''
                ? (string) $c['crm_code']
                : self::codeFromSlug((string) $c['slug']);
            $out[(int) $c['id']] = [
                'id' => (int) $c['id'],
                'code' => $code,
                'name' => (string) $c['name'],
                'rebook' => $c['rebook_after_days'] !== null ? (int) $c['rebook_after_days'] : null,
            ];
        }

        return $out;
    }

    public static function codeFromSlug(string $slug): string
    {
        $s = preg_replace('/^keepnew-/', '', $slug) ?? $slug;
        $s = strtoupper(preg_replace('/[^a-z0-9]+/i', '_', $s) ?? $s);

        return substr(trim($s, '_'), 0, 40) ?: 'AUTRE';
    }

    /**
     * @param array{first:string, last:string} $names noms des champs prénom/nom du compte (PRENOM/NOM ou FIRSTNAME/LASTNAME)
     * @return array{email:string, attributes:array<string, mixed>}|null null : client inconnu, anonymisé ou de démonstration
     */
    public function forCustomer(int $customerId, array $names): ?array
    {
        $c = $this->db->selectOne('SELECT * FROM customers WHERE id = :id', ['id' => $customerId]);
        if ($c === null || $c['anonymized_at'] !== null || str_ends_with((string) $c['email'], '@demo.invalid')) {
            return null;
        }

        $attrs = [
            $names['first'] => (string) ($c['first_name'] ?? ''),
            $names['last'] => (string) ($c['last_name'] ?? ''),
            'KEEPNEW_ID' => (string) $c['id'],
            'TYPE_CLIENT' => $c['type'] === 'b2b' ? 'entreprise' : 'particulier',
            'SOCIETE' => (string) ($c['company_name'] ?? ''),
            'TVA' => (string) ($c['vat_number'] ?? ''),
        ];
        $sms = Phone::e164($c['phone'] ?? null);
        if ($sms !== null) {
            $attrs['SMS'] = $sms;
        }

        $bookings = $this->db->select(
            "SELECT b.id, b.status, b.total_cents, b.created_at, b.source, b.coupon_id,
                    (SELECT MAX(j.scheduled_start) FROM jobs j WHERE j.booking_id = b.id AND j.status = 'completed') AS done_at,
                    (SELECT MIN(j.scheduled_start) FROM jobs j WHERE j.booking_id = b.id AND j.status IN ('scheduled','en_route','in_progress')
                        AND j.scheduled_start > UTC_TIMESTAMP()) AS next_at
               FROM bookings b
              WHERE b.customer_id = :c AND b.reference NOT LIKE 'KN-DEMO-%'
              ORDER BY b.created_at",
            ['c' => $customerId],
        );

        $completed = array_values(array_filter($bookings, static fn (array $b): bool => $b['status'] === 'completed'));
        $doneDates = array_values(array_filter(array_map(static fn (array $b): ?string => $b['done_at'], $completed)));
        sort($doneDates);
        $ca = array_sum(array_map(static fn (array $b): int => (int) $b['total_cents'], $completed)) / 100;
        $next = array_values(array_filter(array_map(static fn (array $b): ?string => in_array($b['status'], ['confirmed', 'in_progress'], true) ? $b['next_at'] : null, $bookings)));
        sort($next);

        $attrs['NB_PRESTATIONS'] = count($completed);
        $attrs['CA_TOTAL'] = round($ca, 2);
        $attrs['PANIER_MOYEN'] = $completed !== [] ? round($ca / count($completed), 2) : 0;
        $attrs['PREMIERE_PRESTATION'] = $doneDates !== [] ? substr($doneDates[0], 0, 10) : '';
        $attrs['DERNIERE_PRESTATION'] = $doneDates !== [] ? substr((string) end($doneDates), 0, 10) : '';
        $attrs['PROCHAIN_RDV'] = $next !== [] ? substr($next[0], 0, 10) : '';
        $attrs['DEVIS_EN_ATTENTE'] = array_filter($bookings, static fn (array $b): bool => $b['status'] === 'pending') !== [];

        $last = $bookings !== [] ? $bookings[count($bookings) - 1] : null;
        if ($last !== null) {
            $attrs['DERNIERE_RESERVATION'] = substr((string) $last['created_at'], 0, 10);
            $attrs['STATUT_DERNIERE_COMMANDE'] = self::STATUS_LABELS[$last['status']] ?? (string) $last['status'];
            $items = $this->db->select(
                'SELECT bi.label_snapshot, bi.mode, sc.name AS category
                   FROM booking_items bi
                   LEFT JOIN services s ON s.id = bi.service_id
                   LEFT JOIN service_categories sc ON sc.id = s.category_id
                  WHERE bi.booking_id = :b AND bi.service_id IS NOT NULL ORDER BY bi.id',
                ['b' => (int) $last['id']],
            );
            if ($items !== []) {
                $attrs['DERNIERE_CATEGORIE'] = (string) ($items[0]['category'] ?? '');
                $attrs['DERNIERE_FORMULE'] = mb_substr(implode(', ', array_unique(array_map(static fn (array $i): string => (string) $i['label_snapshot'], $items))), 0, 250);
                $attrs['DERNIER_MODE'] = $items[0]['mode'] === 'workshop' ? 'atelier' : 'domicile';
            }
        }

        $coupon = $this->db->scalar(
            "SELECT cp.code FROM bookings b JOIN coupons cp ON cp.id = b.coupon_id
              WHERE b.customer_id = :c ORDER BY b.created_at DESC LIMIT 1",
            ['c' => $customerId],
        );
        $attrs['CODE_PROMO'] = (string) ($coupon ?? '');
        $attrs['SOURCE'] = $this->sourceLabel($bookings);

        $review = $this->db->scalar(
            "SELECT MAX(n.sent_at) FROM notifications_log n JOIN bookings b ON b.id = n.booking_id
              WHERE b.customer_id = :c AND n.event_key = 'review_request' AND n.status = 'sent'",
            ['c' => $customerId],
        );
        $attrs['AVIS_DEMANDE'] = $review !== null ? substr((string) $review, 0, 10) : '';

        // Dernière prestation terminée par catégorie, et prochaine relance.
        $categories = $this->categories();
        $perCategory = [];
        foreach ($this->db->select(
            "SELECT s.category_id, MAX(j.scheduled_start) AS last_done
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN booking_items bi ON bi.job_id = j.id
               JOIN services s ON s.id = bi.service_id
              WHERE b.customer_id = :c AND j.status = 'completed' AND b.reference NOT LIKE 'KN-DEMO-%'
              GROUP BY s.category_id",
            ['c' => $customerId],
        ) as $row) {
            $cat = $categories[(int) $row['category_id']] ?? null;
            if ($cat === null) {
                continue;
            }
            $date = substr((string) $row['last_done'], 0, 10);
            // Deux catégories peuvent partager un code (ancienne et nouvelle
            // grille) : on garde la date la plus récente.
            if (!isset($perCategory[$cat['code']]) || $perCategory[$cat['code']]['date'] < $date) {
                $perCategory[$cat['code']] = ['date' => $date, 'rebook' => $cat['rebook']];
            }
        }
        $nextRebook = null;
        foreach ($categories as $cat) {
            $attrs['DERNIER_' . $cat['code']] = $perCategory[$cat['code']]['date'] ?? '';
        }
        foreach ($perCategory as $info) {
            if ($info['rebook'] !== null && $info['rebook'] > 0) {
                $due = (new \DateTimeImmutable($info['date']))->modify('+' . $info['rebook'] . ' days')->format('Y-m-d');
                $nextRebook = $nextRebook === null || $due < $nextRebook ? $due : $nextRebook;
            }
        }
        $attrs['PROCHAINE_RELANCE'] = $nextRebook ?? '';

        $address = $this->db->selectOne(
            'SELECT postal_code, city FROM addresses WHERE customer_id = :c ORDER BY updated_at DESC, id DESC LIMIT 1',
            ['c' => $customerId],
        );
        $attrs['CODE_POSTAL'] = (string) ($address['postal_code'] ?? '');
        $attrs['LOCALITE'] = (string) ($address['city'] ?? '');

        // Brevo refuse une chaîne vide pour un champ date : on n'envoie pas
        // les dates inconnues (le champ garde sa valeur, toujours exacte
        // puisqu'une date de prestation ne disparaît pas).
        foreach ($attrs as $k => $v) {
            if ($v === '' && $this->isDate($k)) {
                unset($attrs[$k]);
            }
        }

        return ['email' => mb_strtolower(trim((string) $c['email'])), 'attributes' => $attrs];
    }

    private function isDate(string $attribute): bool
    {
        return (self::ATTRIBUTES[$attribute] ?? null) === 'date' || str_starts_with($attribute, 'DERNIER_');
    }

    /**
     * « google / cpc / hiver-canape », « facebook.com », « direct ».
     *
     * @param list<array<string, mixed>> $bookings
     */
    private function sourceLabel(array $bookings): string
    {
        foreach ($bookings as $b) {
            $s = json_decode((string) ($b['source'] ?? ''), true);
            if (!is_array($s)) {
                continue;
            }
            if (!empty($s['utm_source'])) {
                return mb_substr(implode(' / ', array_filter([$s['utm_source'], $s['utm_medium'] ?? '', $s['utm_campaign'] ?? ''])), 0, 200);
            }
            if (!empty($s['gclid'])) {
                return 'google / cpc';
            }
            if (!empty($s['fbclid'])) {
                return 'facebook / social';
            }
            if (!empty($s['referrer'])) {
                return (string) (parse_url((string) $s['referrer'], PHP_URL_HOST) ?: 'référent');
            }

            return 'direct';
        }

        return '';
    }
}

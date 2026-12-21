<?php

declare(strict_types=1);

namespace Keepnew\Public;

use Keepnew\Booking\CartService;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Notification\ShortLinks;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\Clock;

/**
 * Liens des messages aux clients :
 *   - /r/{code} (ou /{code} sur le domaine des liens courts) : lien court
 *     d'un SMS ou d'une relance ;
 *   - /rdv/{token}/agenda : « Ajouter à mon agenda ».
 */
final class ShortLinkController
{
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly NotificationService $notifications,
        private readonly CartService $carts,
    ) {
    }

    /** GET /r/{code} */
    public function open(Request $request): Response
    {
        $link = $this->notifications->links()->find((string) $request->attribute('code'));
        if ($link === null) {
            throw new NotFoundException('Ce lien n\'existe pas ou n\'est plus valable.');
        }

        return match ((string) $link['kind']) {
            ShortLinks::MANAGE => $this->manage((int) $link['booking_id']),
            ShortLinks::REBOOK => $this->rebook((int) $link['booking_id'], $link['coupon_code'] !== null ? (string) $link['coupon_code'] : null),
            ShortLinks::UNSUBSCRIBE => $this->unsubscribe((int) $link['customer_id']),
            ShortLinks::RUG => $this->rug((int) ($link['ref_id'] ?? 0)),
            default => throw new NotFoundException('Lien inconnu.'),
        };
    }

    /** Page tapis du client (suivi, choix du retour). */
    private function rug(int $orderId): Response
    {
        $token = $orderId > 0 ? $this->db->scalar('SELECT manage_token FROM rug_orders WHERE id = :id', ['id' => $orderId]) : null;
        if ($token === null) {
            throw new NotFoundException('Ce lien n\'existe pas ou n\'est plus valable.');
        }

        return Response::redirect(rtrim((string) $this->config->get('app.url', ''), '/') . '/tapis/' . $token);
    }

    /** Gérer le rendez-vous, ou choisir sa date s'il n'en a pas encore. */
    private function manage(int $bookingId): Response
    {
        $context = $this->notifications->context($bookingId);
        if ($context === null) {
            throw new NotFoundException('Réservation introuvable.');
        }

        return Response::redirect($context['_awaiting_choice'] ? $context['booking']['schedule_url'] : $context['booking']['manage_url']);
    }

    /**
     * Reprendre le même rendez-vous : un panier neuf avec les mêmes
     * prestations (et le code promo de l'offre), ouvert dans le formulaire.
     * Les coordonnées sont pré-remplies ; aucune relance de panier n'en
     * découle (contact_captured_at reste vide).
     */
    private function rebook(int $bookingId, ?string $coupon): Response
    {
        $page = trim((string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.booking_page_url'") ?? ''));
        $fallback = $page !== '' ? $page : rtrim((string) $this->config->get('app.url', ''), '/') . '/';
        $booking = $bookingId > 0 ? $this->db->selectOne(
            'SELECT b.id, c.first_name, c.email, c.phone, c.anonymized_at
               FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE b.id = :id',
            ['id' => $bookingId],
        ) : null;
        if ($booking === null || $booking['anonymized_at'] !== null || $page === '') {
            return Response::redirect($fallback);
        }

        $token = $this->carts->create();
        $added = 0;
        $items = $this->db->select(
            'SELECT id, service_id, variant_id, mode, quantity FROM booking_items
              WHERE booking_id = :b AND service_id IS NOT NULL ORDER BY id',
            ['b' => $bookingId],
        );
        foreach ($items as $item) {
            $extras = array_map('intval', array_column($this->db->select(
                'SELECT extra_id FROM booking_item_extras WHERE booking_item_id = :i',
                ['i' => (int) $item['id']],
            ), 'extra_id'));
            try {
                $this->carts->addItem(
                    $token,
                    (int) $item['service_id'],
                    (string) $item['mode'],
                    $item['variant_id'] !== null ? (int) $item['variant_id'] : null,
                    $extras,
                    max(1, (int) $item['quantity']),
                );
                $added++;
            } catch (\Throwable) {
                // Prestation retirée du catalogue, option disparue : on passe.
            }
        }
        if ($added === 0) {
            return Response::redirect($fallback);
        }
        if ($coupon !== null) {
            try {
                $this->carts->setCoupon($token, $coupon);
            } catch (\Throwable) {
                // Code expiré : le panier reste valable sans lui.
            }
        }
        $postal = $this->db->scalar(
            'SELECT a.postal_code FROM jobs j JOIN addresses a ON a.id = j.address_id WHERE j.booking_id = :b ORDER BY j.id LIMIT 1',
            ['b' => $bookingId],
        );
        $this->db->run(
            'UPDATE carts SET first_name = :f, email = :e, phone = :p, postal_code = COALESCE(:pc, postal_code) WHERE token = :t',
            [
                'f' => $booking['first_name'],
                'e' => $booking['email'],
                'p' => $booking['phone'],
                'pc' => $postal !== null ? (string) $postal : null,
                't' => $token,
            ],
        );

        return Response::redirect($page . (str_contains($page, '?') ? '&' : '?') . 'kn_cart=' . rawurlencode($token));
    }

    /** Désinscription des relances (entretien, offre de retour). */
    private function unsubscribe(int $customerId): Response
    {
        $this->db->run(
            'UPDATE customers SET unsubscribed_at = COALESCE(unsubscribed_at, UTC_TIMESTAMP()) WHERE id = :id',
            ['id' => $customerId],
        );

        return Response::html($this->page(
            'C\'est noté',
            'Vous ne recevrez plus nos relances (entretien, offres). Les messages liés à vos rendez-vous, eux, continuent d\'arriver.',
        ));
    }

    /** GET /rdv/{token}/agenda */
    public function calendar(Request $request): Response
    {
        $booking = $this->db->selectOne('SELECT id, reference FROM bookings WHERE manage_token = :t', ['t' => (string) $request->attribute('token')]);
        if ($booking === null) {
            throw new NotFoundException('Réservation introuvable.');
        }
        $context = $this->notifications->context((int) $booking['id']);
        $job = $this->db->selectOne(
            "SELECT scheduled_start, scheduled_end, arrival_from, arrival_to, mode FROM jobs
              WHERE booking_id = :b AND scheduled_start IS NOT NULL AND status <> 'cancelled'
              ORDER BY scheduled_start LIMIT 1",
            ['b' => (int) $booking['id']],
        );
        if ($context === null || $job === null) {
            throw new NotFoundException('Ce rendez-vous n\'a pas encore de date.');
        }
        $onsite = $job['mode'] !== 'workshop';
        // Passage d'abonnement : la plage d'arrivée ; sinon l'heure choisie
        // jusqu'à la fin prévue de la prestation.
        $window = $onsite && !($context['job']['en_route_sms'] ?? false);
        $from = (string) ($window && $job['arrival_from'] !== null ? $job['arrival_from'] : $job['scheduled_start']);
        $to = (string) ($window && $job['arrival_to'] !== null ? $job['arrival_to'] : ($job['scheduled_end'] ?? $job['scheduled_start']));
        $stamp = static fn (string $utc): string => (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Ymd\THis\Z');
        $company = (string) ($context['company']['name'] ?? 'Keepnew');
        $title = trim((string) preg_replace('/\s+(SRL|SPRL|SA)$/i', '', $company)) . ' : ' . ($context['job']['services'] ?: 'rendez-vous');
        // La plage reste dans l'agenda (le client bloque le temps utile) ; le
        // texte annonce l'heure choisie et le SMS de départ, comme les messages.
        $desc = ($onsite ? ($context['job']['en_route_sms'] ?? false
                ? 'Arrivée du technicien à ' . Clock::format(new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC')), 'H:i') . '. Vous recevrez un SMS quand il partira chez vous. '
                : 'Arrivée du technicien entre ' . $context['job']['arrival_from'] . ' et ' . $context['job']['arrival_to'] . '. ') : '')
            . 'Gérer ma réservation : ' . $context['booking']['manage_url'];
        $esc = static fn (string $v): string => str_replace(["\\", ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $v);
        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Keepnew//Reservation//FR',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $booking['reference'] . '@keepnew',
            'DTSTAMP:' . Clock::nowUtc()->format('Ymd\THis\Z'),
            'DTSTART:' . $stamp($from),
            'DTEND:' . $stamp($to),
            'SUMMARY:' . $esc($title),
            'LOCATION:' . $esc((string) $context['job']['address']),
            'DESCRIPTION:' . $esc($desc),
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);

        return new Response($ics, 200, [
            'content-type' => 'text/calendar; charset=utf-8',
            'content-disposition' => 'attachment; filename="keepnew-' . preg_replace('/[^A-Za-z0-9-]/', '', (string) $booking['reference']) . '.ics"',
        ]);
    }

    private function page(string $title, string $text): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

        return '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $e($title) . ' — Keepnew</title><link rel="stylesheet" href="/assets/design-tokens.css"></head>'
            . '<body style="margin:0;background:#F7F4EC;font-family:Jost,Arial,sans-serif;color:#24355C;">'
            . '<main style="max-width:520px;margin:12vh auto 0;padding:32px 24px;background:#fff;border-radius:8px;box-shadow:0 2px 10px rgba(36,53,92,.08);">'
            . '<p style="margin:0 0 6px;font-size:13px;letter-spacing:.16em;text-transform:uppercase;color:#5C6479;">Keepnew</p>'
            . '<h1 style="margin:0 0 12px;font-family:\'Playfair Display\',Georgia,serif;font-size:28px;">' . $e($title) . '</h1>'
            . '<p style="margin:0;font-size:16px;line-height:1.55;">' . $e($text) . '</p></main></body></html>';
    }
}

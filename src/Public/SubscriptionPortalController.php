<?php

declare(strict_types=1);

namespace Keepnew\Public;

use Keepnew\Core\Config;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\View;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;

/**
 * Espace client d'un abonnement (/abonnement/{jeton}, sans compte) : solde,
 * prochain passage, voitures par passage, nettoyages à planifier,
 * historique, facture, agenda, renouvellement.
 *
 * Une date se change sur la page du passage (/rdv/{jeton du passage}), avec
 * le calendrier habituel.
 */
final class SubscriptionPortalController
{
    public function __construct(
        private readonly View $view,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly SubscriptionService $subscriptions,
        private readonly InvoicePdf $pdf,
        private readonly Config $config,
    ) {
    }

    /** GET /abonnement/{token} */
    public function show(Request $request): Response
    {
        $sub = $this->sub($request);
        if ($sub === null) {
            return $this->view->render('public/subscription', ['s' => null] + $this->contact(), 404);
        }
        $s = $this->subscriptions->summary((int) $sub['id']);
        $invoice = $s['invoice'];

        return $this->view->render('public/subscription', [
            's' => $s,
            'token' => (string) $sub['manage_token'],
            'csrf' => $this->csrf->field(),
            'msg' => $request->string('msg'),
            'msg_type' => $request->string('msgtype') === 'ok' ? 'ok' : 'error',
            'invoice_url' => $invoice !== null && $invoice['status'] !== 'draft' && $invoice['number'] !== null
                ? '/abonnement/' . $sub['manage_token'] . '/facture' : '',
            'window_hours' => SubscriptionService::CLIENT_WINDOW_HOURS,
        ] + $this->contact());
    }

    /** POST /abonnement/{token}/passage/{booking}/voitures */
    public function cars(Request $request): Response
    {
        $sub = $this->sub($request);
        if ($sub === null) {
            return Response::redirect('/abonnement/' . $this->token($request));
        }
        $bookingId = (int) $request->attribute('booking');
        $owned = (int) $this->db->scalar('SELECT COUNT(*) FROM bookings WHERE id = :b AND subscription_id = :s', ['b' => $bookingId, 's' => (int) $sub['id']]);
        if ($owned === 0) {
            return $this->back($sub, 'Passage introuvable.');
        }
        $cars = $request->int('cars', 0);
        $error = $this->subscriptions->setPassageCars($bookingId, $cars, true);

        return $error !== null
            ? $this->back($sub, $error)
            : $this->back($sub, 'C\'est noté : ' . SubscriptionService::cars(max(1, $cars)) . ' pour ce passage.', 'ok');
    }

    /** POST /abonnement/{token}/planifier — un passage sans date, puis le calendrier. */
    public function plan(Request $request): Response
    {
        $sub = $this->sub($request);
        if ($sub === null) {
            return Response::redirect('/abonnement/' . $this->token($request));
        }
        try {
            $passageToken = $this->subscriptions->planByClient((int) $sub['id'], $request->int('cars', 1));
        } catch (\DomainException $ex) {
            return $this->back($sub, $ex->getMessage());
        }

        return Response::redirect('/rdv/' . $passageToken);
    }

    /** GET|POST /abonnement/{token}/renouveler — bouton des e-mails et de l'espace. */
    public function renew(Request $request): Response
    {
        $sub = $this->sub($request);
        if ($sub === null) {
            return Response::redirect('/abonnement/' . $this->token($request));
        }
        $this->subscriptions->requestRenewal((int) $sub['id']);

        return $this->back($sub, 'Merci ! Nous préparons votre renouvellement et vous recontactons rapidement.', 'ok');
    }

    /** GET /abonnement/{token}/agenda — tous les passages datés, en un fichier. */
    public function calendar(Request $request): Response
    {
        $sub = $this->sub($request);
        if ($sub === null) {
            return Response::redirect('/abonnement/' . $this->token($request));
        }
        $s = $this->subscriptions->summary((int) $sub['id']);
        $company = (string) ($this->setting('company.name') ?: 'Keepnew');
        $company = trim((string) preg_replace('/\s+(SRL|SPRL|SA)$/i', '', $company));
        $esc = static fn (string $v): string => str_replace(["\\", ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $v);
        $stamp = static fn (\DateTimeImmutable $d): string => $d->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $portal = rtrim((string) $this->setting('app.url'), '/');
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Keepnew//Abonnement//FR', 'METHOD:PUBLISH'];
        foreach ($s['passages'] as $p) {
            if (!$p['upcoming'] || $p['start'] === null) {
                continue;
            }
            $job = $this->db->selectOne('SELECT arrival_from, arrival_to FROM jobs WHERE id = :id', ['id' => (int) $p['job_id']]) ?? [];
            $from = isset($job['arrival_from']) && $job['arrival_from'] !== null
                ? new \DateTimeImmutable((string) $job['arrival_from'], new \DateTimeZone('UTC')) : $p['start'];
            $to = isset($job['arrival_to']) && $job['arrival_to'] !== null
                ? new \DateTimeImmutable((string) $job['arrival_to'], new \DateTimeZone('UTC')) : $from->modify('+1 hour');
            array_push(
                $lines,
                'BEGIN:VEVENT',
                'UID:' . $p['reference'] . '@keepnew',
                'DTSTAMP:' . Clock::nowUtc()->format('Ymd\THis\Z'),
                'DTSTART:' . $stamp($from),
                'DTEND:' . $stamp($to),
                'SUMMARY:' . $esc($company . ' : nettoyage auto (' . SubscriptionService::cars((int) $p['cars']) . ')'),
                'LOCATION:' . $esc((string) $s['address_line']),
                'DESCRIPTION:' . $esc('Arrivée du technicien entre ' . str_replace('–', ' et ', (string) $p['window']) . '. Mon abonnement : ' . $portal . '/abonnement/' . $sub['manage_token']),
                'END:VEVENT',
            );
        }
        $lines[] = 'END:VCALENDAR';
        $lines[] = '';

        return new Response(implode("\r\n", $lines), 200, [
            'content-type' => 'text/calendar; charset=utf-8',
            'content-disposition' => 'attachment; filename="keepnew-abonnement.ics"',
        ]);
    }

    /** GET /abonnement/{token}/facture — la facture d'achat, une fois émise. */
    public function invoice(Request $request): Response
    {
        $sub = $this->sub($request);
        $invoiceId = $sub !== null ? (int) ($sub['invoice_id'] ?? 0) : 0;
        $status = $invoiceId > 0 ? $this->db->scalar('SELECT status FROM invoices WHERE id = :id', ['id' => $invoiceId]) : null;
        $file = $status !== null && $status !== 'draft' ? $this->pdf->render($invoiceId) : null;
        if ($sub === null || $file === null) {
            return Response::redirect('/abonnement/' . $this->token($request));
        }

        return new Response($file['content'], 200, [
            'content-type' => 'application/pdf',
            'content-disposition' => 'inline; filename="' . $file['name'] . '"',
        ]);
    }

    // ---------------------------------------------------------------------

    private function token(Request $request): string
    {
        return preg_replace('/[^a-f0-9]/', '', (string) $request->attribute('token')) ?? '';
    }

    /** @return array<string, mixed>|null */
    private function sub(Request $request): ?array
    {
        if (!SubscriptionService::enabled($this->db)) {
            return null;
        }
        $token = $this->token($request);

        return strlen($token) >= 32 ? $this->subscriptions->findByToken($token) : null;
    }

    /** @param array<string, mixed> $sub */
    private function back(array $sub, string $message, string $type = 'error'): Response
    {
        return Response::redirect('/abonnement/' . $sub['manage_token'] . '?msg=' . rawurlencode($message) . '&msgtype=' . $type);
    }

    private function setting(string $key): string
    {
        if ($key === 'app.url') {
            return (string) $this->config->get('app.url', '');
        }

        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }

    /** @return array<string, mixed> */
    private function contact(): array
    {
        return [
            'contact_phone' => $this->setting('company.phone'),
            'contact_email' => $this->setting('company.email'),
        ];
    }
}

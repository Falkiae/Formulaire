<?php

declare(strict_types=1);

namespace Keepnew\Request;

use Keepnew\Core\Database;
use Keepnew\Notification\EmailLayout;
use Keepnew\Notification\MailerInterface;
use Keepnew\Support\Money;

/**
 * « Nouvelle demande » : e-mail à l'équipe quand une demande arrive du site,
 * avec les réponses du client et le devis déjà prérempli par la plateforme.
 * Réglages → Entreprise → Nouvelles demandes : interrupteur et adresse
 * (à défaut l'e-mail de l'entreprise). Passe par le même
 * expéditeur que les autres e-mails (mode test compris).
 */
final class RequestTeamNotifier
{
    public function __construct(
        private readonly Database $db,
        private readonly RequestService $requests,
        private readonly MailerInterface $mailer,
        private readonly string $appUrl,
    ) {
    }

    public function recipient(): string
    {
        if ($this->setting('request.team_alert') === '0') {
            return '';
        }
        $to = trim($this->setting('request.team_email'));
        if ($to === '') {
            $to = trim($this->setting('company.email'));
        }

        return filter_var($to, FILTER_VALIDATE_EMAIL) !== false ? $to : '';
    }

    public function notify(int $requestId): void
    {
        $to = $this->recipient();
        $r = $this->requests->find($requestId);
        // Les messages du formulaire de contact : le site envoie déjà sa copie à l'équipe.
        if ($to === '' || $r === null || $r['kind'] === 'message') {
            return;
        }
        try {
            [$subject, $html] = $this->compose($r);
            $this->mailer->send($to, $subject, $html);
        } catch (\Throwable $e) {
            // Un e-mail interne raté ne doit jamais faire échouer la demande du client.
            error_log('[keepnew] e-mail équipe demande #' . $requestId . ' : ' . $e->getMessage());
        }
    }

    /** @return array{0: string, 1: string} */
    public function compose(array $r): array
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $kind = (string) $r['kind'];
        $name = trim((string) ($r['company_name'] ?: trim($r['first_name'] . ' ' . $r['last_name'])));
        $place = RequestService::place($r);
        $url = $this->appUrl . '/admin/demande/' . (int) $r['id'];
        $helper = QuoteHelper::build($this->db, $r);

        $rows = [['Client', $e($name)]];
        if ((string) $r['phone'] !== '') {
            $rows[] = ['Téléphone', $e((string) $r['phone'])];
        }
        if ((string) $r['email'] !== '') {
            $rows[] = ['E-mail', $e((string) $r['email'])];
        }
        if ($place !== '') {
            $rows[] = ['Où', $e($place)];
        }
        foreach (RequestService::details($r) as [$k, $v]) {
            if (trim($v) !== '') {
                $rows[] = [$e($k), $e(mb_strimwidth($v, 0, 200, '…'))];
            }
        }
        $blocks = [EmailLayout::recap($rows)];
        $msg = trim((string) ($r['message'] ?? ''));
        if ($msg !== '') {
            $blocks[] = EmailLayout::paragraph('<span style="color:#5C6479;">Message du client :</span><br>' . nl2br($e(mb_strimwidth($msg, 0, 900, '…')), false), true);
        }
        $ready = $this->readyLine($helper, $r);
        if ($ready !== '') {
            $blocks[] = EmailLayout::included('<b>Devis prérempli</b> · ' . $e($ready) . '<br><span style="font-weight:400;">Vérifiez les lignes, puis envoyez-le en un clic.</span>');
        }
        $label = match ($kind) {
            'callback' => 'Demande de rappel',
            'message' => 'Nouveau message',
            default => 'Nouvelle demande',
        };
        $subject = $label . ' · ' . (string) $r['title'] . ($name !== '' ? ' · ' . $name : '');
        $phone = preg_replace('/[^0-9+]/', '', (string) $r['phone']) ?? '';

        $html = EmailLayout::render([
            'overline' => $e($label),
            'headline' => $e((string) $r['title']),
            'preheader' => $e(trim($name . ($place !== '' ? ' · ' . $place : ''))),
            'intro' => EmailLayout::paragraph($kind === 'message' || $kind === 'callback'
                ? 'Un client attend votre retour.'
                : 'Une demande de devis vient d\'arriver du site. Le client a reçu l\'accusé de réception « Demande bien reçue » avec la promesse d\'un devis sous 48 h.'),
            'blocks' => $blocks,
            'button' => ['label' => $kind === 'message' || $kind === 'callback' ? 'Ouvrir la demande' : 'Ouvrir et envoyer le devis', 'url' => $url],
            'secondary' => $phone !== '' ? ['label' => 'Appeler ' . $e((string) $r['phone']), 'url' => 'tel:' . $phone] : null,
            'footer' => ['Envoyé par la plateforme Keepnew · désactivable dans Réglages → Entreprise'],
        ]);

        return [$subject, $html];
    }

    /** Résumé du devis prérempli, ou '' quand il n'y a rien à chiffrer d'avance. */
    private function readyLine(?array $h, array $r): string
    {
        if ($h === null) {
            return (int) ($r['estimate_cents'] ?? 0) > 0 ? 'estimation du site ' . Money::format((int) $r['estimate_cents']) . ' TVAC' : '';
        }

        return match ($h['type']) {
            'fleet' => $h['count'] . ' véhicule' . ($h['count'] > 1 ? 's' : '') . ' · ' . Money::format($h['per_month_ht']) . ' HTVA / mois · ' . Money::format($h['total_ht']) . ' HTVA sur ' . $h['months'] . ' mois',
            'terrace' => $h['estimate'] > 0 ? Money::format($h['estimate']) . ' TVAC' . ($h['m2'] > 0 ? ' pour ' . $h['m2'] . ' m²' : '') : '',
            'polish' => 'prix du gabarit · cire ou céramique au choix',
            'caravan' => 'à chiffrer : pas de prix catalogue pour les camping-cars',
            default => '',
        };
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }
}

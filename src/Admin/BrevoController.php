<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Brevo\BrevoClient;
use Keepnew\Brevo\BrevoException;
use Keepnew\Brevo\BrevoMailer;
use Keepnew\Brevo\BrevoSync;
use Keepnew\Brevo\ContactProfile;
use Keepnew\Core\Config;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;

/**
 * GET  /admin/brevo — état de la connexion, file d'envoi, réglages.
 * POST /admin/brevo — une action (champ `do`).
 */
final class BrevoController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly BrevoClient $client,
        private readonly BrevoSync $sync,
        private readonly Config $config,
    ) {
    }

    public function show(Request $request): Response
    {
        $account = null;
        $accountError = null;
        if ($this->client->configured()) {
            try {
                $account = $this->client->get('/account');
            } catch (BrevoException $e) {
                $accountError = self::explain($e);
            }
        }

        return $this->view->render('admin/brevo', [
            'configured' => $this->client->configured(),
            'account' => $account,
            'account_error' => $accountError,
            'sync_enabled' => $this->setting('brevo.sync_enabled') === '1',
            'send_email' => $this->setting('brevo.send_email') === '1',
            'list_id' => $this->setting('brevo.list_id'),
            'prospect_list_id' => $this->setting('brevo.prospect_list_id'),
            'names' => $this->sync->nameAttributes(),
            'sms_provider' => (string) $this->config->get('sms.provider', 'none'),
            'from' => (string) $this->config->get('mail.from_address', ''),
            'webhook_url' => $this->webhookUrl(),
            'app_key_ok' => strlen((string) $this->config->get('app.key', '')) >= 24,
            'stats' => $this->sync->stats(),
            'categories' => $this->db->select(
                'SELECT id, name, slug, crm_code, rebook_after_days, is_visible FROM service_categories ORDER BY is_visible DESC, sort_order, id',
            ),
            'attributes' => ContactProfile::ATTRIBUTES,
            'events' => BrevoSync::EVENTS + ['(relance)' => BrevoSync::REBOOK_EVENT],
            'brevo_templates' => (int) $this->db->scalar('SELECT COUNT(*) FROM notification_templates WHERE brevo_template_id IS NOT NULL AND brevo_template_id > 0'),
            'customers' => (int) $this->db->scalar(
                "SELECT COUNT(*) FROM customers c WHERE c.anonymized_at IS NULL AND c.email NOT LIKE '%@demo.invalid'
                   AND EXISTS (SELECT 1 FROM bookings b WHERE b.customer_id = c.id AND b.reference NOT LIKE 'KN-DEMO-%')",
            ),
            'bad_emails' => $this->db->select(
                "SELECT id, first_name, last_name, email, email_status FROM customers
                  WHERE email_status IS NOT NULL AND anonymized_at IS NULL ORDER BY updated_at DESC LIMIT 20",
            ),
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('brevo_ok'),
            'error' => $this->session->pullFlash('brevo_error'),
            'report' => $this->session->pullFlash('brevo_report'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    public function action(Request $request): Response
    {
        $do = $request->string('do');
        try {
            match ($do) {
                'toggles' => $this->saveToggles($request),
                'setup' => $this->runSetup(),
                'backfill' => $this->ok($this->sync->backfill() . ' fiche(s) client mise(s) en file. Elles partent au prochain passage du cron, ou avec « Envoyer maintenant ».'),
                'process' => $this->runProcess(),
                'retry' => $this->ok($this->sync->retryFailed() . ' envoi(s) en échec remis en file.'),
                'test' => $this->sendTest($request->string('test_email')),
                'rebook' => $this->saveRebook($request),
                default => $this->session->flash('brevo_error', 'Action inconnue.'),
            };
        } catch (BrevoException $e) {
            $this->session->flash('brevo_error', self::explain($e) . ($e->status > 0 ? ' (HTTP ' . $e->status . ($e->brevoCode !== '' ? ', ' . $e->brevoCode : '') . ')' : ''));
        }

        return Response::redirect('/admin/brevo');
    }

    private function saveToggles(Request $request): void
    {
        $sync = $request->bool('sync_enabled');
        $send = $request->bool('send_email');
        if (($sync || $send) && !$this->client->configured()) {
            $this->session->flash('brevo_error', 'Renseignez d\'abord BREVO_API_KEY dans le fichier .env.');

            return;
        }
        if ($sync && $this->setting('brevo.list_id') === '') {
            $this->session->flash('brevo_error', 'Lancez d\'abord « Préparer le compte Brevo » : la liste des clients n\'existe pas encore.');

            return;
        }
        $this->saveSetting('brevo.sync_enabled', $sync ? '1' : '0');
        $this->saveSetting('brevo.send_email', $send ? '1' : '0');
        $this->ok('Réglages Brevo enregistrés.');
    }

    private function runSetup(): void
    {
        if (strlen((string) $this->config->get('app.key', '')) < 24) {
            // L'adresse des retours est protégée par une clé dérivée de APP_KEY :
            // sans elle, n'importe qui pourrait marquer des adresses en échec.
            $this->session->flash('brevo_error', 'Renseignez d\'abord APP_KEY dans .env (au moins 24 caractères aléatoires) : elle protège l\'adresse des retours Brevo.');

            return;
        }
        $report = $this->sync->setup();
        $this->session->flash('brevo_report', implode("\n", $report));
        if (str_contains(implode(' ', $report), 'NON BRANCHÉS')) {
            $this->session->flash('brevo_error', 'Compte préparé (champs et listes), mais les retours de livraison n\'ont pas pu être branchés : voir le compte rendu. Vous pouvez quand même continuer.');

            return;
        }
        $this->ok('Compte Brevo préparé.');
    }

    private function runProcess(): void
    {
        if (!$this->sync->enabled()) {
            $this->session->flash('brevo_error', 'La synchronisation est désactivée : rien n\'est envoyé.');

            return;
        }
        $this->sync->collectChanges();
        // Envoi demandé à la main : ce qui attend son premier essai part
        // tout de suite (les réessais après erreur gardent leur délai).
        $this->db->run("UPDATE brevo_sync_queue SET next_attempt_at = UTC_TIMESTAMP() WHERE status = 'queued' AND attempts = 0");
        [$ok, $ko] = $this->sync->process(200);
        if ($ko > 0) {
            $this->session->flash('brevo_error', $ko . ' envoi(s) en échec — voir « Dernières erreurs ».');
        }
        $this->ok($ok . ' envoi(s) vers Brevo.');
    }

    private function sendTest(string $to): void
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->session->flash('brevo_error', 'Adresse de test invalide.');

            return;
        }
        $mailer = new BrevoMailer(
            $this->client,
            (string) $this->config->get('mail.from_address', 'hello@keepnew.be'),
            (string) $this->config->get('mail.from_name', 'Keepnew'),
            (string) $this->config->get('brevo.reply_to', ''),
        );
        $id = $mailer->send(
            $to,
            'Test Keepnew — envoi par Brevo',
            '<p>Cet e-mail confirme que l\'application Keepnew envoie bien par Brevo.</p>'
                . '<p>Expéditeur : ' . htmlspecialchars((string) $this->config->get('mail.from_address', '')) . '</p>',
        );
        $this->ok('E-mail de test accepté par Brevo (' . $id . '). S\'il n\'arrive pas, vérifiez l\'expéditeur et le domaine dans Brevo.');
    }

    private function saveRebook(Request $request): void
    {
        $days = $request->array('rebook');
        $codes = $request->array('code');
        foreach ($this->db->select('SELECT id FROM service_categories') as $row) {
            $id = (int) $row['id'];
            $d = trim((string) ($days[$id] ?? ''));
            $code = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($codes[$id] ?? '')) ?? '');
            $this->db->run(
                'UPDATE service_categories SET rebook_after_days = :d, crm_code = :c WHERE id = :id',
                [
                    'd' => $d === '' || (int) $d <= 0 ? null : min(3650, (int) $d),
                    'c' => $code === '' ? null : mb_substr($code, 0, 30),
                    'id' => $id,
                ],
            );
        }
        $this->ok('Délais de relance enregistrés. Si vous avez changé un code, relancez « Préparer le compte Brevo » pour créer son champ.');
    }

    /**
     * Refus de Brevo expliqué, avec sa réponse exacte : une clé invalide et
     * une adresse IP de serveur non autorisée donnent toutes deux un 401,
     * mais ne se corrigent pas au même endroit.
     */
    public static function explain(BrevoException $e): string
    {
        $raw = preg_replace('/^Brevo : /', '', $e->getMessage()) ?? $e->getMessage();
        if ($e->status !== 401 && $e->status !== 403) {
            return $e->getMessage();
        }
        if (preg_match('/\bIP\b/', $raw) === 1) {
            preg_match('/\b(\d{1,3}(?:\.\d{1,3}){3}|[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7})\b/i', $raw, $m);
            $ip = $m[1] ?? '';

            return 'La clé est bonne, mais Brevo bloque l\'adresse IP du serveur' . ($ip !== '' ? ' (' . $ip . ')' : '')
                . '. Dans Brevo : Paramètres → Sécurité → IP autorisées, ajoutez cette adresse (ou désactivez le blocage). '
                . 'Réponse de Brevo : « ' . $raw . ' »';
        }
        if (stripos($raw, 'not enabled') !== false || stripos($raw, 'not activated') !== false || stripos($raw, 'suspend') !== false) {
            return 'Brevo n\'autorise pas encore ce compte à utiliser l\'API (compte en cours de validation ou suspendu). '
                . 'Réponse de Brevo : « ' . $raw . ' »';
        }

        return 'Brevo ne reconnaît pas la clé BREVO_API_KEY du fichier .env (mal copiée, clé SMTP « xsmtpsib- » au lieu d\'une clé API « xkeysib- », ou clé supprimée). '
            . 'Réponse de Brevo : « ' . $raw . ' »';
    }

    private function ok(string $message): void
    {
        $this->session->flash('brevo_ok', $message);
    }

    private function webhookUrl(): string
    {
        return rtrim((string) $this->config->get('app.url', ''), '/') . '/webhooks/brevo/'
            . \Keepnew\Brevo\BrevoWebhook::key((string) $this->config->get('app.key', ''));
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }

    private function saveSetting(string $key, string $value): void
    {
        $this->db->run(
            "INSERT INTO settings (`key`, `value`, value_type, `group`) VALUES (:k, :v, 'string', 'integrations')
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['k' => $key, 'v' => $value],
        );
    }
}

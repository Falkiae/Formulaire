<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Config;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Notification\EmailAppearance;
use Keepnew\Notification\MessageCatalog;
use Keepnew\Notification\MessageEditor;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SendingPause;
use Keepnew\Notification\TestMode;
use Keepnew\Review\SatisfactionService;
use Keepnew\Support\Clock;
use Keepnew\Support\ImageUpload;

/**
 * Réglages → Messages aux clients.
 *
 *  - liste des messages par moment du parcours (activer / couper d'un clic) ;
 *  - éditeur d'un message : e-mail et SMS avec variables en pastilles, aperçu
 *    en direct sur une vraie réservation, test envoyé à soi-même, délai
 *    d'envoi, historique des versions avec restauration ;
 *  - apparence commune des e-mails (logo, couleurs, signature, liens,
 *    expéditeur).
 *
 * Le moteur d'envoi (NotificationService) ne change pas : cet écran ne fait
 * que modifier les modèles qu'il lit.
 */
final class NotificationController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly NotificationService $notifications,
        private readonly MessageEditor $editor,
        private readonly Config $config,
        private readonly ImageUpload $images,
    ) {
    }

    /** GET /admin/notifications */
    public function index(Request $request): Response
    {
        $events = $this->db->select('SELECT * FROM notification_events ORDER BY id');
        $templates = [];
        foreach ($this->db->select('SELECT * FROM notification_templates ORDER BY channel') as $t) {
            $templates[(int) $t['event_id']][] = $t;
        }
        $rows = [];
        $counts = ['all' => 0, 'sms' => 0, 'off' => 0];
        foreach ($events as $ev) {
            $tpls = $templates[(int) $ev['id']] ?? [];
            $key = (string) $ev['event_key'];
            $hasSms = array_filter($tpls, static fn (array $t): bool => $t['channel'] === 'sms') !== [];
            $active = (int) $ev['is_active'] === 1;
            $counts['all']++;
            $counts['sms'] += $hasSms ? 1 : 0;
            $counts['off'] += $active ? 0 : 1;
            $rows[MessageCatalog::groupOf($key)][] = [
                'id' => (int) $ev['id'],
                'key' => $key,
                'label' => (string) $ev['label'],
                'when' => $this->reviewRule($key) ?? MessageCatalog::whenSentence($key, $tpls),
                'active' => $active,
                'has_sms' => $hasSms,
                'channels' => array_map(static fn (array $t): array => ['channel' => $t['channel'], 'on' => (int) $t['is_active'] === 1], $tpls),
                'status' => $this->statusLabel($ev, $tpls),
            ];
        }
        $groups = [];
        foreach (array_keys(MessageCatalog::GROUPS) as $name) {
            if (isset($rows[$name])) {
                $order = MessageCatalog::GROUPS[$name]['events'];
                usort($rows[$name], static fn (array $a, array $b): int => array_search($a['key'], $order, true) <=> array_search($b['key'], $order, true));
                $groups[$name] = ['summary' => MessageCatalog::GROUPS[$name]['summary'], 'open' => in_array($name, MessageCatalog::OPEN_GROUPS, true), 'rows' => $rows[$name]];
            }
        }
        if (isset($rows['Autres messages'])) {
            $groups['Autres messages'] = ['summary' => '', 'open' => true, 'rows' => $rows['Autres messages']];
        }

        return $this->view->render('admin/notifications/index', [
            'csrf' => $this->csrf->field(),
            'csrf_token' => $this->csrf->token(),
            'groups' => $groups,
            'counts' => $counts,
            'cron' => $this->cronState(),
            'pause' => $this->pauseState(),
            'test' => ['on' => TestMode::isActive($this->db), 'email' => TestMode::email($this->db) ?: (string) ($this->currentUser()['email'] ?? '')],
            'flash' => $this->session->pullFlash('notif_ok'),
            'flash_error' => $this->session->pullFlash('notif_error'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * POST /admin/notifications/envois — met en pause ou reprend tous les
     * envois automatiques. À la reprise, rien n'est rattrapé.
     */
    public function sending(Request $request): Response
    {
        if ($request->string('etat') === 'test_on') {
            try {
                TestMode::enable($this->db, $request->string('test_email'));
            } catch (\InvalidArgumentException $e) {
                $this->session->flash('notif_error', 'Indiquez une adresse e-mail valable pour recevoir les e-mails de test.');

                return Response::redirect('/admin/notifications#mode-test');
            }
            $this->session->flash('notif_ok', 'Mode test activé : tous les e-mails partent vers ' . TestMode::email($this->db) . ', aucun SMS ne part, rien n\'est envoyé à Brevo. Les envois automatiques sont en pause.');

            return Response::redirect('/admin/notifications#mode-test');
        }
        if ($request->string('etat') === 'test_off') {
            TestMode::disable($this->db);
            $this->session->flash('notif_ok', 'Mode test désactivé : les messages liés à une action partent de nouveau vers les clients. Les envois automatiques restent en pause jusqu\'à leur réactivation.');

            return Response::redirect('/admin/notifications#envois');
        }
        if ($request->string('etat') === 'stop_rattrapage') {
            SendingPause::setCatchup($this->db, 0);
            $this->session->flash('notif_ok', 'Rattrapage de la relance « entretien » arrêté. Les relances normales continuent.');

            return Response::redirect('/admin/notifications#envois');
        }
        if ($request->string('etat') === 'pause') {
            SendingPause::pause($this->db);
            $message = 'Envois aux clients en pause : rappels, relances et Brevo ne partent plus. Les e-mails liés à une action (réservation, devis, test) partent toujours.';
        } elseif (TestMode::isActive($this->db)) {
            // Un rappel « envoyé » vers l'adresse de test serait perdu pour le client.
            $this->session->flash('notif_error', 'Désactivez d\'abord le mode test : en mode test, les envois automatiques restent en pause.');

            return Response::redirect('/admin/notifications#mode-test');
        } else {
            $wasPaused = SendingPause::isPaused($this->db);
            $skipped = SendingPause::resume($this->db);
            $perDay = $request->bool('rattrapage') ? max(SendingPause::CATCHUP_MIN, min(SendingPause::CATCHUP_MAX, $request->int('par_jour') ?: SendingPause::CATCHUP_DEFAULT)) : 0;
            if ($wasPaused) {
                SendingPause::setCatchup($this->db, $perDay);
            }
            $message = 'Envois aux clients réactivés. Les rappels et relances partent pour les échéances à venir'
                . ($skipped > 0 ? ' ; ' . $skipped . ' message' . ($skipped > 1 ? 's' : '') . ' en attente écarté' . ($skipped > 1 ? 's' : '') . ' (non rattrapé' . ($skipped > 1 ? 's' : '') . ')' : '')
                . '.'
                . ($wasPaused && $perDay > 0 ? ' Les anciens clients en retard d\'entretien seront relancés au rythme de ' . $perDay . ' par jour.' : '');
        }
        $this->session->flash('notif_ok', $message);

        return Response::redirect('/admin/notifications#envois');
    }

    /** POST /admin/notifications/{id}/actif — active ou coupe un message entier. */
    public function toggle(Request $request): Response
    {
        $eventId = (int) $request->attribute('id');
        $event = $this->db->selectOne('SELECT id, label FROM notification_events WHERE id = :id', ['id' => $eventId]);
        if ($event === null) {
            return Response::json(['ok' => false, 'message' => 'Message introuvable.'], 404);
        }
        $active = $request->bool('actif');
        $this->editor->setEventActive($eventId, $active);
        $message = '« ' . $event['label'] . ' » ' . ($active ? 'activé.' : 'désactivé : il ne part plus.');
        if ($request->header('x-requested-with') === 'fetch') {
            return Response::json(['ok' => true, 'active' => $active, 'message' => $message]);
        }
        $this->session->flash('notif_ok', $message);

        return Response::redirect('/admin/notifications');
    }

    /** GET /admin/notifications/{id} — éditeur d'un message. */
    public function edit(Request $request): Response
    {
        return $this->renderEditor((int) $request->attribute('id'), $request->string('onglet'), null, []);
    }

    /**
     * Page de l'éditeur ; $posted garde la saisie quand l'enregistrement est
     * refusé (variable inconnue), pour ne rien perdre.
     *
     * @param array<int, array<string, string>>|null $posted
     * @param list<string> $errors
     */
    private function renderEditor(int $eventId, string $tab, ?array $posted, array $errors, int $status = 200): Response
    {
        $event = $this->db->selectOne('SELECT * FROM notification_events WHERE id = :id', ['id' => $eventId]);
        if ($event === null) {
            $this->session->flash('notif_ok', 'Message introuvable.');

            return Response::redirect('/admin/notifications');
        }
        $key = (string) $event['event_key'];
        $templates = $this->db->select(
            "SELECT * FROM notification_templates WHERE event_id = :e ORDER BY FIELD(channel, 'email', 'sms')",
            ['e' => $eventId],
        );
        $email = null;
        $sms = null;
        foreach ($templates as $t) {
            if ($posted !== null && isset($posted[(int) $t['id']])) {
                foreach (['subject', 'preheader', 'headline', 'body'] as $f) {
                    if (array_key_exists($f, $posted[(int) $t['id']])) {
                        $t[$f] = $posted[(int) $t['id']][$f];
                    }
                }
            }
            $t['origin'] = $this->editor->origin((int) $t['id']);
            $t['delay'] = self::delayForm($t);
            if ($t['channel'] === 'email' && $email === null) {
                $email = $t;
            } elseif ($t['channel'] === 'sms' && $sms === null) {
                $sms = $t;
            }
        }
        $allowed = array_keys(array_filter(['email' => $email !== null, 'sms' => $sms !== null, 'envoi' => true, 'historique' => true]));
        if (!in_array($tab, $allowed, true)) {
            $tab = $allowed[0];
        }
        $user = $this->currentUser();
        $sender = EmailAppearance::sender($this->db, $this->config);

        return $this->view->render('admin/notifications/edit', [
            'csrf' => $this->csrf->field(),
            'csrf_token' => $this->csrf->token(),
            'event' => $event,
            'key' => $key,
            'group' => MessageCatalog::groupOf($key),
            'timing' => MessageCatalog::timing($key),
            'when' => $this->reviewRule($key) ?? MessageCatalog::whenSentence($key, $templates),
            // Demande d'avis : l'heure suit la règle des visages, pas un délai.
            'review_rule' => $this->reviewRule($key),
            'email' => $email,
            'sms' => $sms,
            'templates' => $templates,
            'tab' => $tab,
            'variables' => MessageCatalog::variablesFor($key),
            'labels' => array_map(static fn (array $v): string => $v[0], MessageCatalog::VARIABLES),
            'sms_worst' => MessageCatalog::SMS_WORST,
            'history' => $this->editor->history($eventId),
            'blocks' => self::autoBlocks($key),
            'sender' => ['from' => (string) $this->config->get('mail.from_address', ''), 'name' => $sender['name'], 'reply_to' => $sender['reply_to']],
            'test_email' => (string) ($user['email'] ?? ''),
            'test_phone' => (string) ($user['phone'] ?? ''),
            'offer' => $key === 'winback' ? [
                'text' => $this->setting('winback.offer'),
                'code' => $this->setting('winback.coupon_code'),
                'days' => $this->setting('winback.valid_days') ?: '30',
                'coupons' => $this->db->select('SELECT code, label FROM coupons WHERE is_active = 1 ORDER BY code'),
            ] : null,
            'errors' => $errors,
            'flash' => $this->session->pullFlash('notif_ok'),
            'user_name' => $this->session->get('user_name'),
        ], $status);
    }

    /** La demande d'avis suit le visage choisi par le technicien (migration 033). */
    private function reviewRule(string $key): ?string
    {
        return $key === 'review_request' && SatisfactionService::enabled($this->db) ? SatisfactionService::whenSentence($this->db) : null;
    }

    /** POST /admin/notifications/{id} — enregistre texte, délais et canaux. */
    public function update(Request $request): Response
    {
        $eventId = (int) $request->attribute('id');
        $event = $this->db->selectOne('SELECT * FROM notification_events WHERE id = :id', ['id' => $eventId]);
        if ($event === null) {
            $this->session->flash('notif_ok', 'Message introuvable.');

            return Response::redirect('/admin/notifications');
        }
        $key = (string) $event['event_key'];
        $timing = MessageCatalog::timing($key);
        $tab = $request->string('onglet');
        $posted = $request->array('tpl');
        $templates = $this->db->select('SELECT * FROM notification_templates WHERE event_id = :e', ['e' => $eventId]);

        // Garde-fou : aucune variable inconnue n'est enregistrée.
        $errors = [];
        $texts = [];
        foreach ($templates as $t) {
            $in = is_array($posted[$t['id']] ?? null) ? $posted[$t['id']] : [];
            $fields = $t['channel'] === 'email' ? ['subject', 'preheader', 'headline', 'body'] : ['body'];
            foreach ($fields as $f) {
                if (!array_key_exists($f, $in)) {
                    continue;
                }
                $value = self::clean((string) $in[$f], $f === 'body');
                $texts[(int) $t['id']][$f] = $value;
                foreach (MessageCatalog::unknownVariables($value) as $bad) {
                    $errors[] = $bad['raw'] . ' n\'est pas une variable connue'
                        . ($bad['suggestion'] !== null ? ' : vouliez-vous dire « ' . MessageCatalog::label($bad['suggestion']) . ' » ?' : '.');
                }
            }
        }
        if ($errors !== []) {
            return $this->renderEditor($eventId, $tab, $texts, array_values(array_unique($errors)), 422);
        }

        $userId = $this->session->userId();
        $notes = [];
        foreach ($templates as $t) {
            $id = (int) $t['id'];
            $in = is_array($posted[$id] ?? null) ? $posted[$id] : [];
            $changes = $texts[$id] ?? [];
            if (array_key_exists('delay', $in) || array_key_exists('mode', $in)) {
                [$offset, $time] = self::delayFromForm(
                    $timing,
                    (string) ($in['mode'] ?? 'delay'),
                    (int) ($in['delay'] ?? 0),
                    (string) ($in['unit'] ?? 'minutes'),
                    (string) ($in['time'] ?? ''),
                );
                $changes['offset_minutes'] = $offset;
                $changes['send_time'] = $time;
            }
            if (array_key_exists('active_sent', $in)) {
                $changes['is_active'] = !empty($in['active']) ? 1 : 0;
            }
            if ($t['channel'] === 'email' && array_key_exists('brevo', $in)) {
                $changes['brevo_template_id'] = (int) $in['brevo'] > 0 ? (int) $in['brevo'] : null;
            }
            $note = $this->editor->save($id, $changes, $userId);
            if ($note !== null) {
                $notes[] = ($t['channel'] === 'sms' ? 'SMS : ' : 'E-mail : ') . $note;
            }
        }
        if ($request->has('event_active_sent')) {
            $this->editor->setEventActive($eventId, $request->bool('event_active'));
        }
        if ($key === 'winback' && $request->has('offer_text')) {
            foreach (['winback.offer' => $request->string('offer_text'), 'winback.coupon_code' => $request->string('offer_code'), 'winback.valid_days' => (string) max(1, $request->int('offer_days') ?: 30)] as $k => $value) {
                $this->db->run(
                    'INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
                    ['k' => $k, 'v' => trim($value)],
                );
            }
        }

        $this->session->flash('notif_ok', $notes !== [] ? 'Enregistré. ' . implode(' · ', $notes) . '.' : 'Enregistré.');

        return Response::redirect('/admin/notifications/' . $eventId . ($tab !== '' ? '?onglet=' . rawurlencode($tab) : ''));
    }

    /**
     * POST /admin/notifications/{id}/apercu — l'e-mail ou le SMS en cours de
     * saisie, composé avec une vraie réservation. Rien n'est envoyé.
     */
    public function livePreview(Request $request): Response
    {
        $templateId = $this->templateOf((int) $request->attribute('id'), $request->string('channel'));
        if ($templateId === null) {
            return Response::json(['ok' => false, 'message' => 'Canal introuvable.'], 404);
        }
        $preview = $this->notifications->preview($templateId, $this->override($request), $request->int('sample'));
        if ($preview === null) {
            return Response::json(['ok' => false, 'message' => 'Pas encore de réservation pour composer un exemple.']);
        }

        return Response::json([
            'ok' => true,
            'subject' => $preview['subject'],
            'html' => $preview['html'],
            'text' => $preview['text'],
            'label' => $preview['booking'],
            'samples' => $preview['samples'],
            'sample' => $preview['sample'],
            'values' => $preview['values'],
            'unknown' => array_map(
                static fn (array $u): array => ['raw' => $u['raw'], 'suggestion' => $u['suggestion'], 'label' => $u['suggestion'] !== null ? MessageCatalog::label($u['suggestion']) : null],
                MessageCatalog::unknownVariables(implode("\n", $this->override($request))),
            ),
        ]);
    }

    /** POST /admin/notifications/{id}/test — envoie le message à l'admin connecté. */
    public function sendTest(Request $request): Response
    {
        $channel = $request->string('channel') === 'sms' ? 'sms' : 'email';
        $templateId = $this->templateOf((int) $request->attribute('id'), $channel);
        if ($templateId === null) {
            return Response::json(['ok' => false, 'message' => 'Canal introuvable.'], 404);
        }
        $user = $this->currentUser();
        $to = $channel === 'sms' ? (string) ($user['phone'] ?? '') : (string) ($user['email'] ?? '');
        if ($to === '') {
            return Response::json(['ok' => false, 'message' => $channel === 'sms'
                ? 'Aucun numéro sur votre compte : ajoutez-le dans Réglages → Comptes et accès.'
                : 'Aucune adresse sur votre compte : ajoutez-la dans Réglages → Comptes et accès.']);
        }
        $override = $this->override($request);
        if (MessageCatalog::unknownVariables(implode("\n", $override)) !== []) {
            return Response::json(['ok' => false, 'message' => 'Corrigez d\'abord la variable inconnue signalée en orange.']);
        }

        return Response::json($this->notifications->sendTest($templateId, $override, $request->int('sample'), $to));
    }

    /** GET /admin/notifications/version/{id} — une ancienne version, en aperçu. */
    public function version(Request $request): Response
    {
        $v = $this->db->selectOne(
            'SELECT v.*, t.channel, t.event_id FROM notification_template_versions v JOIN notification_templates t ON t.id = v.template_id WHERE v.id = :id',
            ['id' => (int) $request->attribute('id')],
        );
        if ($v === null) {
            return Response::html('<p style="font-family:sans-serif;padding:24px;">Version introuvable.</p>', 404);
        }
        $override = ['body' => (string) $v['body']];
        if ($v['channel'] === 'email') {
            $override += ['subject' => (string) $v['subject'], 'headline' => (string) $v['headline'], 'preheader' => (string) $v['preheader']];
        }
        $preview = $this->notifications->preview((int) $v['template_id'], $override);
        $when = (int) $v['is_original'] === 1 ? 'Texte d\'origine Keepnew' : 'Version du ' . Clock::format(new \DateTimeImmutable((string) $v['created_at'], new \DateTimeZone('UTC')), 'd/m/Y à H:i');
        $banner = '<div style="font-family:Arial,sans-serif;font-size:14px;background:#24355C;color:#fff;padding:12px 16px;">'
            . htmlspecialchars($when, ENT_QUOTES, 'UTF-8')
            . ($v['channel'] === 'email' && $preview !== null ? ' · Objet : <b>' . htmlspecialchars($preview['subject'], ENT_QUOTES, 'UTF-8') . '</b>' : '')
            . '</div>';
        if ($preview === null) {
            return Response::html($banner . '<pre style="white-space:pre-wrap;font-family:sans-serif;padding:24px;">' . htmlspecialchars((string) $v['body'], ENT_QUOTES, 'UTF-8') . '</pre>');
        }
        if ($preview['html'] === '') {
            return Response::html('<!doctype html><meta charset="utf-8"><body style="margin:0;background:#F2F2F5">' . $banner
                . '<p style="max-width:320px;margin:24px auto;padding:12px 14px;border-radius:18px 18px 18px 4px;background:#E5E5EA;font:15px/1.4 Arial,sans-serif;">'
                . nl2br(htmlspecialchars($preview['text'], ENT_QUOTES, 'UTF-8')) . '</p></body>');
        }

        return Response::html((string) preg_replace('/<body([^>]*)>/', '<body$1>' . $banner, $preview['html'], 1));
    }

    /** POST /admin/notifications/version/{id}/restaurer */
    public function restore(Request $request): Response
    {
        $templateId = $this->editor->restore((int) $request->attribute('id'), $this->session->userId());
        if ($templateId === null) {
            $this->session->flash('notif_ok', 'Version introuvable.');

            return Response::redirect('/admin/notifications');
        }
        $tpl = $this->db->selectOne('SELECT event_id, channel FROM notification_templates WHERE id = :id', ['id' => $templateId]);
        $this->session->flash('notif_ok', 'Version restaurée. L\'ancienne reste dans l\'historique.');

        return Response::redirect('/admin/notifications/' . (int) $tpl['event_id'] . '?onglet=' . ($tpl['channel'] === 'sms' ? 'sms' : 'email'));
    }

    /**
     * GET /admin/notifications/apercu/{id} — aperçu d'un modèle tel
     * qu'enregistré (lien direct, ancienne adresse).
     */
    public function preview(Request $request): Response
    {
        $preview = $this->notifications->preview((int) $request->attribute('id'));
        if ($preview === null) {
            return Response::html('<p style="font-family:sans-serif;padding:24px;">Aucune réservation pour faire un aperçu.</p>');
        }
        if ($preview['html'] === '') {
            return Response::html('<p style="font-family:sans-serif;padding:24px;">' . htmlspecialchars($preview['text'], ENT_QUOTES, 'UTF-8') . '</p>');
        }
        $banner = '<div style="font-family:Arial,sans-serif;font-size:13px;background:#24355C;color:#fff;padding:10px 16px;">'
            . 'Aperçu (' . htmlspecialchars($preview['booking'], ENT_QUOTES, 'UTF-8') . ') · Objet : <b>' . htmlspecialchars($preview['subject'], ENT_QUOTES, 'UTF-8') . '</b></div>';

        return Response::html((string) preg_replace('/<body([^>]*)>/', '<body$1>' . $banner, $preview['html'], 1));
    }

    // ------------------------------------------------------------------
    // Apparence des e-mails
    // ------------------------------------------------------------------

    /** GET /admin/notifications/apparence */
    public function appearance(Request $request): Response
    {
        $values = EmailAppearance::load($this->db);
        $sender = EmailAppearance::sender($this->db, $this->config);

        return $this->view->render('admin/notifications/appearance', [
            'csrf' => $this->csrf->field(),
            'csrf_token' => $this->csrf->token(),
            'values' => $values,
            'header_swatches' => EmailAppearance::HEADER_SWATCHES,
            'button_swatches' => EmailAppearance::BUTTON_SWATCHES,
            'logo_url' => $values['email.logo_path'] !== '' ? '/uploads/' . ltrim($values['email.logo_path'], '/') : '',
            'brand' => (string) ($this->setting('company.name') ?: $this->config->get('app.name', 'Keepnew')),
            'company_line' => $this->companyLine(),
            'from_address' => (string) $this->config->get('mail.from_address', ''),
            'default_name' => (string) $this->config->get('mail.from_name', 'Keepnew'),
            'default_reply' => (string) $this->config->get('brevo.reply_to', ''),
            'sender' => $sender,
            'count' => (int) ($this->db->scalar("SELECT COUNT(DISTINCT event_id) FROM notification_templates WHERE channel = 'email'") ?? 0),
            'test_email' => (string) ($this->currentUser()['email'] ?? ''),
            'flash' => $this->session->pullFlash('notif_ok'),
            'error' => $this->session->pullFlash('notif_err'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** POST /admin/notifications/apparence */
    public function saveAppearance(Request $request): Response
    {
        [$values, $error] = $this->appearanceFromRequest($request, true);
        if ($error !== null) {
            $this->session->flash('notif_err', $error);

            return Response::redirect('/admin/notifications/apparence');
        }
        EmailAppearance::save($this->db, $values);
        $this->session->flash('notif_ok', 'Apparence enregistrée : elle s\'applique aux e-mails envoyés à partir de maintenant.');

        return Response::redirect('/admin/notifications/apparence');
    }

    /** POST /admin/notifications/apparence/apercu — exemple avec les réglages en cours. */
    public function appearancePreview(Request $request): Response
    {
        [$values] = $this->appearanceFromRequest($request, false);
        $templateId = $this->sampleTemplate();
        $preview = $templateId !== null ? $this->notifications->preview($templateId, [], 0, $values) : null;
        if ($preview === null) {
            return Response::json(['ok' => false, 'message' => 'Pas encore de réservation pour composer un exemple.']);
        }

        return Response::json(['ok' => true, 'html' => $preview['html'], 'subject' => $preview['subject']]);
    }

    /** POST /admin/notifications/apparence/test */
    public function appearanceTest(Request $request): Response
    {
        [$values] = $this->appearanceFromRequest($request, false);
        $templateId = $this->sampleTemplate();
        $to = (string) ($this->currentUser()['email'] ?? '');
        if ($templateId === null || $to === '') {
            return Response::json(['ok' => false, 'message' => $to === '' ? 'Aucune adresse sur votre compte (Réglages → Comptes et accès).' : 'Aucun e-mail à prendre en exemple.']);
        }

        return Response::json($this->notifications->sendTest($templateId, [], 0, $to, $values));
    }

    /**
     * Réglages d'apparence reçus (enregistrement ou aperçu). Le logo envoyé
     * n'est stocké qu'à l'enregistrement.
     *
     * @return array{0:array<string, string>, 1:?string}
     */
    private function appearanceFromRequest(Request $request, bool $storeLogo): array
    {
        $current = EmailAppearance::load($this->db);
        $values = [
            'email.logo_mode' => $request->string('logo_mode') === 'image' ? 'image' : 'text',
            'email.logo_path' => $current['email.logo_path'],
            'email.header_color' => EmailAppearance::color($request->string('header_color'), $current['email.header_color']),
            'email.button_color' => EmailAppearance::color($request->string('button_color'), $current['email.button_color']),
            'email.signature' => mb_substr(trim($request->string('signature')), 0, 120),
            'email.link_site' => EmailAppearance::url($request->string('link_site')),
            'email.link_facebook' => EmailAppearance::url($request->string('link_facebook')),
            'email.link_instagram' => EmailAppearance::url($request->string('link_instagram')),
            'email.sender_name' => mb_substr(trim(str_replace(['"', '<', '>', "\r", "\n"], '', $request->string('sender_name'))), 0, 60),
            'email.reply_to' => trim($request->string('reply_to')),
        ];
        $error = null;
        if ($values['email.reply_to'] !== '' && filter_var($values['email.reply_to'], FILTER_VALIDATE_EMAIL) === false) {
            $error = 'L\'adresse de réponse n\'est pas valide.';
            $values['email.reply_to'] = $current['email.reply_to'];
        }
        if ($storeLogo) {
            $file = $request->file('logo');
            if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $values['email.logo_path'] = $this->images->storeLogo($file);
                } catch (\RuntimeException $e) {
                    $error = $e->getMessage();
                }
            }
            if ($request->bool('logo_remove')) {
                $values['email.logo_path'] = '';
            }
            if ($values['email.logo_mode'] === 'image' && $values['email.logo_path'] === '') {
                $values['email.logo_mode'] = 'text';
            }
            if (EmailAppearance::contrastWithWhite($values['email.button_color']) < 4.5) {
                $error = 'Avec cette couleur de bouton, le texte blanc devient difficile à lire : choisissez une couleur plus foncée.';
            }
        }

        return [$values, $error];
    }

    // ------------------------------------------------------------------

    /**
     * Saisie en cours (aperçu, test) : seulement les champs envoyés.
     *
     * @return array<string, string>
     */
    private function override(Request $request): array
    {
        $out = [];
        foreach (['subject', 'preheader', 'headline', 'body'] as $f) {
            if ($request->has($f)) {
                $out[$f] = self::clean($request->string($f), $f === 'body');
            }
        }

        return $out;
    }

    private function templateOf(int $eventId, string $channel): ?int
    {
        $id = $this->db->scalar(
            'SELECT id FROM notification_templates WHERE event_id = :e AND channel = :c ORDER BY id LIMIT 1',
            ['e' => $eventId, 'c' => $channel === 'sms' ? 'sms' : 'email'],
        );

        return $id !== null ? (int) $id : null;
    }

    /** E-mail pris en exemple pour l'apparence : la confirmation de rendez-vous. */
    private function sampleTemplate(): ?int
    {
        $id = $this->db->scalar(
            "SELECT t.id FROM notification_templates t JOIN notification_events e ON e.id = t.event_id
              WHERE t.channel = 'email' ORDER BY e.event_key = 'booking_confirmed' DESC, e.event_key = 'appointment_reminder' DESC, t.id LIMIT 1",
        );

        return $id !== null ? (int) $id : null;
    }

    /** @return array<string, mixed>|null */
    private function currentUser(): ?array
    {
        $id = $this->session->userId();

        return $id !== null ? $this->db->selectOne('SELECT id, email, phone, first_name FROM users WHERE id = :id', ['id' => $id]) : null;
    }

    /**
     * « Modifié le 12/12 », « Modifié aujourd'hui », « Texte d'origine »,
     * « Désactivé le 03/12 ».
     *
     * @param array<string, mixed> $event
     * @param list<array<string, mixed>> $templates
     */
    private function statusLabel(array $event, array $templates): string
    {
        $day = static function (string $utc): string {
            $d = Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));

            return $d->format('Y-m-d') === Clock::toDisplay(Clock::nowUtc())->format('Y-m-d') ? 'aujourd\'hui' : 'le ' . $d->format('d/m');
        };
        if ((int) $event['is_active'] !== 1) {
            return !empty($event['updated_at']) ? 'Désactivé ' . $day((string) $event['updated_at']) : 'Désactivé';
        }
        $last = null;
        foreach ($templates as $t) {
            if (!empty($t['updated_at']) && ($last === null || $t['updated_at'] > $last)) {
                $last = (string) $t['updated_at'];
            }
        }

        return $last !== null ? 'Modifié ' . $day($last) : 'Texte d\'origine';
    }

    /**
     * Blocs que le gabarit ajoute de lui-même, selon le message.
     *
     * @return list<array{title:string, text:string, button?:string}>
     */
    private static function autoBlocks(string $event): array
    {
        $scope = MessageCatalog::scope($event);
        $blocks = [];
        if ($scope === 'booking' && in_array($event, ['booking_confirmed', 'appointment_reminder', 'booking_rescheduled', 'booking_created', 'booking_cancelled'], true)) {
            $blocks[] = ['title' => 'Récapitulatif du rendez-vous', 'text' => 'Date, heure, prestations, adresse, technicien'];
        }
        if (in_array($event, ['booking_confirmed', 'appointment_reminder', 'booking_rescheduled'], true)) {
            $blocks[] = ['title' => 'Pour que tout se passe bien', 'text' => 'Conseils de chaque prestation, réglés dans Services'];
        }
        if (in_array($event, ['invoice_issued', 'credit_note_issued'], true)) {
            $blocks[] = ['title' => 'Document PDF joint', 'text' => $event === 'invoice_issued' ? 'Facture ou ticket TVA, et la façon de payer' : 'Note de crédit'];
        }
        if ($scope === 'subscription') {
            $blocks[] = ['title' => 'Solde de l\'abonnement', 'text' => 'Nettoyages restants, prochains passages'];
        }
        if ($scope === 'rug') {
            $blocks[] = ['title' => 'Récapitulatif des tapis', 'text' => 'Numéros, montant, passage prévu'];
        }
        if ($scope === 'series' && $event !== 'series_stopped') {
            $blocks[] = ['title' => 'Liste des dates', 'text' => 'Toutes les dates à venir, l\'heure et le prix par rendez-vous'];
        }
        if ($scope === 'request') {
            $blocks[] = ['title' => 'Récapitulatif de la demande', 'text' => 'Ce que le client a demandé, devis s\'il y en a un'];
        }
        $button = match (true) {
            $event === 'cart_abandoned' => 'Reprendre ma réservation',
            in_array($event, ['booking_link', 'booking_link_reminder'], true) => 'Choisir ma date',
            $event === 'review_request' => 'Laisser un avis',
            in_array($event, ['maintenance_reminder', 'winback'], true) => 'Reprendre rendez-vous',
            str_starts_with($event, 'quote_') => 'Voir le devis',
            $scope === 'subscription' => 'Gérer mon abonnement',
            $scope === 'rug' => 'Suivre mes tapis',
            $scope === 'request', $event === 'series_stopped' => '',
            $scope === 'series' => 'Gérer mes rendez-vous',
            in_array($event, ['invoice_issued', 'credit_note_issued', 'booking_cancelled', 'job_completed'], true) => '',
            default => 'Gérer mon rendez-vous',
        };
        if ($button !== '') {
            $blocks[] = ['title' => 'Bouton', 'text' => 'Ouvre la bonne page pour le client', 'button' => $button];
        }
        if (in_array($event, ['maintenance_reminder', 'winback'], true)) {
            $blocks[] = ['title' => 'Lien de désinscription', 'text' => 'Obligatoire dans les relances'];
        }

        return $blocks;
    }

    /**
     * Valeurs du formulaire de délai pour un modèle.
     *
     * @param array<string, mixed> $tpl
     * @return array{mode:string, value:int, unit:string, time:string}
     */
    public static function delayForm(array $tpl): array
    {
        $offset = (int) $tpl['offset_minutes'];
        $time = NotificationService::sendTime($tpl);
        if ($time !== null) {
            $days = max(0, (int) round(-$offset / 1440));

            return ['mode' => match ($days) { 0 => 'same', 1 => 'eve', default => 'twodays' }, 'value' => 0, 'unit' => 'hours', 'time' => sprintf('%02d:%02d', $time[0], $time[1])];
        }
        [$v, $u] = self::offsetForForm($offset);

        return ['mode' => 'delay', 'value' => $v, 'unit' => $u, 'time' => '18:00'];
    }

    /**
     * Formulaire de délai → [minutes signées, heure fixe ou null].
     *
     * @return array{0:int, 1:?string}
     */
    public static function delayFromForm(string $timing, string $mode, int $value, string $unit, string $time): array
    {
        if ($timing === 'before' && in_array($mode, ['same', 'eve', 'twodays'], true)
            && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($time), $m) === 1) {
            $days = ['same' => 0, 'eve' => 1, 'twodays' => 2][$mode];

            return [-$days * 1440, sprintf('%02d:%02d', (int) $m[1], (int) $m[2])];
        }

        return [self::offsetFromForm($timing, $value, $unit), null];
    }

    /**
     * Délai saisi (« 2 jours avant », « 30 minutes après ») → minutes signées
     * (négatif = avant le rendez-vous).
     */
    public static function offsetFromForm(string $timing, int $value, string $unit): int
    {
        if ($timing === 'immediate' || $timing === 'category') {
            return 0;
        }
        $factor = match ($unit) {
            'days' => 1440,
            'hours' => 60,
            default => 1,
        };
        $minutes = max(0, $value) * $factor;

        return $timing === 'before' ? -$minutes : $minutes;
    }

    /**
     * Minutes signées → [valeur, unité] la plus lisible (2880 → 2 jours).
     *
     * @return array{0:int, 1:string}
     */
    public static function offsetForForm(int $offset): array
    {
        $abs = abs($offset);
        if ($abs !== 0 && $abs % 1440 === 0) {
            return [intdiv($abs, 1440), 'days'];
        }
        if ($abs !== 0 && $abs % 60 === 0) {
            return [intdiv($abs, 60), 'hours'];
        }

        return [$abs, 'minutes'];
    }

    /** Texte saisi : fins de ligne normalisées, espaces superflus retirés. */
    private static function clean(string $value, bool $multiline): string
    {
        $v = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $value);
        if (!$multiline) {
            $v = str_replace("\n", ' ', $v);
        }
        $v = (string) preg_replace("/[ \t]+\n/", "\n", $v);
        $v = (string) preg_replace("/\n{3,}/", "\n\n", $v);

        return trim($v);
    }

    private function companyLine(): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R|\\\\n/', $this->setting('company.address')) ?: [])));
        $city = $lines !== [] ? trim((string) preg_replace('/^\d{4,5}\s+/', '', (string) end($lines))) : '';
        $host = (string) preg_replace('/^www\./', '', strtolower((string) parse_url($this->setting('company.booking_page_url'), PHP_URL_HOST)));

        return implode(' · ', array_filter([
            $this->setting('company.name') ?: 'Keepnew',
            $city,
            $this->setting('company.phone'),
            preg_match('/^(localhost|[\d.]+)$/', $host) === 1 ? '' : $host,
        ]));
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }

    /**
     * Tâche planifiée : dernier passage et messages en retard. Sans elle,
     * tout message différé (rappels, déplacement, demande d'avis, relances)
     * reste « en attente ».
     *
     * @return array{last:?string, minutes:?int, late:int}
     */
    /** @return array{paused:bool, since:?string, queued:int, catchup:array{per_day:int, remaining:int, sent:int}} */
    private function pauseState(): array
    {
        $paused = SendingPause::isPaused($this->db);
        $at = $paused ? SendingPause::pausedAt($this->db) : SendingPause::activeSince($this->db);
        $display = null;
        if ($at !== null) {
            try {
                $display = Clock::format(new \DateTimeImmutable($at, new \DateTimeZone('UTC')), 'd/m/Y à H:i');
            } catch (\Exception) {
                $display = null;
            }
        }
        $queued = $paused ? (int) ($this->db->scalar(
            "SELECT COUNT(*) FROM notifications_log WHERE status = 'queued' AND (scheduled_at IS NULL OR scheduled_at <= :t)",
            ['t' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        ) ?? 0) : 0;

        // Rattrapage de la relance « entretien » : combien d'anciens clients
        // sont concernés (avant la reprise) ou restent à relancer (après).
        $perDay = SendingPause::catchupPerDay($this->db);
        $catchup = ['per_day' => $perDay, 'remaining' => 0, 'sent' => 0];
        if ($paused) {
            $catchup['remaining'] = count($this->notifications->maintenanceCatchupCandidates(Clock::nowUtc()->format('Y-m-d H:i:s')));
        } elseif ($perDay > 0 && ($since = SendingPause::activeSince($this->db)) !== null) {
            $catchup['remaining'] = count($this->notifications->maintenanceCatchupCandidates($since));
            $catchup['sent'] = (int) ($this->db->scalar(
                "SELECT COUNT(DISTINCT followup_id) FROM notifications_log WHERE event_key = :e AND followup_id IS NOT NULL AND scheduled_at >= :s",
                ['e' => NotificationService::MAINTENANCE, 's' => $since],
            ) ?? 0);
        }

        return ['paused' => $paused, 'since' => $display, 'queued' => $queued, 'catchup' => $catchup];
    }

    private function cronState(): array
    {
        $last = $this->setting('cron.last_run_at');
        $late = (int) ($this->db->scalar(
            "SELECT COUNT(*) FROM notifications_log WHERE status = 'queued' AND scheduled_at < :t",
            ['t' => Clock::nowUtc()->modify('-15 minutes')->format('Y-m-d H:i:s')],
        ) ?? 0);
        $minutes = null;
        $display = null;
        if ($last !== '') {
            try {
                $at = new \DateTimeImmutable($last, new \DateTimeZone('UTC'));
                $minutes = (int) floor((Clock::nowUtc()->getTimestamp() - $at->getTimestamp()) / 60);
                $display = Clock::format($at, 'd/m/Y H:i');
            } catch (\Exception) {
                $minutes = null;
            }
        }

        return ['last' => $display, 'minutes' => $minutes, 'late' => $late];
    }
}

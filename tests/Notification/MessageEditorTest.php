<?php

declare(strict_types=1);

namespace Keepnew\Tests\Notification;

use Keepnew\Admin\NotificationController;
use Keepnew\Core\Database;
use Keepnew\Notification\EmailAppearance;
use Keepnew\Notification\EmailComposer;
use Keepnew\Notification\MessageCatalog;
use Keepnew\Notification\MessageEditor;
use Keepnew\Notification\SmsLength;
use PHPUnit\Framework\TestCase;

/**
 * Espace d'édition des messages : variables, délais, longueur des SMS,
 * apparence, mise en forme du texte et historique des versions.
 */
final class MessageEditorTest extends TestCase
{
    public function testUnknownVariablesAndSuggestion(): void
    {
        self::assertSame([], MessageCatalog::unknownVariables('Bonjour {{customer.first_name}}, à {{job.when_label}}'));

        $bad = MessageCatalog::unknownVariables('Bonjour {{prenon}} et {prénom}');
        self::assertCount(2, $bad);
        self::assertSame('{{prenon}}', $bad[0]['raw']);
        self::assertSame('customer.first_name', $bad[0]['suggestion']);
        self::assertSame('customer.first_name', $bad[1]['suggestion']);

        self::assertNull(MessageCatalog::suggest('zzzzzzzzzzzz'));
    }

    public function testDelayLabels(): void
    {
        self::assertSame('48 h avant', MessageCatalog::delayLabelFor(['offset_minutes' => -2880, 'send_time' => null]));
        self::assertSame('la veille à 18:30', MessageCatalog::delayLabelFor(['offset_minutes' => -1440, 'send_time' => '18:30:00']));
        self::assertSame('le jour même à 9:00', MessageCatalog::delayLabelFor(['offset_minutes' => 0, 'send_time' => '09:00']));
        self::assertSame('tout de suite', MessageCatalog::delayLabelFor(['offset_minutes' => 0, 'send_time' => null]));
        self::assertStringEndsWith('après', MessageCatalog::delayLabelFor(['offset_minutes' => 30, 'send_time' => null]));
        self::assertSame('après', MessageCatalog::afterWhat('événement-inconnu'));
    }

    public function testDelayFormRoundTrip(): void
    {
        self::assertSame([-1440, '18:30'], NotificationController::delayFromForm('before', 'eve', 0, 'hours', '18:30'));
        self::assertSame([0, '09:05'], NotificationController::delayFromForm('before', 'same', 0, 'hours', '9:05'));
        self::assertSame([-120, null], NotificationController::delayFromForm('before', 'delay', 2, 'hours', '18:00'));
        self::assertSame([2880, null], NotificationController::delayFromForm('after', 'delay', 2, 'days', ''));
        // Heure invalide : retombe sur le délai saisi.
        self::assertSame([-60, null], NotificationController::delayFromForm('before', 'eve', 1, 'hours', '25:00'));

        $form = NotificationController::delayForm(['offset_minutes' => -1440, 'send_time' => '18:30:00']);
        self::assertSame('eve', $form['mode']);
        self::assertSame('18:30', $form['time']);
        $form = NotificationController::delayForm(['offset_minutes' => -2880, 'send_time' => null]);
        self::assertSame(['delay', 2, 'days'], [$form['mode'], $form['value'], $form['unit']]);
    }

    public function testSmsLength(): void
    {
        $one = SmsLength::measure('Keepnew : rendez-vous confirmé.');
        self::assertFalse($one['unicode']);
        self::assertSame(1, $one['parts']);

        $curly = SmsLength::measure('Keepnew : c’est confirmé.');
        self::assertTrue($curly['unicode']);
        self::assertSame(['’'], $curly['bad']);

        self::assertSame(1, SmsLength::count(str_repeat('a', 160)));
        self::assertSame(2, SmsLength::count(str_repeat('a', 161)));
        // € compte double en GSM.
        self::assertSame(2, SmsLength::count(str_repeat('a', 159) . '€'));
        // Une variable compte pour sa longueur la plus défavorable.
        self::assertSame(MessageCatalog::SMS_WORST['job.sms_when'], SmsLength::measure('{{job.sms_when}}')['chars']);
        self::assertSame(20, SmsLength::measure('{{job.address}}')['chars']);
    }

    public function testVersionNote(): void
    {
        $before = ['channel' => 'email', 'subject' => 'A', 'headline' => 'T', 'preheader' => '', 'body' => 'x', 'offset_minutes' => 0, 'send_time' => null, 'is_active' => 1];
        self::assertNull(MessageEditor::note($before, $before));
        self::assertSame('Objet modifié, texte modifié', MessageEditor::note($before, ['subject' => 'B', 'body' => 'y'] + $before));

        $sms = ['channel' => 'sms', 'body' => str_repeat('a', 200), 'offset_minutes' => -120, 'send_time' => null, 'is_active' => 1];
        self::assertSame('SMS raccourci (2 SMS → 1 SMS)', MessageEditor::note($sms, ['body' => 'court'] + $sms));
        self::assertSame('Délai modifié (la veille à 18:30)', MessageEditor::note($sms, ['offset_minutes' => -1440, 'send_time' => '18:30'] + $sms));
    }

    public function testAppearanceHelpers(): void
    {
        self::assertSame('#24355C', EmailAppearance::color('24355c', '#000000'));
        self::assertSame('#000000', EmailAppearance::color('bleu', '#000000'));
        self::assertSame('https://keepnew.be', EmailAppearance::url('keepnew.be'));
        self::assertSame('', EmailAppearance::url('javascript:alert(1)'));
        self::assertGreaterThan(8.0, EmailAppearance::contrastWithWhite('#24355C'));
        self::assertLessThan(2.0, EmailAppearance::contrastWithWhite('#F5F1E8'));
    }

    public function testInlineFormatting(): void
    {
        $inline = new \ReflectionMethod(EmailComposer::class, 'inline');
        $html = (string) $inline->invoke(null, 'Un **gras**, un *italique* et [nos conseils](https://keepnew.be/conseils) <b>');
        self::assertStringContainsString('<b>gras</b>', $html);
        self::assertStringContainsString('<i>italique</i>', $html);
        self::assertStringContainsString('<a href="https://keepnew.be/conseils"', $html);
        self::assertStringContainsString('>nos conseils</a>', $html);
        self::assertStringContainsString('&lt;b&gt;', $html);
        // Un astérisque isolé reste tel quel.
        self::assertStringNotContainsString('<i>', (string) $inline->invoke(null, '2 * 3 = 6'));
    }

    public function testSaveAndRestoreKeepHistory(): void
    {
        $db = $this->database();
        $tpl = $db->selectOne("SELECT t.* FROM notification_templates t WHERE t.channel = 'email' ORDER BY t.id LIMIT 1");
        if ($tpl === null) {
            self::markTestSkipped('Aucun modèle d\'e-mail en base.');
        }
        $id = (int) $tpl['id'];
        $editor = new MessageEditor($db);
        $db->run('START TRANSACTION');
        try {
            self::assertNull($editor->save($id, ['subject' => $tpl['subject']], null));
            self::assertSame('Objet modifié', $editor->save($id, ['subject' => 'Objet de test'], null));
            $origin = $editor->origin($id);
            self::assertNotNull($origin);
            self::assertSame((string) $tpl['subject'], (string) $origin['subject']);

            self::assertSame($id, $editor->restore((int) $origin['id'], null));
            $now = $db->selectOne('SELECT subject FROM notification_templates WHERE id = :id', ['id' => $id]);
            self::assertSame((string) $tpl['subject'], (string) $now['subject']);
            $last = $db->selectOne('SELECT note FROM notification_template_versions WHERE template_id = :t ORDER BY id DESC LIMIT 1', ['t' => $id]);
            self::assertSame('Restauré : texte d\'origine', $last['note']);
        } finally {
            $db->run('ROLLBACK');
        }
    }

    private function database(): Database
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        try {
            $pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }

        return new Database($pdo);
    }
}

<?php

declare(strict_types=1);

namespace Keepnew\Tests\Core;

use Keepnew\Core\View;
use PHPUnit\Framework\TestCase;

/**
 * Les styles et scripts portent la date du fichier : pas de vieille version
 * gardée par le navigateur après un envoi FTP.
 */
final class ViewTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kn-view-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/views', 0777, true);
        mkdir($this->root . '/public/assets', 0777, true);
        file_put_contents($this->root . '/public/assets/admin.css', 'a{}');
        touch($this->root . '/public/assets/admin.css', 1700000000);
        file_put_contents($this->root . '/views/page.php', '<link href="/assets/admin.css"><script src="/assets/absent.js"></script>'
            . '<link href="/assets/admin.css?v=9"><img src="/assets/logo.svg"><a href="/admin/accueil"><?= $e($data[\'t\']) ?></a>');
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/public/assets/admin.css');
        unlink($this->root . '/views/page.php');
        rmdir($this->root . '/public/assets');
        rmdir($this->root . '/public');
        rmdir($this->root . '/views');
        rmdir($this->root);
    }

    public function testStylesAndScriptsCarryTheFileDate(): void
    {
        $html = (new View($this->root . '/views'))->render('page', ['t' => 'href="/assets/admin.css"'])->body();

        self::assertStringContainsString('<link href="/assets/admin.css?v=1700000000">', $html);
        self::assertStringContainsString('src="/assets/absent.js"', $html, 'Fichier absent : adresse inchangée.');
        self::assertStringContainsString('href="/assets/admin.css?v=9"', $html, 'Version déjà écrite : gardée.');
        self::assertStringContainsString('src="/assets/logo.svg"', $html);
        self::assertStringContainsString('href=&quot;/assets/admin.css&quot;', $html, 'Un texte saisi n\'est pas touché.');
    }
}

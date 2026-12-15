<?php

declare(strict_types=1);

namespace Keepnew\Tests\Support;

use Keepnew\Support\Env;
use PHPUnit\Framework\TestCase;

final class EnvTest extends TestCase
{
    public function testInlineCommentsAreNotPartOfTheValue(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, implode("\n", [
            '# commentaire',
            'APP_ENV=production              # production | staging | local',
            'APP_KEY=                        # clé aléatoire',
            'SMS_PROVIDER=brevo   # none | twilio | brevo',
            'MAIL_FROM_NAME="Keepnew # SRL"   # nom',
            'PASS=abc#def',
            "Q='a b'",
            'EMPTY=',
        ]));
        try {
            self::assertSame([
                'APP_ENV' => 'production',
                'APP_KEY' => '',
                'SMS_PROVIDER' => 'brevo',
                'MAIL_FROM_NAME' => 'Keepnew # SRL',
                'PASS' => 'abc#def',
                'Q' => 'a b',
                'EMPTY' => '',
            ], Env::load($file));
        } finally {
            unlink($file);
        }
    }
}

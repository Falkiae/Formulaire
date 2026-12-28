<?php

declare(strict_types=1);

namespace Keepnew\Tests\Push;

use Keepnew\Push\WebPush;
use PHPUnit\Framework\TestCase;

/** Chiffrement et adresses acceptées (sans base de données). */
final class WebPushTest extends TestCase
{
    /** Exemple officiel de la norme (RFC 8291, section 5). */
    public function testEncryptionMatchesTheStandardExample(): void
    {
        $private = WebPush::decode('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
        $public = WebPush::decode('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
        $der = hex2bin('30770201010420') . $private . hex2bin('a00a06082a8648ce3d030107a144034200') . $public;
        $key = openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n");
        self::assertNotFalse($key);

        $out = WebPush::encrypt(
            'When I grow up, I want to be a watermelon',
            WebPush::decode('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
            WebPush::decode('BTBZMqHH6r4Tts7J_aSIgg'),
            $key,
            WebPush::decode('DGv6ra1nlYgDCS1FRnbzlw'),
        );

        self::assertSame(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
            WebPush::encode($out),
        );
    }

    public function testOnlyBrowserServicesAreAccepted(): void
    {
        foreach ([
            'https://fcm.googleapis.com/fcm/send/abc:def',
            'https://web.push.apple.com/QOabc',
            'https://updates.push.services.mozilla.com/wpush/v2/abc',
            'https://wns2-par02p.notify.windows.com/w/?token=abc',
        ] as $ok) {
            self::assertTrue(WebPush::knownService($ok), $ok);
        }
        foreach ([
            'http://fcm.googleapis.com/x', 'https://exemple.be/x', 'https://fcm.googleapis.com.exemple.be/x', 'https://127.0.0.1/x',
            'https://fcm.googleapis.com@exemple.be/x', 'https://fcm.googleapis.com:8443/x', 'https://evilpush.apple.com.be/', '', 'https://xpush.apple.com/a',
        ] as $no) {
            self::assertFalse(WebPush::knownService($no), $no);
        }
    }

    public function testKeysFromTheBrowserAreChecked(): void
    {
        $p = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
        self::assertTrue(WebPush::validKeys($p, 'BTBZMqHH6r4Tts7J_aSIgg'));
        self::assertFalse(WebPush::validKeys($p, 'abc'));
        self::assertFalse(WebPush::validKeys('BAAA', 'BTBZMqHH6r4Tts7J_aSIgg'));
        self::assertFalse(WebPush::validKeys(WebPush::encode("\x04" . str_repeat("\x01", 64)), 'BTBZMqHH6r4Tts7J_aSIgg'));
    }
}

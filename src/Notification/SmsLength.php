<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Longueur d'un SMS : 160 caractères GSM pour 1 SMS, 153 par SMS ensuite ;
 * un seul caractère hors GSM (guillemet courbe, emoji) passe tout le message
 * en Unicode (70, puis 67 par SMS). Les variables comptent pour leur longueur
 * la plus longue probable (MessageCatalog::SMS_WORST, 20 sinon).
 */
final class SmsLength
{
    public const GSM = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
    public const EXT = "^{}\\[~]|€";

    /** Nombre de SMS facturés pour ce modèle. */
    public static function count(string $template): int
    {
        $info = self::measure($template);

        return $info['parts'];
    }

    /**
     * @return array{chars:int, parts:int, unicode:bool, bad:list<string>}
     */
    public static function measure(string $template): array
    {
        $text = (string) preg_replace_callback(
            '/\{\{\s*([a-z_.]+)\s*\}\}/',
            static fn (array $m): string => str_repeat('x', MessageCatalog::SMS_WORST[$m[1]] ?? 20),
            $template,
        );
        $gsm = mb_str_split(self::GSM);
        $ext = mb_str_split(self::EXT);
        $n = 0;
        $bad = [];
        foreach (mb_str_split($text) as $c) {
            if (in_array($c, $gsm, true)) {
                $n++;
            } elseif (in_array($c, $ext, true)) {
                $n += 2;
            } else {
                $n++;
                $bad[$c] = $c;
            }
        }
        $unicode = $bad !== [];
        if ($unicode) {
            $n = mb_strlen($text);
            $parts = $n <= 70 ? 1 : (int) ceil($n / 67);
        } else {
            $parts = $n <= 160 ? 1 : (int) ceil($n / 153);
        }

        return ['chars' => $n, 'parts' => max(1, $parts), 'unicode' => $unicode, 'bad' => array_values($bad)];
    }
}

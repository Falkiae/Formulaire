<?php

declare(strict_types=1);

namespace Keepnew\Push;

/** Tous les envois partent en même temps : un service lent ne retient pas les autres. */
final class CurlPushTransport implements PushTransport
{
    public function send(array $messages): array
    {
        $codes = [];
        foreach (array_chunk($messages, 20, true) as $batch) {
            $multi = curl_multi_init();
            $handles = [];
            foreach ($batch as $key => $m) {
                $h = curl_init($m['url']);
                curl_setopt_array($h, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $m['body'],
                    CURLOPT_HTTPHEADER => $m['headers'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT => 8,
                ]);
                curl_multi_add_handle($multi, $h);
                $handles[$key] = $h;
            }
            do {
                $status = curl_multi_exec($multi, $running);
                if ($running > 0) {
                    curl_multi_select($multi, 0.5);
                }
            } while ($running > 0 && $status === CURLM_OK);
            foreach ($handles as $key => $h) {
                $codes[$key] = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
                curl_multi_remove_handle($multi, $h);
                curl_close($h);
            }
            curl_multi_close($multi);
        }

        return $codes;
    }
}

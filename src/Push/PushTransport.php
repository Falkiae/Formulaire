<?php

declare(strict_types=1);

namespace Keepnew\Push;

/** Porte les notifications chiffrées jusqu'aux services des navigateurs. */
interface PushTransport
{
    /**
     * @param array<int|string, array{url:string, headers:list<string>, body:string}> $messages
     * @return array<int|string, int> code HTTP de chaque envoi (0 = pas de réponse)
     */
    public function send(array $messages): array;
}

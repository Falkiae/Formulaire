<?php

declare(strict_types=1);

namespace Keepnew\Http\Api;

use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Geo\AddressDirectory;

/**
 * API publique — suggestions de rues pendant la saisie de l'adresse.
 */
final class AddressApiController
{
    public function __construct(private readonly AddressDirectory $directory)
    {
    }

    /**
     * GET /api/addresses/streets?postal=4000&q=fero
     */
    public function streets(Request $request): Response
    {
        return Response::json([
            'streets' => $this->directory->streets($request->string('postal'), $request->string('q')),
        ]);
    }
}

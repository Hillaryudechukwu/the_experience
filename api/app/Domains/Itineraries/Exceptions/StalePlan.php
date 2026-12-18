<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Exceptions;

use Illuminate\Http\Exceptions\HttpResponseException;

final class StalePlan extends HttpResponseException
{
    public function __construct(int $revision)
    {
        parent::__construct(response()->json([
            'code' => 'stale_revision',
            'message' => 'The plan changed. Refresh and try again.',
            'revision' => $revision,
        ], 409));
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Exceptions;

use Illuminate\Http\Exceptions\HttpResponseException;

/** The traveller changed the trip while its plan was being made, so the plan answers the wrong question. */
final class JourneyChanged extends HttpResponseException
{
    public function __construct()
    {
        parent::__construct(response()->json([
            'code' => 'journey_changed',
            'message' => 'Your trip details changed while this plan was being made, so your previous plan was kept. Build it again to use the new details.',
            'retryable' => true,
        ], 409));
    }
}

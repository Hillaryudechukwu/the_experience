<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Exceptions;

use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The generated plan failed its own post-save check and was rolled back.
 * The previous plan is still the current one. Safe to retry.
 */
final class PlanNotPublished extends HttpResponseException
{
    public function __construct(public readonly string $reason)
    {
        report(new \RuntimeException('Generated plan rolled back: '.$reason));

        parent::__construct(response()->json([
            'code' => 'plan_not_published',
            'message' => 'We could not finish this plan safely, so your previous plan was kept. Try again.',
            'reason' => $reason,
            'retryable' => true,
        ], 409));
    }
}

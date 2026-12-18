<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Exceptions;

use Illuminate\Http\Exceptions\HttpResponseException;

final class ScheduleRejected extends HttpResponseException
{
    /**
     * @param  array<string, mixed>  $result
     */
    public function __construct(array $result, int $revision)
    {
        parent::__construct(response()->json([
            'message' => $result['message'] ?? 'This visit cannot be saved.',
            'code' => $result['code'] ?? 'blocked',
            'decision' => $result['decision'] ?? 'blocked',
            'issues' => $result['issues'] ?? [],
            'evidence' => $result['evidence'] ?? [],
            'acknowledge_required' => (bool) ($result['acknowledge_required'] ?? false),
            'revision' => $revision,
            'alternatives' => [],
        ], 422));
    }
}

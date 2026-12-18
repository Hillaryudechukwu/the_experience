<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Services;

use App\Domains\Billing\Services\EntitlementService;
use App\Domains\Shared\ValueObjects\Actor;

/**
 * Whether sandbox ticketing may appear in ordinary customer journeys.
 */
final readonly class SandboxAccess
{
    public function __construct(private EntitlementService $entitlements) {}

    public function allows(?Actor $actor = null): bool
    {
        if (! app()->environment('production')) {
            return true;
        }

        /* Turned on deliberately for a production QA window: everyone sees it. */
        if ((bool) config('experience.providers.sandbox.expose_in_production', false)) {
            return true;
        }

        return $actor !== null && $this->entitlements->isTester($actor);
    }

    public function isSandboxProvider(string $provider): bool
    {
        return $provider === 'sandbox';
    }
}

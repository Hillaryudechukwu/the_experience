<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\ExternalSources\Services\SandboxAccess;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\Actor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SandboxIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sandbox_is_available_outside_production(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertTrue(app(SandboxAccess::class)->allows(new Actor(guestSessionId: (string) Str::uuid())));
    }

    public function test_production_hides_sandbox_from_ordinary_accounts(): void
    {
        $this->app['env'] = 'production';
        config(['experience.providers.sandbox.expose_in_production' => false]);
        config(['experience.billing.tester_emails' => ['qa@example.com']]);

        $guest = GuestSession::create(['token' => Str::random(40)]);
        $ordinary = User::factory()->create(['email' => 'traveller@example.com']);
        $tester = User::factory()->create(['email' => 'qa@example.com']);

        $access = app(SandboxAccess::class);

        $this->assertFalse($access->allows(new Actor(guestSessionId: $guest->id)));
        $this->assertFalse($access->allows(new Actor(userId: $ordinary->id)));
        $this->assertTrue($access->allows(new Actor(userId: $tester->id)));
    }

    public function test_production_flag_shows_sandbox_to_signed_in_accounts_too(): void
    {
        $this->app['env'] = 'production';
        config(['experience.providers.sandbox.expose_in_production' => true]);
        config(['experience.billing.tester_emails' => ['qa@example.com']]);

        $ordinary = User::factory()->create(['email' => 'traveller@example.com']);

        $this->assertTrue(app(SandboxAccess::class)->allows(new Actor(userId: $ordinary->id)));
    }
}

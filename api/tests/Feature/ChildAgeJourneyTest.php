<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Identity\Models\GuestSession;
use App\Domains\Journeys\Models\Journey;
use App\Domains\Journeys\Models\JourneyContextSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/**
 * PR99-05 FAM01–FAM08: optional child ages, saved with the journey, kept
 * consistent with the number of children, and never copied into per-request
 * records or logs. Synthetic fixtures.
 */
class ChildAgeJourneyTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    private string $destinationId;

    private GuestSession $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $london = $this->destination(['name' => 'London', 'timezone' => 'Europe/London']);
        $this->destinationId = $london->id;
        $this->experience($london, ['title' => 'Toy Museum', 'categories' => ['family']]);
        $this->guest = GuestSession::create(['token' => Str::random(40)]);
    }

    /** FAM01/FAM02: ages are saved and read back, and skipping them is fine. */
    public function test_fam01_02_ages_persist_and_are_optional(): void
    {
        $with = $this->create(['children' => 2, 'child_ages' => [6, 11]])->assertCreated();
        $this->assertSame([6, 11], $with->json('data.child_ages'));
        $this->assertSame([6, 11], $this->getJson('/api/journeys/'.$with->json('data.id'), $this->headers())->json('data.child_ages'));

        $skipped = $this->create(['children' => 2])->assertCreated();
        $this->assertSame([], $skipped->json('data.child_ages'));

        $partial = $this->create(['children' => 2, 'child_ages' => [4]])->assertCreated();
        $this->assertSame([4], $partial->json('data.child_ages'), 'One age given for two children is kept as given.');
    }

    /** FAM03: only whole ages from 0 to 17, and never more ages than children. */
    public function test_fam03_invalid_ages_are_rejected(): void
    {
        foreach ([[-1], [18], ['six'], [6.5]] as $ages) {
            $this->create(['children' => 1, 'child_ages' => $ages])->assertUnprocessable()->assertJsonValidationErrors('child_ages.0');
        }
        $this->create(['children' => 1, 'child_ages' => [5, 7]])->assertUnprocessable()->assertJsonValidationErrors('child_ages');
        $this->create(['children' => 0, 'child_ages' => [5]])->assertUnprocessable()->assertJsonValidationErrors('child_ages');
        $this->assertSame(0, Journey::query()->count());
    }

    /** FAM04/FAM05: fewer children drops extra ages; no children clears them. */
    public function test_fam04_05_obsolete_ages_are_removed(): void
    {
        $id = $this->create(['children' => 3, 'child_ages' => [3, 8, 12]])->json('data.id');

        $this->patchJson("/api/journeys/{$id}", ['children' => 2], $this->headers())->assertOk()->assertJsonPath('data.child_ages', [3, 8]);
        $this->patchJson("/api/journeys/{$id}", ['children' => 0], $this->headers())->assertOk()->assertJsonPath('data.child_ages', []);
    }

    /** FAM06: an update that does not mention ages keeps them; one that does replaces them. */
    public function test_fam06_updates_keep_or_replace_ages(): void
    {
        $id = $this->create(['children' => 2, 'child_ages' => [5, 9]])->json('data.id');

        $this->patchJson("/api/journeys/{$id}", ['adults' => 3], $this->headers())->assertOk()->assertJsonPath('data.child_ages', [5, 9]);
        $this->patchJson("/api/journeys/{$id}", ['child_ages' => [10]], $this->headers())->assertOk()->assertJsonPath('data.child_ages', [10]);
        $this->patchJson("/api/journeys/{$id}", ['child_ages' => [1, 2, 3]], $this->headers())->assertUnprocessable();
        $this->assertSame([10], Journey::query()->find($id)->child_ages);
    }

    /** FAM07: a journey from before ages existed (children, no ages) still works everywhere. */
    public function test_fam07_legacy_journey_without_ages_is_compatible(): void
    {
        /* Older rows: no ages at all, or more ages than children (saved before this rule). */
        $none = $this->create(['children' => 1])->json('data.id');
        $this->getJson("/api/journeys/{$none}", $this->headers())->assertOk()->assertJsonPath('data.child_ages', []);

        $id = $this->create(['children' => 1])->json('data.id');
        Journey::query()->whereKey($id)->update(['child_ages' => json_encode([5, 9])]);
        $this->getJson("/api/journeys/{$id}", $this->headers())->assertOk();
        $this->patchJson("/api/journeys/{$id}", ['adults' => 3], $this->headers())->assertOk()->assertJsonPath('data.child_ages', [5, 9]);
        $this->patchJson("/api/journeys/{$id}", ['children' => 1], $this->headers())->assertOk()->assertJsonPath('data.child_ages', [5]);
    }

    /** FAM08: ages are used, but not copied into per-request records or logs. */
    public function test_fam08_ages_stay_out_of_snapshots_and_logs(): void
    {
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = json_encode([$message->message, $message->context]);
        });

        $id = $this->create(['children' => 2, 'child_ages' => [7, 13]])->json('data.id');
        $now = $this->postJson('/api/discovery/now', ['destination_id' => $this->destinationId, 'journey_id' => $id], $this->headers());
        $this->assertSame(200, $now->status(), json_encode($now->json()));

        $snapshot = JourneyContextSnapshot::query()->latest('captured_at')->firstOrFail();
        $this->assertArrayNotHasKey('child_ages', (array) $snapshot->companions);
        $this->assertSame(2, $snapshot->companions['child_ages_given']);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('child_ages', $line);
        }
    }

    private function create(array $attributes): TestResponse
    {
        return $this->postJson('/api/journeys', array_merge([
            'destination_id' => $this->destinationId,
            'reason' => 'family',
            'adults' => 2,
        ], $attributes), $this->headers());
    }

    private function headers(): array
    {
        return ['X-Guest-Token' => $this->guest->token];
    }
}

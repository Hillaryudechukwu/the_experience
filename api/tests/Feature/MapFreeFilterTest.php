<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Discovery\Services\CandidateBuilder;
use App\Domains\Discovery\Services\ContextEngine;
use App\Domains\Identity\Models\GuestSession;
use App\Domains\Shared\ValueObjects\Actor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

class MapFreeFilterTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    public function test_free_category_chip_includes_untagged_free_experiences(): void
    {
        $destination = $this->destination();
        $guest = GuestSession::create(['token' => Str::random(40)]);
        $actor = new Actor(guestSessionId: $guest->id);

        $freeTagged = $this->experience($destination, [
            'slug' => 'free-park',
            'title' => 'Free park',
            'is_free' => true,
            'categories' => ['free', 'nature'],
        ]);
        $freeUntagged = $this->experience($destination, [
            'slug' => 'free-viewpoint',
            'title' => 'Free viewpoint',
            'is_free' => true,
            'categories' => ['culture'],
        ]);
        $paid = $this->experience($destination, [
            'slug' => 'paid-museum',
            'title' => 'Paid museum',
            'is_free' => false,
            'price_from_minor' => 1500,
            'categories' => ['culture'],
        ]);

        $context = app(ContextEngine::class)->build($actor, [
            'destination_id' => $destination->id,
            'surface' => 'now',
        ]);

        $ids = collect(app(CandidateBuilder::class)->build($context, [
            'destination_id' => $destination->id,
            'categories' => ['free'],
        ]))->map(fn ($candidate) => $candidate->experience->id)->all();

        $this->assertContains($freeTagged->id, $ids);
        $this->assertContains($freeUntagged->id, $ids);
        $this->assertNotContains($paid->id, $ids);
    }
}

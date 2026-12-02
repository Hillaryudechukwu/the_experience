<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Destinations\Actions\EnsureCountryEssentials;
use App\Domains\Destinations\Models\CityEssential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

class CountryEssentialsTest extends TestCase
{
    use BuildsTravelScenarios, RefreshDatabase;

    public function test_country_pack_fills_essentials_when_a_destination_has_none(): void
    {
        $destination = $this->destination([
            'slug' => 'paris-essentials-test',
            'name' => 'Paris',
            'country' => 'France',
            'country_code' => 'FR',
            'currency' => 'EUR',
            'languages' => ['fr', 'en'],
        ]);

        $written = app(EnsureCountryEssentials::class)->handle($destination);

        $this->assertGreaterThanOrEqual(4, $written);
        $categories = $destination->essentials()->pluck('category')->all();
        $this->assertContains('currency', $categories);
        $this->assertContains('emergency', $categories);
        $this->assertContains('power', $categories);
        $this->assertContains('driving', $categories);
        $this->assertContains('language', $categories);
        $this->assertTrue(
            $destination->essentials()->where('category', 'emergency')->whereNotNull('source_name')->exists(),
        );
    }

    public function test_country_pack_does_not_overwrite_editorial_essentials(): void
    {
        $destination = $this->destination([
            'slug' => 'london-essentials-test',
            'name' => 'London',
            'country' => 'United Kingdom',
            'country_code' => 'GB',
            'currency' => 'GBP',
        ]);
        CityEssential::create([
            'destination_id' => $destination->id,
            'category' => 'transport',
            'title' => 'Editorial transport',
            'body' => 'Hand-written TfL guidance.',
            'source_name' => 'Transport for London',
            'source_url' => 'https://tfl.gov.uk',
            'verified_at' => now(),
            'sort' => 0,
        ]);

        $written = app(EnsureCountryEssentials::class)->handle($destination);

        $this->assertSame(0, $written);
        $this->assertSame(1, $destination->essentials()->count());
        $this->assertSame('Editorial transport', $destination->essentials()->first()->title);
    }

    public function test_destination_show_returns_country_pack_essentials(): void
    {
        $destination = $this->destination([
            'slug' => 'amsterdam-essentials-test',
            'name' => 'Amsterdam',
            'country' => 'Netherlands',
            'country_code' => 'NL',
            'currency' => 'EUR',
            'languages' => ['nl', 'en'],
        ]);
        app(EnsureCountryEssentials::class)->handle($destination);

        $this->getJson('/api/destinations/'.$destination->slug)
            ->assertOk()
            ->assertJsonPath('data.name', 'Amsterdam')
            ->assertJsonCount(5, 'data.city_essentials')
            ->assertJsonFragment(['category' => 'emergency']);
    }

    public function test_backfill_command_fills_empty_destinations_only(): void
    {
        $empty = $this->destination([
            'slug' => 'berlin-essentials-test',
            'name' => 'Berlin',
            'country' => 'Germany',
            'country_code' => 'DE',
            'currency' => 'EUR',
        ]);
        $editorial = $this->destination([
            'slug' => 'rome-essentials-test',
            'name' => 'Rome',
            'country' => 'Italy',
            'country_code' => 'IT',
            'currency' => 'EUR',
        ]);
        CityEssential::create([
            'destination_id' => $editorial->id,
            'category' => 'customs',
            'title' => 'Church dress code',
            'body' => 'Shoulders and knees covered.',
            'source_name' => 'Vatican',
            'source_url' => null,
            'verified_at' => now(),
            'sort' => 0,
        ]);

        $this->artisan('destinations:backfill-country-essentials')
            ->assertSuccessful();

        $this->assertGreaterThanOrEqual(4, $empty->essentials()->count());
        $this->assertSame(1, $editorial->essentials()->count());
    }

    public function test_unsupported_country_writes_nothing(): void
    {
        $destination = $this->destination([
            'slug' => 'nowhere-essentials-test',
            'name' => 'Nowhere',
            'country' => 'Nowhere',
            'country_code' => 'XX',
            'currency' => 'XXX',
        ]);

        $written = app(EnsureCountryEssentials::class)->handle($destination);

        $this->assertSame(0, $written);
        $this->assertSame(0, $destination->essentials()->count());
    }

    public function test_currency_card_uses_pack_code_when_destination_fell_back_to_usd(): void
    {
        $destination = $this->destination([
            'slug' => 'lyon-essentials-test',
            'name' => 'Lyon',
            'country' => 'France',
            'country_code' => 'FR',
            'currency' => 'USD',
        ]);

        app(EnsureCountryEssentials::class)->handle($destination);

        $currency = $destination->essentials()->where('category', 'currency')->firstOrFail();
        $this->assertStringStartsWith('Euro (EUR).', $currency->body);
    }

    public function test_english_speaking_country_has_no_english_caveat(): void
    {
        $destination = $this->destination([
            'slug' => 'manchester-essentials-test',
            'name' => 'Manchester',
            'country' => 'United Kingdom',
            'country_code' => 'GB',
            'currency' => 'GBP',
        ]);

        app(EnsureCountryEssentials::class)->handle($destination);

        $language = $destination->essentials()->where('category', 'language')->firstOrFail();
        $this->assertSame('Widely used languages include English.', $language->body);
    }

    public function test_running_twice_writes_the_pack_once(): void
    {
        $destination = $this->destination([
            'slug' => 'madrid-essentials-test',
            'name' => 'Madrid',
            'country' => 'Spain',
            'country_code' => 'ES',
            'currency' => 'EUR',
        ]);

        $first = app(EnsureCountryEssentials::class)->handle($destination);
        $second = app(EnsureCountryEssentials::class)->handle($destination);

        $this->assertSame(0, $second);
        $this->assertSame($first, $destination->essentials()->count());
    }

    public function test_a_failed_insert_leaves_no_partial_pack(): void
    {
        $destination = $this->destination([
            'slug' => 'porto-essentials-test',
            'name' => 'Porto',
            'country' => 'Portugal',
            'country_code' => 'PT',
            'currency' => 'EUR',
        ]);
        $inserted = 0;
        CityEssential::creating(function () use (&$inserted): void {
            if (++$inserted === 3) {
                throw new \RuntimeException('connection lost');
            }
        });

        try {
            app(EnsureCountryEssentials::class)->handle($destination);
            $this->fail('Expected the insert to throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('connection lost', $exception->getMessage());
        } finally {
            CityEssential::flushEventListeners();
        }

        $this->assertSame(0, $destination->essentials()->count());
        $this->assertGreaterThan(0, app(EnsureCountryEssentials::class)->handle($destination));
    }

    public function test_language_card_uses_country_pack_not_activation_placeholder(): void
    {
        /* ActivateDestination still seeds languages as ['en']. The pack must
           still publish Icelandic for IS, not an English-only card. */
        $destination = $this->destination([
            'slug' => 'reykjavik-essentials-test',
            'name' => 'Reykjavik',
            'country' => 'Iceland',
            'country_code' => 'IS',
            'currency' => 'ISK',
            'languages' => ['en'],
        ]);

        app(EnsureCountryEssentials::class)->handle($destination);

        $language = $destination->essentials()->where('category', 'language')->first();
        $this->assertNotNull($language);
        $this->assertStringContainsString('Icelandic', $language->body);
        $this->assertStringNotContainsString('Widely used languages include English.', $language->body);
    }
}

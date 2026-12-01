<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Destinations\Enums\DestinationCoverageStatus;
use App\Domains\Destinations\Enums\DestinationImportStage;
use App\Domains\Destinations\Enums\DestinationImportStatus;
use App\Domains\Destinations\Models\Destination;
use App\Domains\Destinations\Models\DestinationImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsTravelScenarios;
use Tests\TestCase;

/**
 * A city whose places we could not source is kept out of search, and says
 * why in plain words, rather than being offered again into the same dead end.
 */
class UnsupportedDestinationSearchTest extends TestCase
{
    use BuildsTravelScenarios;
    use RefreshDatabase;

    public function test_a_city_we_could_not_source_is_hidden_from_search_and_the_geocoder(): void
    {
        $this->failedForLackOfContent();

        Http::fake(['*' => Http::response([[
            'name' => 'Onitsha',
            'display_name' => 'Onitsha, Anambra, Nigeria',
            'lat' => '6.1497',
            'lon' => '6.7857',
            'addresstype' => 'city',
            'osm_type' => 'relation',
            'osm_id' => 4242,
            'address' => ['country' => 'Nigeria', 'country_code' => 'ng'],
        ]])]);

        $response = $this->getJson('/api/destinations?q=Onitsha')->assertOk();

        $response->assertJsonPath('data', []);
        $response->assertJsonPath('elsewhere', []);
    }

    public function test_the_import_says_why_in_plain_words_and_offers_no_retry(): void
    {
        $import = $this->importFor($this->failedForLackOfContent());

        $response = $this->getJson("/api/destination-imports/{$import->id}")->assertOk();

        $response->assertJsonPath('data.status', 'failed');
        $response->assertJsonPath('data.retryable', false);
        $this->assertStringContainsString("don't have enough sourced recommendations for Onitsha", $response->json('data.message'));
    }

    public function test_a_city_that_later_became_ready_is_shown_again(): void
    {
        $onitsha = $this->failedForLackOfContent();
        $onitsha->update(['coverage_status' => DestinationCoverageStatus::Ready]);

        $this->getJson('/api/destinations?q=Onitsha')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Onitsha');
    }

    private function failedForLackOfContent(): Destination
    {
        $destination = $this->destination([
            'slug' => 'onitsha',
            'name' => 'Onitsha',
            'country' => 'Nigeria',
            'country_code' => 'NG',
            'timezone' => 'Africa/Lagos',
            'coverage_status' => DestinationCoverageStatus::Failed,
        ]);

        DestinationImport::create([
            'destination_id' => $destination->id,
            'status' => DestinationImportStatus::Failed,
            'stage' => DestinationImportStage::Failed,
            'provider_key' => 'osm',
            'error_code' => 'insufficient_grounded_content',
            'retryable' => false,
            'finished_at' => now(),
        ]);

        return $destination;
    }

    private function importFor(Destination $destination): DestinationImport
    {
        return DestinationImport::query()->where('destination_id', $destination->id)->sole();
    }
}

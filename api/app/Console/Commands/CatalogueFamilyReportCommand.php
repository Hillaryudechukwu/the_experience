<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Destinations\Models\Destination;
use App\Domains\Experiences\Models\Experience;
use Illuminate\Console\Command;

/**
 * Read-only family-tag inventory for a destination.
 *
 * Kids on the map is the family category. This report counts assignments
 * and lists titles so a human can review them. It never writes.
 */
class CatalogueFamilyReportCommand extends Command
{
    protected $signature = 'experience:catalogue-family-report
                            {slug : Destination slug (e.g. bangkok)}
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Read-only family-tag report for map Kids results';

    public function handle(): int
    {
        $slug = strtolower((string) $this->argument('slug'));
        $destination = Destination::query()->where('slug', $slug)->first();

        if ($destination === null) {
            $this->error("No destination with slug [{$slug}].");

            return self::FAILURE;
        }

        $published = Experience::query()
            ->with(['categories', 'place'])
            ->where('destination_id', $destination->id)
            ->where('status', 'published')
            ->orderBy('title')
            ->get();

        $family = $published->filter(
            fn (Experience $experience) => $experience->categories->contains(fn ($category) => $category->key === 'family'),
        );
        $untagged = $published->filter(fn (Experience $experience) => $experience->categories->isEmpty());
        $sources = $published->groupBy(fn (Experience $experience) => (string) ($experience->data_source ?? 'unknown'))
            ->map->count()
            ->all();

        $payload = [
            'slug' => $destination->slug,
            'name' => $destination->name,
            'published' => $published->count(),
            'family_tagged' => $family->count(),
            'free_flag' => $published->where('is_free', true)->count(),
            'untagged' => $untagged->count(),
            'sources' => $sources,
            'family_titles' => $family->pluck('title')->values()->all(),
            /* Canonical ids, so the report can be compared with what discovery
               actually returned for the same destination and filters. */
            'published_ids' => $published->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            'family_ids' => $family->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            'free_ids' => $published->where('is_free', true)->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            'untagged_ids' => $untagged->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            'category_assignments' => $published
                ->mapWithKeys(fn (Experience $experience) => [
                    (string) $experience->id => [
                        'title' => $experience->title,
                        'categories' => $experience->categories->pluck('key')->values()->all(),
                        'data_source' => (string) ($experience->data_source ?? 'unknown'),
                        'is_free' => (bool) $experience->is_free,
                    ],
                ])
                ->all(),
            'writes' => 0,
            'correction' => $family->isEmpty()
                ? 'No published venue currently carries the family category. Kids must return an empty set, not the unfiltered catalogue. Do not tag every venue as family. Review parks, zoos and genuinely child-suitable places before any human-approved correction.'
                : 'Family tags exist. Confirm each tagged venue is suitable for a family visit, not merely open to children.',
        ];

        if ($this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("{$destination->name} ({$destination->slug})");
        $this->table(
            ['Metric', 'Value'],
            [
                ['Published', $payload['published']],
                ['Family tagged', $payload['family_tagged']],
                ['Free flag', $payload['free_flag']],
                ['Untagged', $payload['untagged']],
            ],
        );
        $this->line($payload['correction']);
        $this->line('Writes: 0');

        unset($payload);

        return self::SUCCESS;
    }
}

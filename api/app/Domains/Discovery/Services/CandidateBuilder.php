<?php

declare(strict_types=1);

namespace App\Domains\Discovery\Services;

use App\Domains\Destinations\Models\Destination;
use App\Domains\Experiences\Models\Experience;
use App\Domains\ExternalSources\Contracts\RoutingProvider;
use App\Domains\Places\Services\GeospatialRepository;
use App\Domains\Places\Services\OpeningHours;
use App\Domains\Recommendations\DTO\ExperienceCandidate;
use App\Domains\Recommendations\DTO\ScoringContext;
use App\Domains\Shared\ValueObjects\GeoPoint;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns a context into the set of experiences worth scoring.
 *
 * Hard constraints are applied here, not in the scorer: an option that cannot
 * physically work is removed rather than given a low score (acceptance 55).
 */
class CandidateBuilder
{
    public function __construct(
        private readonly GeospatialRepository $geo,
        private readonly RoutingProvider $routing,
    ) {}

    /** @return list<ExperienceCandidate> */
    public function build(ScoringContext $context, array $options = []): array
    {
        $limit = (int) ($options['limit'] ?? config('experience.scoring.max_candidates', 400));
        $radius = (int) ($options['radius_metres'] ?? 12000);
        $destinationId = $this->destinationId($context, $options);

        $query = Experience::query()
            /* place.neighbourhood because the presenter reads its name for
               every card, which was a query per result. */
            ->with(['place.neighbourhood', 'categories'])
            ->where('experiences.status', 'published');

        if ($destinationId !== null) {
            $query->where('experiences.destination_id', $destinationId);
        }

        if (! empty($options['categories'])) {
            $categories = array_values((array) $options['categories']);
            /* Map "Free" chip uses the free category key; travellers mean free
               of charge, which is experiences.is_free — not only tagged rows. */
            if (in_array('free', $categories, true)) {
                $options['free_only'] = true;
                $categories = array_values(array_filter($categories, fn ($key) => $key !== 'free'));
            }
            if ($categories !== []) {
                $query->whereHas('categories', fn ($q) => $q->whereIn('key', $categories));
            }
        }

        /* A stated age limit is a hard restriction, not a preference: a venue
           that says ages 12 and up is never suggested for a six-year-old.
           A venue with no stated limit is unknown, not unsuitable. */
        if ($context->childAges !== []) {
            $youngest = min($context->childAges);
            $query->where(function ($q) use ($youngest) {
                $q->whereNull('experiences.child_min_age')
                    ->orWhere('experiences.child_min_age', '<=', $youngest);
            });
        }

        if (! empty($options['exclude_categories'])) {
            $excluded = (array) $options['exclude_categories'];
            $query->whereDoesntHave('categories', fn ($q) => $q->whereIn('key', $excluded));
        }

        if (! empty($options['best_time'])) {
            $query->whereJsonContains('experiences.best_time_of_day', $options['best_time']);
        }

        if (! empty($options['weather_exposure'])) {
            $query->where('experiences.weather_exposure', $options['weather_exposure']);
        }

        if (! empty($options['free_only'])) {
            $query->where('experiences.is_free', true);
        }

        if (! empty($options['max_price_minor'])) {
            $query->where(function ($q) use ($options) {
                $q->where('experiences.is_free', true)
                    ->orWhere('experiences.price_from_minor', '<=', (int) $options['max_price_minor']);
            });
        }

        if (! empty($options['query'])) {
            $term = '%'.mb_strtolower($options['query']).'%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('lower(experiences.title) like ?', [$term])
                    ->orWhereRaw('lower(experiences.summary) like ?', [$term])
                    ->orWhereRaw('lower(experiences.why_it_matters) like ?', [$term]);
            });
        }

        /* Geo filter runs against the canonical place. Unmapped venues have
           no coordinates, so they cannot satisfy a radius. They stay in a
           city-wide browse, or when the map asks for them, and only for the
           resolved city. A slug-only or nearby request must not pick up
           unmapped venues from another destination. */
        if ($context->location !== null) {
            $includeUnmapped = $this->includeUnmapped($context, $options, $destinationId);

            /* leftJoin keeps unmapped rows available and lets PostgreSQL order
               the outer query by distance. whereHas would hide that order
               inside EXISTS, so LIMIT could drop the nearest venues. */
            $query->leftJoin('places', 'places.id', '=', 'experiences.place_id')
                ->select('experiences.*')
                ->where(function ($outer) use ($context, $radius, $includeUnmapped, $destinationId) {
                    $outer->where(function ($mapped) use ($context, $radius) {
                        $mapped->whereNotNull('places.id');
                        $this->geo->constrainToRadius($mapped, 'places', $context->location, $radius);
                    });

                    if ($includeUnmapped) {
                        $outer->orWhere(function ($unmapped) use ($destinationId) {
                            $unmapped->whereNull('experiences.place_id')
                                ->where('experiences.destination_id', $destinationId);
                        });
                    }
                });

            $this->geo->orderByDistance($query, 'places', $context->location, true);
        }

        /* Hard filters (spec s6, config-driven). */
        $filters = config('experience.scoring.hard_filters');

        if (($filters['exclude_completed'] ?? true) && $context->completedExperienceIds !== []) {
            $query->whereNotIn('experiences.id', $context->completedExperienceIds);
        }

        $candidates = $query->limit($limit)->get();

        if (($filters['respect_avoid_list'] ?? true)) {
            $candidates = $this->applyAvoidList($candidates, $context);
        }

        $built = [];
        foreach ($candidates as $experience) {
            $candidate = $this->toCandidate($experience, $context);

            if (! $this->passesHardFilters($candidate, $context, $filters)) {
                continue;
            }

            $built[] = $candidate;
        }

        return $built;
    }

    public function toCandidate(Experience $experience, ScoringContext $context): ExperienceCandidate
    {
        $point = $experience->place?->point();
        $travel = null;
        $distance = null;

        if ($point !== null && $context->location !== null) {
            $distance = (int) round($context->location->distanceTo($point));
            /* A routing failure is an unknown travel time, never a crash and
               never a zero-minute walk. */
            try {
                $travel = $this->routing->estimate($context->location, $point, $context->walkingTolerance);
            } catch (\Throwable) {
                $travel = null;
            }
        }

        return new ExperienceCandidate(
            experience: $experience,
            point: $point,
            categoryKeys: $experience->categories->pluck('key')->all(),
            openingHours: new OpeningHours($experience->place?->opening_hours),
            travel: $travel,
            distanceMetres: $distance,
        );
    }

    private function applyAvoidList(Collection $candidates, ScoringContext $context): Collection
    {
        $avoid = array_filter(array_map('mb_strtolower', (array) ($context->journey?->avoid ?? [])));

        if ($avoid === []) {
            return $candidates;
        }

        return $candidates->reject(function (Experience $experience) use ($avoid) {
            $haystack = mb_strtolower($experience->title.' '.$experience->summary.' '.$experience->categories->pluck('key')->implode(' '));

            foreach ($avoid as $term) {
                if ($term !== '' && Str::contains($haystack, $term)) {
                    return true;
                }
            }

            return false;
        });
    }

    private function passesHardFilters(ExperienceCandidate $candidate, ScoringContext $context, array $filters): bool
    {
        /* The traveller cannot physically fit it into the window they have. */
        if (($filters['respect_time_window'] ?? true) && $context->availableWindow !== null) {
            if ($candidate->minimumMinutes() > $context->availableWindow->minutes()) {
                return false;
            }
        }

        /* It must not put a fixed commitment at risk. */
        if ($context->nextAnchor !== null) {
            $available = (int) $context->now->diffInMinutes($context->nextAnchor->blockedWindow()->start, false);
            if ($available > 0 && $candidate->minimumMinutes() > $available) {
                return false;
            }
        }

        /* Accessibility claims must be positively confirmed, never assumed. */
        if (($filters['respect_accessibility'] ?? true) && $context->accessibilityMode) {
            $access = (array) $candidate->experience->accessibility;
            if (($access['wheelchair_accessible'] ?? null) === false) {
                return false;
            }
        }

        return true;
    }

    public function point(Experience $experience): ?GeoPoint
    {
        return $experience->place?->point();
    }

    /** @param  array<string, mixed>  $options */
    private function destinationId(ScoringContext $context, array $options): ?string
    {
        if (! empty($options['destination_id'])) {
            return (string) $options['destination_id'];
        }

        if (! empty($options['destination'])) {
            $id = Destination::query()->where('slug', $options['destination'])->value('id');

            return $id === null ? null : (string) $id;
        }

        return $context->journey?->destination_id;
    }

    /** @param  array<string, mixed>  $options */
    private function includeUnmapped(ScoringContext $context, array $options, ?string $destinationId): bool
    {
        if ($destinationId === null) {
            return false;
        }

        if (filter_var($options['include_unmapped'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        $surface = (string) ($options['surface'] ?? $context->surface);

        if ($surface === 'search') {
            return true;
        }

        return in_array($surface, ['now', 'mood', 'time_boxed', 'surprise_me'], true)
            && $context->locationPrecision === 'city';
    }
}

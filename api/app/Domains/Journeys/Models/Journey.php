<?php

declare(strict_types=1);

namespace App\Domains\Journeys\Models;

use App\Domains\Destinations\Models\Destination;
use App\Domains\Shared\Concerns\BelongsToActor;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Journey extends Model
{
    use BelongsToActor, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'child_ages' => 'array',
            'mission_goals' => 'array',
            'must_do' => 'array',
            'avoid' => 'array',
            'accessibility_mode' => 'boolean',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
        ];
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }

    public function anchors(): HasMany
    {
        return $this->hasMany(JourneyAnchor::class)->orderBy('starts_at');
    }

    public function goals(): HasMany
    {
        return $this->hasMany(JourneyGoal::class);
    }

    public function playbook(): array
    {
        return config("experience.playbooks.{$this->reason}", config('experience.playbooks.other'));
    }

    /**
     * Identifies the answers a plan is built from: it moves when any of them
     * does, and not when something else (the title) is edited. Opaque to
     * clients, which only compare it.
     */
    public function planningRevision(): string
    {
        $answers = [
            (string) $this->getKey(),
            $this->starts_on?->toDateString(),
            $this->ends_on?->toDateString(),
        ];
        foreach (['destination_id', 'reason', 'adults', 'children', 'child_ages', 'familiarity', 'budget_total_minor', 'daily_budget_minor', 'currency', 'mission_text', 'mission_goals', 'must_do', 'avoid', 'accessibility_mode', 'pace_override'] as $field) {
            $answers[] = $this->getAttribute($field);
        }
        foreach ($this->anchors as $anchor) {
            $answers[] = [
                (string) $anchor->getKey(), $anchor->starts_at?->getTimestamp(), $anchor->ends_at?->getTimestamp(),
                $anchor->place_id, $anchor->lat, $anchor->lng, $anchor->buffer_before_minutes, $anchor->buffer_after_minutes,
            ];
        }

        return substr(hash('sha256', json_encode($answers, JSON_THROW_ON_ERROR)), 0, 32);
    }

    public function partySize(): int
    {
        return $this->adults + $this->children;
    }

    public function hasChildren(): bool
    {
        return $this->children > 0;
    }

    public function youngestChildAge(): ?int
    {
        $ages = array_filter((array) $this->child_ages, 'is_numeric');

        return $ages === [] ? null : (int) min($ages);
    }
}

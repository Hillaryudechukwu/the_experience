<?php

declare(strict_types=1);

namespace App\Domains\Itineraries\Services;

/**
 * The one mapping from a review rule code to what the traveller is told.
 *
 * Review, the banner and row actions all read `category` from here, so a
 * missing route is never presented as a known conflict. A code this map does
 * not know stays visible as "needs review" and keeps the plan from reading as
 * all clear; it is never dropped and never promoted to a conflict by guess.
 */
final class ReviewCategory
{
    public const HARD_CONFLICT = 'hard_conflict';

    public const TRAVEL_UNVERIFIED = 'travel_unverified';

    public const HOURS_UNVERIFIED = 'hours_unverified';

    public const FLEXIBLE_BLOCK = 'flexible_block';

    public const CHOICE_REQUIRED = 'choice_required';

    public const NEEDS_REVIEW = 'needs_review';

    public const ALL = [
        self::HARD_CONFLICT,
        self::TRAVEL_UNVERIFIED,
        self::HOURS_UNVERIFIED,
        self::FLEXIBLE_BLOCK,
        self::CHOICE_REQUIRED,
        self::NEEDS_REVIEW,
    ];

    private const CODES = [
        'closed' => self::HARD_CONFLICT,
        'outside_hours' => self::HARD_CONFLICT,
        'after_last_admission' => self::HARD_CONFLICT,
        'visit_overruns_close' => self::HARD_CONFLICT,
        'split_interval' => self::HARD_CONFLICT,
        'unreachable_previous' => self::HARD_CONFLICT,
        'unreachable_next' => self::HARD_CONFLICT,
        'overlaps_stop' => self::HARD_CONFLICT,
        'travel_unconfirmed' => self::TRAVEL_UNVERIFIED,
        'travel_unavailable' => self::TRAVEL_UNVERIFIED,
        'hours_unconfirmed' => self::HOURS_UNVERIFIED,
        'hours_stale' => self::HOURS_UNVERIFIED,
        'repeat_visit' => self::CHOICE_REQUIRED,
    ];

    public static function of(string $code, string $severity = 'warning'): string
    {
        if (isset(self::CODES[$code])) {
            return self::CODES[$code];
        }

        /* An unknown error is still an error: never softened to a warning. */
        return $severity === 'error' ? self::HARD_CONFLICT : self::NEEDS_REVIEW;
    }
}

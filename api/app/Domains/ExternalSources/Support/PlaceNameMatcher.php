<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Support;

use Illuminate\Support\Str;

/**
 * Whether two names plausibly refer to the same place.
 *
 * A name alone is not an identity, so callers pair this with a distance check.
 * An exact match (after folding case, accents and punctuation) is strong; a
 * containment match ("National Theatre" inside "National Arts Theatre Lagos")
 * is weaker and callers should demand that the places sit close together.
 */
final class PlaceNameMatcher
{
    public const NONE = 0;

    public const PARTIAL = 1;

    public const EXACT = 2;

    /** Words that say what a place is, not which one it is. */
    private const GENERIC = ['the', 'of', 'and', 'de', 'la', 'le', 'el', 'museum', 'park', 'market', 'church', 'mosque', 'hotel', 'restaurant', 'beach', 'gardens', 'garden', 'centre', 'center'];

    public function compare(string $a, string $b): int
    {
        $first = $this->tokens($a);
        $second = $this->tokens($b);

        if ($first === [] || $second === []) {
            return self::NONE;
        }

        if ($first === $second) {
            return self::EXACT;
        }

        [$short, $long] = count($first) <= count($second) ? [$first, $second] : [$second, $first];
        $distinctive = array_diff($short, self::GENERIC);

        /* One distinctive word ("Lekki") is far too weak to call a match. */
        if (count($short) < 2 || count($distinctive) < 1 || array_diff($short, $long) !== []) {
            return self::NONE;
        }

        return self::PARTIAL;
    }

    /** @return list<string> */
    private function tokens(string $name): array
    {
        $folded = Str::of(Str::ascii($name))->lower()->replaceMatches('/[^a-z0-9\s]/', ' ')->squish()->toString();

        return $folded === '' ? [] : explode(' ', $folded);
    }
}

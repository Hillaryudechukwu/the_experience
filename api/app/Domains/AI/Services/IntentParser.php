<?php

declare(strict_types=1);

namespace App\Domains\AI\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Reads a traveller's own words into structured discovery filters (spec s5.6).
 *
 * Deliberately deterministic: the same sentence always produces the same
 * filters, which keeps recommendation regression tests meaningful.
 */
class IntentParser
{
    /** Moods that do not read as "something <mood>". */
    private const MOOD_ECHO = [
        'hungry' => 'somewhere to eat',
        'curious' => 'something to explore',
        'inspired' => 'something inspiring',
        'energetic' => 'something active',
    ];

    public function parse(string $message, CarbonImmutable $now): array
    {
        $text = mb_strtolower(trim($message));

        $intent = [
            'kind' => 'recommend',
            'filters' => [],
            'window_minutes' => null,
            'mood' => null,
            'echo' => [],
        ];

        if ($this->mentions($text, [
            'currency', 'tipping', 'do i tip', 'should i tip', 'how much to tip', 'emergency number',
            'power socket', 'plug ', 'adapter', 'which side of the road', 'local customs', 'etiquette',
            'scam', 'local law', 'how do i pay', 'how to pay', 'oyster', 'metro card', 'travel card',
            'is it safe', 'what language', 'do they speak',
        ])) {
            $intent['kind'] = 'essentials';

            return $intent;
        }

        if ($this->mentions($text, ['weather', 'will it rain', 'forecast', 'temperature'])) {
            $intent['kind'] = 'weather';

            return $intent;
        }

        if ($this->mentions($text, ['my day', 'my itinerary', 'my plan', 'what am i doing', 'schedule'])) {
            $intent['kind'] = 'itinerary';

            return $intent;
        }

        /* "within 20 minutes", "20 minutes away", "a 15 minute walk": how far,
           not how long. A travel limit, never the visit window. */
        $travel = $this->travelLimit($text);
        if ($travel !== null) {
            $intent['filters']['max_travel_minutes'] = $travel['minutes'];
            if ($travel['mode'] !== null) {
                $intent['filters']['travel_mode'] = $travel['mode'];
            }
            $intent['echo'][] = self::travelEcho($travel['minutes'], $travel['mode']);
            $text = str_replace($travel['phrase'], ' ', $text);
        }

        /* "my 6-year-old", "a six-year-old", "kids aged 6", "teenagers".
           A child's age is a hard restriction on what is suggested; "a
           six-year-old building" is not a child at all. */
        $ages = $this->childAges($text);
        if ($ages['ages'] !== [] || $ages['family']) {
            $intent['filters']['categories'][] = 'family';
            if ($ages['ages'] !== []) {
                $intent['filters']['child_ages'] = $ages['ages'];
                $intent['echo'][] = $ages['teens'] ? 'for teenagers' : 'suitable for age '.implode(' and ', $ages['ages']);
            } else {
                $intent['echo'][] = 'for children';
            }
            foreach ($ages['phrases'] as $phrase) {
                $text = str_replace($phrase, ' ', $text);
            }
        }

        /* "I have 3 hours", "45 minutes", "half a day" */
        if (preg_match('/(\d+(?:\.\d+)?)\s*(hours?|hrs?|h)\b/', $text, $m)) {
            $intent['window_minutes'] = (int) round((float) $m[1] * 60);
            $intent['echo'][] = sprintf('a %s-hour window', rtrim(rtrim($m[1], '0'), '.'));
        } elseif (preg_match('/(\d+)\s*(minutes?|mins?)\b/', $text, $m)) {
            $intent['window_minutes'] = (int) $m[1];
            $intent['echo'][] = sprintf('%d minutes', (int) $m[1]);
        } elseif ($this->mentions($text, ['half a day', 'half day'])) {
            $intent['window_minutes'] = 300;
            $intent['echo'][] = 'half a day';
        } elseif ($this->mentions($text, ['all day', 'whole day', 'full day'])) {
            $intent['window_minutes'] = 600;
            $intent['echo'][] = 'the whole day';
        }

        /* "before my flight at 7pm" */
        if (preg_match('/before .*?(\d{1,2})(?::(\d{2}))?\s*(am|pm)?/', $text, $m)) {
            $hour = (int) $m[1];
            $minute = (int) ($m[2] ?? 0);
            if (($m[3] ?? '') === 'pm' && $hour < 12) {
                $hour += 12;
            }
            $deadline = $now->setTime($hour, $minute);
            if ($deadline->gt($now)) {
                $intent['window_minutes'] = min($intent['window_minutes'] ?? 10000, (int) $now->diffInMinutes($deadline));
                $intent['echo'][] = 'the time before '.$deadline->format('H:i');
            }
        }

        if (preg_match('/under\s*[£$€]?\s*(\d+)/', $text, $m)) {
            $intent['filters']['max_price_minor'] = ((int) $m[1]) * 100;
            $intent['echo'][] = 'under '.$m[0];
        }

        if ($this->mentions($text, ['free', 'no cost', 'without spending'])) {
            $intent['filters']['free_only'] = true;
            $intent['echo'][] = 'free things';
        }

        $categoryMap = [
            'family' => ['child', 'children', 'kid', 'kids', 'family', 'toddler'],
            'romantic' => ['romantic', 'romance', 'date night', 'my partner'],
            'food_experience' => ['food', 'eat', 'hungry', 'lunch', 'dinner', 'restaurant', 'market'],
            'nightlife' => ['nightlife', 'bar', 'drinks', 'club', 'tonight out'],
            'culture' => ['museum', 'gallery', 'culture', 'art', 'history', 'historical'],
            'hidden_gem' => ['unusual', 'hidden', 'off the beaten', 'different', 'secret'],
            'local_favourite' => ['locals', 'a local', 'like a local', 'not touristy', 'non touristy', 'authentic'],
            'adventure' => ['adventure', 'adrenaline', 'active'],
            'nature' => ['park', 'nature', 'green space', 'garden', 'walk outside'],
            'shopping' => ['shopping', 'shops', 'market stalls'],
        ];

        /* "Museum Siam" contains a category word and is still a place name.
           Treating it as "any museum" hides the venue the traveller typed.
           "somewhere to eat" is two leftover words and is still a food request. */
        /* Durations and prices were read above; they are not part of a name. */
        $namedPlace = $this->freeText(trim((string) preg_replace(
            '/[,;!?]|\b(i\s+)?(have|got)\b|\b\d+(?:\.\d+)?\s*(hours?|hrs?|h|minutes?|mins?)\b|\b(half|whole|full|all)\s+(a\s+)?day\b/u',
            ' ',
            $text,
        )));
        $looksLikePlaceName = $namedPlace !== null && $this->looksLikePlaceName($namedPlace, $categoryMap);

        if (! $looksLikePlaceName) {
            foreach ($categoryMap as $category => $words) {
                foreach ($words as $word) {
                    if (! Str::contains($text, $word)) {
                        continue;
                    }

                    /* "I don't want another museum" is a filter too — just an inverted one. */
                    if ($this->isNegated($text, $word)) {
                        $intent['filters']['exclude_categories'][] = $category;
                        $intent['echo'][] = 'no '.str_replace('_', ' ', $category);
                    } elseif (! in_array($category, $intent['filters']['categories'] ?? [], true)) {
                        $intent['filters']['categories'][] = $category;
                    }
                    break;
                }
            }
        }

        if ($this->mentions($text, ['rain', 'rainy', 'wet', 'indoors', 'indoor'])) {
            $intent['filters']['weather_exposure'] = 'indoor';
            $intent['echo'][] = 'somewhere indoors';
        }

        if ($this->mentions($text, ['sunset', 'golden hour', 'watch the sun'])) {
            $intent['filters']['best_time'] = 'golden_hour';
            $intent['echo'][] = 'somewhere to be at golden hour';
        } elseif ($this->mentions($text, ['sunrise', 'early morning', 'first thing'])) {
            $intent['filters']['best_time'] = 'morning';
            $intent['echo'][] = 'an early start';
        }

        foreach (config('experience.moods') as $mood) {
            if (Str::contains($text, $mood)) {
                $intent['mood'] = $mood;
            }
        }

        if ($intent['mood'] !== null) {
            $intent['echo'][] = self::MOOD_ECHO[$intent['mood']] ?? 'something '.$intent['mood'];
        }

        /* "Tonight" is the evening they named, not whatever hour the question
           was asked. ContextEngine scores it at the evening's start; it is
           not a filter on what can be recommended. */
        if ($this->mentions($text, ['tonight', 'this evening', 'later tonight'])) {
            $intent['echo'][] = 'tonight';
            $intent['filters']['tonight'] = true;
        }

        if ($this->mentions($text, ['walking distance', 'near me', 'nearby', 'close to me', 'around here'])) {
            $intent['filters']['radius_metres'] = 2000;
            $intent['echo'][] = 'within walking distance';
        }

        if ($intent['mood'] === null && in_array('food_experience', $intent['filters']['categories'] ?? [], true)) {
            $intent['mood'] = 'hungry';
            $intent['echo'][] = 'hungry';
        }

        /* "never mind", "anything", or "surprise me" without a new mood drops
           the previous mood and the things they had ruled out. */
        if ($intent['mood'] === null && $this->mentions($text, ['never mind', 'anything', 'surprise me'])) {
            $intent['clear'] = ['mood', 'exclude_categories'];
        }

        /* Only fall back to a text query when nothing structured was understood.
           Otherwise "free things for children" would also demand those three
           words appear in the title, and match nothing. */
        $structured = array_diff_key($intent['filters'], array_flip(['radius_metres', 'tonight', 'max_travel_minutes', 'travel_mode']));

        if ($looksLikePlaceName || ($structured === [] && $intent['window_minutes'] === null && $intent['mood'] === null)) {
            $intent['filters']['query'] = $namedPlace;
        }

        return array_filter($intent, fn ($v) => $v !== null && $v !== []) + ['kind' => $intent['kind'], 'filters' => array_filter($intent['filters'], fn ($v) => $v !== null), 'echo' => $intent['echo'], 'window_minutes' => $intent['window_minutes'], 'mood' => $intent['mood']];
    }

    /** How a travel limit is read back to the traveller. */
    public static function travelEcho(int $minutes, ?string $mode): string
    {
        return sprintf('within %d minutes%s', $minutes, $mode === 'walk' ? ' on foot' : '');
    }

    private function freeText(string $text): ?string
    {
        $stripped = preg_replace('/\b(what|whats|where|when|can|i|me|my|the|a|an|is|are|to|do|for|near|with|something|things|good|best|show|find|any|tonight|this evening|later)\b/', ' ', $text);
        $stripped = trim(preg_replace('/\s+/', ' ', (string) $stripped));

        $minimum = preg_match('/[^\p{Latin}\p{N}\p{P}\p{Z}\s]/u', $stripped) === 1 ? 1 : 4;

        return mb_strlen($stripped) >= $minimum && $this->wordCount($stripped) <= 4 ? $stripped : null;
    }

    /** `str_word_count` ignores non-Latin scripts, so Thai queries were treated as unstructured browsing. */
    private function wordCount(string $text): int
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($words) ? count($words) : 0;
    }

    /**
     * A place name keeps a distinctive token after category and mood words
     * are removed. Generic leftovers such as "somewhere eat" do not.
     *
     * @param  array<string, list<string>>  $categoryMap
     */
    private function looksLikePlaceName(string $namedPlace, array $categoryMap): bool
    {
        if ($this->wordCount($namedPlace) < 2) {
            return false;
        }

        $remainder = ' '.$namedPlace.' ';
        foreach ($categoryMap as $words) {
            foreach ($words as $word) {
                $remainder = str_replace(' '.$word.' ', ' ', $remainder);
            }
        }
        foreach (config('experience.moods') as $mood) {
            $remainder = str_replace(' '.$mood.' ', ' ', $remainder);
        }
        $remainder = preg_replace('/\b(somewhere|anywhere|nearby|please|now|here|there|out|eat|free|cheap|from|our|we|son|sons|daughter|daughters|boy|girl|boys|girls)\b/', ' ', $remainder);
        $remainder = trim(preg_replace('/\s+/', ' ', (string) $remainder));

        return $remainder !== '';
    }

    /** True when the phrase is preceded by a refusal, e.g. "not another museum". */
    private function isNegated(string $text, string $phrase): bool
    {
        $position = mb_strpos($text, $phrase);

        if ($position === false) {
            return false;
        }

        $preceding = mb_substr($text, max(0, $position - 40), min(40, $position));

        /* A refusal only applies inside its own clause: "no museums. somewhere a
           local would go" must not negate the second half of the sentence. */
        $boundary = max(
            (int) mb_strrpos(' '.$preceding, '.'),
            (int) mb_strrpos(' '.$preceding, ','),
            (int) mb_strrpos(' '.$preceding, ';'),
        );

        if ($boundary > 0) {
            $preceding = mb_substr($preceding, $boundary);
        }

        foreach (["don't want", 'do not want', 'dont want', 'avoid', 'no more', 'not another',
            'rather not', 'sick of', 'tired of', 'anything but', 'except', 'without'] as $negation) {
            if (Str::contains($preceding, $negation)) {
                return true;
            }
        }

        return false;
    }

    private function mentions(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (Str::contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    private const NUMBER_WORDS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7,
        'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13,
        'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'twenty' => 20, 'thirty' => 30,
    ];

    /** Things that have ages and are not children. */
    private const NOT_A_CHILD = [
        'building', 'house', 'church', 'temple', 'tree', 'bridge', 'wine', 'whisky', 'whiskey', 'cheese',
        'tradition', 'company', 'shop', 'restaurant', 'market', 'castle', 'palace', 'monument', 'site', 'city',
        'bar', 'pub', 'brand', 'recipe', 'bakery', 'garden', 'museum', 'statue', 'ship', 'boat', 'car', 'tower',
    ];

    /** @return array{ages: list<int>, family: bool, phrases: list<string>, teens: bool} */
    private function childAges(string $text): array
    {
        $number = '(\d{1,2}|'.implode('|', array_keys(self::NUMBER_WORDS)).')';
        $ages = [];
        $phrases = [];
        $family = false;

        if (preg_match_all('/\b'.$number.'[\s-]*(?:year|yr)s?[\s-]*olds?\b(?:\s+(\p{L}+))?/u', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $following = $m[2] ?? '';
                if ($following !== '' && in_array($following, self::NOT_A_CHILD, true)) {
                    continue;
                }
                $age = $this->toNumber($m[1]);
                if ($age !== null && $age <= 17) {
                    $ages[] = $age;
                    $phrases[] = $following === '' ? $m[0] : rtrim(substr($m[0], 0, -strlen($following)));
                }
            }
        }

        if (preg_match_all('/\b(?:aged?|ages)\s+'.$number.'(?:\s*(?:and|&|-|to)\s*'.$number.')?\b/u', $text, $matches, PREG_SET_ORDER)) {
            $mentionsChild = preg_match('/\b(kids?|child|children|son|daughter|boy|girl|toddler|teen|teens|teenagers?|family)\b/u', $text) === 1;
            foreach ($matches as $m) {
                if (! $mentionsChild && ! preg_match('/\b(my|our)\b/u', $text)) {
                    continue;
                }
                foreach ([$m[1] ?? null, $m[2] ?? null] as $raw) {
                    $age = $raw === null ? null : $this->toNumber($raw);
                    if ($age !== null && $age <= 17) {
                        $ages[] = $age;
                    }
                }
                $phrases[] = $m[0];
            }
        }

        if (preg_match('/\b(teens|teenagers?)\b/u', $text, $m)) {
            $family = true;
            $ages[] = 13;
            $phrases[] = $m[0];
        }

        $ages = array_values(array_unique($ages));
        sort($ages);

        return ['ages' => $ages, 'family' => $family || $ages !== [], 'phrases' => $phrases, 'teens' => $family && count($ages) === 1 && $ages[0] === 13];
    }

    /** @return array{minutes: int, mode: ?string, phrase: string}|null */
    private function travelLimit(string $text): ?array
    {
        $number = '(\d{1,3}|'.implode('|', array_keys(self::NUMBER_WORDS)).')';
        $patterns = [
            '/\bwithin\s+(?:a\s+)?'.$number.'\s*(?:minutes?|mins?)(?:\s+(walking|walk|on foot|driving|drive|by car|by taxi|by transit|by train|by metro))?(?:\s+(?:of|from)\s+(?:me|here|my hotel))?/u',
            '/\b(?:a\s+)?'.$number.'[\s-]*(?:minutes?|mins?)[\s-]+(walking|walk|driving|drive|ride|away)\b(?:\s+(?:of|from)\s+(?:me|here|my hotel))?/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $minutes = $this->toNumber($m[1]);
                if ($minutes === null || $minutes <= 0) {
                    continue;
                }
                $word = $m[2] ?? '';
                $mode = match (true) {
                    in_array($word, ['walk', 'walking', 'on foot'], true) => 'walk',
                    in_array($word, ['drive', 'driving', 'by car', 'by taxi', 'ride'], true) => 'drive',
                    in_array($word, ['by transit', 'by train', 'by metro'], true) => 'transit',
                    default => null,
                };

                return ['minutes' => $minutes, 'mode' => $mode, 'phrase' => $m[0]];
            }
        }

        return null;
    }

    private function toNumber(string $raw): ?int
    {
        if (ctype_digit($raw)) {
            return (int) $raw;
        }

        return self::NUMBER_WORDS[$raw] ?? null;
    }
}

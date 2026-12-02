<?php

declare(strict_types=1);

namespace App\Domains\ExternalSources\Support;

/**
 * Pulls the place listings out of a Wikivoyage article's wikitext.
 *
 * A Wikivoyage guide lists its places as templates:
 *
 *   {{see | name=National Theatre | lat=6.47 | long=3.36 | wikidata=Q6970499
 *         | content=Built in 1977 as the principal forum for ... }}
 *
 * The templates nest ({{convert}}, {{flag}}) and the descriptions are wiki
 * markup, so neither a regex over the whole template nor a naive split on "|"
 * is safe. This walks the braces and brackets itself.
 */
final class WikivoyageListingParser
{
    private const TYPES = ['see', 'do', 'eat', 'drink', 'buy', 'sleep', 'listing', 'go'];

    /**
     * @return list<array{type:string,name:string,alt:?string,lat:?float,lng:?float,wikidata:?string,wikipedia:?string,url:?string,content:string}>
     */
    public function parse(string $wikitext): array
    {
        $listings = [];
        $length = strlen($wikitext);
        $offset = 0;

        while (($start = strpos($wikitext, '{{', $offset)) !== false) {
            $end = $this->closingBraces($wikitext, $start, $length);

            if ($end === null) {
                break;
            }

            $inner = substr($wikitext, $start + 2, $end - $start - 2);
            $offset = $end + 2;

            $parts = $this->splitTopLevel($inner);
            $type = strtolower(trim((string) array_shift($parts)));

            if (! in_array($type, self::TYPES, true)) {
                continue;
            }

            $fields = $this->fields($parts);
            $name = $this->plain($fields['name'] ?? '');
            $content = $this->plain($fields['content'] ?? '');

            if ($name === '' || $content === '') {
                continue;
            }

            $listings[] = [
                'type' => $type,
                'name' => $name,
                'alt' => ($alt = $this->plain($fields['alt'] ?? '')) !== '' ? $alt : null,
                'lat' => $this->coordinate($fields['lat'] ?? null),
                'lng' => $this->coordinate($fields['long'] ?? null),
                'wikidata' => $this->wikidata($fields['wikidata'] ?? null),
                'wikipedia' => ($wikipedia = trim($fields['wikipedia'] ?? '')) !== '' ? $wikipedia : null,
                'url' => $this->url($fields['url'] ?? null),
                'content' => $content,
            ];
        }

        return $listings;
    }

    /** Wiki markup to the plain sentence a reader would see. */
    public function plain(string $markup): string
    {
        $text = $markup;

        $text = (string) preg_replace('/<!--.*?-->/s', '', $text);
        $text = (string) preg_replace('/<ref\b[^>]*\/>/i', '', $text);
        $text = (string) preg_replace('/<ref\b[^>]*>.*?<\/ref>/is', '', $text);

        /* Templates inside the text ({{convert|5|km}}) cannot be rendered
           faithfully here, so they are dropped rather than half-shown. Remove
           the innermost first until none are left. */
        do {
            $before = $text;
            $text = (string) preg_replace('/\{\{[^{}]*\}\}/', '', $text);
        } while ($text !== $before);

        $text = (string) preg_replace('/\[\[(?:File|Image|Category):[^\]]*\]\]/i', '', $text);
        $text = (string) preg_replace('/\[\[[^\]|]*\|([^\]]*)\]\]/', '$1', $text);
        $text = (string) preg_replace('/\[\[([^\]]*)\]\]/', '$1', $text);
        $text = (string) preg_replace('/\[(?:https?:)?\/\/\S+\s+([^\]]*)\]/', '$1', $text);
        $text = (string) preg_replace('/\[(?:https?:)?\/\/\S+\]/', '', $text);
        $text = strip_tags($text);
        $text = str_replace(["'''", "''"], '', $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Position of the "}}" that closes the "{{" at $start, or null if unbalanced. */
    private function closingBraces(string $text, int $start, int $length): ?int
    {
        $depth = 0;

        for ($i = $start; $i < $length - 1; $i++) {
            $pair = $text[$i].$text[$i + 1];

            if ($pair === '{{') {
                $depth++;
                $i++;
            } elseif ($pair === '}}') {
                $depth--;
                $i++;

                if ($depth === 0) {
                    return $i - 1;
                }
            }
        }

        return null;
    }

    /**
     * Split on "|" that is not inside {{ }} or [[ ]].
     *
     * @return list<string>
     */
    private function splitTopLevel(string $inner): array
    {
        $parts = [];
        $current = '';
        $braces = 0;
        $brackets = 0;
        $length = strlen($inner);

        for ($i = 0; $i < $length; $i++) {
            $char = $inner[$i];
            $next = $inner[$i + 1] ?? '';

            if ($char === '{' && $next === '{') {
                $braces++;
                $current .= '{{';
                $i++;
            } elseif ($char === '}' && $next === '}') {
                $braces = max(0, $braces - 1);
                $current .= '}}';
                $i++;
            } elseif ($char === '[' && $next === '[') {
                $brackets++;
                $current .= '[[';
                $i++;
            } elseif ($char === ']' && $next === ']') {
                $brackets = max(0, $brackets - 1);
                $current .= ']]';
                $i++;
            } elseif ($char === '|' && $braces === 0 && $brackets === 0) {
                $parts[] = $current;
                $current = '';
            } else {
                $current .= $char;
            }
        }

        $parts[] = $current;

        return $parts;
    }

    /**
     * @param  list<string>  $parts
     * @return array<string,string>
     */
    private function fields(array $parts): array
    {
        $fields = [];

        foreach ($parts as $part) {
            if (! str_contains($part, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $part, 2);
            $fields[strtolower(trim($key))] = trim($value);
        }

        return $fields;
    }

    private function coordinate(?string $value): ?float
    {
        $value = trim((string) $value);

        return $value !== '' && is_numeric($value) ? (float) $value : null;
    }

    private function wikidata(?string $value): ?string
    {
        $value = strtoupper(trim((string) $value));

        return preg_match('/^Q\d+$/', $value) === 1 ? $value : null;
    }

    private function url(?string $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('#^https?://#i', $value) === 1 ? $value : null;
    }
}

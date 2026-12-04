<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\ExternalSources\Support\WikivoyageListingParser;
use PHPUnit\Framework\TestCase;

class WikivoyageListingParserTest extends TestCase
{
    public function test_it_reads_multiline_and_inline_listings(): void
    {
        $listings = (new WikivoyageListingParser)->parse(<<<'WIKI'
{{pagebanner|Lagos banner.jpg}}
== See ==
* {{see
| name=Jaekel House | alt= | url=http://legacy1995.org.ng/ | email=
| address=17 Federal Rd | lat=6.48903 | long=3.37805
| content=Historical house and Nigerian railway museum.
}}
*{{see | name=National Theatre | lat=6.476389 | long=3.369444 | wikidata=Q6970499 | content=Built in 1977 as the principal forum for the Festival of Black Arts.}}
WIKI);

        $this->assertCount(2, $listings);
        $this->assertSame('Jaekel House', $listings[0]['name']);
        $this->assertSame(6.48903, $listings[0]['lat']);
        $this->assertSame('http://legacy1995.org.ng/', $listings[0]['url']);
        $this->assertSame('Q6970499', $listings[1]['wikidata']);
    }

    public function test_it_turns_wiki_markup_into_plain_text(): void
    {
        $listings = (new WikivoyageListingParser)->parse(
            "{{see | name=Old Fort | content=A '''stone''' fort on the [[Niger River|river]], built in [[1850]]{{ref|1}}.<ref>Some source</ref> See [http://x.test the site] for more. It is {{convert|5|km}} away. }}",
        );

        $this->assertSame('A stone fort on the river, built in 1850. See the site for more. It is away.', $listings[0]['content']);
    }

    public function test_pipes_inside_nested_templates_and_links_do_not_split_fields(): void
    {
        $listings = (new WikivoyageListingParser)->parse(
            '{{see | name=Eko [[Atlantic|Bridge]] | content=Crosses the {{flag|Nigeria}} lagoon, see [[Lagos|the city]]. | lat=6.45}}',
        );

        $this->assertSame('Eko Bridge', $listings[0]['name']);
        $this->assertSame('Crosses the lagoon, see the city.', $listings[0]['content']);
        $this->assertSame(6.45, $listings[0]['lat']);
    }

    public function test_listings_without_a_name_or_a_description_are_ignored(): void
    {
        $listings = (new WikivoyageListingParser)->parse(
            '{{see | name=No description | content= }} {{eat | name= | content=Nameless}} {{IsPartOf|Lagos}} {{eat | name=Mama Put | content=Rice and stew.}}',
        );

        $this->assertCount(1, $listings);
        $this->assertSame('Mama Put', $listings[0]['name']);
    }

    public function test_an_unbalanced_template_does_not_loop_or_throw(): void
    {
        $this->assertSame([], (new WikivoyageListingParser)->parse('{{see | name=Broken | content=never closes'));
    }
}

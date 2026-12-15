<?php

namespace Shirahcan\Pml\Tests;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\ElementCatalog;

/**
 * PML v3 L1 (owner 2026-11-10): one definition of the elements, read by the schema, the compliance scan and (through a
 * generated copy) the frontend. Moved here from Portify's tests on 2026-12-07: it tests this package, and its Portify
 * copy had gone stale (it still counted 59 elements while the catalog held 81).
 */
class ElementCatalogTest extends TestCase
{
    public function test_it_defines_the_elements_in_order(): void
    {
        $names = ElementCatalog::names();

        // These pin the facts a regression would most likely break; a new element changes the count on purpose.
        $this->assertCount(82, $names); // 82: `initial` (an author's initial circle, 2026-12-16)
        $this->assertSame(['text', 'p', 'rich_text'], array_slice($names, 0, 3));
        $this->assertSame('caption', end($names));
        $this->assertEqualsCanonicalizing(
            ['box', 'grid', 'list', 'list_item', 'table', 'row', 'cell', 'form', 'header', 'nav', 'footer', 'callout', 'toc', 'sources', 'faq', 'faq_item',
                'post_badges', 'post_meta',
                'p', 'span', 'strong', 'emphasis', 'small', 'mark', 'link', 'quote', 'keyboard', 'sub', 'sup', 'abbr', 'time',
                'blockquote', 'details', 'summary', 'definitions', 'term', 'definition', 'figure', 'caption'],
            ElementCatalog::containers(),
        );
    }

    public function test_props_and_containment(): void
    {
        $this->assertSame(['text', 'level', 'anchor'], ElementCatalog::propNames('heading'));
        $this->assertSame([], ElementCatalog::propNames('row'));
        $this->assertSame(['row'], ElementCatalog::childrenOf('table'));
        $this->assertSame(['field', 'box', 'grid', 'heading', 'text', 'rich_text', 'p'], ElementCatalog::childrenOf('form'));
        // Words: a paragraph holds runs and inline elements; an inline element sits only inside words.
        $this->assertSame('text', ElementCatalog::childrenOf('p')[0]);
        $this->assertContains('link', ElementCatalog::childrenOf('p'));
        $this->assertContains('p', ElementCatalog::parentsOf('strong'));
        $this->assertNotContains('box', ElementCatalog::parentsOf('strong'));
        $this->assertNull(ElementCatalog::childrenOf('box'));
        $this->assertSame(['table'], ElementCatalog::parentsOf('row'));
        $this->assertSame(['box', 'header', 'footer'], ElementCatalog::parentsOf('layer'));
        $this->assertNull(ElementCatalog::parentsOf('heading'));
    }

    public function test_enum_values(): void
    {
        $this->assertSame(['primary', 'outline', 'link', 'soft', 'ghost'], ElementCatalog::enumValues(ElementCatalog::prop('button', 'variant')));
        $this->assertSame(['stacked', 'inline', 'prompt'], ElementCatalog::enumValues(ElementCatalog::prop('form', 'layout')));
        $this->assertSame(['grid', 'stack'], ElementCatalog::enumValues(ElementCatalog::prop('testimonials', 'layout')));
        // 14 glyphs + the 6 social marks a template's footer draws (growth templates mirror F2b).
        $this->assertCount(20, ElementCatalog::enum('icon'));
        $this->assertSame(['none', 'circle'], ElementCatalog::enumValues(ElementCatalog::prop('icon', 'frame')));
        $this->assertSame(ElementCatalog::enum('icon'), ElementCatalog::enumValues(ElementCatalog::prop('list_item', 'icon')));
    }

    public function test_prose_keys_match_the_compliance_scan(): void
    {
        $prose = [
            'heading', 'subhead', 'headline', 'text', 'value', 'title', 'label', 'intro',
            'opening_line', 'body', 'caption', 'description', 'note', 'address',
            'consent_notice', 'success_message', 'placeholder', 'options', 'submit_label',
            'publisher', 'question',
            // PML v3 L4: rich text's Markdown.
            'markdown',
            // A form's own question labels.
            'situation_label', 'how_found_label', 'outcome_label',
            // Growth templates mirror F2e: a list item's short mark (a tick, a province code) is read words too.
            'badge',
        ];

        $this->assertEqualsCanonicalizing($prose, ElementCatalog::proseKeys());

        foreach (ElementCatalog::names() as $element) {
            foreach (ElementCatalog::propNames($element) as $key) {
                $this->assertSame(in_array($key, $prose, true), ElementCatalog::isProse($element, $key), "{$element}.{$key}");
            }
        }

        // A component's setting (not an element) is prose when its key is prose anywhere.
        $this->assertTrue(ElementCatalog::isProse('pricing_card', 'headline'));
        $this->assertFalse(ElementCatalog::isProse('pricing_card', 'href'));
    }

    public function test_urls_and_typed_props_are_declared(): void
    {
        $this->assertSame('url', ElementCatalog::prop('image', 'src')['type']);
        $this->assertSame('url', ElementCatalog::prop('button', 'href')['type']);
        $this->assertSame('bool', ElementCatalog::prop('field', 'required')['type']);
        $this->assertSame('pattern', ElementCatalog::prop('video', 'id')['type']);
        $this->assertTrue(ElementCatalog::prop('heading', 'level')['number']);
        $this->assertNull(ElementCatalog::prop('heading', 'nope'));
        $this->assertNull(ElementCatalog::props('not_an_element'));
    }

    public function test_a_quoted_value_takes_its_declared_type(): void
    {
        $this->assertSame(2, ElementCatalog::coerce('heading', 'level', '2'));
        $this->assertSame(12, ElementCatalog::coerce('grid', 'columns', '12'));
        $this->assertFalse(ElementCatalog::coerce('field', 'required', 'false'));
        $this->assertTrue(ElementCatalog::coerce('cell', 'header', 'true'));
        $this->assertSame('primary', ElementCatalog::coerce('button', 'variant', 'primary'));
        $this->assertSame('nine', ElementCatalog::coerce('heading', 'level', 'nine'), 'a wrong value stays text for the validator to name');
        $this->assertSame('yes', ElementCatalog::coerce('field', 'required', 'yes'));
        $this->assertSame('2', ElementCatalog::coerce('heading', 'nope', '2'), 'an unknown prop stays text');
        $this->assertSame('2', ElementCatalog::coerce('pricing_card', 'level', '2'), 'a component setting is not an element prop');
    }
}

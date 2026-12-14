<?php

namespace Shirahcan\Pml\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Blocks\BlockSchema;
use Shirahcan\Pml\InvalidPmlException;
use Shirahcan\Pml\Layout\LayoutDefinition;
use Shirahcan\Pml\PrimitiveSchema;

/** A layout's one validated shape (post layouts A1b): what a layout may say, never whether a post follows it. */
class LayoutDefinitionTest extends TestCase
{
    /** @return array<string, mixed> */
    private function fullGuideShaped(): array
    {
        return [
            'key' => 'full-guide',
            'name' => 'Full guide',
            'kind' => 'post',
            'allowed_formats' => ['explainer', 'how-to-guide', 'explainer'],
            'parts' => [
                ['key' => 'header', 'label' => 'Post header', 'kind' => 'bound', 'locked' => true],
                ['key' => 'hook', 'label' => 'Hook', 'kind' => 'fill', 'rules' => ['words' => ['max' => 200, 'min' => 150]],
                    'skeleton' => [['primitive' => 'p', 'part' => 'hook', 'children' => [['primitive' => 'text', 'props' => ['value' => 'Start with why this matters now.']]]]]],
                ['key' => 'cta-awareness', 'label' => 'Call to action: awareness', 'kind' => 'cta', 'stage' => 'awareness', 'locked' => true],
                ['key' => 'body', 'label' => 'Question sections', 'kind' => 'repeat', 'min' => 4],
                ['key' => 'cta-consideration', 'label' => 'Call to action: consideration', 'kind' => 'cta', 'stage' => 'consideration', 'moves_within' => 'body'],
                ['key' => 'story', 'label' => 'Client story', 'kind' => 'record', 'required' => false],
                ['key' => 'cta-decision', 'label' => 'Call to action: decision', 'kind' => 'cta', 'stage' => 'decision', 'locked' => true],
                ['key' => 'faq', 'label' => 'FAQs', 'kind' => 'fill'],
                ['key' => 'faq-item', 'label' => 'FAQ', 'kind' => 'repeat', 'min' => 5, 'max' => 5, 'inside' => 'faq', 'rules' => ['words' => ['min' => 40, 'max' => 60]]],
                ['key' => 'closing', 'label' => 'Closing banner', 'kind' => 'cta', 'stage' => 'decision', 'variant' => 'banner', 'locked' => true],
            ],
        ];
    }

    public function test_a_full_guide_shaped_layout_reads_and_writes_one_canonical_form(): void
    {
        $layout = LayoutDefinition::fromArray($this->fullGuideShaped(), new PrimitiveSchema(new BlockSchema()));

        $this->assertSame(['explainer', 'how-to-guide'], $layout->allowedFormats);
        $this->assertSame(['max' => 200, 'min' => 150], $layout->part('hook')['rules']['words']);
        $this->assertSame([5, 5, 'faq'], [$layout->part('faq-item')['min'], $layout->part('faq-item')['max'], $layout->part('faq-item')['inside']]);
        $this->assertSame(['inline', 'body'], [$layout->part('cta-consideration')['variant'], $layout->part('cta-consideration')['moves_within']]);
        $this->assertFalse($layout->part('story')['required']);
        $this->assertTrue($layout->part('header')['required']);
        $this->assertNull($layout->part('nope'));

        $again = LayoutDefinition::fromArray($layout->toArray());
        $this->assertSame($layout->toArray(), $again->toArray());
    }

    public function test_a_layout_may_say_how_it_is_scored_and_keeps_it_through_a_round_trip(): void
    {
        $data = ['score' => ['ranges' => ['body_words' => ['max' => 1000, 'min' => 600], 'title_chars' => ['max' => 60]], 'set' => 'news', 'pass' => 85, 'name' => 'Rank Math']] + $this->fullGuideShaped();
        $layout = LayoutDefinition::fromArray($data);

        $this->assertSame(['name' => 'Rank Math', 'pass' => 85, 'ranges' => ['body_words' => ['max' => 1000, 'min' => 600], 'title_chars' => ['max' => 60]], 'set' => 'news'], $layout->score);
        $this->assertSame($layout->toArray(), LayoutDefinition::fromArray($layout->toArray())->toArray());
    }

    public function test_a_layout_without_a_score_writes_no_score_key_so_its_fingerprint_is_unchanged(): void
    {
        $layout = LayoutDefinition::fromArray($this->fullGuideShaped());

        $this->assertNull($layout->score);
        $this->assertArrayNotHasKey('score', $layout->toArray());
        $this->assertNull(LayoutDefinition::fromArray(['score' => null] + $this->fullGuideShaped())->score);
    }

    public function test_a_library_template_says_its_category_audience_and_when_its_figures_were_true(): void
    {
        $data = ['library' => ['examples_as_of' => '2026-11-22', 'description' => ' Three tips, the week in four lines. ', 'category' => 'Newsletter', 'audience' => 'Applicants']] + $this->fullGuideShaped();
        $layout = LayoutDefinition::fromArray($data);

        $this->assertSame(['audience' => 'Applicants', 'category' => 'Newsletter', 'description' => 'Three tips, the week in four lines.', 'examples_as_of' => '2026-11-22'], $layout->library);
        $this->assertSame($layout->toArray(), LayoutDefinition::fromArray($layout->toArray())->toArray());
        $this->assertArrayNotHasKey('library', LayoutDefinition::fromArray($this->fullGuideShaped())->toArray());

        $email = LayoutDefinition::fromArray(['library' => ['subject' => '3 things to check before the next draw', 'preheader' => 'Your CRS score may have changed.']] + $this->fullGuideShaped());
        $this->assertSame(['preheader' => 'Your CRS score may have changed.', 'subject' => '3 things to check before the next draw'], $email->library);
    }

    public function test_a_finished_post_template_carries_the_posts_own_details_and_dated_facts(): void
    {
        $post = [
            'title' => 'LMIA wages: check the number before you post the job',
            'answer' => 'Before you advertise a job for an LMIA, look up the wage on Job Bank.',
            'cover' => ['alt' => 'A consultant meeting an employer', 'src' => '{{reference:LI.emp169}}'],
            'facts' => [['source' => 'Job Bank', 'text' => 'The prevailing wage comes from Job Bank.', 'review_by' => '2027-05-22']],
        ];
        $layout = LayoutDefinition::fromArray(['library' => ['post' => $post]] + $this->fullGuideShaped());

        $this->assertSame([
            'answer' => $post['answer'],
            'cover' => ['alt' => 'A consultant meeting an employer', 'src' => '{{reference:LI.emp169}}'],
            'facts' => [['review_by' => '2027-05-22', 'source' => 'Job Bank', 'text' => 'The prevailing wage comes from Job Bank.']],
            'title' => $post['title'],
        ], $layout->library['post']);
        $this->assertSame($layout->toArray(), LayoutDefinition::fromArray($layout->toArray())->toArray());
    }

    public function test_a_page_layout_holds_the_sign_up_form_and_carries_the_pages_own_words(): void
    {
        $data = [
            'key' => 'waitlist', 'name' => 'Waitlist page', 'kind' => 'page',
            'library' => ['page' => ['headline' => 'Join the Portify waitlist', 'button_label' => 'Join the Portify waitlist', 'question_label' => 'What do you need help with?']],
            'parts' => [
                ['key' => 'intro', 'label' => 'Intro', 'kind' => 'fill', 'skeleton' => [['primitive' => 'heading', 'props' => ['level' => 1, 'text' => 'Join the Portify waitlist']]]],
                ['key' => 'signup', 'label' => 'Sign-up form', 'kind' => 'bound', 'locked' => true, 'skeleton' => [['primitive' => 'box', 'children' => [['primitive' => 'growth_form']]]]],
            ],
        ];
        $layout = LayoutDefinition::fromArray($data, new PrimitiveSchema(new BlockSchema()));

        $this->assertSame('page', $layout->kind);
        $this->assertSame(['button_label' => 'Join the Portify waitlist', 'headline' => 'Join the Portify waitlist', 'question_label' => 'What do you need help with?'], $layout->library['page']);
        $this->assertSame('growth_form', $layout->starter()[1]['children'][0]['primitive']);
        $this->assertSame($layout->toArray(), LayoutDefinition::fromArray($layout->toArray())->toArray());
    }

    /** @return array<string, array{0: callable(array): array, 1: string, 2: string}> */
    public static function mistakes(): array
    {
        return [
            'library with an unknown key' => [fn ($d) => ['library' => ['tags' => 'x']] + $d, 'layout.library.tags', 'category, audience'],
            'library date not a date' => [fn ($d) => ['library' => ['examples_as_of' => '22 Nov 2026']] + $d, 'layout.library.examples_as_of', 'YYYY-MM-DD'],
            'library date impossible' => [fn ($d) => ['library' => ['examples_as_of' => '2026-02-30']] + $d, 'layout.library.examples_as_of', 'YYYY-MM-DD'],
            'library post unknown key' => [fn ($d) => ['library' => ['post' => ['slug' => 'x']]] + $d, 'layout.library.post.slug', 'title, dek'],
            'library post cover without alt' => [fn ($d) => ['library' => ['post' => ['cover' => ['src' => 'https://x.test/a.jpg']]]] + $d, 'layout.library.post.cover', '{src, alt'],
            'library post fact without a review date' => [fn ($d) => ['library' => ['post' => ['facts' => [['text' => 'A fee']]]]] + $d, 'layout.library.post.facts.0.review_by', 'YYYY-MM-DD'],
            'library description too long' => [fn ($d) => ['library' => ['description' => str_repeat('a', 241)]] + $d, 'layout.library.description', '1 to 240'],
            'unknown kind' => [fn ($d) => ['kind' => 'flyer'] + $d, 'layout.kind', 'page, linkedin_post'],
            'page without the sign-up form' => [fn ($d) => ['kind' => 'page'] + $d, 'layout.parts', 'sign-up form'],
            'library page unknown key' => [fn ($d) => ['library' => ['page' => ['slug' => 'x']]] + $d, 'layout.library.page.slug', 'headline, intro'],
            'library page button too long' => [fn ($d) => ['library' => ['page' => ['button_label' => str_repeat('a', 61)]]] + $d, 'layout.library.page.button_label', '60'],
            'no parts' => [fn ($d) => ['parts' => []] + $d, 'layout.parts', 'at least one'],
            'score with an unknown key' => [fn ($d) => ['score' => ['passmark' => 85]] + $d, 'layout.score.passmark', 'name, set, pass and ranges'],
            'score set not a known list' => [fn ($d) => ['score' => ['set' => 'linkedin']] + $d, 'layout.score.set', 'guide, news, email'],
            'score pass over 100' => [fn ($d) => ['score' => ['pass' => 120]] + $d, 'layout.score.pass', '0 to 100'],
            'score range not a known target' => [fn ($d) => ['score' => ['ranges' => ['word_count' => ['min' => 1]]]] + $d, 'layout.score.ranges.word_count', 'body_words'],
            'score range min above max' => [fn ($d) => ['score' => ['ranges' => ['body_words' => ['min' => 900, 'max' => 600]]]] + $d, 'layout.score.ranges.body_words', 'cannot be above'],
            'score range not a whole number' => [fn ($d) => ['score' => ['ranges' => ['meta_chars' => ['max' => '155']]]] + $d, 'layout.score.ranges.meta_chars.max', 'whole numbers'],
            'unknown part kind' => [function ($d) { $d['parts'][1]['kind'] = 'freeform'; return $d; }, 'layout.parts.1.kind', 'bound, fill'],
            'two parts, one name' => [function ($d) { $d['parts'][2]['key'] = 'hook'; return $d; }, 'layout.parts.2.key', 'Two parts'],
            'cta without a stage' => [function ($d) { unset($d['parts'][2]['stage']); return $d; }, 'layout.parts.2.stage', 'one stage'],
            'min above max' => [function ($d) { $d['parts'][8]['min'] = 6; return $d; }, 'layout.parts.8', 'how many'],
            'min on a fill part' => [function ($d) { $d['parts'][1]['min'] = 2; return $d; }, 'layout.parts.1', 'Only a repeating part'],
            'moves within nowhere' => [function ($d) { $d['parts'][4]['moves_within'] = 'sidebar'; return $d; }, 'layout.parts.4.moves_within', 'another part'],
            'inside two levels' => [function ($d) { $d['parts'][3]['inside'] = 'faq-item'; return $d; }, 'layout.parts.3.inside', 'one level'],
            'rule min above max' => [function ($d) { $d['parts'][1]['rules']['words'] = ['min' => 300, 'max' => 200]; return $d; }, 'layout.parts.1.rules.words', 'cannot be above'],
            'bad skeleton element' => [function ($d) { $d['parts'][1]['skeleton'] = [['primitive' => 'p', 'part' => '9 bad']]; return $d; }, 'layout.parts.1.skeleton.0.part', 'part'],
            'skeleton of another part' => [function ($d) { $d['parts'][1]['skeleton'] = [['primitive' => 'p', 'part' => 'title', 'children' => []]]; return $d; }, 'layout.parts.1.skeleton.0.part', 'belongs to the "hook" part'],
        ];
    }

    /** 0.23.2: an author who leaves `part` off a skeleton element still gets a starter that passes its own checks. */
    public function test_a_skeleton_element_is_marked_with_its_part_when_the_author_left_it_off(): void
    {
        $definition = ['key' => 'classic', 'name' => 'Classic', 'kind' => 'post', 'parts' => [
            ['key' => 'title', 'label' => 'Title', 'kind' => 'fill', 'skeleton' => [['primitive' => 'heading', 'props' => ['text' => '[The question]', 'level' => 1]]]],
            ['key' => 'hook', 'label' => 'Hook', 'kind' => 'fill', 'skeleton' => [['primitive' => 'p', 'children' => [['primitive' => 'text', 'props' => ['value' => '[Why it matters]']]]]]],
        ]];

        $layout = LayoutDefinition::fromArray($definition, new PrimitiveSchema(new BlockSchema()));

        foreach ($layout->parts as $part) {
            foreach ($part['skeleton'] as $node) {
                $this->assertSame($part['key'], $node['part']);
            }
        }
        $fresh = \Shirahcan\Pml\Layout\LayoutChecks::check($layout, $layout->starter());
        $structure = array_filter($fresh['findings'], static fn ($f) => $f['severity'] === 'block' && $f['rule'] !== 'layout.unfilled');
        $this->assertSame([], array_values($structure), 'a fresh document has its layout\'s structure (its example words are layout.unfilled\'s, 0.27.0)');
    }

    #[DataProvider('mistakes')]
    public function test_each_mistake_names_its_part_and_the_reason(callable $break, string $path, string $words): void
    {
        try {
            LayoutDefinition::fromArray($break($this->fullGuideShaped()), new PrimitiveSchema(new BlockSchema()));
            $this->fail('The layout should have been refused.');
        } catch (InvalidPmlException $e) {
            $this->assertStringContainsString($words, $e->getMessage());
            $this->assertSame($path, $e->path);
        }
    }
}

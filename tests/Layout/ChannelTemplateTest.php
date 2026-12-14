<?php

namespace Shirahcan\Pml\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Channel\ChannelChecks;
use Shirahcan\Pml\InvalidPmlException;
use Shirahcan\Pml\Layout\LayoutDefinition;

/** Growth templates mirror F3: a LinkedIn, Google or Medium piece is a template, its finished fields in library.channel. */
class ChannelTemplateTest extends TestCase
{
    /** @return array<string, mixed> */
    private function linkedinPost(array $channel = []): array
    {
        return [
            'key' => 'crs-change',
            'name' => 'LinkedIn post: your CRS score may have changed',
            'kind' => 'linkedin_post',
            'parts' => [],
            'library' => [
                'category' => 'LinkedIn post',
                'channel' => $channel + [
                    'hook' => 'If you checked your Express Entry score in October, it may not be your score today.',
                    'insights' => [['heading' => '', 'body' => "→ One new factor, worth up to 150 points\n→ No LMIA needed"]],
                    'hashtags' => '#ExpressEntry #CanadaImmigration #CRS',
                    'image_url' => '{{reference:LI.licard}}',
                ],
            ],
        ];
    }

    public function test_the_channel_kinds_are_the_channel_checks_channels(): void
    {
        $this->assertSame(array_keys(ChannelChecks::CHANNELS), LayoutDefinition::CHANNEL_KINDS);
        foreach (LayoutDefinition::CHANNEL_KINDS as $kind) {
            $this->assertContains($kind, LayoutDefinition::KINDS);
        }
    }

    public function test_a_channel_template_keeps_its_piece_exactly_and_round_trips(): void
    {
        $layout = LayoutDefinition::fromArray($this->linkedinPost());

        $this->assertSame('linkedin_post', $layout->kind);
        $this->assertSame([], $layout->parts);
        $this->assertSame("→ One new factor, worth up to 150 points\n→ No LMIA needed", $layout->library['channel']['insights'][0]['body']);
        $this->assertSame('LinkedIn post', $layout->library['category']);
        $this->assertEquals($layout, LayoutDefinition::fromArray($layout->toArray()));
    }

    public function test_a_field_the_channel_does_not_hold_is_refused(): void
    {
        $this->expectException(InvalidPmlException::class);
        $this->expectExceptionMessageMatches('/linkedin_post piece holds/');

        LayoutDefinition::fromArray($this->linkedinPost(['subtitle' => 'Medium only']));
    }

    public function test_a_channel_template_with_parts_or_without_its_piece_is_refused(): void
    {
        $withParts = $this->linkedinPost();
        $withParts['parts'] = [['key' => 'body', 'label' => 'Body', 'kind' => 'fill', 'skeleton' => []]];
        $noPiece = $this->linkedinPost();
        unset($noPiece['library']['channel']);

        foreach ([$withParts, $noPiece] as $data) {
            try {
                LayoutDefinition::fromArray($data);
                $this->fail('refused');
            } catch (InvalidPmlException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_post_layout_may_not_carry_a_channel_piece(): void
    {
        $this->expectException(InvalidPmlException::class);

        LayoutDefinition::fromArray([
            'key' => 'news', 'name' => 'News', 'kind' => 'post',
            'parts' => [['key' => 'body', 'label' => 'Body', 'kind' => 'fill', 'skeleton' => [['primitive' => 'p', 'children' => [['primitive' => 'text', 'props' => ['value' => 'x']]]]]]],
            'library' => ['channel' => ['hook' => 'x']],
        ]);
    }
}

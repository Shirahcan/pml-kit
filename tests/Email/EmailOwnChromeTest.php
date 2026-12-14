<?php

namespace Shirahcan\Pml\Tests\Email;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Email\EmailBrand;
use Shirahcan\Pml\Email\EmailParts;
use Shirahcan\Pml\Email\EmailProfile;
use Shirahcan\Pml\Email\EmailRenderer;

/**
 * A template's own header and footer (growth templates F9b): a detached part names its role, may fill its row with
 * the brand's strong colour, and the rows can be drawn alone for a product that sends inside its own frame.
 */
final class EmailOwnChromeTest extends TestCase
{
    private function brand(): EmailBrand
    {
        return new class implements EmailBrand
        {
            public function productName(): string
            {
                return 'Portify';
            }

            public function colors(): array
            {
                return ['accent' => '#4361EE', 'strong' => '#050351', 'on_strong' => '#FFFFFF', 'text' => '#32325A'];
            }

            public function fontStack(): string
            {
                return 'Arial, sans-serif';
            }
        };
    }

    private static function p(string $words): array
    {
        return ['primitive' => 'p', 'children' => [['primitive' => 'text', 'props' => ['value' => $words]]]];
    }

    /** @return list<array<string, mixed>> */
    private static function design(): array
    {
        return [
            ['primitive' => 'part', 'props' => ['ref' => 'masthead', 'linked' => false, 'role' => 'header', 'band' => 'strong'], 'children' => [self::p('DRAW ALERT')]],
            self::p('The body.'),
            ['primitive' => 'part', 'props' => ['ref' => 'social', 'linked' => false, 'role' => 'footer'], 'children' => [self::p('Follow us')]],
        ];
    }

    public function test_a_detached_part_names_its_own_role_and_band(): void
    {
        $rows = EmailParts::rows(self::design(), []);

        $this->assertSame(['header', 'body', 'footer'], array_column($rows, 'role'));
        $this->assertSame('strong', $rows[0]['band']);
        $this->assertNull($rows[2]['band']);
        $this->assertTrue(EmailRenderer::drawsOwnChrome(self::design()));
        $this->assertFalse(EmailRenderer::drawsOwnChrome([self::p('Only a body.')]));
    }

    public function test_a_linked_part_never_takes_a_role_of_its_own(): void
    {
        $linked = ['primitive' => 'part', 'props' => ['ref' => 'email_header', 'role' => 'header']];

        $this->assertSame(EmailParts::ROLE_INLINE, EmailParts::role($linked, []));
        $this->assertSame(EmailParts::ROLE_HEADER, EmailParts::role($linked, ['email_header' => ['role' => 'header', 'nodes' => [self::p('x')]]]));
    }

    public function test_a_banded_row_is_filled_with_the_strong_colour_and_its_words_read_on_it(): void
    {
        $html = (new EmailRenderer())->card(self::design(), $this->brand());

        $this->assertStringStartsWith('<table role="presentation" class="pml-email-card" width="100%"', $html);
        $this->assertStringNotContainsString('<!DOCTYPE', $html);
        $this->assertMatchesRegularExpression('/class="pml-email-header pml-email-band" style="padding:20px 32px;background-color:#050351;color:#FFFFFF"/', $html);
        // The masthead's words are white on the band; the body keeps the brand's text colour.
        $this->assertMatchesRegularExpression('/color:#FFFFFF;"?[^>]*>DRAW ALERT/', $html);
        $this->assertMatchesRegularExpression('/color:#32325A;"?[^>]*>The body\./', $html);
        $this->assertStringContainsString('class="pml-email-footer"', $html);
    }

    public function test_the_profile_refuses_an_unknown_role_or_band(): void
    {
        $bad = [['primitive' => 'part', 'props' => ['ref' => 'x', 'linked' => false, 'role' => 'sidebar', 'band' => 'neon'], 'children' => [self::p('x')]]];
        $texts = array_column(EmailProfile::violations($bad), 'text');

        $this->assertContains('A part draws as the header, the footer or inline with the body.', $texts);
        $this->assertContains('A part\'s band is "strong" (the brand\'s strong colour), or none.', $texts);
        $this->assertSame([], EmailProfile::violations(self::design()));
    }
}

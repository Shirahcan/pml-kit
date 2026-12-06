<?php

namespace Shirahcan\Pml\Tests\Email;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Email\EmailBrand;
use Shirahcan\Pml\Email\EmailParts;
use Shirahcan\Pml\Email\EmailProfile;
use Shirahcan\Pml\Email\EmailRenderer;

/**
 * Standard parts held in an email's design (owner 2026-12-06): linked or customised, moved or removed, and the
 * standard order drawn exactly as the same email with its chrome passed separately.
 */
final class EmailPartsTest extends TestCase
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
                return ['accent' => '#4361EE'];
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

    private static function part(string $ref, ?array $children = null): array
    {
        return $children === null
            ? ['primitive' => 'part', 'props' => ['ref' => $ref, 'linked' => true]]
            : ['primitive' => 'part', 'props' => ['ref' => $ref, 'linked' => false], 'children' => $children];
    }

    private function parts(): array
    {
        return [
            'email_header' => ['role' => EmailParts::ROLE_HEADER, 'nodes' => [self::p('PORTIFY HEADER')]],
            'email_signoff' => ['role' => EmailParts::ROLE_INLINE, 'nodes' => [self::p('Regards, the team')]],
            'email_footer' => ['role' => EmailParts::ROLE_FOOTER, 'nodes' => [self::p('Unsubscribe: {{unsubscribe_url}}')]],
        ];
    }

    public function test_the_standard_order_draws_exactly_as_chrome_passed_separately(): void
    {
        $renderer = new EmailRenderer();
        $parts = $this->parts();
        $values = ['unsubscribe_url' => 'https://x.test/u'];

        $inDesign = $renderer->render([self::part('email_header'), self::p('Body words.'), self::part('email_signoff'), self::part('email_footer')], $this->brand(), [], [], [], $values, $parts);
        $separate = $renderer->render([self::p('Body words.'), self::p('Regards, the team')], $this->brand(), [], $parts['email_header']['nodes'], $parts['email_footer']['nodes'], $values);

        $this->assertSame($separate, $inDesign);

        $textIn = $renderer->text([self::part('email_header'), self::p('Body words.'), self::part('email_signoff'), self::part('email_footer')], [], [], [], $values, $parts);
        $textSeparate = $renderer->text([self::p('Body words.'), self::p('Regards, the team')], [], $parts['email_header']['nodes'], $parts['email_footer']['nodes'], $values);
        $this->assertSame($textSeparate, $textIn);
    }

    public function test_a_moved_part_draws_where_it_was_put_and_a_removed_one_not_at_all(): void
    {
        $html = (new EmailRenderer())->render([self::p('Body words.'), self::part('email_footer'), self::part('email_signoff')], $this->brand(), [], [], [], [], $this->parts());

        $this->assertStringNotContainsString('PORTIFY HEADER', $html);
        $this->assertLessThan(strpos($html, 'Regards, the team'), strpos($html, 'Unsubscribe'));
    }

    public function test_a_customised_part_draws_its_own_words(): void
    {
        $html = (new EmailRenderer())->render([self::part('email_header', [self::p('Our own header')]), self::p('Body.')], $this->brand(), [], [], [], [], $this->parts());

        $this->assertStringContainsString('Our own header', $html);
        $this->assertStringNotContainsString('PORTIFY HEADER', $html);
        $this->assertStringContainsString('pml-email-header', $html, 'a customised header still draws as the header row');
    }

    public function test_a_linked_part_the_product_does_not_have_draws_nothing_and_is_named(): void
    {
        $design = [self::part('email_banner'), self::p('Body.')];

        $this->assertSame(['email_banner'], EmailParts::missing($design, $this->parts()));
        $this->assertStringContainsString('Body.', (new EmailRenderer())->render($design, $this->brand(), [], [], [], [], $this->parts()));
    }

    public function test_the_profile_holds_parts_to_their_rules(): void
    {
        $this->assertSame([], EmailProfile::violations([self::part('email_header'), self::p('Body.'), self::part('email_footer', [self::p('Own footer')])]));

        $codes = fn (array $design) => array_column(EmailProfile::violations($design), 'code');
        $this->assertSame(['part'], $codes([['primitive' => 'part', 'props' => ['linked' => true]]]), 'a part names its ref');
        $this->assertSame(['part'], $codes([self::part('email_footer', [])]), 'a customised part is not empty');
        $this->assertSame(['part'], $codes([['primitive' => 'part', 'props' => ['ref' => 'email_footer', 'linked' => true], 'children' => [self::p('x')]]]), 'a linked part holds no words of its own');
        $this->assertContains('part', $codes([['primitive' => 'box', 'children' => [self::part('email_footer')]]]), 'a part sits at the top level');
    }

    public function test_variables_count_what_a_linked_part_draws(): void
    {
        $withFooter = [self::p('Hi {{recipient_name}}'), self::part('email_footer')];

        $this->assertSame(['recipient_name', 'unsubscribe_url'], EmailProfile::variables($withFooter, $this->parts()));
        $this->assertSame(['recipient_name'], EmailProfile::variables([self::p('Hi {{recipient_name}}')], $this->parts()), 'a removed footer carries no unsubscribe line');
    }
}

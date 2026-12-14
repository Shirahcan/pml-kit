<?php

namespace Shirahcan\Pml\Tests\Email;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Email\EmailBrand;
use Shirahcan\Pml\Email\EmailStyle;
use Shirahcan\Pml\PrimitiveSchema;
use Shirahcan\Pml\TemplateFaces;

/** Growth templates mirror F2a: a template's own named faces, a closed set, drawn in an email by their stack and weight. */
class TemplateFacesTest extends TestCase
{
    private function style(): EmailStyle
    {
        return new EmailStyle(new class implements EmailBrand {
            public function productName(): string
            {
                return 'Portify';
            }

            public function colors(): array
            {
                return [];
            }

            public function fontStack(): string
            {
                return 'Inter, Arial, sans-serif';
            }
        });
    }

    public function test_font_accepts_the_site_pair_and_exactly_the_template_faces(): void
    {
        $this->assertSame(['heading', 'body', ...TemplateFaces::names()], PrimitiveSchema::styleChoices('font'));
    }

    public function test_a_template_face_brings_its_email_stack_and_its_own_weight(): void
    {
        $css = $this->style()->css(['font' => 'rounded']);

        $this->assertStringContainsString("font-family:Nunito, 'Arial Rounded MT Bold', Arial, sans-serif", $css);
        $this->assertStringContainsString('font-weight:900', $css);
    }

    public function test_a_weight_the_element_sets_wins_over_the_faces_own(): void
    {
        $css = $this->style()->css(['font' => 'light-sans', 'font_weight' => 'bold']);

        $this->assertStringContainsString("font-family:'Helvetica Neue', Helvetica, Arial, sans-serif", $css);
        $this->assertStringContainsString('font-weight:700', $css);
        $this->assertStringNotContainsString('font-weight:300', $css);
    }

    public function test_the_site_pair_and_an_unknown_name_add_no_family(): void
    {
        $this->assertStringNotContainsString('font-family', $this->style()->css(['font' => 'heading']));
        $this->assertStringNotContainsString('font-family', $this->style()->css(['font' => 'comic-sans']));
    }
}

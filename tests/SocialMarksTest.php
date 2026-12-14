<?php

namespace Shirahcan\Pml\Tests;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Blocks\BlockSchema;
use Shirahcan\Pml\ElementCatalog;
use Shirahcan\Pml\Natives;
use Shirahcan\Pml\PmlCompiler;
use Shirahcan\Pml\PrimitiveSchema;

/** Growth templates mirror F2b: a social badge is a link holding one framed, labelled mark. */
class SocialMarksTest extends TestCase
{
    protected function setUp(): void
    {
        Natives::declare(['owner' => ['description' => 'Owner.', 'fields' => []]]);
    }

    private function compiler(): PmlCompiler
    {
        $blocks = new BlockSchema;

        return new PmlCompiler(new PrimitiveSchema($blocks), $blocks, new \Shirahcan\Pml\Compliance\ComplianceRulePack);
    }

    public function test_the_six_social_marks_are_icons(): void
    {
        foreach (['facebook', 'instagram', 'linkedin', 'x', 'youtube', 'website'] as $mark) {
            $this->assertContains($mark, ElementCatalog::enum('icon'));
        }
    }

    public function test_a_link_holding_a_framed_labelled_mark_compiles(): void
    {
        $compiled = $this->compiler()->compile([
            ['uid' => 'para01', 'primitive' => 'p', 'children' => [
                ['uid' => 'link01', 'primitive' => 'link', 'props' => ['href' => 'https://www.linkedin.com/company/yourportify/'], 'children' => [
                    ['uid' => 'icon01', 'primitive' => 'icon', 'props' => ['name' => 'linkedin', 'frame' => 'circle', 'label' => 'LinkedIn']],
                ]],
            ]],
        ]);

        $icon = $compiled[0]['children'][0]['children'][0];
        $this->assertSame('icon', $icon['primitive']);
        $this->assertSame(['name' => 'linkedin', 'frame' => 'circle', 'label' => 'LinkedIn'], $icon['props']);
    }

    public function test_the_sign_up_form_has_the_outlined_look_of_the_reference_page(): void
    {
        // F2c: tall square outlined fields over a square display-serif button (growth-ui `LandingForm look`).
        $this->assertSame(['default', 'outlined'], ElementCatalog::enumValues(ElementCatalog::prop('growth_form', 'look')));
    }

    public function test_an_unknown_frame_is_refused(): void
    {
        $this->expectException(\Shirahcan\Pml\InvalidPmlException::class);
        $this->expectExceptionMessageMatches('/frame/');

        $this->compiler()->compile([
            ['uid' => 'icon01', 'primitive' => 'icon', 'props' => ['name' => 'linkedin', 'frame' => 'hexagon']],
        ]);
    }
}

<?php

namespace Shirahcan\Pml\Tests\Email;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\ElementCatalog;
use Shirahcan\Pml\Email\EmailBrand;
use Shirahcan\Pml\Email\EmailRenderer;

/** Growth templates mirror F2d: a `steps` list draws the reference newsletter's numbered circles. */
class StepsListTest extends TestCase
{
    private function brand(): EmailBrand
    {
        return new class implements EmailBrand {
            public function productName(): string
            {
                return 'Portify';
            }

            public function colors(): array
            {
                return ['accent' => '#625FFB'];
            }

            public function fontStack(): string
            {
                return 'Inter, Arial, sans-serif';
            }
        };
    }

    public function test_steps_is_a_list_type(): void
    {
        $this->assertContains('steps', ElementCatalog::enum('type'));
    }

    public function test_each_step_is_a_row_with_its_number_in_an_accent_circle_and_its_title_on_its_own_line(): void
    {
        $html = (new EmailRenderer())->render([
            ['primitive' => 'list', 'props' => ['type' => 'steps'], 'children' => [
                ['primitive' => 'list_item', 'props' => ['title' => 'Check your new CRS score'], 'children' => [['primitive' => 'text', 'props' => ['value' => 'IRCC is recalculating every profile.']]]],
                ['primitive' => 'list_item', 'props' => ['title' => 'Get a wage letter'], 'children' => [['primitive' => 'text', 'props' => ['value' => 'Well-paid work can add points.']]]],
            ]],
        ], $this->brand(), [], [], []);

        $this->assertStringContainsString('class="pml-email-steps"', $html);
        $this->assertSame(2, substr_count($html, 'border-radius:14px;background-color:#625FFB'));
        $this->assertMatchesRegularExpression('/line-height:28px;font-weight:800;[^>]*>1<\/div>/', $html);
        $this->assertMatchesRegularExpression('/>2<\/div>/', $html);
        $this->assertStringContainsString('<b style="display:block;font-size:16px;margin-bottom:2px">Check your new CRS score</b>IRCC is recalculating every profile.', $html);
        $this->assertStringNotContainsString('<ol', $html);
    }

    public function test_benefits_are_tinted_cells_side_by_side_with_their_mark_on_top(): void
    {
        $html = (new EmailRenderer())->render([
            ['primitive' => 'list', 'props' => ['type' => 'benefits'], 'children' => [
                ['primitive' => 'list_item', 'props' => ['badge' => '✓', 'title' => 'Licensed and verified', 'text' => 'Every professional is licensed.']],
                ['primitive' => 'list_item', 'props' => ['badge' => '$', 'title' => 'Fees before you start', 'text' => 'No surprises.']],
                ['primitive' => 'list_item', 'props' => ['title' => 'Your case in one place', 'text' => 'Documents and messages.']],
            ]],
        ], $this->brand(), [], [], []);

        $this->assertStringContainsString('class="pml-email-benefits"', $html);
        $this->assertSame(3, substr_count($html, 'class="pml-email-col pml-email-box" width="32%"'));
        $this->assertSame(2, substr_count($html, '<td width="2%"></td>'));
        $this->assertStringContainsString('font-size:24px;line-height:1;margin-bottom:8px">✓</div><b style="display:block;font-size:15px;margin-bottom:4px">Licensed and verified</b>Every professional is licensed.', $html);
    }

    public function test_badges_are_rows_with_a_small_dark_pill_then_the_title_and_words(): void
    {
        $html = (new EmailRenderer())->render([
            ['primitive' => 'list', 'props' => ['type' => 'badges'], 'children' => [
                ['primitive' => 'list_item', 'props' => ['badge' => 'BC', 'title' => '384+ invitations on 13 Nov.', 'text' => 'Childcare and health.']],
                ['primitive' => 'list_item', 'props' => ['title' => 'No badge', 'text' => 'Still a row.']],
            ]],
        ], $this->brand(), [], [], []);

        $this->assertStringContainsString('class="pml-email-badges"', $html);
        $this->assertMatchesRegularExpression('/border-radius:6px;padding:3px 6px;font-size:11px;font-weight:800;[^>]*>BC<\/span>/', $html);
        $this->assertStringContainsString('<b>384+ invitations on 13 Nov.</b> Childcare and health.', $html);
        $this->assertStringContainsString('<b>No badge</b> Still a row.', $html);
    }
}

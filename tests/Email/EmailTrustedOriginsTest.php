<?php

namespace Shirahcan\Pml\Tests\Email;

use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Email\EmailProfile;

/**
 * A host may trust its own local media host outside production (owner 2026-12-18, option A): every developer-machine
 * template carries its pictures at http://localhost:8051/media/..., and without this the email canvas refused to draw
 * any of them. Production trusts nothing extra, so a plain http:// picture is still refused there.
 */
final class EmailTrustedOriginsTest extends TestCase
{
    protected function tearDown(): void
    {
        EmailProfile::trustOrigins([]);
    }

    private function image(string $src): array
    {
        return [['primitive' => 'image', 'props' => ['src' => $src, 'alt' => 'Portify']]];
    }

    public function test_a_plain_http_picture_is_refused_when_nothing_is_trusted(): void
    {
        $found = EmailProfile::violations($this->image('http://localhost:8051/media/logo.png'));

        $this->assertSame(['image'], array_column($found, 'code'));
    }

    public function test_a_picture_on_a_trusted_origin_passes(): void
    {
        EmailProfile::trustOrigins(['http://localhost:8051/']);

        $this->assertSame([], EmailProfile::violations($this->image('http://localhost:8051/media/logo.png')));
        $this->assertSame([], EmailProfile::violations($this->image('HTTP://LOCALHOST:8051/media/logo.png')));
    }

    public function test_an_origin_is_matched_whole_never_as_a_prefix_of_another_host_or_port(): void
    {
        EmailProfile::trustOrigins(['http://localhost:8051']);

        $this->assertNotSame([], EmailProfile::violations($this->image('http://localhost:80511/media/logo.png')));
        $this->assertNotSame([], EmailProfile::violations($this->image('http://localhost:8051.evil.test/logo.png')));
        $this->assertNotSame([], EmailProfile::violations($this->image('http://localhost:8050/media/logo.png')));
    }

    public function test_blank_and_non_origin_entries_are_ignored(): void
    {
        EmailProfile::trustOrigins(['', 'javascript:alert(1)', 'localhost:8051', 'http://localhost:8051/media', 'https://cdn.example.test']);

        $this->assertSame(['https://cdn.example.test'], EmailProfile::trustedOrigins());
    }

    public function test_links_and_buttons_on_a_trusted_origin_pass_too(): void
    {
        EmailProfile::trustOrigins(['http://localhost:8051']);
        $nodes = [
            ['primitive' => 'button', 'props' => ['label' => 'Open', 'href' => 'http://localhost:8051/blog'], 'style' => ['align' => 'center']],
            ['primitive' => 'p', 'children' => [['primitive' => 'link', 'props' => ['href' => 'http://localhost:8051/marketplace'], 'children' => [['primitive' => 'text', 'props' => ['value' => 'Find a consultant']]]]]],
        ];

        $this->assertSame([], EmailProfile::violations($nodes));
    }
}

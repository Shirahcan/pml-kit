<?php

namespace Shirahcan\Pml;

/**
 * The named typefaces a TEMPLATE may set beyond the site's own two (growth templates mirror F2a, owner 2026-12-13:
 * "everything MUST be mirrored 1:1"). The reference waitlist page heads in Nunito 900 and writes in Helvetica Neue 300
 * with a Playfair Display button; the Medium essay is set in Georgia. A site still keeps its own pair (`font=heading|body`);
 * these are a CLOSED set of extra faces, never a free family, so nothing can be set in an unreadable or unlicensed face.
 *
 * ONE authority: the element schema (`font=`), the email compiler and the spec Porter reads all derive from FACES.
 * `web` is the CSS stack a page draws (the product self-hosts the first family under the `variable`); `email` is the
 * stack an inbox gets (no web font is loaded in an email, exactly as the reference, so clients fall back down the stack);
 * `weight` is the face's own weight, used when the element sets none.
 */
final class TemplateFaces
{
    /** @var array<string, array{label: string, web: string, email: string, weight: int, serif: bool, variable: string}> */
    public const FACES = [
        'rounded' => [
            'label' => 'Nunito Black, a rounded sans-serif (the waitlist headline)',
            'web' => "var(--template-font-rounded, Nunito), 'Arial Rounded MT Bold', Arial, sans-serif",
            'email' => "Nunito, 'Arial Rounded MT Bold', Arial, sans-serif",
            'weight' => 900,
            'serif' => false,
            'variable' => '--template-font-rounded',
        ],
        'display-serif' => [
            'label' => 'Playfair Display, a high-contrast serif (the waitlist button)',
            'web' => "var(--template-font-display-serif, 'Playfair Display'), Georgia, serif",
            'email' => "'Playfair Display', Georgia, serif",
            'weight' => 400,
            'serif' => true,
            'variable' => '--template-font-display-serif',
        ],
        'book-serif' => [
            'label' => 'Georgia, a book serif for long reading (a Medium essay)',
            'web' => "Georgia, 'Times New Roman', serif",
            'email' => "Georgia, 'Times New Roman', serif",
            'weight' => 400,
            'serif' => true,
            'variable' => '',
        ],
        'light-sans' => [
            'label' => 'Helvetica Neue Light, a thin sans-serif (the waitlist intro and fields)',
            'web' => "'Helvetica Neue', Helvetica, Arial, sans-serif",
            'email' => "'Helvetica Neue', Helvetica, Arial, sans-serif",
            'weight' => 300,
            'serif' => false,
            'variable' => '',
        ],
    ];

    /** @return list<string> the face names `font=` accepts after the site pair */
    public static function names(): array
    {
        return array_keys(self::FACES);
    }

    /** @return array{label: string, web: string, email: string, weight: int, serif: bool, variable: string}|null */
    public static function get(mixed $name): ?array
    {
        return is_string($name) ? (self::FACES[$name] ?? null) : null;
    }
}

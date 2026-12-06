<?php

namespace Shirahcan\Pml\Email;

/**
 * A PML email design as the HTML an inbox receives (pml-email A3a; owner 2026-11-16: "PML gets its own email renderer").
 * The same for every product: the product passes its brand, its standard header and footer partials (A4) and the
 * values to fill; the renderer owns the structure every mail client needs (a 600px table card on a page colour,
 * inline styles, bulletproof buttons).
 *
 * `{{variables}}` are filled by EmailValues: ordinary values into the design before drawing (so they are escaped like
 * every word, in ONE pass: a value holding `{{x}}` is not filled again), prepared-HTML values after it. `missing`:
 * `strip` (the default, sending) removes a variable with no value, as today's sender does; `keep` (a preview) shows it.
 *
 * The design must already have passed EmailProfile: the renderer draws, it does not judge.
 */
final class EmailRenderer
{
    public const WIDTH = 600;

    /**
     * @param  list<array<string, mixed>>  $nodes  the email's own design
     * @param  array{chrome?: string, preheader?: string, subject?: string, missing?: string}  $config  `chrome: none` leaves the header and footer out
     * @param  list<array<string, mixed>>  $header  the product's standard header partial
     * @param  list<array<string, mixed>>  $footer  the product's standard footer partial
     * @param  array<string, scalar|null>  $values
     * @param  array<string, array{role?: string, nodes?: list<array<string, mixed>>}>  $parts  the product's standard
     *                                                                                          parts, for a design that holds them in place ({@see EmailParts}); such a design
     *                                                                                          decides its own header and footer, so `$header`, `$footer` and `chrome` are not used
     */
    public function render(array $nodes, EmailBrand $brand, array $config = [], array $header = [], array $footer = [], array $values = [], array $parts = []): string
    {
        $style = new EmailStyle($brand);
        $blocks = new EmailBlocks($style);
        $chrome = ($config['chrome'] ?? 'standard') !== 'none';
        $strip = ($config['missing'] ?? 'strip') !== 'keep';

        if (EmailParts::has($nodes)) {
            $rows = '';
            foreach (EmailParts::rows($nodes, $parts) as $row) {
                $rows .= $this->row($row['role'], $blocks->blocks(EmailValues::fillTree($row['nodes'], $values, $strip)), $style);
            }

            return $this->page($rows, $brand, $config, $values, $strip, $style);
        }

        [$nodes, $header, $footer] = [EmailValues::fillTree($nodes, $values, $strip), EmailValues::fillTree($header, $values, $strip), EmailValues::fillTree($footer, $values, $strip)];

        $body = $this->row('body', $blocks->blocks($nodes), $style);
        $top = $chrome && $header !== [] ? $this->row(EmailParts::ROLE_HEADER, $blocks->blocks($header), $style) : '';
        $bottom = $chrome && $footer !== [] ? $this->row(EmailParts::ROLE_FOOTER, $blocks->blocks($footer), $style) : '';

        return $this->page($top.$body.$bottom, $brand, $config, $values, $strip, $style);
    }

    /** One row of the card: the header, a body or the footer, each with the padding it has always had. */
    private function row(string $role, string $html, EmailStyle $style): string
    {
        return match ($role) {
            EmailParts::ROLE_HEADER => '<tr><td class="pml-email-header" style="padding:24px 32px 0">'.$html.'</td></tr>',
            EmailParts::ROLE_FOOTER => '<tr><td class="pml-email-footer" style="padding:16px 32px 28px;border-top:1px solid '.$style->color('border').'">'.$html.'</td></tr>',
            default => '<tr><td class="pml-email-body" style="padding:32px 32px 16px">'.$html.'</td></tr>',
        };
    }

    /**
     * @param  array{chrome?: string, preheader?: string, subject?: string, missing?: string}  $config
     * @param  array<string, scalar|null>  $values
     */
    private function page(string $rows, EmailBrand $brand, array $config, array $values, bool $strip, EmailStyle $style): string
    {

        $html = '<!DOCTYPE html><html lang="en">'.EmailHead::head((string) ($config['subject'] ?? $brand->productName()), $style)
            .'<body style="margin:0;padding:0;background-color:'.$style->color('page').'">'
            .EmailHead::preheader(EmailValues::fillWords((string) ($config['preheader'] ?? ''), $values, $strip))
            .'<table role="presentation" class="pml-email-page" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:'.$style->color('page').'"><tr><td align="center" style="padding:24px 12px">'
            .EmailHead::outlookOpen(self::WIDTH)
            .'<table role="presentation" class="pml-email-card" width="'.self::WIDTH.'" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:'.self::WIDTH.'px;background-color:'.$style->color('card').';border-radius:16px">'
            .$rows
            .'</table>'.EmailHead::outlookClose().'</td></tr></table></body></html>';

        return EmailValues::fillPrepared($html, $values, $strip);
    }

    /**
     * The plain-text part of the same email (A3b): every word in order, buttons and links with their addresses.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<array<string, mixed>>  $header
     * @param  list<array<string, mixed>>  $footer
     * @param  array<string, scalar|null>  $values
     * @param  array<string, array{role?: string, nodes?: list<array<string, mixed>>}>  $parts  as for {@see render()}
     */
    public function text(array $nodes, array $config = [], array $header = [], array $footer = [], array $values = [], array $parts = []): string
    {
        // A design holding its parts reads in its own order; every block is already separated by a blank line, so the
        // standard order reads exactly as the same design with chrome passed separately.
        if (EmailParts::has($nodes)) {
            return (new EmailPlainText())->text(EmailParts::expand($nodes, $parts), ['chrome' => 'none'] + $config, [], [], $values);
        }

        return (new EmailPlainText())->text($nodes, $config, $header, $footer, $values);
    }
}

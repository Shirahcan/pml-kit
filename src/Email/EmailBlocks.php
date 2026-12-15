<?php

namespace Shirahcan\Pml\Email;

/**
 * Each email element as the HTML mail clients render (pml-email A3a): tables for layout, inline styles, nothing that
 * depends on a stylesheet. Words are escaped here; `{{variables}}` stay as written and are filled (escaped) by the
 * renderer at send time. The design was checked by EmailProfile before it got here.
 */
final class EmailBlocks
{
    /**
     * A button is a pill (owner 2026-11-20: "the buttons are still not rounded (pills)"), the same as the editor canvas's
     * default (`--site-button-radius`, 9999px), so the canvas and the inbox agree. Clients without border-radius (desktop
     * Outlook) draw a square, as before.
     */
    private const BUTTON_RADIUS = '9999px';

    private const TONE_COLOR = ['info' => 'info', 'tip' => 'tip', 'success' => 'success', 'warning' => 'warning', 'danger' => 'danger'];

    public function __construct(private readonly EmailStyle $style) {}

    /** @param  list<array<string, mixed>>  $nodes */
    public function blocks(array $nodes): string
    {
        return implode('', array_map(fn (array $n) => $this->block($n), $nodes));
    }

    /** @param  array<string, mixed>  $node */
    public function block(array $node): string
    {
        $props = (array) ($node['props'] ?? []);
        $style = (array) ($node['style'] ?? []);
        $kids = (array) ($node['children'] ?? []);
        $css = $this->style->css($style);
        $font = 'font-family:'.$this->style->font();

        if (($node['primitive'] ?? '') === 'text' && ($name = EmailValues::preparedPlaceholder((string) ($props['value'] ?? ''))) !== null) {
            return '{{'.$name.'}}'; // prepared HTML, filled unescaped after drawing, standing alone as a block
        }

        return match ((string) ($node['primitive'] ?? '')) {
            'box', 'header', 'footer' => $this->cell($this->blocks($kids), $css),
            'grid' => $this->grid($kids, $css, $props),
            'heading' => $this->heading($props, $style, $font),
            'p', 'text' => '<p style="margin:0 0 14px;'.$font.';font-size:'.$this->style->bodyPx($style['body_size'] ?? null).'px;line-height:1.6;color:'.$this->style->color('text').';'.$css.'">'.$this->inline($node).'</p>',
            'rich_text' => $this->richText($props, $font),
            'small' => '<p style="margin:0 0 10px;'.$font.';font-size:13px;line-height:1.5;color:'.$this->style->color('muted').'">'.$this->inlines($kids).'</p>',
            'list' => $this->listBlock($props, $kids, $font),
            'blockquote' => '<blockquote style="margin:0 0 14px;padding:4px 0 4px 14px;border-left:3px solid '.$this->style->color('border').';'.$font.';color:'.$this->style->color('muted').'">'.$this->blocks($kids).'</blockquote>',
            'table' => $this->table($kids, $font),
            'initial' => $this->initial($props, $font),
            'divider' => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="padding:12px 0"><div style="border-top:1px solid '.$this->style->color('border').';height:1px;line-height:1px;font-size:1px">&nbsp;</div></td></tr></table>',
            'spacer' => '<div style="height:'.(['xs' => 8, 'sm' => 16, 'md' => 24, 'lg' => 40][(string) ($props['size'] ?? 'md')] ?? 24).'px;line-height:1px;font-size:1px">&nbsp;</div>',
            'image' => $this->image($props),
            'button' => $this->button($props, $style, $font),
            'callout' => $this->callout($props, $kids, $font),
            'pre' => '<pre style="margin:0 0 14px;padding:12px 14px;background-color:'.$this->style->color('surface').';border-radius:8px;font-family:Menlo,Consolas,monospace;font-size:14px;white-space:pre-wrap;color:'.$this->style->color('text').'">'.self::h((string) ($props['text'] ?? '')).'</pre>',
            default => $this->inline($node),
        };
    }

    /** A node's words and inline marks. */
    public function inline(array $node): string
    {
        $props = (array) ($node['props'] ?? []);
        $kids = (array) ($node['children'] ?? []);

        return match ((string) ($node['primitive'] ?? '')) {
            // A line break in the words (a filled value written on several lines) stays a line break in the email.
            'text' => isset($props['value']) ? str_replace("\n", '<br>', self::h(str_replace("\r\n", "\n", (string) $props['value']))) : $this->inlines($kids),
            'p', 'span' => $this->inlines($kids),
            'strong' => '<strong>'.$this->inlines($kids).'</strong>',
            'emphasis' => '<em>'.$this->inlines($kids).'</em>',
            'small' => '<small style="font-size:13px;color:'.$this->style->color('muted').'">'.$this->inlines($kids).'</small>',
            // `tone: alert` is a badge (F9b-5): white 12px capitals on the alert colour. Its own colour, set inline on the
            // span, survives dark mode (EmailHead recolours blocks, never an inline span's own colour), so it stays legible.
            'mark' => ($props['tone'] ?? null) === 'alert'
                ? '<span style="background-color:'.$this->style->color('alert').';color:'.$this->style->color('on_alert').';padding:2px 8px;border-radius:4px;font-size:12px;font-weight:800;letter-spacing:0.06em;text-transform:uppercase">'.$this->inlines($kids).'</span>'
                : '<span style="background-color:'.$this->style->color('surface').';padding:1px 6px;border-radius:4px">'.$this->inlines($kids).'</span>',
            'code' => '<code style="font-family:Menlo,Consolas,monospace;font-size:14px">'.self::h((string) ($props['text'] ?? '')).'</code>',
            'link' => '<a href="'.self::h((string) ($props['href'] ?? '')).'" style="color:'.$this->style->color('accent').';text-decoration:underline">'.$this->inlines($kids).'</a>',
            'br' => '<br>',
            default => '',
        };
    }

    /** @param  list<array<string, mixed>>  $nodes */
    public function inlines(array $nodes): string
    {
        return implode('', array_map(fn (array $n) => $this->inline($n), $nodes));
    }

    private function cell(string $inner, string $css): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="'.$css.'">'.$inner.'</td></tr></table>';
    }

    /**
     * The uneven splits (growth templates F9b-5): the reference's picture beside its words is 44% / a 4% gutter / 52%.
     * `narrow-wide` puts the narrow cell first.
     */
    public const SPLITS = ['narrow-wide' => [44, 52], 'wide-narrow' => [52, 44]];

    /** The gutter between the two cells of an uneven split, in percent. */
    public const SPLIT_GUTTER = 4;

    private function grid(array $kids, string $css, array $props = []): string
    {
        $cols = array_slice($kids, 0, EmailProfile::MAX_COLUMNS);
        // `stack: false` keeps the cells side by side on a phone too (the reference's spotlight never stacks).
        $stack = ($props['stack'] ?? true) !== false && ($props['stack'] ?? true) !== 'false';
        $class = $stack ? ' class="pml-email-col"' : '';
        // `fit-rest` (O2): the first cell as wide as what it holds (an author's initial circle), the second the rest. A
        // 1% cell grows to its content in every client; the 12 px gap is the cell's own padding.
        if (($props['split'] ?? null) === 'fit-rest' && count($cols) === 2) {
            return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="'.$css.'"><tr>'
                .'<td'.$class.' width="1%" valign="middle" style="width:1%;white-space:nowrap;padding:0 12px 0 0">'.$this->block($cols[0]).'</td>'
                .'<td'.$class.' valign="middle" style="padding:0">'.$this->block($cols[1]).'</td></tr></table>';
        }
        $split = self::SPLITS[(string) ($props['split'] ?? '')] ?? null;
        if ($split !== null && count($cols) === 2) {
            [$a, $b] = $split;
            $cell = fn (array $k, int $w, string $pad) => '<td'.$class.' width="'.$w.'%" valign="top" style="width:'.$w.'%;padding:'.$pad.'">'.$this->block($k).'</td>';
            $gutter = '<td width="'.self::SPLIT_GUTTER.'%" style="width:'.self::SPLIT_GUTTER.'%;font-size:0;line-height:0">&nbsp;</td>';

            // Stacking, the gutter would become an empty row of its own on a phone: the cells' own padding spaces them.
            return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="'.$css.'"><tr>'
                .$cell($cols[0], $a, $stack ? '0 8px 0 0' : '0').($stack ? '' : $gutter).$cell($cols[1], $b, $stack ? '0 0 0 8px' : '0').'</tr></table>';
        }
        $width = (int) floor(100 / max(1, count($cols)));
        $cells = implode('', array_map(fn (array $k) => '<td'.$class.' width="'.$width.'%" valign="top" style="width:'.$width.'%;padding:0 8px">'.$this->block($k).'</td>', $cols));

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="'.$css.'"><tr>'.$cells.'</tr></table>';
    }

    /** An initial circle's diameter by size (the reference author circle is 56 px). */
    public const INITIAL_PX = ['sm' => 40, 'md' => 56, 'lg' => 72];

    /**
     * A person's initial in a circle (O2, the reference founder's note): the first letter of `text`, white on the accent,
     * as a fixed-size table cell, which every client sizes. Its colours are inline, so dark mode keeps it legible.
     */
    private function initial(array $props, string $font): string
    {
        $px = self::INITIAL_PX[(string) ($props['size'] ?? 'md')] ?? self::INITIAL_PX['md'];
        $letter = mb_strtoupper(mb_substr(trim((string) ($props['text'] ?? '')), 0, 1));
        if ($letter === '') {
            return '';
        }
        $type = (int) round($px * 0.4);

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 12px"><tr><td width="'.$px.'" height="'.$px.'" align="center" valign="middle" style="width:'.$px.'px;height:'.$px.'px;border-radius:50%;background-color:'.$this->style->color('accent').';color:'.$this->style->color('on_accent').';'.$font.';font-size:'.$type.'px;font-weight:700;line-height:'.$px.'px;text-align:center">'.self::h($letter).'</td></tr></table>';
    }

    private function heading(array $props, array $style, string $font): string
    {
        $level = min(EmailProfile::MAX_HEADING_LEVEL, max(1, (int) ($props['level'] ?? 2)));
        $px = $this->style->headingPx($level, $style['heading_size'] ?? null);

        return '<h'.$level.' style="margin:0 0 12px;'.$font.';font-size:'.$px.'px;line-height:1.3;font-weight:700;color:'.$this->style->color('text').';'.$this->style->css($style).'">'.self::h((string) ($props['text'] ?? '')).'</h'.$level.'>';
    }

    private function image(array $props): string
    {
        // `logo` (0.13.0) is a brand mark: email clients size by width, so it gets a wordmark-friendly width.
        $width = ['xs' => 120, 'sm' => 240, 'md' => 400, 'lg' => 568, 'logo' => 160][(string) ($props['size'] ?? 'lg')] ?? 568;
        $img = '<img src="'.self::h((string) ($props['src'] ?? '')).'" alt="'.self::h((string) ($props['alt'] ?? '')).'" width="'.$width.'" style="display:block;width:100%;max-width:'.$width.'px;height:auto;border:0;outline:none">';

        return '<div style="margin:0 0 14px">'.$img.'</div>';
    }

    /** A "bulletproof" button: a table cell carries the colour, so it shows in clients that drop link padding. */
    private function button(array $props, array $style, string $font): string
    {
        $primary = ($props['variant'] ?? 'primary') === 'primary';
        $bg = $primary ? $this->style->color('accent') : $this->style->color('card');
        $fg = $primary ? $this->style->color('on_accent') : $this->style->color('accent');
        $align = in_array($style['align'] ?? null, ['left', 'center', 'right'], true) ? $style['align'] : 'left';
        $a = '<a href="'.self::h((string) ($props['href'] ?? '')).'" style="display:inline-block;padding:12px 24px;'.$font.';font-size:16px;font-weight:600;color:'.$fg.';text-decoration:none;border-radius:'.self::BUTTON_RADIUS.'">'.self::h((string) ($props['label'] ?? '')).'</a>';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px"><tr><td align="'.$align.'">'
            .'<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td class="pml-email-button'.($primary ? '' : ' pml-email-button-secondary').'" bgcolor="'.$bg.'" style="border-radius:'.self::BUTTON_RADIUS.';background-color:'.$bg.';border:1px solid '.$this->style->color('accent').'">'.$a.'</td></tr></table>'
            .'</td></tr></table>';
    }

    /** A note card (no tone) or an alert (tone); `pml-email-box` lets dark mode recolour it with the text (A3b). */
    private function callout(array $props, array $kids, string $font): string
    {
        $tone = self::TONE_COLOR[(string) ($props['tone'] ?? '')] ?? null;
        $edge = $tone !== null ? $this->style->color($tone) : $this->style->color('border');
        $title = trim((string) ($props['title'] ?? ''));
        $inner = ($title !== '' ? '<p style="margin:0 0 6px;'.$font.';font-weight:700;color:'.$this->style->color('text').'">'.self::h($title).'</p>' : '').$this->blocks($kids);

        return '<table role="presentation" class="pml-email-box" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px"><tr>'
            .'<td class="pml-email-box" style="padding:14px 16px;background-color:'.$this->style->color('surface').';border-left:4px solid '.$edge.';border-radius:8px">'.$inner.'</td></tr></table>';
    }

    /**
     * A list item is words (`props.text`) OR, when it carries bold, italic or a link, a paragraph's inline word nodes
     * (`children`, 0.25.0), drawn exactly as a paragraph draws them, so a link looks and recolours in dark mode like a
     * paragraph's link. Inline children win when present. A bold opening label stays `props.title`; the words after it
     * start after its separating space. After the words, at most one nested `list` (two levels in all) is drawn inside
     * the item, indented under it. An item of words only is drawn byte for byte as before.
     */
    private function listBlock(array $props, array $kids, string $font, bool $nested = false): string
    {
        if (! $nested) {
            $drawn = match ($props['type'] ?? 'bullet') {
                'steps' => $this->stepsBlock($kids, $font),
                'benefits' => $this->benefitsBlock($kids, $font),
                'badges' => $this->badgesBlock($kids, $font),
                default => null,
            };
            if ($drawn !== null) {
                return $drawn;
            }
        }
        $tag = in_array($props['type'] ?? 'bullet', ['numbered', 'steps'], true) ? 'ol' : 'ul';
        $items = implode('', array_map(function (array $k) use ($font) {
            $p = (array) ($k['props'] ?? []);
            $title = trim((string) ($p['title'] ?? ''));
            [$inline, $sub] = self::itemParts((array) ($k['children'] ?? []));
            $words = $inline !== [] ? $this->inlines($inline) : self::h((string) ($p['text'] ?? ''));
            if ($inline !== [] && $title !== '') {
                $words = ltrim($words, ' ');
            }
            $under = $sub !== null ? $this->listBlock((array) ($sub['props'] ?? []), (array) ($sub['children'] ?? []), $font, true) : '';

            return '<li style="margin:0 0 6px;'.$font.';font-size:16px;line-height:1.6;color:'.$this->style->color('text').'">'
                .($title !== '' ? '<strong>'.self::h($title).'</strong> ' : '').$words.$under.'</li>';
        }, $kids));

        // A nested list sits tight under its item's words; a top-level list keeps its paragraph spacing.
        return '<'.$tag.' style="margin:'.($nested ? '6px 0 0' : '0 0 14px').';padding-left:22px">'.$items.'</'.$tag.'>';
    }

    /**
     * A `steps` list (growth templates mirror F2d): the reference newsletter's numbered circles. Each item is a row: a
     * 28px accent circle holding its number, then its title as its own bold line over its words. A table, because a
     * circle beside wrapping text is the one layout every mail client draws the same.
     *
     * @param  list<array<string, mixed>>  $kids
     */
    private function stepsBlock(array $kids, string $font): string
    {
        $rows = '';
        foreach (array_values($kids) as $i => $k) {
            [$title, $words] = $this->itemTitleAndWords($k);

            $rows .= '<tr><td width="40" valign="top" style="padding:0 0 18px">'
                .'<div style="width:28px;height:28px;border-radius:14px;background-color:'.$this->style->color('accent').';color:'.$this->style->color('on_accent').';text-align:center;line-height:28px;font-weight:800;'.$font.'">'.($i + 1).'</div></td>'
                .'<td valign="top" style="padding:0 0 18px;'.$font.';font-size:15px;line-height:1.6;color:'.$this->style->color('text').'">'
                .($title !== '' ? '<b style="display:block;font-size:16px;margin-bottom:2px">'.$title.'</b>' : '')
                .$words.'</td></tr>';
        }

        return '<table role="presentation" class="pml-email-steps" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 14px">'.$rows.'</table>';
    }

    /**
     * An item's title and words, the part every special list shares.
     *
     * @param  array<string, mixed>  $k
     * @return array{0: string, 1: string, 2: string} [title escaped, words as html, badge escaped]
     */
    private function itemTitleAndWords(array $k): array
    {
        $p = (array) ($k['props'] ?? []);
        [$inline] = self::itemParts((array) ($k['children'] ?? []));

        return [
            self::h(trim((string) ($p['title'] ?? ''))),
            $inline !== [] ? ltrim($this->inlines($inline), ' ') : self::h((string) ($p['text'] ?? '')),
            self::h(trim((string) ($p['badge'] ?? ''))),
        ];
    }

    /**
     * A `benefits` list (mirror F2e): the reference promo's trio, side by side. Each item a tinted, rounded cell with its
     * `badge` large on top (a short mark: a tick, a dollar sign), its title bold, then its words. A mail client that
     * narrows the email stacks the cells (`pml-email-col`), as a grid does.
     *
     * @param  list<array<string, mixed>>  $kids
     */
    private function benefitsBlock(array $kids, string $font): string
    {
        $cells = [];
        $width = $kids === [] ? 100 : (int) floor((100 - 2 * (count($kids) - 1)) / count($kids));
        foreach ($kids as $k) {
            [$title, $words, $badge] = $this->itemTitleAndWords($k);
            $cells[] = '<td class="pml-email-col pml-email-box" width="'.$width.'%" valign="top" style="background-color:'.$this->style->color('surface').';border-radius:10px;padding:16px;'.$font.';font-size:14px;line-height:1.5;color:'.$this->style->color('text').'">'
                .($badge !== '' ? '<div style="font-size:24px;line-height:1;margin-bottom:8px">'.$badge.'</div>' : '')
                .($title !== '' ? '<b style="display:block;font-size:15px;margin-bottom:4px">'.$title.'</b>' : '')
                .$words.'</td>';
        }

        return '<table role="presentation" class="pml-email-benefits" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 14px"><tr>'
            .implode('<td width="2%"></td>', $cells).'</tr></table>';
    }

    /**
     * A `badges` list (mirror F2e): the reference digest's rows. Each item its `badge` in a small dark pill (a province
     * code, a tag), then its title bold and its words on the same line.
     *
     * @param  list<array<string, mixed>>  $kids
     */
    private function badgesBlock(array $kids, string $font): string
    {
        $rows = '';
        foreach ($kids as $k) {
            [$title, $words, $badge] = $this->itemTitleAndWords($k);
            $rows .= '<tr><td width="52" valign="top" style="padding:0 0 16px">'
                .($badge !== '' ? '<span style="display:inline-block;min-width:34px;text-align:center;background-color:'.$this->style->color('text').';color:'.$this->style->color('card').';border-radius:6px;padding:3px 6px;font-size:11px;font-weight:800;'.$font.'">'.$badge.'</span>' : '')
                .'</td><td valign="top" style="padding:0 0 16px;'.$font.';font-size:15px;line-height:1.55;color:'.$this->style->color('text').'">'
                .($title !== '' ? '<b>'.$title.'</b> ' : '').$words.'</td></tr>';
        }

        return '<table role="presentation" class="pml-email-badges" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 14px">'.$rows.'</table>';
    }

    /**
     * A list item's children split into its inline words and its one nested list (the first `list` among them).
     *
     * @param  list<mixed>  $children
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>|null}
     */
    public static function itemParts(array $children): array
    {
        $inline = [];
        $sub = null;
        foreach ($children as $child) {
            if (! is_array($child)) {
                continue;
            }
            if (($child['primitive'] ?? '') === 'list') {
                $sub ??= $child;
            } else {
                $inline[] = $child;
            }
        }

        return [$inline, $sub];
    }

    private function table(array $rows, string $font): string
    {
        $html = '';
        foreach ($rows as $row) {
            $cells = '';
            foreach ((array) ($row['children'] ?? []) as $cell) {
                $tag = ! empty($cell['props']['header']) ? 'th' : 'td';
                $cells .= '<'.$tag.' style="padding:8px 10px;border-bottom:1px solid '.$this->style->color('border').';'.$font.';font-size:15px;text-align:left;color:'.$this->style->color('text').'">'.$this->blocksOrInline((array) ($cell['children'] ?? [])).'</'.$tag.'>';
            }
            $html .= '<tr>'.$cells.'</tr>';
        }

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;border-collapse:collapse">'.$html.'</table>';
    }

    private function blocksOrInline(array $kids): string
    {
        if (count($kids) === 1 && ($kids[0]['primitive'] ?? '') === 'p') {
            return $this->inlines((array) ($kids[0]['children'] ?? [])); // a cell's one paragraph, without paragraph spacing
        }

        $inline = array_filter($kids, fn ($k) => in_array($k['primitive'] ?? '', ['text', 'strong', 'emphasis', 'link', 'span', 'mark', 'code', 'br', 'small'], true));

        return count($inline) === count($kids) ? $this->inlines($kids) : $this->blocks($kids);
    }

    /** A rich text field's document (paragraphs, headings, lists, code, marked words) as email HTML. */
    private function richText(array $props, string $font): string
    {
        $doc = is_array($props['doc'] ?? null) ? $props['doc'] : (new \Shirahcan\Pml\MarkdownToDoc())->convert((string) ($props['markdown'] ?? ''));

        return (new EmailRichText($this->style, $font))->doc($doc);
    }

    /** Escape words (and attribute values) for HTML. `{{variables}}` survive (braces are not escaped) and are filled later. */
    public static function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

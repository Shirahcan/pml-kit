<?php

namespace Shirahcan\Pml\Channel;

use Shirahcan\Pml\Layout\LayoutChecks;

/**
 * The checks a blog post converted for another channel is held to (growth templates mirror C1, owner 2026-12-12: the
 * LinkedIn, Google Business and Medium pieces come from a blog post converter, not from templates of their own).
 *
 * ONE authority for every product: the reference studio's `insight` (a LinkedIn post), `li_article` (a LinkedIn
 * article) and `gbp` (a Google Business update) check lists, item for item and weight for weight, plus a Medium story
 * (the reference has none; its rules are Medium's own: a title, a subtitle, at most five tags, a canonical link).
 * Each list's weights add to 100, so the score is what was earned; the pass mark is {@see PASS}.
 *
 * Deterministic, no model call. What differs per product is passed in `$context`, never baked in:
 *   - `brand`          the product's name (`Portify`): "Where Portify fits names Portify";
 *   - `domain`         the product's public host (`portify.shirah.co`): "links back", "link goes to";
 *   - `official_hosts` hosts a figure's source must be on (`canada.ca`, `gc.ca`): "has an official source".
 * Unset, the items that need them fail and say so; nothing is assumed.
 *
 * Each item carries `field`: the field it is fixed in, so a panel can take the author there.
 */
final class ChannelChecks
{
    public const PASS = 85;

    public const LINKEDIN_POST = 'linkedin_post';

    public const LINKEDIN_ARTICLE = 'linkedin_article';

    public const GOOGLE_POST = 'google_post';

    public const MEDIUM = 'medium';

    /** The channels, and the fields each piece holds (lists are marked `[]`). */
    public const CHANNELS = [
        self::LINKEDIN_POST => ['headline', 'audience', 'hook', 'pain', 'scenario', 'insights[]', 'portify', 'data_stat', 'data_source', 'question', 'hashtags', 'image_url', 'image_alt'],
        self::LINKEDIN_ARTICLE => ['headline', 'audience', 'hook', 'problem', 'sections[]', 'takeaways[]', 'portify', 'question', 'share', 'hashtags', 'source_url', 'image_url', 'image_alt'],
        self::GOOGLE_POST => ['kind', 'title', 'text', 'start', 'end', 'button', 'link', 'image_url', 'image_alt'],
        self::MEDIUM => ['title', 'subtitle', 'body', 'tags[]', 'canonical_url', 'image_url', 'image_alt'],
    ];

    /** Google Business's button labels. Every one but "Call now" needs a link. */
    public const GOOGLE_BUTTONS = ['Learn more', 'Book', 'Sign up', 'Order online', 'Call now'];

    /**
     * @param  array<string, mixed>  $fields
     * @param  array{brand?: string, domain?: string, official_hosts?: list<string>}  $context
     * @return array{channel: string, score: int, pass: int, verify_open: bool, groups: list<array{name: string, errors: int, items: list<array{label: string, ok: bool, weight: int, field: string}>}>}
     */
    public static function for(string $channel, array $fields, array $context = []): array
    {
        $groups = match ($channel) {
            self::LINKEDIN_POST => self::linkedinPost($fields, $context),
            self::LINKEDIN_ARTICLE => self::linkedinArticle($fields, $context),
            self::GOOGLE_POST => self::googlePost($fields, $context),
            self::MEDIUM => self::medium($fields, $context),
            default => throw new \InvalidArgumentException("Unknown channel \"{$channel}\". One of: ".implode(', ', array_keys(self::CHANNELS)).'.'),
        };

        $score = 0;
        $out = [];
        foreach ($groups as $name => $items) {
            $rows = [];
            foreach ($items as [$label, $weight, $ok, $field]) {
                $score += $ok ? $weight : 0;
                $rows[] = ['label' => $label, 'ok' => (bool) $ok, 'weight' => $weight, 'field' => $field];
            }
            $out[] = ['name' => $name, 'errors' => count(array_filter($rows, fn ($r) => ! $r['ok'])), 'items' => $rows];
        }

        return ['channel' => $channel, 'score' => $score, 'pass' => self::PASS, 'verify_open' => self::verifyOpen($fields), 'groups' => $out];
    }

    /** The reference's `insight` list. */
    private static function linkedinPost(array $f, array $ctx): array
    {
        $hook = mb_strlen(self::s($f, 'hook'));
        $headline = mb_strlen(self::s($f, 'headline'));
        $tags = self::hashtags(self::s($f, 'hashtags'));
        $scenario = self::words(self::s($f, 'scenario'));
        $insights = count(array_filter(self::list($f, 'insights'), fn ($i) => is_array($i) && trim((string) ($i['heading'] ?? '')) !== '' && trim((string) ($i['body'] ?? '')) !== ''));
        $words = self::words(implode("\n\n", [
            self::s($f, 'hook'), self::s($f, 'pain'), self::s($f, 'scenario'),
            ...array_map(fn ($i) => is_array($i) ? (string) ($i['body'] ?? '') : '', self::list($f, 'insights')),
            self::s($f, 'portify'), self::s($f, 'question'),
        ]));

        return [
            'Feed' => [
                ["Hook is 210 characters or fewer ({$hook})", 12, $hook > 0 && $hook <= 210, 'hook'],
                ["Headline 100 characters or fewer ({$headline})", 6, $headline > 0 && $headline <= 100, 'headline'],
                ['Audience chosen', 8, self::s($f, 'audience') !== '', 'audience'],
                ['Cover image attached', 0, self::s($f, 'image_url') !== '', 'image_url'],
                ["3 to 5 hashtags ({$tags})", 6, $tags >= 3 && $tags <= 5, 'hashtags'],
            ],
            'Pain point to solution' => [
                ['Pain point written', 8, self::words(self::s($f, 'pain')) >= 40, 'pain'],
                ["Scenario is 80 to 150 words ({$scenario})", 10, $scenario >= 80 && $scenario <= 150, 'scenario'],
                ["2 to 4 insights ({$insights})", 8, $insights >= 2 && $insights <= 4, 'insights'],
                ['Where '.self::brand($ctx).' fits names '.self::brand($ctx), 6, self::namesBrand(self::s($f, 'portify'), $ctx), 'portify'],
            ],
            'Content' => [
                [sprintf('500 to 1,200 words (%s)', number_format($words)), 15, $words >= 500 && $words <= 1200, 'insights'],
                ['Data point has an official source', 8, self::s($f, 'data_stat') !== '' && self::onHosts(self::s($f, 'data_source'), $ctx['official_hosts'] ?? []), 'data_source'],
                ['Ends with a question', 8, (bool) preg_match('/\?\s*$/', self::s($f, 'question')), 'question'],
                ['No '.LayoutChecks::MARKER.' left', 5, ! self::verifyOpen($f), 'hook'],
            ],
        ];
    }

    /** The reference's `li_article` list. */
    private static function linkedinArticle(array $f, array $ctx): array
    {
        $headline = mb_strlen(self::s($f, 'headline'));
        $hook = mb_strlen(self::s($f, 'hook'));
        $share = self::s($f, 'share');
        $shareLen = mb_strlen($share);
        $tags = self::hashtags(self::s($f, 'hashtags'));
        $sections = array_values(array_filter(self::list($f, 'sections'), fn ($s) => is_array($s) && trim((string) ($s['heading'] ?? '')) !== '' && trim((string) ($s['body'] ?? '')) !== ''));
        $takeaways = count(array_filter(self::list($f, 'takeaways'), fn ($t) => is_string($t) && trim($t) !== ''));
        $prose = implode("\n\n", [self::s($f, 'problem'), ...array_map(fn ($s) => (string) $s['body'], $sections)]);
        $paras = array_values(array_filter(preg_split('/\n\s*\n/', $prose) ?: [], fn ($p) => trim($p) !== ''));
        $long = array_filter($paras, fn ($p) => preg_match_all('/[.!?](\s|$)/', $p) > 3 || self::words($p) > 70);
        $words = self::words(implode("\n\n", [
            self::s($f, 'hook'), $prose, ...array_map(fn ($t) => is_string($t) ? $t : '', self::list($f, 'takeaways')),
            self::s($f, 'portify'), self::s($f, 'question'),
        ]));
        $firstLine = mb_strlen(explode("\n", $share)[0]);

        return [
            'Article structure' => [
                ["Headline 100 characters or fewer ({$headline})", 6, $headline > 0 && $headline <= 100, 'headline'],
                ["Hook is 300 characters or fewer ({$hook})", 8, $hook > 0 && $hook <= 300, 'hook'],
                [sprintf('3 to 5 body sections with subheadings (%d)', count($sections)), 10, count($sections) >= 3 && count($sections) <= 5, 'sections'],
                ['Short paragraphs: none over 3 sentences or 70 words', 8, $paras !== [] && $long === [], 'sections'],
                ["3 to 5 key takeaways ({$takeaways})", 6, $takeaways >= 3 && $takeaways <= 5, 'takeaways'],
                ['Ends with a question', 6, (bool) preg_match('/\?\s*$/', self::s($f, 'question')), 'question'],
            ],
            'Reach' => [
                [sprintf('800 to 1,500 words (%s)', number_format($words)), 14, $words >= 800 && $words <= 1500, 'sections'],
                ["Share post 300 to 900 characters ({$shareLen})", 8, $shareLen >= 300 && $shareLen <= 900, 'share'],
                ['Share post hook in the first 210 characters', 4, $shareLen > 0 && $firstLine <= 210, 'share'],
                ["3 to 5 hashtags ({$tags})", 4, $tags >= 3 && $tags <= 5, 'hashtags'],
                ['Cover image attached', 6, self::s($f, 'image_url') !== '', 'image_url'],
                ['Audience chosen', 4, self::s($f, 'audience') !== '', 'audience'],
            ],
            self::brand($ctx).' rules' => [
                ['Links back to the blog post', 6, self::onHosts(self::s($f, 'source_url'), self::domains($ctx)), 'source_url'],
                ['Where '.self::brand($ctx).' fits names '.self::brand($ctx), 5, self::namesBrand(self::s($f, 'portify'), $ctx), 'portify'],
                ['No '.LayoutChecks::MARKER.' left', 5, ! self::verifyOpen($f), 'sections'],
            ],
        ];
    }

    /** The reference's `gbp` list. */
    private static function googlePost(array $f, array $ctx): array
    {
        $text = self::s($f, 'text');
        $n = mb_strlen($text);
        $update = self::s($f, 'kind') === '' || strtolower(self::s($f, 'kind')) === 'update';
        $title = mb_strlen(self::s($f, 'title'));
        $button = self::s($f, 'button');
        $link = self::s($f, 'link');
        $needsLink = $button !== '' && $button !== 'Call now';
        $lead = mb_substr($text, 0, 80);

        return [
            'Google rules' => [
                ["Text is 1,500 characters or fewer ({$n})", 12, $n > 0 && $n <= 1500, 'text'],
                ['No phone number in the text', 12, ! preg_match('/(\+?1[\s.-]?)?\(?\d{3}\)?[\s.-]\d{3}[\s.-]\d{4}/', $text), 'text'],
                ['No email address in the text', 8, ! preg_match('/\S+@\S+\.\S+/', $text), 'text'],
                ['Button has a link', 10, ! $needsLink || (bool) preg_match('#^https?://#', $link), 'link'],
                ['Offer or event has a title of 58 characters or fewer', 6, $update || ($title > 0 && $title <= 58), 'title'],
                ['Offer or event has start and end dates', 6, $update || (self::s($f, 'start') !== '' && self::s($f, 'end') !== ''), 'start'],
            ],
            'Reach' => [
                ["Text is 300 characters or more, so it reads as a real update ({$n})", 10, $n >= 300, 'text'],
                ['Key point in the first 80 characters', 6, $n > 0 && (bool) preg_match('/\w/u', $lead) && count(preg_split('/\s+/', trim($lead)) ?: []) >= 8, 'text'],
                ['Photo attached', 12, self::s($f, 'image_url') !== '', 'image_url'],
                ['Photo has alt text', 4, self::s($f, 'image_alt') !== '', 'image_alt'],
                ['Link goes to '.(($ctx['domain'] ?? '') !== '' ? $ctx['domain'] : 'your site (no site set)'), 6, self::onHosts($link, self::domains($ctx)), 'link'],
            ],
            'Trust' => [
                ['No '.LayoutChecks::MARKER.' left', 4, ! self::verifyOpen($f), 'text'],
                ['No promise of approval', 4, ! preg_match('/guarantee|100%|approved for sure/i', $text), 'text'],
            ],
        ];
    }

    /**
     * A Medium story. Not in the reference: Medium's own rules (a title, a subtitle that shows under it, at most five
     * tags, and a canonical link so the blog post keeps the search credit), weighted to 100.
     */
    private static function medium(array $f, array $ctx): array
    {
        $title = mb_strlen(self::s($f, 'title'));
        $subtitle = mb_strlen(self::s($f, 'subtitle'));
        $tags = count(array_filter(self::list($f, 'tags'), fn ($t) => is_string($t) && trim($t) !== ''));
        $words = self::words(self::s($f, 'body'));

        return [
            'Story' => [
                ["Title 100 characters or fewer ({$title})", 12, $title > 0 && $title <= 100, 'title'],
                ["Subtitle 140 characters or fewer ({$subtitle})", 10, $subtitle > 0 && $subtitle <= 140, 'subtitle'],
                [sprintf('The story is written (%s words)', number_format($words)), 20, $words >= 300, 'body'],
                ['Cover image attached', 8, self::s($f, 'image_url') !== '', 'image_url'],
                ['Cover image has alt text', 6, self::s($f, 'image_alt') !== '', 'image_alt'],
            ],
            'Reach' => [
                ["3 to 5 tags ({$tags})", 12, $tags >= 3 && $tags <= 5, 'tags'],
                ['Canonical link to the blog post', 22, self::onHosts(self::s($f, 'canonical_url'), self::domains($ctx)), 'canonical_url'],
            ],
            'Trust' => [
                ['No '.LayoutChecks::MARKER.' left', 10, ! self::verifyOpen($f), 'body'],
            ],
        ];
    }

    /** A `[VERIFY` marker anywhere in the piece. */
    public static function verifyOpen(array $fields): bool
    {
        return str_contains((string) json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LayoutChecks::MARKER);
    }

    private static function s(array $f, string $key): string
    {
        return is_scalar($f[$key] ?? null) ? trim((string) $f[$key]) : '';
    }

    /** @return list<mixed> */
    private static function list(array $f, string $key): array
    {
        return is_array($f[$key] ?? null) ? array_values($f[$key]) : [];
    }

    private static function words(string $text): int
    {
        return preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’.,-]*/u', $text);
    }

    private static function hashtags(string $text): int
    {
        return preg_match_all('/#\w+/u', $text);
    }

    /** @return list<string> */
    private static function domains(array $ctx): array
    {
        return ($ctx['domain'] ?? '') !== '' ? [(string) $ctx['domain']] : [];
    }

    /** The product's name for "Where X fits": the context's `brand`, else the reference's "the product". */
    private static function brand(array $ctx): string
    {
        return ($ctx['brand'] ?? '') !== '' ? (string) $ctx['brand'] : 'the product';
    }

    private static function namesBrand(string $text, array $ctx): bool
    {
        $brand = (string) ($ctx['brand'] ?? '');

        return $brand !== '' && $text !== '' && mb_stripos($text, $brand) !== false;
    }

    /** An http(s) address on one of these hosts (or a subdomain of one). None given: false, never assumed. */
    private static function onHosts(string $url, array $hosts): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || ! preg_match('#^https?://#i', $url)) {
            return false;
        }
        foreach ($hosts as $h) {
            $h = strtolower(trim((string) $h));
            if ($h !== '' && ($host === $h || str_ends_with($host, '.'.$h))) {
                return true;
            }
        }

        return false;
    }
}

<?php

namespace Shirahcan\Pml\Layout;

use Shirahcan\Pml\Channel\ChannelChecks;
use Shirahcan\Pml\InvalidPmlException;
use Shirahcan\Pml\PmlParser;
use Shirahcan\Pml\PrimitiveSchema;

/**
 * A layout: the fixed skeleton a blog post or a newsletter follows (post layouts A1b, owner 2026-11-16: "blog posts
 * ... require well-defined templates/layout/starters"). One validated shape, so every product, the designer and the
 * structural check read the same thing.
 *
 * A layout is a list of PARTS in order. Each part is one of:
 * - `bound`: draws the document's own fields (title, byline, cover, related) and is never typed into;
 * - `fill`: words the writer (or Porter) fills;
 * - `repeat`: a part that repeats between `min` and `max` times (question sections, FAQs); `inside` puts it inside
 *   another part (each FAQ inside the FAQ part);
 * - `cta`: a call to action of one `stage` (awareness, consideration, decision), its copy from the CTA library;
 *   `moves_within` names the part it may move inside (the consideration CTA anywhere in the body); since 0.27.1 a
 *   fill or repeat part may move too (a data block between question sections), and `starts_after: N` places it in a
 *   fresh document right after the N-th instance of that part;
 * - `record`: picked from records, never written (a consented client story).
 *
 * The design marks each part on the PML with `part="<key>"` (0.14.0); `skeleton` is the PML a part starts as.
 * ⚠ Rules here are what a layout MAY say; whether a post FOLLOWS its layout is LayoutChecks (A3).
 */
final class LayoutDefinition
{
    /** `page` (0.67.0, growth templates mirror D3a): a landing page, so a waitlist page is a template, not a copy. */
    public const KINDS = ['post', 'email', 'page', ...self::CHANNEL_KINDS];

    /**
     * The channel kinds (0.70.0, growth templates mirror F3, owner 2026-12-13: "The LinkedIn, Google, etc should still be
     * made available as templates"): one per {@see ChannelChecks::CHANNELS} channel, so the names and each channel's
     * fields have ONE authority. A channel template has NO parts: its look is the channel's own frame (a LinkedIn post,
     * a Google update), drawn by the product. What it carries is `library.channel`, the finished piece in that channel's
     * fields, which "Use template" starts a channel piece from.
     */
    public const CHANNEL_KINDS = [ChannelChecks::LINKEDIN_POST, ChannelChecks::LINKEDIN_ARTICLE, ChannelChecks::GOOGLE_POST, ChannelChecks::MEDIUM];

    /** The longest text one channel field may hold (a Medium body is the longest: about 2,000 words). */
    public const CHANNEL_FIELD_MAX = 20000;

    /** The form a `page` layout must hold somewhere, or visitors of a page made from it have no way to answer. */
    public const PAGE_FORM = 'growth_form';

    public const PART_KINDS = ['bound', 'fill', 'repeat', 'cta', 'record'];

    public const STAGES = ['awareness', 'consideration', 'decision'];

    public const VARIANTS = ['inline', 'rail', 'ask', 'banner'];

    private const KEY = '/^[a-z][a-z0-9_-]{0,63}$/';

    /**
     * The counted targets a layout's `score` may set (0.60.0, growth templates mirror A2): a 600-word news post and a
     * 2,000-word guide are scored on their own numbers, not one product-wide setting. Each is {min?, max?}.
     */
    public const SCORE_RANGES = ['body_words', 'title_chars', 'meta_chars', 'url_chars', 'subject_chars', 'preheader_chars'];

    /**
     * Which check list a layout's `score` uses (0.61.0, growth templates mirror B1b): the reference studio judges a guide,
     * a news post and an email each on its own groups. Absent = the kind's usual list (guide for a post, email for an
     * email); the scorer owns what each list holds.
     */
    public const SCORE_SETS = ['guide', 'news', 'email'];

    /**
     * What a finished library template says about itself (0.64.0, growth templates mirror D2): the Templates page's
     * `category` chip, its `audience` and one-line `description`, and `examples_as_of` (Y-m-d), the date its example
     * figures were true, so the page and designer can say "Figures as of 22 Nov 2026: check them". An email template
     * may also carry its finished `subject` and `preheader` (0.65.0), which "Use template" fills in. Each optional.
     */
    public const LIBRARY_FIELDS = ['category' => 60, 'audience' => 80, 'description' => 240, 'subject' => 150, 'preheader' => 150];

    /**
     * A finished POST template's own details (0.66.0), which "Use template" gives the new post so it is ready to publish
     * once its author is named: each a text of at most this many characters. `cover` is {src, alt, caption?} and
     * `facts` lists {text, review_by (Y-m-d), source?}: every changeable figure the post quotes, with when to check it.
     */
    public const LIBRARY_POST_FIELDS = ['title' => 200, 'dek' => 500, 'answer' => 2000, 'meta_title' => 200, 'meta_description' => 200, 'focus_keyword' => 120];

    /**
     * A finished PAGE template's own details (0.67.0): the landing page's headline, intro, the form's question and its
     * button, which "Use template" gives the new page. Each a text of at most this many characters.
     */
    public const LIBRARY_PAGE_FIELDS = ['headline' => 200, 'intro' => 2000, 'question_label' => 200, 'button_label' => 60];

    /**
     * @param  list<array<string, mixed>>  $parts
     * @param  list<string>  $allowedFormats
     * @param  array{name?: string, pass?: int, ranges?: array<string, array<string, int>>}|null  $score  how the
     *         layout's check panel scores a document: its name ("Rank Math", "Email check"), pass mark and targets;
     *         null = the product's own setting applies
     */
    private function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $kind,
        public readonly array $parts,
        public readonly array $allowedFormats,
        public readonly ?array $score = null,
        public readonly ?array $library = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidPmlException naming the part and the reason
     */
    public static function fromArray(array $data, ?PrimitiveSchema $schema = null): self
    {
        $key = self::key($data['key'] ?? null, 'layout.key');
        $name = self::text($data['name'] ?? null, 'layout.name');
        $kind = $data['kind'] ?? null;

        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidPmlException('A layout is for one of: '.implode(', ', self::KINDS).'.', 'layout.kind');
        }

        if (in_array($kind, self::CHANNEL_KINDS, true)) {
            return self::channelTemplate($key, $name, $kind, $data);
        }

        if (! is_array($data['parts'] ?? null) || $data['parts'] === [] || ! array_is_list($data['parts'])) {
            throw new InvalidPmlException('A layout lists its parts in order, at least one.', 'layout.parts');
        }

        $parts = [];

        foreach ($data['parts'] as $i => $part) {
            $parts[] = self::readPart($part, "layout.parts.{$i}", $schema);
        }

        self::crossCheck($parts);

        if ($kind === 'page' && ! self::holdsIn(array_merge(...array_column($parts, 'skeleton')), self::PAGE_FORM)) {
            throw new InvalidPmlException('A page layout holds the sign-up form (growth_form) in one of its parts, or visitors have no way to answer.', 'layout.parts');
        }

        $formats = $data['allowed_formats'] ?? [];

        if (! is_array($formats) || ! array_is_list($formats)) {
            throw new InvalidPmlException('"allowed_formats" lists writing format keys.', 'layout.allowed_formats');
        }

        foreach ($formats as $i => $format) {
            self::key($format, "layout.allowed_formats.{$i}");
        }

        $score = array_key_exists('score', $data) && $data['score'] !== null ? self::score($data['score']) : null;

        $library = array_key_exists('library', $data) && $data['library'] !== null ? self::library($data['library']) : null;

        return new self($key, $name, $kind, $parts, array_values(array_unique($formats)), $score, $library);
    }

    /**
     * A channel template (0.70.0, F3): no parts, no writing formats, no score of its own (a channel piece is held to
     * {@see ChannelChecks}); its `library` must carry `channel`, the finished piece in the kind's own fields.
     *
     * @param  array<string, mixed>  $data
     */
    private static function channelTemplate(string $key, string $name, string $kind, array $data): self
    {
        if (($data['parts'] ?? []) !== []) {
            throw new InvalidPmlException('A channel template has no parts: its look is the channel\'s own frame. Put the piece in library.channel.', 'layout.parts');
        }
        if (($data['allowed_formats'] ?? []) !== [] || ($data['score'] ?? null) !== null) {
            throw new InvalidPmlException('A channel template has no writing formats or score: a channel piece is held to its channel\'s checks.', 'layout.kind');
        }

        if (! is_array($data['library'] ?? null) || ! array_key_exists('channel', $data['library'])) {
            throw new InvalidPmlException('A channel template carries its finished piece in library.channel.', 'layout.library.channel');
        }
        $library = self::library($data['library'], true);
        $library['channel'] = self::libraryChannel($kind, $data['library']['channel']);
        ksort($library);

        return new self($key, $name, $kind, [], [], null, $library);
    }

    /**
     * `library.channel`: the piece in the channel's fields ({@see ChannelChecks::CHANNELS}; a `[]` field is a list).
     * A text field is a string; a list holds strings, or {heading, body} objects (a LinkedIn insight, an article
     * section). Known fields only, so a typo is refused instead of silently never shown.
     *
     * @return array<string, string|list<string|array{heading: string, body: string}>>
     */
    private static function libraryChannel(string $kind, mixed $value): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            throw new InvalidPmlException('library.channel is an object of the channel\'s fields.', 'layout.library.channel');
        }

        $fields = [];
        foreach (ChannelChecks::CHANNELS[$kind] as $field) {
            $fields[rtrim($field, '[]')] = str_ends_with($field, '[]');
        }

        $out = [];
        foreach ($value as $field => $given) {
            $at = "layout.library.channel.{$field}";
            if (! array_key_exists($field, $fields)) {
                throw new InvalidPmlException('A '.$kind.' piece holds: '.implode(', ', array_keys($fields)).'.', $at);
            }
            if (! $fields[$field]) {
                $out[$field] = self::channelText($given, $at);

                continue;
            }
            if (! is_array($given) || ! array_is_list($given)) {
                throw new InvalidPmlException("\"{$field}\" is a list.", $at);
            }
            $out[$field] = array_map(function (mixed $item, int $i) use ($at): string|array {
                if (is_array($item)) {
                    if (array_diff(array_keys($item), ['heading', 'body']) !== []) {
                        throw new InvalidPmlException('A list item is a text, or a heading and a body.', "{$at}.{$i}");
                    }

                    return ['heading' => self::channelText($item['heading'] ?? '', "{$at}.{$i}.heading", true), 'body' => self::channelText($item['body'] ?? null, "{$at}.{$i}.body")];
                }

                return self::channelText($item, "{$at}.{$i}");
            }, $given, array_keys($given));
        }
        ksort($out);

        return $out;
    }

    private static function channelText(mixed $value, string $at, bool $mayBeEmpty = false): string
    {
        if (! is_string($value) || (! $mayBeEmpty && trim($value) === '') || mb_strlen($value) > self::CHANNEL_FIELD_MAX) {
            throw new InvalidPmlException('A channel field is a text of 1 to '.number_format(self::CHANNEL_FIELD_MAX).' characters.', $at);
        }

        // Kept as written: line breaks, arrows and emoji are the piece (a LinkedIn post's shape is its line breaks).
        return $value;
    }

    /**
     * A layout's `library` ({@see LIBRARY_FIELDS} plus `examples_as_of`). Known keys only, so a typo is refused.
     *
     * @return array{category?: string, audience?: string, description?: string, examples_as_of?: string}
     */
    private static function library(mixed $library, bool $channel = false): array
    {
        if (! is_array($library) || array_is_list($library) && $library !== []) {
            throw new InvalidPmlException('"library" is an object: category, audience, description, subject, preheader, examples_as_of, post and page.', 'layout.library');
        }

        $out = [];

        foreach ($library as $name => $value) {
            if (isset(self::LIBRARY_FIELDS[$name])) {
                $max = self::LIBRARY_FIELDS[$name];
                if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $max) {
                    throw new InvalidPmlException("A library {$name} is 1 to {$max} characters.", "layout.library.{$name}");
                }
                $out[$name] = trim($value);
            } elseif ($name === 'examples_as_of') {
                $out['examples_as_of'] = self::date($value, 'layout.library.examples_as_of');
            } elseif ($name === 'channel' && $channel) {
                // Read by channelTemplate(), which knows the kind's fields.
                continue;
            } elseif ($name === 'post') {
                $out['post'] = self::libraryPost($value);
            } elseif ($name === 'page') {
                if (! is_array($value) || array_is_list($value) && $value !== []) {
                    throw new InvalidPmlException('"page" is an object: headline, intro, question_label and button_label.', 'layout.library.page');
                }
                $page = [];
                foreach ($value as $field => $words) {
                    if (! isset(self::LIBRARY_PAGE_FIELDS[$field])) {
                        throw new InvalidPmlException('"page" holds headline, intro, question_label and button_label only.', "layout.library.page.{$field}");
                    }
                    $page[$field] = self::words($words, self::LIBRARY_PAGE_FIELDS[$field], "layout.library.page.{$field}");
                }
                ksort($page);
                $out['page'] = $page;
            } else {
                throw new InvalidPmlException('"library" holds category, audience, description, subject, preheader, examples_as_of, post and page only.', "layout.library.{$name}");
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * A layout's `score`: `name` (the check's name), `pass` (0 to 100) and `ranges` ({@see SCORE_RANGES}, each a
     * {min?, max?} of whole numbers). Known keys only, so a typo is refused instead of silently scoring nothing.
     *
     * @return array{name?: string, pass?: int, ranges?: array<string, array<string, int>>}
     */
    private static function score(mixed $score): array
    {
        if (! is_array($score) || array_is_list($score) && $score !== []) {
            throw new InvalidPmlException('"score" is an object: name, pass and ranges.', 'layout.score');
        }

        $out = [];

        foreach ($score as $name => $value) {
            if ($name === 'name') {
                $out['name'] = self::text($value, 'layout.score.name');
            } elseif ($name === 'set') {
                if (! is_string($value) || ! in_array($value, self::SCORE_SETS, true)) {
                    throw new InvalidPmlException('A score "set" is one of: '.implode(', ', self::SCORE_SETS).'.', 'layout.score.set');
                }
                $out['set'] = $value;
            } elseif ($name === 'pass') {
                if (! is_int($value) || $value < 0 || $value > 100) {
                    throw new InvalidPmlException('"pass" is a whole number from 0 to 100.', 'layout.score.pass');
                }
                $out['pass'] = $value;
            } elseif ($name === 'ranges') {
                if (! is_array($value) || array_is_list($value) && $value !== []) {
                    throw new InvalidPmlException('"ranges" maps a target to its min and/or max.', 'layout.score.ranges');
                }
                $ranges = [];
                foreach ($value as $target => $range) {
                    if (! in_array($target, self::SCORE_RANGES, true)) {
                        throw new InvalidPmlException('A score range is one of: '.implode(', ', self::SCORE_RANGES).'.', "layout.score.ranges.{$target}");
                    }
                    if (! is_array($range) || $range === []) {
                        throw new InvalidPmlException('A score range has a min and/or a max.', "layout.score.ranges.{$target}");
                    }
                    foreach ($range as $bound => $n) {
                        if (! in_array($bound, ['min', 'max'], true) || ! is_int($n) || $n < 0) {
                            throw new InvalidPmlException('A score range\'s "min" and "max" are whole numbers.', "layout.score.ranges.{$target}.{$bound}");
                        }
                    }
                    if (isset($range['min'], $range['max']) && $range['min'] > $range['max']) {
                        throw new InvalidPmlException('A score range\'s "min" cannot be above its "max".', "layout.score.ranges.{$target}");
                    }
                    ksort($range);
                    $ranges[$target] = $range;
                }
                ksort($ranges);
                $out['ranges'] = $ranges;
            } else {
                throw new InvalidPmlException('"score" holds name, set, pass and ranges only.', "layout.score.{$name}");
            }
        }

        ksort($out);

        return $out;
    }

    private static function date(mixed $value, string $path): string
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidPmlException('A date is written YYYY-MM-DD.', $path);
        }

        return $value;
    }

    private static function words(mixed $value, int $max, string $path): string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $max) {
            throw new InvalidPmlException("This is 1 to {$max} characters.", $path);
        }

        return trim($value);
    }

    /**
     * A finished post template's details ({@see LIBRARY_POST_FIELDS}, `cover`, `facts`). Known keys only.
     *
     * @return array<string, mixed>
     */
    private static function libraryPost(mixed $post): array
    {
        $path = 'layout.library.post';
        if (! is_array($post) || array_is_list($post) && $post !== []) {
            throw new InvalidPmlException('"post" is an object: title, dek, answer, meta_title, meta_description, focus_keyword, cover and facts.', $path);
        }

        $out = [];
        foreach ($post as $name => $value) {
            if (isset(self::LIBRARY_POST_FIELDS[$name])) {
                $out[$name] = self::words($value, self::LIBRARY_POST_FIELDS[$name], "{$path}.{$name}");
            } elseif ($name === 'cover') {
                if (! is_array($value) || ! isset($value['src'], $value['alt']) || array_diff(array_keys($value), ['src', 'alt', 'caption']) !== []) {
                    throw new InvalidPmlException('A cover is {src, alt, caption?}.', "{$path}.cover");
                }
                $cover = ['src' => self::words($value['src'], 255, "{$path}.cover.src"), 'alt' => self::words($value['alt'], 200, "{$path}.cover.alt")];
                if (isset($value['caption'])) {
                    $cover['caption'] = self::words($value['caption'], 300, "{$path}.cover.caption");
                }
                ksort($cover);
                $out['cover'] = $cover;
            } elseif ($name === 'facts') {
                if (! is_array($value) || ! array_is_list($value) || count($value) > 30) {
                    throw new InvalidPmlException('"facts" lists at most 30 facts.', "{$path}.facts");
                }
                $out['facts'] = array_map(function ($fact, int $i) use ($path) {
                    $at = "{$path}.facts.{$i}";
                    if (! is_array($fact) || array_diff(array_keys($fact), ['text', 'review_by', 'source']) !== []) {
                        throw new InvalidPmlException('A fact is {text, review_by, source?}.', $at);
                    }
                    $f = ['text' => self::words($fact['text'] ?? null, 300, "{$at}.text"), 'review_by' => self::date($fact['review_by'] ?? null, "{$at}.review_by")];
                    if (isset($fact['source'])) {
                        $f['source'] = self::words($fact['source'], 300, "{$at}.source");
                    }
                    ksort($f);

                    return $f;
                }, $value, array_keys($value));
            } else {
                throw new InvalidPmlException('"post" holds title, dek, answer, meta_title, meta_description, focus_keyword, cover and facts only.', "{$path}.{$name}");
            }
        }

        ksort($out);

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function part(string $key): ?array
    {
        foreach ($this->parts as $part) {
            if ($part['key'] === $key) {
                return $part;
            }
        }

        return null;
    }

    /**
     * A fresh document for this layout: each part's skeleton in order, a repeating part as many times as its minimum
     * (at least once). A part that sits inside another is already in that part's skeleton, so it is skipped here.
     * What "New post" starts from, so a new post follows its layout before anyone types a word.
     *
     * @return list<array<string, mixed>>
     */
    public function starter(): array
    {
        // Segments in definition order: [part key, its nodes]. A part that moves within another and says where it
        // starts (`starts_after`) is moved after that instance once every part is laid out, so a fresh document
        // already sits inside its range (0.27.1: the Classic starter warned "consideration sits outside Question section").
        $segments = [];
        $movers = [];

        foreach ($this->parts as $part) {
            if (isset($part['inside']) || $part['skeleton'] === []) {
                continue;
            }

            $times = $part['kind'] === 'repeat' ? max(1, $part['min']) : 1;

            if (isset($part['moves_within'], $part['starts_after'])) {
                $nodes = [];
                for ($i = 0; $i < $times; $i++) {
                    array_push($nodes, ...$part['skeleton']);
                }
                $movers[] = ['part' => $part, 'nodes' => $nodes];
                // Holds its definition place, used only when the part it moves within is absent.
                $segments[] = ['key' => '@slot:'.$part['key'], 'nodes' => []];
            } else {
                // One segment per instance, so "after the N-th" can be found.
                for ($i = 0; $i < $times; $i++) {
                    $segments[] = ['key' => $part['key'], 'nodes' => $part['skeleton']];
                }
            }
        }

        foreach ($movers as $mover) {
            $instances = array_keys(array_filter($segments, static fn (array $s) => $s['key'] === $mover['part']['moves_within']));

            if ($instances === []) {
                $slot = array_key_first(array_filter($segments, static fn (array $s) => $s['key'] === '@slot:'.$mover['part']['key']));
                $segments[$slot]['nodes'] = $mover['nodes'];

                continue;
            }

            $target = $instances[min($mover['part']['starts_after'], count($instances)) - 1];
            // After that instance and any mover already placed right behind it, so movers keep their definition order.
            $insertAt = $target + 1;
            while (isset($segments[$insertAt]) && $segments[$insertAt]['key'] === '@moved') {
                $insertAt++;
            }
            array_splice($segments, $insertAt, 0, [['key' => '@moved', 'nodes' => $mover['nodes']]]);
        }

        $nodes = [];
        foreach ($segments as $segment) {
            array_push($nodes, ...$segment['nodes']);
        }

        return $nodes;
    }

    /**
     * A layout read back from a design whose parts are marked (growth templates A1): see {@see LayoutFromDesign}.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  string  $words  `keep` the design's words as example text, or turn them into `guidance`
     */
    public static function fromDesign(array $nodes, string $key, string $name, string $kind, string $words, ?self $from = null): self
    {
        return LayoutFromDesign::build($nodes, $key, $name, $kind, $words, $from);
    }

    /** The definition in one canonical form: the same layout always writes the same array. */
    public function toArray(): array
    {
        $out = ['key' => $this->key, 'name' => $this->name, 'kind' => $this->kind, 'allowed_formats' => $this->allowedFormats, 'parts' => $this->parts];

        // Written only when set, so every layout without a score keeps its exact canonical form (and fingerprint).
        if ($this->score !== null) {
            $out['score'] = $this->score;
        }

        if ($this->library !== null && $this->library !== []) {
            $out['library'] = $this->library;
        }

        return $out;
    }

    /**
     * @param  mixed  $part
     * @return array<string, mixed>
     */
    private static function readPart($part, string $path, ?PrimitiveSchema $schema): array
    {
        if (! is_array($part)) {
            throw new InvalidPmlException('Each part is an object.', $path);
        }

        $kind = $part['kind'] ?? null;

        if (! in_array($kind, self::PART_KINDS, true)) {
            throw new InvalidPmlException('A part is bound, fill, repeat, cta or record.', "{$path}.kind");
        }

        $out = [
            'key' => self::key($part['key'] ?? null, "{$path}.key"),
            'label' => self::text($part['label'] ?? null, "{$path}.label"),
            'kind' => $kind,
            'required' => self::flag($part['required'] ?? true, "{$path}.required"),
            'locked' => self::flag($part['locked'] ?? false, "{$path}.locked"),
        ];

        if ($kind === 'repeat') {
            $min = $part['min'] ?? 1;
            $max = $part['max'] ?? null;

            if (! is_int($min) || $min < 0 || ($max !== null && (! is_int($max) || $max < 1 || $max < $min))) {
                throw new InvalidPmlException('A repeating part says how many: "min" (0 or more) up to "max" (at least min).', $path);
            }

            $out['min'] = $min;
            $out['max'] = $max;

            if (isset($part['inside'])) {
                $out['inside'] = self::key($part['inside'], "{$path}.inside");
            }
        } elseif (isset($part['min']) || isset($part['max']) || isset($part['inside'])) {
            throw new InvalidPmlException('Only a repeating part has "min", "max" or "inside".', $path);
        }

        if ($kind === 'cta') {
            if (! in_array($part['stage'] ?? null, self::STAGES, true)) {
                throw new InvalidPmlException('A call to action is for one stage: awareness, consideration or decision.', "{$path}.stage");
            }

            $out['stage'] = $part['stage'];
            $out['variant'] = $part['variant'] ?? 'inline';

            if (! in_array($out['variant'], self::VARIANTS, true)) {
                throw new InvalidPmlException('A call to action is inline, rail, ask or banner.', "{$path}.variant");
            }

        } elseif (isset($part['stage']) || isset($part['variant'])) {
            throw new InvalidPmlException('Only a call to action has "stage" or "variant".', $path);
        }

        // Moving within another part (0.27.1): a call to action, or a fill / repeat part (the reference's data block
        // between question sections). `starts_after: N` is where a fresh document places it: right after the N-th
        // instance of that part (after the last when there are fewer).
        if (isset($part['moves_within'])) {
            if (! in_array($kind, ['cta', 'fill', 'repeat'], true)) {
                throw new InvalidPmlException('Only a call to action, a fill part or a repeating part can move within another part.', "{$path}.moves_within");
            }
            if (isset($part['inside'])) {
                throw new InvalidPmlException('A part either sits inside another part or moves within one, not both.', "{$path}.moves_within");
            }
            $out['moves_within'] = self::key($part['moves_within'], "{$path}.moves_within");

            if (isset($part['starts_after'])) {
                if (! is_int($part['starts_after']) || $part['starts_after'] < 1) {
                    throw new InvalidPmlException('"starts_after" is a whole number from 1: which instance it starts after.', "{$path}.starts_after");
                }
                $out['starts_after'] = $part['starts_after'];
            }
        } elseif (isset($part['starts_after'])) {
            throw new InvalidPmlException('"starts_after" goes with "moves_within": it says where a moving part starts.', "{$path}.starts_after");
        }

        $out['rules'] = self::rules($part['rules'] ?? [], "{$path}.rules");
        $out['skeleton'] = self::skeleton($part['skeleton'] ?? [], "{$path}.skeleton", $schema, $out['key']);

        return $out;
    }

    /**
     * Rules a part's words follow: `words` {min, max} and `chars` {max}. Counters, never prose.
     *
     * @return array<string, array<string, int>>
     */
    private static function rules(mixed $rules, string $path): array
    {
        if (! is_array($rules)) {
            throw new InvalidPmlException('"rules" is an object.', $path);
        }

        $out = [];

        foreach ($rules as $name => $range) {
            if (! in_array($name, ['words', 'chars'], true) || ! is_array($range) || $range === []) {
                throw new InvalidPmlException('A rule counts "words" or "chars" with a min and/or a max.', "{$path}.{$name}");
            }

            foreach ($range as $bound => $value) {
                if (! in_array($bound, ['min', 'max'], true) || ! is_int($value) || $value < 0) {
                    throw new InvalidPmlException('A rule\'s "min" and "max" are whole numbers.', "{$path}.{$name}.{$bound}");
                }
            }

            if (isset($range['min'], $range['max']) && $range['min'] > $range['max']) {
                throw new InvalidPmlException('A rule\'s "min" cannot be above its "max".', "{$path}.{$name}");
            }

            ksort($range);
            $out[$name] = $range;
        }

        ksort($out);

        return $out;
    }

    /** @return list<array<string, mixed>> */
    /**
     * A part's skeleton belongs to that part, so each top-level element carries `part="<key>"` (0.23.2). Validation
     * stamps it when the author left it out and refuses an element that names ANOTHER part: without the mark, a
     * fresh document from {@see starter()} would fail its own checks (`part_missing`), and every new post or issue
     * started on an edited layout would be refused at publish for a reason its author never caused.
     */
    private static function skeleton(mixed $nodes, string $path, ?PrimitiveSchema $schema, string $partKey): array
    {
        if (! is_array($nodes) || ! array_is_list($nodes)) {
            throw new InvalidPmlException('A part\'s "skeleton" is a list of PML elements.', $path);
        }

        foreach ($nodes as $i => $node) {
            if (! is_array($node)) {
                throw new InvalidPmlException('Each skeleton element is a PML element.', "{$path}.{$i}");
            }

            // A purpose note for Porter and the designer (`<!-- ... -->`, 0.26.0): kept exactly as written, never
            // stamped with a part or validated as an element. The snapshot drops it, so no reader ever sees it.
            if (PmlParser::isCommentNode($node)) {
                if (! is_string($node['comment']) || trim($node['comment']) === '') {
                    throw new InvalidPmlException('A skeleton note needs its words.', "{$path}.{$i}.comment");
                }

                continue;
            }

            $named = $node['part'] ?? null;

            if ($named !== null && $named !== $partKey) {
                throw new InvalidPmlException("This skeleton element is marked part=\"{$named}\", but it belongs to the \"{$partKey}\" part.", "{$path}.{$i}.part");
            }

            $nodes[$i]['part'] = $partKey;
            $schema?->validateNode($nodes[$i], "{$path}.{$i}");
        }

        return PrimitiveSchema::canonical($nodes);
    }

    /** @param  array<int, mixed>  $nodes */
    private static function holdsIn(array $nodes, string $primitive): bool
    {
        foreach ($nodes as $node) {
            if (is_array($node) && (($node['primitive'] ?? null) === $primitive || (is_array($node['children'] ?? null) && self::holdsIn($node['children'], $primitive)))) {
                return true;
            }
        }

        return false;
    }

    /** References between parts point at real parts, in a shape the designer can honour. */
    private static function crossCheck(array $parts): void
    {
        $byKey = [];

        foreach ($parts as $i => $part) {
            if (isset($byKey[$part['key']])) {
                throw new InvalidPmlException("Two parts are both called \"{$part['key']}\".", "layout.parts.{$i}.key");
            }

            $byKey[$part['key']] = $part;
        }

        foreach ($parts as $i => $part) {
            foreach (['inside', 'moves_within'] as $field) {
                $target = $part[$field] ?? null;

                if ($target === null) {
                    continue;
                }

                if ($target === $part['key'] || ! isset($byKey[$target])) {
                    throw new InvalidPmlException("\"{$field}\" must name another part of this layout.", "layout.parts.{$i}.{$field}");
                }

                if ($field === 'inside' && isset($byKey[$target]['inside'])) {
                    throw new InvalidPmlException('A part can sit inside another part, but only one level deep.', "layout.parts.{$i}.inside");
                }
            }
        }
    }

    private static function key(mixed $value, string $path): string
    {
        if (! is_string($value) || preg_match(self::KEY, $value) !== 1) {
            throw new InvalidPmlException('A key is a short id: a lowercase letter, then lowercase letters, digits, "_" or "-".', $path);
        }

        return $value;
    }

    private static function text(mixed $value, string $path): string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 120) {
            throw new InvalidPmlException('A name is a few words (1 to 120 characters).', $path);
        }

        return trim($value);
    }

    private static function flag(mixed $value, string $path): bool
    {
        if (! is_bool($value)) {
            throw new InvalidPmlException('This is true or false.', $path);
        }

        return $value;
    }
}

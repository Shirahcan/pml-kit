<?php

namespace Shirahcan\Pml\Email;

/**
 * The standard parts an email design holds in place (pml-email parts, owner 2026-12-06: "predefined components -
 * header and footer - that all templates include by default but can be customised, including removal, reorder").
 *
 * A part is a top-level `part` node in the design:
 *   - LINKED  `{primitive: part, props: {ref: 'email_header', linked: true}}` draws the product's current standard
 *     part, so a change to the standard part reaches every email still linked to it;
 *   - DETACHED `{primitive: part, props: {ref: 'email_header', linked: false}, children: [...]}` draws its own copy
 *     (the email customised it).
 *
 * The product passes its parts as `ref => ['role' => header|footer|inline, 'nodes' => [...]]`. The role decides
 * where the part draws in the card: a header or footer part is a row of its own (the header and footer rows the
 * renderer has always drawn), an inline part sits in the body row with the blocks around it. So a design in the
 * standard order (header, body, sign-off, footer) renders exactly as the same design with chrome passed separately.
 */
final class EmailParts
{
    public const ELEMENT = 'part';

    public const ROLE_HEADER = 'header';

    public const ROLE_FOOTER = 'footer';

    public const ROLE_INLINE = 'inline';

    /** @param  list<array<string, mixed>>  $nodes */
    public static function has(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (is_array($node) && ($node['primitive'] ?? null) === self::ELEMENT) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $node */
    public static function isLinked(array $node): bool
    {
        return ($node['props']['linked'] ?? true) !== false;
    }

    /**
     * The design in order, each part replaced by what it draws. A linked part whose standard part the product did not
     * pass draws nothing (see {@see missing()}).
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, array{role?: string, nodes?: list<array<string, mixed>>}>  $parts
     * @return list<array<string, mixed>>
     */
    public static function expand(array $nodes, array $parts): array
    {
        $out = [];

        foreach (self::rows($nodes, $parts) as $row) {
            array_push($out, ...$row['nodes']);
        }

        return $out;
    }

    /**
     * The design as the card's rows, in order: header and footer parts each a row of their own, everything else
     * gathered into body rows between them.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, array{role?: string, nodes?: list<array<string, mixed>>}>  $parts
     * @return list<array{role: string, nodes: list<array<string, mixed>>, band?: ?string}>
     */
    public static function rows(array $nodes, array $parts): array
    {
        $rows = [];
        $body = [];

        foreach ($nodes as $node) {
            if (! is_array($node) || ($node['primitive'] ?? null) !== self::ELEMENT) {
                $body[] = $node;

                continue;
            }

            $ref = (string) ($node['props']['ref'] ?? '');
            $role = self::role($node, $parts);
            $drawn = self::isLinked($node)
                ? array_values((array) ($parts[$ref]['nodes'] ?? []))
                : array_values((array) ($node['children'] ?? []));

            if ($role === self::ROLE_HEADER || $role === self::ROLE_FOOTER) {
                if ($body !== []) {
                    $rows[] = ['role' => 'body', 'nodes' => $body];
                    $body = [];
                }
                if ($drawn !== []) {
                    $rows[] = ['role' => $role, 'nodes' => $drawn, 'band' => self::band($node)];
                }

                continue;
            }

            array_push($body, ...$drawn);
        }

        if ($body !== []) {
            $rows[] = ['role' => 'body', 'nodes' => $body];
        }

        return $rows;
    }

    /**
     * Where a part draws. The product's standard part says it; a DETACHED part a template carries as its own (growth
     * templates F9b: a newsletter's navy masthead, its social footer) may say it itself with `role`, since no standard
     * part stands behind it.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $parts
     */
    public static function role(array $node, array $parts): string
    {
        $ref = (string) ($node['props']['ref'] ?? '');
        if (isset($parts[$ref]['role'])) {
            return (string) $parts[$ref]['role'];
        }
        $own = (string) ($node['props']['role'] ?? '');

        return ! self::isLinked($node) && in_array($own, self::BAND_ROLES, true) ? $own : self::ROLE_INLINE;
    }

    /** The roles a detached part may name for itself. */
    public const BAND_ROLES = [self::ROLE_HEADER, self::ROLE_FOOTER];

    /** The fills a header or footer row may take: `strong`, the brand kit's strong colour, edge to edge. */
    public const BANDS = ['strong'];

    /** @param  array<string, mixed>  $node */
    public static function band(array $node): ?string
    {
        $band = (string) ($node['props']['band'] ?? '');

        return in_array($band, self::BANDS, true) ? $band : null;
    }

    /**
     * The refs of linked parts the product did not pass: drawn as nothing, so the product can report them.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, mixed>  $parts
     * @return list<string>
     */
    public static function missing(array $nodes, array $parts): array
    {
        $missing = [];

        foreach ($nodes as $node) {
            if (is_array($node) && ($node['primitive'] ?? null) === self::ELEMENT && self::isLinked($node)) {
                $ref = (string) ($node['props']['ref'] ?? '');
                if ($ref !== '' && empty($parts[$ref]['nodes'])) {
                    $missing[] = $ref;
                }
            }
        }

        return array_values(array_unique($missing));
    }
}

<?php

namespace Shirahcan\Pml\Psl;

/**
 * Template literals for the {@see Lexer} (helpers plan 01a): `Hello ${name}, you owe ${total - paid}`.
 *
 * A template is ONE token. Its value holds the literal text runs (`quasis`, always one more than the expressions) and
 * each `${...}` part's SOURCE with the line and column it starts at; the parser parses each part as an expression from
 * that position, so an error inside `${}` points at the author's real spot. A template may span lines (JS does).
 */
trait ScansTemplates
{
    private function scanTemplate(int $line, int $col): Token
    {
        $start = $this->i;
        $this->advance(); // opening backtick
        $quasis = [];
        $expressions = [];
        $buf = '';

        while (true) {
            if ($this->i >= $this->len) {
                throw new PslException('Unterminated template literal (a "`" is missing).', $line, $col, 'lex');
            }
            $c = $this->src[$this->i];

            if ($c === '`') {
                $this->advance();
                break;
            }

            if ($c === '\\') {
                $this->advance();
                if ($this->i >= $this->len) {
                    throw new PslException('Unterminated escape in a template literal.', $this->line, $this->col, 'lex');
                }
                $e = $this->src[$this->i];
                $this->advance();
                $buf .= match ($e) {
                    '`' => '`',
                    '\\' => '\\',
                    '$' => '$',
                    'n' => "\n",
                    't' => "\t",
                    default => throw new PslException("Unknown escape \"\\{$e}\" in a template literal.", $this->line, $this->col, 'lex'),
                };

                continue;
            }

            if ($c === '$' && $this->peek(1) === '{') {
                $quasis[] = $buf;
                $buf = '';
                $expressions[] = $this->scanTemplatePart();

                continue;
            }

            $buf .= $c;
            $this->advance();
        }

        $quasis[] = $buf;

        return new Token(TokenType::Template, substr($this->src, $start, $this->i - $start),
            ['quasis' => $quasis, 'expressions' => $expressions], $line, $col);
    }

    /**
     * One `${...}` part: its source up to the matching `}` (braces, strings and nested templates inside are skipped
     * over whole, so `${ {a: 1}.a }` and `${ "}" }` end in the right place).
     *
     * @return array{source: string, line: int, col: int}
     */
    private function scanTemplatePart(): array
    {
        $openLine = $this->line;
        $openCol = $this->col;
        $this->advance(); // $
        $this->advance(); // {
        $line = $this->line;
        $col = $this->col;
        $from = $this->i;
        $depth = 1;

        while (true) {
            if ($this->i >= $this->len) {
                throw new PslException('A "${" in a template literal is never closed with "}".', $openLine, $openCol, 'lex');
            }
            $ch = $this->src[$this->i];
            if ($ch === '"') {
                $this->scanString($this->line, $this->col);

                continue;
            }
            if ($ch === '`') {
                $this->scanTemplate($this->line, $this->col);

                continue;
            }
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}' && --$depth === 0) {
                break;
            }
            $this->advance();
        }

        $source = substr($this->src, $from, $this->i - $from);
        $this->advance(); // closing }
        if (trim($source) === '') {
            throw new PslException('A "${}" in a template literal needs an expression inside it.', $openLine, $openCol, 'lex');
        }

        return ['source' => $source, 'line' => $line, 'col' => $col];
    }
}

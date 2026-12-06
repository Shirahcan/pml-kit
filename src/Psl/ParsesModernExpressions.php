<?php

namespace Shirahcan\Pml\Psl;

/**
 * The JS-like half of the expression parser (disposable helpers plan 01a): arrow functions, template literals, spread
 * in lists / maps / calls, and destructuring patterns. (No `{name}` map shorthand: see mapEntry.) A trait on {@see Parser} for the same reason as
 * {@see ParsesStatements}: it shares the token cursor and keeps each file under the size limit.
 *
 * A parameter is `{name, paramType}` as before; this adds `default` (`a = 1`), `rest: true` (`...args`) and, for a
 * destructured parameter, `{name: null, paramType: null, pattern}`. A plain parameter's shape is unchanged.
 */
trait ParsesModernExpressions
{
    /** At an arrow function: `x =>` or `( ... ) =>` (the parentheses are matched, then `=>` must follow). */
    private function isArrowAhead(): bool
    {
        $t = $this->peek();
        if ($t->type === TokenType::Ident) {
            return ($this->tokens[$this->pos + 1]->type ?? null) === TokenType::Arrow;
        }
        if ($t->type !== TokenType::LParen) {
            return false;
        }
        $depth = 0;
        for ($k = $this->pos; isset($this->tokens[$k]); $k++) {
            $type = $this->tokens[$k]->type;
            if (in_array($type, [TokenType::LParen, TokenType::LBracket, TokenType::LBrace], true)) {
                $depth++;
            } elseif (in_array($type, [TokenType::RParen, TokenType::RBracket, TokenType::RBrace], true)) {
                if (--$depth === 0) {
                    return ($this->tokens[$k + 1]->type ?? null) === TokenType::Arrow;
                }
            } elseif ($type === TokenType::Eof) {
                return false;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function arrowFunction(): array
    {
        $start = $this->peek();
        if ($start->type === TokenType::Ident) {
            $this->advance();
            $params = [Ast::param($start->lexeme, null)];
        } else {
            $params = $this->parameterList();
        }
        $this->expect(TokenType::Arrow, 'Expected "=>" after the parameters.');

        if ($this->peek()->type === TokenType::LBrace) {
            return Ast::arrowFunc($params, $this->block(), false, $start->line, $start->col);
        }

        return Ast::arrowFunc($params, $this->assignment(), true, $start->line, $start->col);
    }

    /** @return array<string, mixed> */
    private function templateLiteral(): array
    {
        $t = $this->advance();
        $expressions = array_map(
            fn (array $part): array => (new Parser)->parseExpression($part['source'], $part['line'], $part['col']),
            $t->value['expressions'],
        );

        return Ast::template($t->value['quasis'], $expressions, $t->line, $t->col);
    }

    /** An element of a list literal or an argument of a call: an expression, or `...expression`. */
    private function elementOrSpread(): array
    {
        $t = $this->peek();
        if ($t->type !== TokenType::Ellipsis) {
            return $this->expression();
        }
        $this->advance();

        return Ast::spread($this->expression(), $t->line, $t->col);
    }

    /** @return array<int, array<string, mixed>> */
    private function argumentList(): array
    {
        $args = [];
        if ($this->peek()->type === TokenType::RParen) {
            return $args;
        }
        $args[] = $this->elementOrSpread();
        while ($this->peek()->type === TokenType::Comma) {
            $this->advance();
            if ($this->peek()->type === TokenType::RParen) {
                break; // tolerate a trailing comma, as JS does
            }
            $args[] = $this->elementOrSpread();
        }

        return $args;
    }

    /** @return array<string, mixed> */
    private function listLiteral(): array
    {
        $open = $this->advance(); // [
        $elements = [];
        if ($this->peek()->type !== TokenType::RBracket) {
            $elements[] = $this->elementOrSpread();
            while ($this->peek()->type === TokenType::Comma) {
                $this->advance();
                if ($this->peek()->type === TokenType::RBracket) {
                    break; // tolerate a trailing comma
                }
                $elements[] = $this->elementOrSpread();
            }
        }
        $this->expect(TokenType::RBracket, 'Expected "]" to close the list.');

        return Ast::listLit($elements, $open->line, $open->col);
    }

    /** @return array<string, mixed> */
    private function mapLiteral(): array
    {
        $open = $this->advance(); // {
        $entries = [];
        if ($this->peek()->type !== TokenType::RBrace) {
            $entries[] = $this->mapEntry();
            while ($this->peek()->type === TokenType::Comma) {
                $this->advance();
                if ($this->peek()->type === TokenType::RBrace) {
                    break; // tolerate a trailing comma
                }
                $entries[] = $this->mapEntry();
            }
        }
        $this->expect(TokenType::RBrace, 'Expected "}" to close the map.');

        return Ast::mapLit($entries, $open->line, $open->col);
    }

    /**
     * `key: value`, `"key": value`, or `...other` (its entries copied in).
     *
     * @return array<string, mixed>
     */
    private function mapEntry(): array
    {
        $keyToken = $this->peek();
        if ($keyToken->type === TokenType::Ellipsis) {
            $this->advance();

            return ['spread' => $this->expression()];
        }
        // No `{name}` shorthand: in PML words `{{ name }}` is a mistyped template variable that must be REFUSED, and
        // shorthand would make it a valid map (pml TemplateVariableTest). `{name: name}` says the same thing.
        if ($keyToken->type === TokenType::Ident) {
            $this->advance();
            $key = $keyToken->lexeme;
        } elseif ($keyToken->type === TokenType::Str) {
            $this->advance();
            $key = $keyToken->value;
        } else {
            throw new PslException('A map key must be a name or a string.', $keyToken->line, $keyToken->col);
        }
        $this->expect(TokenType::Colon, 'Expected ":" after the map key.');

        return ['key' => $key, 'value' => $this->expression()];
    }

    /** What a destructuring puts a value into: a name, or a nested `{...}` / `[...]` pattern. */
    private function bindingTarget(): array
    {
        $t = $this->peek();

        return match ($t->type) {
            TokenType::LBrace => $this->objectPattern(),
            TokenType::LBracket => $this->arrayPattern(),
            TokenType::Ident => Ast::identifier($this->advance()->lexeme, $t->line, $t->col),
            default => throw new PslException('Expected a name, "{" or "[" to destructure into.', $t->line, $t->col),
        };
    }

    /** `= default` after a binding, or null. */
    private function optionalDefault(): ?array
    {
        if ($this->peek()->type !== TokenType::Assign) {
            return null;
        }
        $this->advance();

        return $this->assignment();
    }

    /** `...name` as the last part of a pattern; it must be followed by the closing bracket. */
    private function patternRest(TokenType $close): string
    {
        $this->advance(); // ...
        $name = $this->expect(TokenType::Ident, 'Expected a name after "...".')->lexeme;
        if ($this->peek()->type !== $close) {
            $t = $this->peek();
            throw new PslException('"...'.$name.'" must be the last part of the pattern.', $t->line, $t->col);
        }

        return $name;
    }

    /** @return array<string, mixed> */
    private function objectPattern(): array
    {
        $open = $this->advance(); // {
        $properties = [];
        $rest = null;
        while ($this->peek()->type !== TokenType::RBrace) {
            if ($this->peek()->type === TokenType::Ellipsis) {
                $rest = $this->patternRest(TokenType::RBrace);
                break;
            }
            $keyToken = $this->peek();
            if ($keyToken->type !== TokenType::Ident && $keyToken->type !== TokenType::Str) {
                throw new PslException('Expected a key name in the pattern.', $keyToken->line, $keyToken->col);
            }
            $this->advance();
            $key = $keyToken->type === TokenType::Str ? (string) $keyToken->value : $keyToken->lexeme;
            if ($this->peek()->type === TokenType::Colon) {
                $this->advance();
                $target = $this->bindingTarget();
            } elseif ($keyToken->type === TokenType::Ident) {
                $target = Ast::identifier($key, $keyToken->line, $keyToken->col);
            } else {
                throw new PslException('A quoted key needs ": name" to say where its value goes.', $keyToken->line, $keyToken->col);
            }
            $properties[] = ['key' => $key, 'target' => $target, 'default' => $this->optionalDefault()];
            if ($this->peek()->type !== TokenType::Comma) {
                break;
            }
            $this->advance();
        }
        $this->expect(TokenType::RBrace, 'Expected "}" to close the pattern.');

        return Ast::objectPattern($properties, $rest, $open->line, $open->col);
    }

    /** @return array<string, mixed> */
    private function arrayPattern(): array
    {
        $open = $this->advance(); // [
        $elements = [];
        $rest = null;
        while ($this->peek()->type !== TokenType::RBracket) {
            if ($this->peek()->type === TokenType::Comma) {
                $this->advance();
                $elements[] = null; // a skipped slot: [a, , b]

                continue;
            }
            if ($this->peek()->type === TokenType::Ellipsis) {
                $rest = $this->patternRest(TokenType::RBracket);
                break;
            }
            $elements[] = ['target' => $this->bindingTarget(), 'default' => $this->optionalDefault()];
            if ($this->peek()->type !== TokenType::Comma) {
                break;
            }
            $this->advance();
        }
        $this->expect(TokenType::RBracket, 'Expected "]" to close the pattern.');

        return Ast::arrayPattern($elements, $rest, $open->line, $open->col);
    }
}

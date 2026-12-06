<?php

namespace Shirahcan\Pml\Psl;

/**
 * JS-like statements (disposable helpers plan 01b): `switch` / `case` / `default`, `try` / `catch (e)` / `finally`,
 * `throw`, and `for (const x of list)`. A trait on {@see Parser}, beside {@see ParsesStatements}.
 *
 * The words are CONTEXTUAL, never reserved: they mean a statement only where one can start and only in the statement's
 * shape (`switch (...) {`, `try {`, `throw <value>`), so a script that already uses `default` or `catch` as a name
 * (`opts.default`, a field called `case`) reads exactly as before.
 */
trait ParsesModernStatements
{
    /** At the start of a statement: is this `switch (...) {`, `try {` or `throw <value>`? */
    private function modernStatementAhead(): ?string
    {
        $t = $this->peek();
        if ($t->type !== TokenType::Ident) {
            return null;
        }
        $next = $this->tokens[$this->pos + 1]->type ?? TokenType::Eof;

        return match ($t->lexeme) {
            'switch' => $next === TokenType::LParen && $this->tokenAfterParens($this->pos + 1) === TokenType::LBrace ? 'switch' : null,
            'try' => $next === TokenType::LBrace ? 'try' : null,
            'throw' => in_array($next, [TokenType::Dot, TokenType::QuestionDot, TokenType::LBracket, TokenType::Assign, TokenType::PlusAssign,
                TokenType::MinusAssign, TokenType::StarAssign, TokenType::SlashAssign, TokenType::PlusPlus, TokenType::MinusMinus,
                TokenType::Semicolon, TokenType::RBrace, TokenType::RParen, TokenType::Eof, TokenType::Comma], true) ? null : 'throw',
            default => null,
        };
    }

    /** The type of the token after the parentheses that open at $k. */
    private function tokenAfterParens(int $k): ?TokenType
    {
        $depth = 0;
        for (; isset($this->tokens[$k]); $k++) {
            $type = $this->tokens[$k]->type;
            if ($type === TokenType::LParen) {
                $depth++;
            } elseif ($type === TokenType::RParen && --$depth === 0) {
                return $this->tokens[$k + 1]->type ?? null;
            } elseif ($type === TokenType::Eof) {
                return null;
            }
        }

        return null;
    }

    private function isWord(string $word): bool
    {
        return $this->peek()->type === TokenType::Ident && $this->peek()->lexeme === $word;
    }

    /** @return array<string, mixed> */
    private function switchStatement(): array
    {
        $kw = $this->advance();
        $this->expect(TokenType::LParen, 'Expected "(" after "switch".');
        $discriminant = $this->expression();
        $this->expect(TokenType::RParen, 'Expected ")" after the switch value.');
        $this->expect(TokenType::LBrace, 'Expected "{" to open the switch.');

        $cases = [];
        $sawDefault = false;
        while ($this->peek()->type !== TokenType::RBrace) {
            $t = $this->peek();
            if ($this->isWord('case')) {
                $this->advance();
                $test = $this->expression();
            } elseif ($this->isWord('default')) {
                if ($sawDefault) {
                    throw new PslException('A switch can have only one "default".', $t->line, $t->col);
                }
                $sawDefault = true;
                $this->advance();
                $test = null;
            } else {
                throw new PslException('Expected "case" or "default" in the switch.', $t->line, $t->col);
            }
            $this->expect(TokenType::Colon, 'Expected ":" after the case.');
            $body = [];
            while (! $this->isWord('case') && ! $this->isWord('default') && ! in_array($this->peek()->type, [TokenType::RBrace, TokenType::Eof], true)) {
                $body[] = $this->statement();
            }
            $cases[] = ['test' => $test, 'body' => $body];
        }
        $this->expect(TokenType::RBrace, 'Expected "}" to close the switch.');

        return Ast::switchStmt($discriminant, $cases, $kw->line, $kw->col);
    }

    /** @return array<string, mixed> */
    private function tryStatement(): array
    {
        $kw = $this->advance();
        $block = $this->block();
        $param = null;
        $handler = null;
        $finalizer = null;

        if ($this->isWord('catch')) {
            $this->advance();
            if ($this->peek()->type === TokenType::LParen) {
                $this->advance();
                $param = $this->bindingTarget();
                $this->expect(TokenType::RParen, 'Expected ")" after the catch name.');
            }
            $handler = $this->block();
        }
        if ($this->isWord('finally')) {
            $this->advance();
            $finalizer = $this->block();
        }
        if ($handler === null && $finalizer === null) {
            throw new PslException('A "try" needs a "catch" or a "finally".', $kw->line, $kw->col);
        }

        return Ast::tryStmt($block, $param, $handler, $finalizer, $kw->line, $kw->col);
    }

    /** @return array<string, mixed> */
    private function throwStatement(): array
    {
        $kw = $this->advance();
        $argument = $this->expression();
        $this->consumeStatementEnd();

        return Ast::throwStmt($argument, $kw->line, $kw->col);
    }

    /** After `for (`: is this `const x of`, `let [a, b] of` or `x of`? */
    private function forOfAhead(): bool
    {
        $t = $this->peek();
        if ($t->type === TokenType::Const || $t->type === TokenType::Let) {
            return true;
        }
        $next = $this->tokens[$this->pos + 1] ?? null;

        return $t->type === TokenType::Ident && $next !== null && $next->type === TokenType::Ident && $next->lexeme === 'of';
    }

    /** The rest of `for (<binding> of <iterable>) { ... }` once `for (` is read. */
    private function forOfStatement(Token $kw): array
    {
        $kind = null;
        if ($this->peek()->type === TokenType::Const || $this->peek()->type === TokenType::Let) {
            $kind = $this->advance()->type === TokenType::Const ? 'const' : 'let';
        }
        $target = $this->bindingTarget();
        if (! $this->isWord('of')) {
            $t = $this->peek();
            throw new PslException('Expected "of" in the for-loop ("for (const x of list)").', $t->line, $t->col);
        }
        $this->advance();
        $iterable = $this->expression();
        $this->expect(TokenType::RParen, 'Expected ")" after the iterable.');
        $body = $this->block();

        return Ast::forOfStmt($kind, $target, $iterable, $body, $kw->line, $kw->col);
    }
}

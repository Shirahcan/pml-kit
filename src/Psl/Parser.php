<?php

namespace Shirahcan\Pml\Psl;

/**
 * Turns a token stream into an AST (arrays; see {@see Ast}). A hand-written precedence-climbing
 * parser - one method per precedence level - which is easy to read and to extend. This file is the
 * expression half (Phase 02); statement parsing + `parseProgram` are added in Phase 03.
 *
 * The parser only builds the tree. It never evaluates and never type-checks: an undefined variable
 * or a const reassignment is a job for the advisory {@see Analyzer}, not a parse error. The ONE
 * thing that fails here is source that cannot form a tree - a {@see PslException} with a position.
 */
class Parser
{
    use ParsesModernExpressions;
    use ParsesModernStatements;
    use ParsesStatements;

    /** @var Token[] */
    private array $tokens = [];

    private int $pos = 0;

    /** Left-associative binary levels, tightest last. Keyed by TokenType->value. `??` sits below `||` (JS). */
    private const NULLISH_OPS = ['NULLISH' => '??'];

    private const OR_OPS = ['OR' => '||'];

    private const AND_OPS = ['AND' => '&&'];

    private const EQUALITY_OPS = ['EQ' => '==', 'NEQ' => '!='];

    private const COMPARISON_OPS = ['LT' => '<', 'LTE' => '<=', 'GT' => '>', 'GTE' => '>='];

    private const TERM_OPS = ['PLUS' => '+', 'MINUS' => '-'];

    private const FACTOR_OPS = ['STAR' => '*', 'SLASH' => '/', 'PERCENT' => '%'];

    /**
     * Parse a single expression (used by tests + wherever a bare expression is wanted). Rejects
     * trailing input so `1 2` is an error, not a silent `1`.
     *
     * @return array<string, mixed>
     */
    public function parseExpression(string $source, int $line = 1, int $col = 1): array
    {
        // $line/$col: where the source starts in a larger text (a template literal's `${...}`).
        $this->tokens = (new Lexer)->tokenize($source, $line, $col);
        $this->pos = 0;

        $expr = $this->expression();
        $this->expect(TokenType::Eof, 'Unexpected extra input after the expression.');

        return $expr;
    }

    /** @return array<string, mixed> */
    private function expression(): array
    {
        return $this->assignment();
    }

    /** @return array<string, mixed> */
    private function assignment(): array
    {
        $left = $this->ternary();

        $op = match ($this->peek()->type) {
            TokenType::Assign => '=',
            TokenType::PlusAssign => '+=',
            TokenType::MinusAssign => '-=',
            TokenType::StarAssign => '*=',
            TokenType::SlashAssign => '/=',
            default => null,
        };

        if ($op === null) {
            return $left;
        }

        $t = $this->advance();

        if (! in_array($left['type'], ['Identifier', 'Member', 'Index'], true)) {
            throw new PslException('The left side of an assignment must be a variable, member, or index.', $t->line, $t->col);
        }

        $value = $this->assignment(); // right-associative

        return Ast::assign($op, $left, $value, $left['line'], $left['col']);
    }

    /** @return array<string, mixed> */
    private function ternary(): array
    {
        $cond = $this->binaryLeft('logicalOr', self::NULLISH_OPS);

        if ($this->peek()->type !== TokenType::Question) {
            return $cond;
        }

        $this->advance();
        $then = $this->assignment();
        $this->expect(TokenType::Colon, 'Expected ":" in a conditional expression.');
        $else = $this->assignment();

        return Ast::ternary($cond, $then, $else, $cond['line'], $cond['col']);
    }

    /**
     * A left-associative binary level: parse the tighter level, then fold `<op> tighter` while the
     * next token is one of $ops.
     *
     * @param  array<string, string>  $ops  TokenType->value => operator string
     * @return array<string, mixed>
     */
    private function binaryLeft(string $tighter, array $ops): array
    {
        $left = $this->$tighter();

        while (($op = $ops[$this->peek()->type->value] ?? null) !== null) {
            $this->advance();
            $right = $this->$tighter();
            $left = Ast::binary($op, $left, $right, $left['line'], $left['col']);
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function logicalOr(): array
    {
        return $this->binaryLeft('logicalAnd', self::OR_OPS);
    }

    /** @return array<string, mixed> */
    private function logicalAnd(): array
    {
        return $this->binaryLeft('equality', self::AND_OPS);
    }

    /** @return array<string, mixed> */
    private function equality(): array
    {
        return $this->binaryLeft('comparison', self::EQUALITY_OPS);
    }

    /** @return array<string, mixed> */
    private function comparison(): array
    {
        return $this->binaryLeft('term', self::COMPARISON_OPS);
    }

    /** @return array<string, mixed> */
    private function term(): array
    {
        return $this->binaryLeft('factor', self::TERM_OPS);
    }

    /** @return array<string, mixed> */
    private function factor(): array
    {
        return $this->binaryLeft('unary', self::FACTOR_OPS);
    }

    /** @return array<string, mixed> */
    private function unary(): array
    {
        $t = $this->peek();

        if ($t->type === TokenType::Bang || $t->type === TokenType::Minus) {
            $this->advance();
            $operand = $this->unary();

            return Ast::unary($t->type === TokenType::Bang ? '!' : '-', $operand, $t->line, $t->col);
        }

        if ($t->type === TokenType::PlusPlus || $t->type === TokenType::MinusMinus) {
            $this->advance();
            $operand = $this->unary();
            $this->assertUpdatable($operand, $t);

            return Ast::update($t->type === TokenType::PlusPlus ? '++' : '--', $operand, true, $t->line, $t->col);
        }

        return $this->postfix();
    }

    /** @return array<string, mixed> */
    private function postfix(): array
    {
        $expr = $this->primary();
        $optional = false; // a `?.` link anywhere in this chain wraps the whole chain in an OptionalChain

        while (true) {
            $t = $this->peek();

            if ($t->type === TokenType::QuestionDot) {
                $this->advance();
                $optional = true;
                $next = $this->peek();
                if ($next->type === TokenType::LParen) {
                    $this->advance();
                    $args = $this->argumentList();
                    $this->expect(TokenType::RParen, 'Expected ")" after the arguments.');
                    $expr = Ast::optionalCall($expr, $args, $expr['line'], $expr['col']);
                } elseif ($next->type === TokenType::LBracket) {
                    $this->advance();
                    $index = $this->expression();
                    $this->expect(TokenType::RBracket, 'Expected "]" after the index.');
                    $expr = Ast::optionalIndex($expr, $index, $expr['line'], $expr['col']);
                } else {
                    $name = $this->expect(TokenType::Ident, 'Expected a property name, "(" or "[" after "?.".');
                    $expr = Ast::optionalMember($expr, $name->lexeme, $expr['line'], $expr['col']);
                }
            } elseif ($t->type === TokenType::LParen) {
                $this->advance();
                $args = $this->argumentList();
                $this->expect(TokenType::RParen, 'Expected ")" after the arguments.');
                $expr = Ast::call($expr, $args, $expr['line'], $expr['col']);
            } elseif ($t->type === TokenType::Dot) {
                $this->advance();
                $name = $this->expect(TokenType::Ident, 'Expected a property name after ".".');
                $expr = Ast::member($expr, $name->lexeme, $expr['line'], $expr['col']);
            } elseif ($t->type === TokenType::LBracket) {
                $this->advance();
                $index = $this->expression();
                $this->expect(TokenType::RBracket, 'Expected "]" after the index.');
                $expr = Ast::index($expr, $index, $expr['line'], $expr['col']);
            } else {
                break;
            }
        }

        if ($optional) {
            // An OptionalChain is not an l-value, so `a?.b = 1` and `a?.b++` are refused below and by assignment().
            $expr = Ast::optionalChain($expr, $expr['line'], $expr['col']);
        }

        // A postfix ++ / -- binds to the whole postfix chain (i++, obj.count++, xs[0]++).
        $t = $this->peek();
        if ($t->type === TokenType::PlusPlus || $t->type === TokenType::MinusMinus) {
            $this->advance();
            $this->assertUpdatable($expr, $t);
            $expr = Ast::update($t->type === TokenType::PlusPlus ? '++' : '--', $expr, false, $expr['line'], $expr['col']);
        }

        return $expr;
    }

    /**
     * The operand of ++/-- must be an assignable l-value, same as an assignment target.
     *
     * @param  array<string, mixed>  $node
     */
    private function assertUpdatable(array $node, Token $t): void
    {
        if (! in_array($node['type'], ['Identifier', 'Member', 'Index'], true)) {
            throw new PslException('The target of "++"/"--" must be a variable, member, or index.', $t->line, $t->col);
        }
    }

    /** @return array<string, mixed> */
    private function primary(): array
    {
        $t = $this->peek();

        if ($this->isArrowAhead()) {
            return $this->arrowFunction();
        }

        switch ($t->type) {
            case TokenType::Template:
                return $this->templateLiteral();

            case TokenType::Number:
                $this->advance();

                return Ast::number($t->value, $t->line, $t->col);

            case TokenType::Str:
                $this->advance();

                return Ast::str($t->value, $t->line, $t->col);

            case TokenType::BoolTrue:
                $this->advance();

                return Ast::boolean(true, $t->line, $t->col);

            case TokenType::BoolFalse:
                $this->advance();

                return Ast::boolean(false, $t->line, $t->col);

            case TokenType::Nil:
                $this->advance();

                return Ast::nullLit($t->line, $t->col);

            case TokenType::Ident:
                $this->advance();

                return Ast::identifier($t->lexeme, $t->line, $t->col);

            case TokenType::Function:
                return $this->functionExpression();

            case TokenType::LBracket:
                return $this->listLiteral();

            case TokenType::LBrace:
                return $this->mapLiteral();

            case TokenType::LParen:
                $this->advance();
                $expr = $this->expression();
                $this->expect(TokenType::RParen, 'Expected ")" to close the group.');

                return $expr;

            default:
                if ($t->type === TokenType::Eof) {
                    throw new PslException('Unexpected end of input.', $t->line, $t->col);
                }

                throw new PslException("Unexpected \"{$t->lexeme}\".", $t->line, $t->col);
        }
    }

    private function peek(): Token
    {
        return $this->tokens[$this->pos];
    }

    private function advance(): Token
    {
        return $this->tokens[$this->pos++];
    }

    private function expect(TokenType $type, string $message): Token
    {
        $t = $this->peek();

        if ($t->type !== $type) {
            throw new PslException($message, $t->line, $t->col);
        }

        return $this->advance();
    }
}

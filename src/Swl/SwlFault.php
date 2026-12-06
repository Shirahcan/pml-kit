<?php

namespace Shirahcan\Pml\Swl;

/**
 * A runtime fault (pml-ui's PslSoftFail): divide by zero, an undefined name, a bad index, the step budget. Thrown
 * inside the evaluator and caught at its boundary as `{ok: false, diagnostics}`; a `try` may catch any but the
 * budget. {@see SwlThrown} is a PSL `throw`, carrying the thrown value.
 */
class SwlFault extends \RuntimeException
{
    /** The helper field this fault is about (02c), drawn under that field: `throw fieldError(...)`, a refusal naming one. */
    public ?string $field = null;

    /** `$faultCode`, not `$code`: Exception already declares an int `$code`. */
    public function __construct(public readonly string $faultCode, string $message, public readonly int $atLine = 0, public readonly int $atCol = 0)
    {
        parent::__construct($message);
    }

    /** @return array{code: string, message: string, line: int, col: int, field?: string} */
    public function diagnostic(): array
    {
        return ['code' => $this->faultCode, 'message' => $this->getMessage(), 'line' => $this->atLine, 'col' => $this->atCol]
            + ($this->field !== null ? ['field' => $this->field] : []);
    }
}

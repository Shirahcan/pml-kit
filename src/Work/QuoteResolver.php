<?php

namespace Shirahcan\Pml\Work;

/** Answers whether a quote really occurs in a resource (qa-kit's ResourceSearch::quoted behind it in a product). */
interface QuoteResolver
{
    /** @param int|null $line the cited line; the quote may run over the next few lines */
    public function quoted(string $handle, string $quote, ?int $line): bool;
}

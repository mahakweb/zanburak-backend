<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Business-rule failure for the local processor hand-off; carries the HTTP status
 * the API should answer with.
 */
class LocalProcessException extends RuntimeException
{
    public function __construct(string $message, private int $status = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function status(): int
    {
        return $this->status;
    }
}

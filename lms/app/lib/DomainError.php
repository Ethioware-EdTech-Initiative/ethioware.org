<?php
declare(strict_types=1);

namespace Lms;

/** A rule refused the action. `reason` is a stable machine code; the message is safe to show to the person. */
class DomainError extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

<?php
declare(strict_types=1);

namespace App;

/** An error whose message is safe to show to the visitor. */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}

<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Services;

use RuntimeException;

/**
 * A cycle-count action that is not allowed: who, what state, or what data.
 * Controllers turn it into a flash message (pages) or a JSON error with the
 * HTTP status and machine-readable code (JSON and the API).
 */
final class CountRefusal extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly string $errorCode = 'refused')
    {
        parent::__construct($message);
    }

    public static function forbidden(string $message = 'You may not do that on this count.'): self
    {
        return new self($message, 403, 'forbidden');
    }

    public static function notFound(string $message = 'Cycle count not found.'): self
    {
        return new self($message, 404, 'not_found');
    }

    public static function conflict(string $message, string $code = 'conflict'): self
    {
        return new self($message, 409, $code);
    }

    public static function invalid(string $message, string $code = 'invalid'): self
    {
        return new self($message, 422, $code);
    }
}

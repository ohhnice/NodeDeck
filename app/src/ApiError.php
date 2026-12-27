<?php
declare(strict_types=1);

/** Fehler, dessen Text dem Benutzer gezeigt werden darf. */
final class ApiError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

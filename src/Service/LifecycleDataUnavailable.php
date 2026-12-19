<?php

declare(strict_types=1);

namespace M2Performance\Service;

/**
 * No trustworthy lifecycle answer could be produced. The status says why:
 * UNKNOWN = the source does not track this version, UNAVAILABLE = the source could not be used.
 */
final class LifecycleDataUnavailable extends \RuntimeException
{
    public const UNKNOWN = 'UNKNOWN';
    public const UNAVAILABLE = 'UNAVAILABLE';

    public function __construct(string $message, private string $status)
    {
        parent::__construct($message);
    }

    public function getStatus(): string
    {
        return $this->status;
    }
}

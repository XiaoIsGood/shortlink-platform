<?php

declare(strict_types=1);

namespace Shortlink;

final class HttpError extends \RuntimeException
{
    public function __construct(public int $status, public string $businessCode, string $message)
    {
        parent::__construct($message);
    }
}

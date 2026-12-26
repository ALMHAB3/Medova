<?php

namespace App\Modules\Shared;

use RuntimeException;

/** An expected failure whose code and Arabic message are shown to the client as given. */
class ApiError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
    ) {
        parent::__construct($message);
    }
}

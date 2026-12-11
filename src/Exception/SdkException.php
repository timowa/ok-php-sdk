<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Exception;

use RuntimeException;

abstract class SdkException extends RuntimeException
{
    protected function __construct(
        string $message,
        public readonly string $operation,
    ) {
        parent::__construct($message);
    }
}

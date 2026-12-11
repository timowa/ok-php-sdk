<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Exception;

final class AuthenticationException extends SdkException
{
    public function __construct(
        string $operation,
        public readonly string $reason,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct("OK authorization failed ({$reason}).", $operation);
    }
}

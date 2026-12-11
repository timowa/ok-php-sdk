<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Exception;

final class ApiException extends SdkException
{
    public function __construct(
        string $operation,
        public readonly int $okCode,
        public readonly int $httpStatus,
        public readonly ?string $errorField = null,
        public readonly mixed $errorData = null,
        public readonly ?int $waitMillis = null,
        public readonly ?string $apiMessage = null,
    ) {
        parent::__construct("OK API returned error {$okCode}.", $operation);
        $this->code = $okCode;
    }

    public function isInvalidSignature(): bool
    {
        return $this->okCode === 104;
    }

    public function isSessionExpired(): bool
    {
        return $this->okCode === 102;
    }

    public function isPermissionDenied(): bool
    {
        return in_array($this->okCode, [10, 50, 200], true);
    }
}

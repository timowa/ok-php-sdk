<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Exception;

final class UnexpectedResponseException extends SdkException
{
    public function __construct(string $operation, public readonly int $httpStatus, ?string $reason = null)
    {
        $message = 'OK API returned an unexpected response.';
        parent::__construct($reason === null ? $message : $message . ' ' . $reason, $operation);
    }
}

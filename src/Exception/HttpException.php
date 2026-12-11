<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Exception;

final class HttpException extends SdkException
{
    public function __construct(string $operation, public readonly int $httpStatus)
    {
        parent::__construct("OK API returned HTTP status {$httpStatus}.", $operation);
    }
}

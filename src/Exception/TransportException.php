<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Exception;

final class TransportException extends SdkException
{
    public function __construct(
        string $operation,
        public readonly bool $outcomeUnknown,
    ) {
        parent::__construct(
            $outcomeUnknown ? 'OK API transport failed. The operation outcome is unknown.' : 'OK API transport failed.',
            $operation,
        );
    }
}

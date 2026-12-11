<?php

declare(strict_types=1);

namespace Timowae\OkSdk;

use SensitiveParameter;

final readonly class PhotoUpload
{
    /**
     * @param non-empty-list<non-empty-string> $photoIds
     * @param array<string, mixed> $fields Original preparation response, including expiration metadata.
     */
    public function __construct(
        #[SensitiveParameter] public string $url,
        public array $photoIds,
        #[SensitiveParameter] public array $fields,
    ) {
    }
}

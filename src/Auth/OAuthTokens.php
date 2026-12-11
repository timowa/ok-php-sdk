<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Auth;

use SensitiveParameter;

final class OAuthTokens
{
    /** @internal */
    public function __construct(
        #[SensitiveParameter] private readonly string $accessToken,
        #[SensitiveParameter] private readonly ?string $refreshToken,
        public readonly ?int $expiresIn,
        public readonly ?string $tokenType,
    ) {
    }

    public function accessToken(): string
    {
        return $this->accessToken;
    }

    public function refreshToken(): ?string
    {
        return $this->refreshToken;
    }

    /** @return array{expiresIn: ?int} */
    public function __debugInfo(): array
    {
        return ['expiresIn' => $this->expiresIn];
    }
}

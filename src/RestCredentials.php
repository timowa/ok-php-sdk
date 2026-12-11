<?php

declare(strict_types=1);

namespace Timowae\OkSdk;

use InvalidArgumentException;
use SensitiveParameter;

final class RestCredentials
{
    private function __construct(
        private readonly string $applicationKey,
        #[SensitiveParameter] private readonly string $signingSecret,
        private readonly ?string $sessionParameter = null,
        #[SensitiveParameter] private readonly ?string $sessionValue = null,
        #[SensitiveParameter] private readonly ?string $applicationSecret = null,
    ) {
        if ($applicationKey === '' || $signingSecret === '' || $sessionValue === '') {
            throw new InvalidArgumentException('OK API credentials must be non-empty.');
        }
    }

    public static function application(
        string $applicationKey,
        #[SensitiveParameter] string $applicationSecret,
    ): self {
        return new self($applicationKey, $applicationSecret);
    }

    public static function accessToken(
        string $applicationKey,
        #[SensitiveParameter] string $applicationSecret,
        #[SensitiveParameter] string $accessToken,
    ): self {
        if ($applicationSecret === '') {
            throw new InvalidArgumentException('OK application secret must be non-empty.');
        }

        return new self(
            $applicationKey,
            md5($accessToken . $applicationSecret),
            'access_token',
            $accessToken,
            $applicationSecret,
        );
    }

    public static function session(
        string $applicationKey,
        #[SensitiveParameter] string $sessionKey,
        #[SensitiveParameter] string $sessionSecret,
    ): self {
        return new self($applicationKey, $sessionSecret, 'session_key', $sessionKey);
    }

    public function hasSession(): bool
    {
        return $this->sessionParameter !== null;
    }

    /**
     * @internal
     * @param array<string, string> $parameters
     * @return array<string, string>&array{sig: string}
     */
    public function sign(array $parameters): array
    {
        $parameters['application_key'] = $this->applicationKey;
        ksort($parameters, SORT_STRING);

        $signatureInput = '';
        foreach ($parameters as $key => $value) {
            $signatureInput .= $key . '=' . $value;
        }

        $parameters['sig'] = md5($signatureInput . $this->signingSecret);
        if ($this->sessionParameter !== null && $this->sessionValue !== null) {
            $parameters[$this->sessionParameter] = $this->sessionValue;
        }

        return $parameters;
    }

    /**
     * @internal
     * @return list<non-empty-string>
     */
    public function sensitiveValues(): array
    {
        return array_values(array_filter(
            [$this->signingSecret, $this->sessionValue, $this->applicationSecret],
            static fn (?string $value): bool => $value !== null && $value !== '',
        ));
    }

    /** @return array{applicationKey: string, sessionParameter: ?string} */
    public function __debugInfo(): array
    {
        return ['applicationKey' => $this->applicationKey, 'sessionParameter' => $this->sessionParameter];
    }
}

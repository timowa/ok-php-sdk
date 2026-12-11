<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Auth;

use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SensitiveParameter;
use Timowae\OkSdk\Exception\AuthenticationException;
use Timowae\OkSdk\RestClient;
use Timowae\OkSdk\RestCredentials;

final class EmbeddedAuth
{
    private const OPERATION = 'iframe.authenticate';

    public function __construct(
        private readonly string $applicationKey,
        #[SensitiveParameter] private readonly string $applicationSecret,
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {
        if ($applicationKey === '' || $applicationSecret === '') {
            throw new InvalidArgumentException('OK iframe application credentials must be non-empty.');
        }
    }

    /** @param array<array-key, mixed> $launch */
    public function authenticate(#[SensitiveParameter] array $launch): EmbeddedSession
    {
        $userId = $launch['logged_user_id'] ?? null;
        $sessionKey = $launch['session_key'] ?? null;
        $sessionSecret = $launch['session_secret_key'] ?? null;
        $signature = $launch['auth_sig'] ?? null;

        if (
            !is_string($userId) || preg_match('/\A[0-9]+\z/', $userId) !== 1
            || !is_string($sessionKey) || $sessionKey === ''
            || !is_string($sessionSecret) || $sessionSecret === ''
            || !is_string($signature) || preg_match('/\A[0-9a-f]{32}\z/i', $signature) !== 1
            || ($launch['application_key'] ?? null) !== $this->applicationKey
        ) {
            throw new AuthenticationException(self::OPERATION, 'invalid_launch_parameters');
        }

        $expected = md5($userId . $sessionKey . $this->applicationSecret);
        if (!hash_equals($expected, strtolower($signature))) {
            throw new AuthenticationException(self::OPERATION, 'invalid_signature');
        }

        // auth_sig covers the user ID and session key. Verify the session secret with OK.
        $credentials = RestCredentials::session($this->applicationKey, $sessionKey, $sessionSecret);
        $rest = new RestClient($credentials, $this->httpClient, $this->requests, $this->streams);
        $profile = $rest->getCurrentUser(['UID']);
        if ($profile->uid() !== $userId) {
            throw new AuthenticationException(self::OPERATION, 'user_mismatch');
        }

        return new EmbeddedSession($credentials, $profile);
    }

    /** @return array{applicationKey: string} */
    public function __debugInfo(): array
    {
        return ['applicationKey' => $this->applicationKey];
    }
}

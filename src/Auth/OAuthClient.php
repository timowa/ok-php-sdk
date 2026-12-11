<?php

declare(strict_types=1);

namespace Timowae\OkSdk\Auth;

use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Timowae\OkSdk\Exception\AuthenticationException;
use Timowae\OkSdk\Exception\HttpException;
use Timowae\OkSdk\Exception\TransportException;
use Timowae\OkSdk\Exception\UnexpectedResponseException;
use Timowae\OkSdk\RestCredentials;

final class OAuthClient
{
    private const AUTHORIZE_URL = 'https://connect.ok.ru/oauth/authorize';
    private const TOKEN_URL = 'https://api.ok.ru/oauth/token.do';
    private const ERROR_CODES = [
        'invalid_request', 'invalid_client', 'unauthorized_client', 'access_denied',
        'invalid_grant', 'invalid_token', 'invalid_scope', 'server_error', 'temporarily_unavailable',
    ];

    public function __construct(
        private readonly string $applicationId,
        private readonly string $applicationKey,
        #[SensitiveParameter] private readonly string $applicationSecret,
        private readonly string $redirectUri,
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requests,
    ) {
        if ($applicationId === '' || $applicationKey === '' || $applicationSecret === '') {
            throw new InvalidArgumentException('OK OAuth application credentials must be non-empty.');
        }

        $uri = parse_url($redirectUri);
        if (
            $uri === false || !isset($uri['host'])
            || !in_array(strtolower($uri['scheme'] ?? ''), ['https', 'http'], true)
            || isset($uri['fragment']) || isset($uri['user']) || isset($uri['pass'])
            || preg_match('/[\x00-\x20\x7f]/', $redirectUri) !== 0
        ) {
            throw new InvalidArgumentException('OK OAuth requires an absolute HTTP redirect URI without a fragment.');
        }
    }

    public static function createState(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** @param list<string> $scopes */
    public function authorizationUrl(#[SensitiveParameter] string $state, array $scopes, ?string $layout = null): string
    {
        if ($state === '' || ($layout !== null && !in_array($layout, ['w', 'm', 'a'], true))) {
            throw new InvalidArgumentException('Invalid OK OAuth state or layout.');
        }

        foreach ($scopes as $scope) {
            if (preg_match('/\A[A-Z][A-Z0-9_]*\z/', $scope) !== 1) {
                throw new InvalidArgumentException('Invalid OK OAuth scope name.');
            }
        }

        $query = [
            'client_id' => $this->applicationId,
            'scope' => implode(';', $scopes),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri,
            'state' => $state,
        ];
        if ($layout !== null) {
            $query['layout'] = $layout;
        }

        return self::AUTHORIZE_URL . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Pass the saved one-time state for the current browser session.
     *
     * @param array<array-key, mixed> $callback
     */
    public function exchangeCallback(
        #[SensitiveParameter] array $callback,
        #[SensitiveParameter] string $expectedState,
    ): OAuthTokens {
        $state = $callback['state'] ?? null;
        if ($expectedState === '' || !is_string($state) || !hash_equals($expectedState, $state)) {
            throw new AuthenticationException('oauth.exchangeCode', 'invalid_state');
        }

        if (array_key_exists('error', $callback)) {
            throw new AuthenticationException('oauth.exchangeCode', $this->errorCode($callback['error']));
        }

        $code = $callback['code'] ?? null;
        if (!is_string($code) || $code === '') {
            throw new AuthenticationException('oauth.exchangeCode', 'missing_code');
        }

        return $this->requestTokens('oauth.exchangeCode', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
        ]);
    }

    public function refresh(#[SensitiveParameter] string $refreshToken): OAuthTokens
    {
        if ($refreshToken === '') {
            throw new InvalidArgumentException('OK OAuth refresh token must be non-empty.');
        }

        return $this->requestTokens('oauth.refresh', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ], $refreshToken);
    }

    public function restCredentials(#[SensitiveParameter] OAuthTokens $tokens): RestCredentials
    {
        return RestCredentials::accessToken($this->applicationKey, $this->applicationSecret, $tokens->accessToken());
    }

    /** @param array<string, string> $parameters */
    private function requestTokens(
        string $operation,
        #[SensitiveParameter] array $parameters,
        #[SensitiveParameter] ?string $previousRefreshToken = null,
    ): OAuthTokens {
        $query = http_build_query([
            ...$parameters,
            'client_id' => $this->applicationId,
            'client_secret' => $this->applicationSecret,
        ], '', '&', PHP_QUERY_RFC3986);
        $request = $this->requests->createRequest('POST', self::TOKEN_URL . '?' . $query)
            ->withHeader('Accept', 'application/json');

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface) {
            throw new TransportException($operation, outcomeUnknown: true);
        }

        $status = $response->getStatusCode();
        try {
            $stream = $response->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $data = json_decode($stream->getContents(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException | RuntimeException) {
            $data = null;
        }

        if ($data instanceof stdClass && property_exists($data, 'error')) {
            throw new AuthenticationException($operation, $this->errorCode($data->error), $status);
        }

        if ($status < 200 || $status >= 300) {
            throw new HttpException($operation, $status);
        }

        if (!$data instanceof stdClass) {
            throw new UnexpectedResponseException($operation, $status);
        }

        $accessToken = $data->access_token ?? null;
        $refreshToken = $data->refresh_token ?? $previousRefreshToken;
        $tokenType = $data->token_type ?? null;
        $expiresIn = $data->expires_in ?? null;
        $expires = is_int($expiresIn) || is_string($expiresIn)
            ? filter_var($expiresIn, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
            : null;

        if (
            !is_string($accessToken) || $accessToken === ''
            || ($refreshToken !== null && (!is_string($refreshToken) || $refreshToken === ''))
            || ($tokenType !== null && (!is_string($tokenType) || $tokenType === ''))
            || ($expiresIn !== null && !is_int($expires))
        ) {
            throw new UnexpectedResponseException($operation, $status);
        }

        return new OAuthTokens($accessToken, $refreshToken, is_int($expires) ? $expires : null, $tokenType);
    }

    private function errorCode(#[SensitiveParameter] mixed $value): string
    {
        return is_string($value) && in_array($value, self::ERROR_CODES, true) ? $value : 'unknown_error';
    }

    /** @return array{applicationId: string, applicationKey: string} */
    public function __debugInfo(): array
    {
        return ['applicationId' => $this->applicationId, 'applicationKey' => $this->applicationKey];
    }
}

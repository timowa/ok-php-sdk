<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Timowae\OkSdk\Auth\EmbeddedAuth;
use Timowae\OkSdk\Auth\OAuthClient;
use Timowae\OkSdk\Exception\ApiException;
use Timowae\OkSdk\Exception\AuthenticationException;
use Timowae\OkSdk\Exception\TransportException;
use Timowae\OkSdk\Exception\UnexpectedResponseException;
use Timowae\OkSdk\RestClient;
use Timowae\OkSdk\RestCredentials;

final class AuthTest extends TestCase
{
    private const REDIRECT = 'https://app.example/callback?source=ok';

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    public function testOAuthUrlContainsNoSecret(): void
    {
        $state = OAuthClient::createState();
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $state);
        self::assertNotSame($state, OAuthClient::createState());

        $url = $this->oauth()->authorizationUrl($state, ['VALUABLE_ACCESS', 'GET_EMAIL'], 'm');
        self::assertStringStartsWith('https://connect.ok.ru/oauth/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame([
            'client_id' => '42',
            'scope' => 'VALUABLE_ACCESS;GET_EMAIL',
            'response_type' => 'code',
            'redirect_uri' => self::REDIRECT,
            'state' => $state,
            'layout' => 'm',
        ], $query);
    }

    public function testExchangesCodeAndReadsProfileUsingResultingCredentials(): void
    {
        $http = $this->transport(
            new Response(body: '{"access_token":"access+token","refresh_token":"refresh+token","expires_in":"1800","token_type":"session"}'),
            new Response(body: '{"uid":"42"}'),
        );
        $factory = new HttpFactory();
        $oauth = new OAuthClient('42', 'public-key', 'app-secret', self::REDIRECT, $http, $factory);
        $tokens = $oauth->exchangeCallback(['state' => 'same', 'code' => 'code+x'], 'same');
        self::assertSame('access+token', $tokens->accessToken());
        self::assertSame('refresh+token', $tokens->refreshToken());
        self::assertSame(1800, $tokens->expiresIn);
        self::assertSame('session', $tokens->tokenType);
        self::assertStringNotContainsString('access+token', print_r($tokens, true));

        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('api.ok.ru', $request->getUri()->getHost());
        self::assertSame('/oauth/token.do', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame([
            'grant_type' => 'authorization_code',
            'code' => 'code+x',
            'redirect_uri' => self::REDIRECT,
            'client_id' => '42',
            'client_secret' => 'app-secret',
        ], $query);

        $rest = new RestClient($oauth->restCredentials($tokens), $http, $factory, $factory);
        self::assertSame('42', $rest->getCurrentUser(['UID'])->uid());
        parse_str((string) $this->history[1]['request']->getBody(), $restParameters);
        self::assertSame('access+token', $restParameters['access_token']);
    }

    public static function invalidCallbacks(): iterable
    {
        yield 'state mismatch' => [['state' => 'other', 'code' => 'test'], 'invalid_state'];
        yield 'state array' => [['state' => ['same'], 'code' => 'test'], 'invalid_state'];
        yield 'state absent' => [['code' => 'test'], 'invalid_state'];
        yield 'code absent' => [['state' => 'same'], 'missing_code'];
        yield 'code array' => [['state' => 'same', 'code' => ['test']], 'missing_code'];
        yield 'explicit denial' => [['state' => 'same', 'error' => 'access_denied'], 'access_denied'];
    }

    #[DataProvider('invalidCallbacks')]
    public function testRejectsInvalidCallbackBeforeMakingRequest(array $callback, string $reason): void
    {
        try {
            $this->oauth()->exchangeCallback($callback, 'same');
            self::fail('Expected callback validation failure.');
        } catch (AuthenticationException $error) {
            self::assertSame($reason, $error->reason);
            self::assertSame([], $this->history);
        }
    }

    public static function refreshResponses(): iterable
    {
        yield 'original token retained' => ['{"access_token":"next","expires_in":0}', 'refresh+token'];
        yield 'rotated token retained' => ['{"access_token":"next","refresh_token":"rotated"}', 'rotated'];
    }

    #[DataProvider('refreshResponses')]
    public function testRefreshesToken(string $json, string $expectedRefreshToken): void
    {
        $tokens = $this->oauth(new Response(body: $json))->refresh('refresh+token');
        self::assertSame('next', $tokens->accessToken());
        self::assertSame($expectedRefreshToken, $tokens->refreshToken());

        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/oauth/token.do', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame([
            'grant_type' => 'refresh_token',
            'refresh_token' => 'refresh+token',
            'client_id' => '42',
            'client_secret' => 'app-secret',
        ], $query);
    }

    public function testReturnsSafeOAuthErrorOnHttpFailure(): void
    {
        $oauth = $this->oauth(new Response(400, body: '{"error":"invalid_token","error_description":"refresh+token app-secret"}'));

        try {
            $oauth->refresh('refresh+token');
            self::fail('Expected OAuth API error.');
        } catch (AuthenticationException $error) {
            self::assertSame('invalid_token', $error->reason);
            self::assertSame(400, $error->httpStatus);
            self::assertStringNotContainsString('app-secret', (string) $error);
            self::assertStringNotContainsString('refresh+token', (string) $error);
        }
    }

    public function testTransportFailureDoesNotExposeOAuthUrl(): void
    {
        $oauth = $this->oauth(static fn (RequestInterface $request): ConnectException =>
            new ConnectException((string) $request->getUri(), $request));

        try {
            $oauth->refresh('refresh+token');
            self::fail('Expected transport failure.');
        } catch (TransportException $error) {
            self::assertTrue($error->outcomeUnknown);
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('app-secret', (string) $error);
            self::assertCount(1, $this->history);
        }
    }

    public function testRejectsMalformedTokenResponse(): void
    {
        $this->expectException(UnexpectedResponseException::class);
        $this->oauth(new Response(body: '{"access_token":"next","expires_in":"invalid"}'))->refresh('refresh');
    }

    public function testVerifiesEmbeddedSessionAgainstOkAtFixedEndpoint(): void
    {
        $session = $this->embedded(new Response(body: '{"uid":9223372036854775808}'))->authenticate(self::launch());
        self::assertSame('9223372036854775808', $session->profile->uid());
        self::assertTrue($session->credentials->hasSession());

        $request = $this->history[0]['request'];
        self::assertSame('https://api.ok.ru/fb.do', (string) $request->getUri());
        parse_str((string) $request->getBody(), $parameters);
        self::assertSame('iframe+key', $parameters['session_key']);
        self::assertSame('UID', $parameters['fields']);
        self::assertArrayNotHasKey('session_secret_key', $parameters);
    }

    public static function invalidLaunches(): iterable
    {
        yield 'tampered user' => [['logged_user_id' => '13'], 'invalid_signature'];
        yield 'tampered session key' => [['session_key' => 'other'], 'invalid_signature'];
        yield 'app mismatch' => [['application_key' => 'other'], 'invalid_launch_parameters'];
        yield 'malformed signature' => [['auth_sig' => ['fake']], 'invalid_launch_parameters'];
    }

    #[DataProvider('invalidLaunches')]
    public function testRejectsInvalidEmbeddedLaunchBeforeHttp(array $changes, string $reason): void
    {
        try {
            $this->embedded()->authenticate([...self::launch(), ...$changes]);
            self::fail('Expected launch validation failure.');
        } catch (AuthenticationException $error) {
            self::assertSame($reason, $error->reason);
            self::assertSame([], $this->history);
        }
    }

    public function testRejectsEmbeddedLaunchIfApiReturnsDifferentUser(): void
    {
        try {
            $this->embedded(new Response(body: '{"uid":"another"}'))->authenticate(self::launch());
            self::fail('Expected profile mismatch.');
        } catch (AuthenticationException $error) {
            self::assertSame('user_mismatch', $error->reason);
        }
    }

    public function testRejectsEmbeddedLaunchIfOkRejectsSessionSecret(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(104);
        $this->embedded(new Response(body: '{"error_code":104}'))
            ->authenticate([...self::launch(), 'session_secret_key' => 'tampered']);
    }

    public function testTouchSessionRequiresUserSession(): void
    {
        $factory = new HttpFactory();
        $rest = new RestClient(RestCredentials::application('public-key', 'app-secret'), $this->transport(), $factory, $factory);
        try {
            $rest->touchSession();
            self::fail('Expected the session requirement to reject the request.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->history);
        }
    }

    public function testTouchSessionReturnsBooleanAndSignsRequest(): void
    {
        $factory = new HttpFactory();
        $rest = new RestClient(
            RestCredentials::accessToken('public-key', 'app-secret', 'token'),
            $this->transport(new Response(body: 'false'), new Response(body: '"true"')),
            $factory,
            $factory,
        );

        self::assertFalse($rest->touchSession());
        parse_str((string) $this->history[0]['request']->getBody(), $parameters);
        self::assertSame('auth.touchSession', $parameters['method']);
        self::assertArrayHasKey('sig', $parameters);
        $this->expectException(UnexpectedResponseException::class);
        $rest->touchSession();
    }

    private static function launch(): array
    {
        return [
            'logged_user_id' => '9223372036854775808',
            'session_key' => 'iframe+key',
            'session_secret_key' => 'iframe-secret',
            'auth_sig' => 'eac81c4d08f1f1892a4d2116aff5c9e1',
            'application_key' => 'public-key',
            'api_server' => 'https://attacker.invalid/',
        ];
    }

    private function oauth(Response|Closure ...$responses): OAuthClient
    {
        return new OAuthClient('42', 'public-key', 'app-secret', self::REDIRECT, $this->transport(...$responses), new HttpFactory());
    }

    private function embedded(Response ...$responses): EmbeddedAuth
    {
        $factory = new HttpFactory();

        return new EmbeddedAuth('public-key', 'app-secret', $this->transport(...$responses), $factory, $factory);
    }

    private function transport(Response|Closure ...$responses): Client
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->history));

        return new Client(['handler' => $handler]);
    }
}

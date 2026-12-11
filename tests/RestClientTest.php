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
use Timowae\OkSdk\Exception\ApiException;
use Timowae\OkSdk\Exception\HttpException;
use Timowae\OkSdk\Exception\TransportException;
use Timowae\OkSdk\Exception\UnexpectedResponseException;
use Timowae\OkSdk\PhotoUpload;
use Timowae\OkSdk\RestClient;
use Timowae\OkSdk\RestCredentials;
use Timowae\OkSdk\UserTopicType;

final class RestClientTest extends TestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    public function testResharesProfileTopicToGroup(): void
    {
        $client = $this->client(new Response(body: '"987"'));
        self::assertSame('987', $client->reshareUserTopicToGroup('123', '456'));
        $params = $this->requestParameters();
        self::assertSame('123', $params['gid']);
        self::assertSame('GROUP_THEME', $params['type']);
        self::assertSame(['type' => 'topic', 'topicId' => '456', 'group' => 'false'],
            json_decode($params['attachment'], true)['media'][0]);
    }

    public function testCreatesProductAndReadsItsId(): void
    {
        $client = $this->client(new Response(body: '{"success":true,"product_id":"987"}'));
        self::assertSame('987', $client->addGroupProduct('123', [['type' => 'text', 'text' => 'Listing']]));
        self::assertSame('market.add', $this->requestParameters()['method']);
    }

    public function testCommitsAMomentWithALinkToThePost(): void
    {
        $client = $this->client(new Response(body: '{"result":[{"status":"SUCCESS","id":"0_123"}]}'));
        self::assertSame('0_123', $client->commitPhotoMoment('photo', 'private-token', 'https://ok.ru/test'));
        $photos = json_decode($this->requestParameters()['photos'], true);
        self::assertSame('photo', $photos[0]['photo_id']);
        self::assertSame('https://ok.ru/test', $photos[0]['blocks'][0]['link']['href']);
    }

    public function testRejectsUnconfirmedProductClosure(): void
    {
        $client = $this->client(new Response(body: '{"success":false}'));
        $this->expectException(UnexpectedResponseException::class);
        $client->closeProduct('123');
    }

    public static function signatures(): iterable
    {
        yield 'application' => [
            RestCredentials::application('demo-key', 'app-secret'),
            '974b3d1d83bdeb61b07ca895baad4352',
            [],
        ];
        yield 'access token' => [
            RestCredentials::accessToken('demo-key', 'app-secret', 'access+token'),
            '951265b7ab56bb6b60938c8dfec63e14',
            ['access_token' => 'access+token'],
        ];
        yield 'session' => [
            RestCredentials::session('demo-key', 'session+key', 'session-secret'),
            '0ea2a189bec108d234899640e5a5666b',
            ['session_key' => 'session+key'],
        ];
    }

    #[DataProvider('signatures')]
    public function testSignsRawValuesBeforeEncoding(RestCredentials $credentials, string $sig, array $session): void
    {
        $client = $this->client(new Response(body: 'null'), $credentials);
        self::assertNull($client->call('example.read', [
            'payload' => '{"ok":true,"text":"да нет"}',
            'note' => 'Привет мир',
        ]));

        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.ok.ru/fb.do', (string) $request->getUri());
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString('note=%D0%9F', (string) $request->getBody());
        self::assertStringContainsString('%20', (string) $request->getBody());
        self::assertSame([
            'application_key' => 'demo-key',
            'format' => 'json',
            'method' => 'example.read',
            'note' => 'Привет мир',
            'payload' => '{"ok":true,"text":"да нет"}',
            'sig' => $sig,
            ...$session,
        ], $this->requestParameters());
    }

    public function testReadsPartialProfileWithLargeIdAndAdditionalFields(): void
    {
        $client = $this->client(new Response(body: '{"uid":18446744073709551615,"first_name":null,"future":[]}'));
        $profile = $client->getCurrentUser(['UID', 'FIRST_NAME']);

        self::assertSame('18446744073709551615', $profile->uid());
        self::assertSame(['uid' => '18446744073709551615', 'first_name' => null, 'future' => []], $profile->fields);
        self::assertSame('UID,FIRST_NAME', $this->requestParameters()['fields']);
        self::assertSame('users.getCurrentUser', $this->requestParameters()['method']);
    }

    public function testRejectsMissingSessionBeforeSending(): void
    {
        $client = $this->client(new Response(), RestCredentials::application('demo-key', 'app-secret'));

        try {
            $client->getCurrentUser();
            self::fail('Expected session validation to reject the request.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->history);
        }
    }

    public function testPostsUserTopicAndSignsAttachmentBeforeFormEncoding(): void
    {
        $client = $this->client(new Response(body: '18446744073709551615'));
        $media = [
            ['type' => 'text', 'text' => 'Привет + мир'],
            ['type' => 'link', 'url' => 'https://example.test/a?b=c'],
        ];

        self::assertSame('18446744073709551615', $client->postUserTopic($media, textLinkPreview: true));
        self::assertSame([
            'application_key' => 'demo-key',
            'attachment' => '{"media":[{"type":"text","text":"Привет + мир"},{"type":"link","url":"https://example.test/a?b=c"}]}',
            'format' => 'json',
            'method' => 'mediatopic.post',
            'text_link_preview' => 'true',
            'type' => 'USER',
            'sig' => 'f2aa944b8f9679453d1d6f8a406efd1f',
            'access_token' => 'access+token',
        ], $this->requestParameters());
    }

    public static function userTopicTypes(): iterable
    {
        yield 'status' => [UserTopicType::Status, 'USER_STATUS'];
        yield 'note' => [UserTopicType::Note, 'USER_NOTE'];
    }

    #[DataProvider('userTopicTypes')]
    public function testPostsTextWithExplicitUserIdWithoutSession(UserTopicType $type, string $expected): void
    {
        $client = $this->client(new Response(body: '"1234"'), RestCredentials::application('demo-key', 'app-secret'));

        self::assertSame('1234', $client->postUserText("Строка 1\nСтрока 2", $type, userId: '42'));
        $parameters = $this->requestParameters();
        self::assertSame('42', $parameters['uid']);
        self::assertSame($expected, $parameters['type']);
        self::assertSame(['media' => [['type' => 'text', 'text' => "Строка 1\nСтрока 2"]]], json_decode(
            $parameters['attachment'],
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        ));
        self::assertArrayNotHasKey('access_token', $parameters);
        self::assertArrayNotHasKey('text_link_preview', $parameters);
    }

    public function testRejectsInvalidMediaBeforePublishing(): void
    {
        $client = $this->client(new Response());
        foreach ([[], [['text' => 'missing type']], [['type' => 'text', 'text' => "\xFF"]]] as $media) {
            try {
                $client->postUserTopic($media);
                self::fail('Expected an invalid attachment to be rejected.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->history);
            }
        }
    }

    public function testPreparesUploadsAndPublishesPhotoTokens(): void
    {
        $url = 'https://iuup.okcdn.ru/uploadImage?sig=signed%2Bvalue';
        $uploadResponse = '{"photos":{"second":{"token":"token/2="},"first":{"token":"token+1="}}}';
        $client = $this->client([
            new Response(body: '{"upload_url":"' . $url . '","photo_ids":["first","second"],"ttl_ms":60000}'),
            static function (RequestInterface $request) use ($url, $uploadResponse): Response {
                self::assertSame('POST', $request->getMethod());
                self::assertSame($url, (string) $request->getUri());
                self::assertFalse($request->hasHeader('Authorization'));
                $contentType = $request->getHeaderLine('Content-Type');
                self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
                $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
                self::assertSame(
                    "--{$boundary}\r\n"
                    . "Content-Disposition: form-data; name=\"pic1\"; filename=\"pic1\"\r\n"
                    . "Content-Type: application/octet-stream\r\n\r\nfirst\0image\r\n"
                    . "--{$boundary}\r\n"
                    . "Content-Disposition: form-data; name=\"pic2\"; filename=\"pic2\"\r\n"
                    . "Content-Type: application/octet-stream\r\n\r\nsecond\r\n"
                    . "--{$boundary}--\r\n",
                    (string) $request->getBody(),
                );

                return new Response(body: $uploadResponse);
            },
            new Response(body: '"4321"'),
        ]);

        $upload = $client->getPhotoUploadUrl(count: 2, albumId: 'album-1');
        self::assertSame(['first', 'second'], $upload->photoIds);
        self::assertSame(60000, $upload->fields['ttl_ms']);
        $parameters = $this->requestParameters();
        self::assertSame('photosV2.getUploadUrl', $parameters['method']);
        self::assertSame('2', $parameters['count']);
        self::assertSame('album-1', $parameters['aid']);
        self::assertArrayNotHasKey('gid', $parameters);
        self::assertSame('access+token', $parameters['access_token']);
        $factory = new HttpFactory();
        $tokens = $client->uploadPhotos($upload, [$factory->createStream("first\0image"), $factory->createStream('second')]);
        self::assertSame(['token+1=', 'token/2='], $tokens);
        self::assertCount(2, $this->history);

        $media = [['type' => 'photo', 'list' => array_map(static fn (string $token): array => ['id' => $token], $tokens)]];
        self::assertSame('4321', $client->postUserTopic($media));
        self::assertCount(3, $this->history);
        self::assertSame('mediatopic.post', $this->requestParameters(2)['method']);
        self::assertSame(['media' => $media], json_decode($this->requestParameters(2)['attachment'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testPreparesAndUploadsGroupPhoto(): void
    {
        $url = 'https://iugp.okcdn.ru/uploadImage?sig=signed%2Bvalue';
        $client = $this->client([
            new Response(body: '{"upload_url":"' . $url . '","photo_ids":["first"]}'),
            new Response(body: '{"photos":{"first":{"token":"group-photo-token"}}}'),
        ]);

        $upload = $client->getPhotoUploadUrl(groupId: '12345');
        $parameters = $this->requestParameters();
        self::assertSame('photosV2.getUploadUrl', $parameters['method']);
        self::assertSame('12345', $parameters['gid']);
        self::assertSame(
            md5('application_key=demo-keycount=1format=jsongid=12345method=photosV2.getUploadUrl'
                . md5('access+tokenapp-secret')),
            $parameters['sig'],
        );

        $tokens = $client->uploadPhotos($upload, [(new HttpFactory())->createStream('image')]);
        self::assertSame(['group-photo-token'], $tokens);
        self::assertCount(2, $this->history);
        self::assertSame('POST', $this->history[1]['request']->getMethod());
        self::assertSame($url, (string) $this->history[1]['request']->getUri());
    }

    public static function invalidUploadPreparations(): iterable
    {
        $url = 'https://gup.mycdn.me/uploadImage?sig=private-signature';
        yield 'disallowed host' => [
            ['upload_url' => 'https://example.test:443/private-path?sig=private-signature'],
            'upload_url uses a disallowed host (scheme=https, host=example.test, port=443).',
        ];
        yield 'upload host subdomain' => [
            ['upload_url' => 'https://sub.iuup.okcdn.ru/uploadImage'],
            'upload_url uses a disallowed host (scheme=https, host=sub.iuup.okcdn.ru, port=default).',
        ];
        yield 'upload host over HTTP' => [
            ['upload_url' => 'http://iuup.okcdn.ru/uploadImage'],
            'upload_url requires HTTPS (scheme=http, host=iuup.okcdn.ru, port=default).',
        ];
        yield 'group upload host subdomain' => [
            ['upload_url' => 'https://sub.iugp.okcdn.ru/uploadImage'],
            'upload_url uses a disallowed host (scheme=https, host=sub.iugp.okcdn.ru, port=default).',
        ];
        yield 'wrong field type' => [
            ['upload_url' => $url, 'photo_ids' => (object) ['id' => 'private-id']],
            'photo_ids must be an array (type=object, received_count=unavailable, requested_count=2).',
        ];
        yield 'wrong count' => [
            ['upload_url' => $url, 'photo_ids' => ['private-id']],
            'photo_ids count mismatch (type=array, received_count=1, requested_count=2).',
        ];
        yield 'duplicate ID' => [
            ['upload_url' => $url, 'photo_ids' => ['private-id', 'private-id']],
            'photo_ids contains a duplicate ID (type=array, received_count=2, requested_count=2).',
        ];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidUploadPreparations')]
    public function testReportsUploadPreparationRejection(array $fields, string $reason): void
    {
        $client = $this->client(new Response(body: json_encode($fields, JSON_THROW_ON_ERROR)));

        try {
            $client->getPhotoUploadUrl(count: 2);
            self::fail('Expected the upload preparation to be rejected.');
        } catch (UnexpectedResponseException $exception) {
            self::assertSame('OK API returned an unexpected response. ' . $reason, $exception->getMessage());
            self::assertSame('photosV2.getUploadUrl', $exception->operation);
            self::assertSame(200, $exception->httpStatus);
        }
    }

    public function testRejectsInvalidUploadUrlBeforeSendingImage(): void
    {
        $client = $this->client(new Response());
        $this->expectException(InvalidArgumentException::class);
        $client->uploadPhotos(
            new PhotoUpload('https://gup.mycdn.me.example.test/uploadImage', ['first'], []),
            [(new HttpFactory())->createStream('image')],
        );
    }

    public function testRejectsIncompleteUploadResponse(): void
    {
        $client = $this->client(new Response(body: '{"photos":{"first":{"token":"token1"}}}'));
        $factory = new HttpFactory();
        $this->expectException(UnexpectedResponseException::class);
        $client->uploadPhotos(
            new PhotoUpload('https://gup.mycdn.me/uploadImage', ['first', 'second'], []),
            [$factory->createStream('first'), $factory->createStream('second')],
        );
    }

    public function testReportsUploadPreparationApiError(): void
    {
        $client = $this->client(new Response(body: '{"error_code":10}'));
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(10);
        $client->getPhotoUploadUrl();
    }

    public function testRejectsZeroAsPublishedTopicId(): void
    {
        $client = $this->client(new Response(body: '"0"'));
        $this->expectException(UnexpectedResponseException::class);
        $client->postUserText('Example');
    }

    public function testRejectsReservedParameters(): void
    {
        $client = $this->client(new Response());

        try {
            $client->call('example.read', ['access_token' => 'overridden']);
            self::fail('Expected reserved parameter validation to reject the request.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->history);
        }
    }

    public static function errorCodes(): iterable
    {
        yield 'expired session' => [102, [false, true, false]];
        yield 'invalid signature' => [104, [true, false, false]];
        yield 'permission denied' => [10, [false, false, true]];
        yield 'unknown error' => [9876, [false, false, false]];
    }

    #[DataProvider('errorCodes')]
    public function testReadsApiErrorFromSuccessfulResponse(int $code, array $expected): void
    {
        $client = $this->client(new Response(body: '{"error_code":' . $code . ',"error_field":"fields","error_data":"1"}'));

        try {
            $client->getCurrentUser();
            self::fail('Expected an OK API error.');
        } catch (ApiException $error) {
            self::assertSame($code, $error->okCode);
            self::assertSame(200, $error->httpStatus);
            self::assertSame('users.getCurrentUser', $error->operation);
            self::assertSame('fields', $error->errorField);
            self::assertSame('1', $error->errorData);
            self::assertSame($expected, [
                $error->isInvalidSignature(),
                $error->isSessionExpired(),
                $error->isPermissionDenied(),
            ]);
        }
    }

    public function testReadsInvocationErrorWithEmptyBody(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(104);
        $this->client(new Response(200, ['Invocation-Error' => '104']))->getCurrentUser();
    }

    public function testReportsFloodDelayAndRedactsErrorDetails(): void
    {
        $client = $this->client(new Response(429, ['Invocation-Error' => '8'], <<<'JSON'
{"error_data":{"wait_millis":"250","url":"https://host.invalid/file?sig=private","context":"access%2Btoken app-secret"}}
JSON
        ));

        try {
            $client->getCurrentUser();
            self::fail('Expected a flood error.');
        } catch (ApiException $error) {
            self::assertSame(429, $error->httpStatus);
            self::assertSame(8, $error->okCode);
            self::assertSame(250, $error->waitMillis);
            self::assertSame('[redacted]', $error->errorData->url);
            self::assertSame('[redacted] [redacted]', $error->errorData->context);
            self::assertCount(1, $this->history);
        }
    }

    public function testRejectsMalformedJson(): void
    {
        $this->expectException(UnexpectedResponseException::class);
        $this->client(new Response(body: '{invalid'))->getCurrentUser();
    }

    public function testRejectsArrayAsProfile(): void
    {
        $this->expectException(UnexpectedResponseException::class);
        $this->client(new Response(body: '[]'))->getCurrentUser();
    }

    public function testReportsHttpFailureWithoutApiError(): void
    {
        $this->expectException(HttpException::class);
        $this->client(new Response(502, body: '<html>Bad Gateway</html>'))->getCurrentUser();
    }

    public static function potentialWrites(): iterable
    {
        yield 'raw REST call' => [
            static fn (RestClient $client): mixed => $client->call('example.write', ['public' => false]),
            ['method' => 'example.write', 'public' => 'false'],
        ];
        yield 'user topic' => [
            static fn (RestClient $client): string => $client->postUserText('Example'),
            ['method' => 'mediatopic.post'],
        ];
    }

    #[DataProvider('potentialWrites')]
    public function testTransportFailureDoesNotRepeatPotentialWriteOrExposeRequest(Closure $write, array $parameters): void
    {
        $failure = static function (RequestInterface $request): ConnectException {
            return new ConnectException('Request contained access+token', $request);
        };
        $client = $this->client($failure);

        try {
            $write($client);
            self::fail('Expected a transport failure.');
        } catch (TransportException $error) {
            self::assertTrue($error->outcomeUnknown);
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('access+token', (string) $error);
            self::assertCount(1, $this->history);
            self::assertSame($parameters, array_intersect_key($this->requestParameters(), $parameters));
        }
    }

    /** @param Response|Closure|list<Response|Closure> $response */
    private function client(Response|Closure|array $response, ?RestCredentials $credentials = null): RestClient
    {
        $handler = HandlerStack::create(new MockHandler(is_array($response) ? $response : [$response]));
        $handler->push(Middleware::history($this->history));

        $factory = new HttpFactory();

        return new RestClient(
            $credentials ?? RestCredentials::accessToken('demo-key', 'app-secret', 'access+token'),
            new Client(['handler' => $handler]),
            $factory,
            $factory,
        );
    }

    private function requestParameters(int $index = 0): array
    {
        parse_str((string) $this->history[$index]['request']->getBody(), $parameters);

        return $parameters;
    }
}

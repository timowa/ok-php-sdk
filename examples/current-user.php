<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Timowae\OkSdk\Exception\SdkException;
use Timowae\OkSdk\RestClient;
use Timowae\OkSdk\RestCredentials;

require dirname(__DIR__) . '/vendor/autoload.php';

$key = getenv('OK_APPLICATION_KEY');
$secret = getenv('OK_APPLICATION_SECRET');
$token = getenv('OK_ACCESS_TOKEN');
if ($key === false || $key === '' || $secret === false || $secret === '' || $token === false || $token === '') {
    fwrite(STDERR, "Set OK_APPLICATION_KEY, OK_APPLICATION_SECRET and OK_ACCESS_TOKEN.\n");
    exit(2);
}

$factory = new HttpFactory();
$client = new RestClient(
    RestCredentials::accessToken($key, $secret, $token),
    new Client(['timeout' => 10]),
    $factory,
    $factory,
);

try {
    $profile = $client->getCurrentUser(['UID', 'FIRST_NAME', 'LAST_NAME']);
    echo json_encode($profile->fields, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
} catch (SdkException $exception) {
    fwrite(STDERR, $exception->operation . ' — ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

# PHP SDK для Одноклассников

SDK читает профиль пользователя и публикует медиатопики на его странице. Пакет требует PHP 8.3 или новее в линейке 8.x и принимает транспорт PSR-18 и фабрики PSR-17. Пример использует Guzzle.

## Запуск из рабочей копии

```bash
composer install
php examples/current-user.php
```

Перед запуском передайте процессу `OK_APPLICATION_KEY`, `OK_APPLICATION_SECRET` и `OK_ACCESS_TOKEN` через окружение. Нужен действующий пользовательский токен для REST API ОК. Запрашивайте `EMAIL` только если приложению выдано право `GET_EMAIL`. [Описание метода](https://apiok.ru/dev/methods/rest/users/users.getCurrentUser)

## Подключение в другом проекте

До публикации подключите рабочую копию через репозиторий Composer типа `path`. Если в проекте-потребителе ещё нет `composer.json`, выполните `composer init`. Затем укажите путь к SDK.

```bash
composer config repositories.ok-php-sdk path /path/to/ok-php-sdk
composer require 'timowae/ok-php-sdk:@dev' 'guzzlehttp/guzzle:^7.9'
```

```php
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Timowae\OkSdk\RestClient;
use Timowae\OkSdk\RestCredentials;

$factory = new HttpFactory();
$ok = new RestClient(
    RestCredentials::accessToken($applicationKey, $applicationSecret, $accessToken),
    new Client(['timeout' => 10]),
    $factory,
    $factory,
);
$profile = $ok->getCurrentUser(['UID', 'FIRST_NAME', 'LAST_NAME']);

echo $profile->uid() ?? '';
```

`UserProfile::$fields` содержит полученные поля, включая неизвестные SDK поля. Используйте `array_key_exists()`, если важно отличить отсутствующее поле от `null`. Вложенные JSON-объекты представлены как `stdClass`, списки остаются массивами. Целые числа за пределами `PHP_INT_MAX` декодируются как строки.

`RestCredentials::application()` предназначен для вызовов без сессии, `RestCredentials::session()` принимает уже доверенные `session_key` и `session_secret_key`. Для остальных REST-методов есть `RestClient::call($method, $parameters)`. Формат списков и JSON задаёт документация конкретного метода. Передавайте такие параметры готовыми строками. Метод принимает также строки, целые числа и логические значения. [Общие параметры и подпись REST](https://apiok.ru/dev/methods/)

## Авторизация

### OAuth для сайта

Включите серверную OAuth-авторизацию в настройках приложения ОК и зарегистрируйте URL обработчика. SDK использует серверный поток OAuth для ОК, опубликованный в документации VK ID. Этот поток получает токен для REST ОК. Спецификация потока не содержит параметров PKCE. [Серверная OAuth-авторизация в ОК](https://id.vk.com/about/business/go/docs/ru/vkid/latest/oauth/oauth-ok/server)

Создайте клиент на сервере. Передавайте один и тот же зарегистрированный `redirectUri` при формировании ссылки и при обмене кода.

```php
use Timowae\OkSdk\Auth\OAuthClient;

$http = new Client(['timeout' => 10]);
$factory = new HttpFactory();
$oauth = new OAuthClient(
    $applicationId,
    $applicationKey,
    $applicationSecret,
    'https://app.example/oauth/ok/callback',
    $http,
    $factory,
);
```

В обработчике начала входа создайте `state` и сохраните его в серверной сессии браузера.

```php
session_start();
$state = OAuthClient::createState();
$_SESSION['ok_oauth_state'] = $state;
header('Location: ' . $oauth->authorizationUrl($state, ['VALUABLE_ACCESS']), true, 302);
exit;
```

В обработчике обратного вызова извлеките и удалите одноразовый `state` до обмена кода. `exchangeCallback()` сверит его со значением из запроса. Код действителен две минуты. При отказе ОК может вернуть ошибку во фрагменте URL. Браузер может показать её пользователю или предложить начать вход заново. Фрагмент URL в запрос PHP не передаётся.

```php
session_start();
$state = $_SESSION['ok_oauth_state'] ?? '';
unset($_SESSION['ok_oauth_state']);
session_write_close();

$tokens = $oauth->exchangeCallback($_GET, $state);
$ok = new RestClient($oauth->restCredentials($tokens), $http, $factory, $factory);
$profile = $ok->getCurrentUser(['UID']);
```

Храните токены на сервере. Используйте `refresh($refreshToken)` для получения нового токена и сохраняйте возвращённый `refreshToken()` вместе с ним. Если ОК не прислал замену, SDK вернёт исходный refresh token. При истёкшем или отозванном refresh token начните вход заново. По протоколу ОК POST на `oauth/token.do` содержит секретные параметры в URL. Отключите запись URL этих запросов в журналах HTTP-транспорта. [Обмен и обновление токенов](https://id.vk.com/about/business/go/docs/ru/vkid/latest/oauth/oauth-ok/server)

### Запуск в iframe ОК

Передайте входные GET-параметры в `EmbeddedAuth::authenticate()`. Метод проверяет `auth_sig` и ключ приложения, затем проверяет сессию запросом `users.getCurrentUser` и сверяет UID. Для HTTP-запроса используется фиксированный адрес REST API ОК. [Параметры запуска приложения](https://apiok.ru/dev/app/)

```php
use Timowae\OkSdk\Auth\EmbeddedAuth;

$launch = new EmbeddedAuth($applicationKey, $applicationSecret, $http, $factory, $factory);
$session = $launch->authenticate($_GET);
$ok = new RestClient($session->credentials, $http, $factory, $factory);
```

`RestClient::touchSession()` возвращает `bool` и требует пользовательскую сессию и право `VALUABLE_ACCESS`. ОК ограничивает этот вызов десятью запросами в месяц на пользователя. [Описание метода](https://apiok.ru/dev/methods/rest/auth/auth.touchSession)

## Публикация на странице пользователя

`postUserText()` публикует текст. `postUserTopic()` принимает список блоков `media` в формате ОК, например текст, ссылку, фото или опрос. Оба метода возвращают ID медиатопика строкой.

```php
$topicId = $ok->postUserText('Привет!');

$topicId = $ok->postUserTopic([
    ['type' => 'text', 'text' => 'Документация API ОК'],
    ['type' => 'link', 'url' => 'https://apiok.ru/'],
]);
```

Для внешнего приложения нужна пользовательская сессия. Приложения, которым ОК разрешает вызов без сессии, передают `userId`. Для установки статуса используйте `UserTopicType::Status` с правом `SET_STATUS`, для заметки используйте `UserTopicType::Note` с правом `PUBLISH_NOTE`. Для вложения видео нужно право `VIDEO_CONTENT`. Параметр `textLinkPreview: true` включает предпросмотр ссылки из текстового блока с ограничениями ОК. [Контракт mediatopic.post](https://apiok.ru/dev/methods/rest/mediatopic/mediatopic.post)

### Публикация с новым фото

Для загрузки и публикации фото нужно право `PHOTO_CONTENT`. Сначала получите URL, затем передайте в `uploadPhotos()` по одному потоку на каждый запрошенный ID. URL и данные о сроке его действия возвращает ОК. Токены из ответа загрузки передаются в блок `photo` как `id`. [Получение URL](https://apiok.ru/dev/methods/rest/photosV2/photosV2.getUploadUrl) · [Пример загрузки ОК](https://apiok.ru/dev/examples/photo_upload)

```php
$upload = $ok->getPhotoUploadUrl();
$image = $factory->createStreamFromFile('/path/to/photo.jpg', 'rb');
try {
    [$token] = $ok->uploadPhotos($upload, [$image]);
} finally {
    $image->close();
}

$topicId = $ok->postUserTopic([
    ['type' => 'text', 'text' => 'Фото дня'],
    ['type' => 'photo', 'list' => [['id' => $token]]],
]);
```

Каждый шаг выполняется отдельным запросом. При отказе ОК на этапе публикации сохраните токены и используйте их с исправленным запросом, пока они действительны. Если при публикации получен `TransportException` с `outcomeUnknown = true`, сначала проверьте, появился ли пост, чтобы избежать дубля.

## Ошибки

- `TransportException` обозначает сбой транспорта. Если `outcomeUnknown` равно `true`, запрос мог изменить состояние на стороне ОК.
- `HttpException` содержит HTTP-статус ответа без распознанного кода ОК.
- `UnexpectedResponseException` обозначает неожиданный ответ, например повреждённый JSON.
- `AuthenticationException` содержит безопасный код причины `reason` при отказе OAuth или проверке iframe. Для ответа OAuth также доступен `httpStatus`.
- `ApiException` содержит код ОК, HTTP-статус, имя операции и доступные детали. Методы `isInvalidSignature()`, `isSessionExpired()` и `isPermissionDenied()` различают частые причины. Для `FLOOD_BLOCKED` поле `waitMillis` содержит рекомендованную задержку, если ОК её передал. SDK отправляет один запрос на вызов. [Коды ошибок](https://apiok.ru/dev/errors) · [Ограничения](https://apiok.ru/dev/limits)

## Проверки

```bash
composer test
composer analyse
```

Контрактные тесты подменяют транспорт и проверяют отправляемый HTTP-запрос. Интеграционную проверку профиля можно выполнить через `examples/current-user.php` с действующей сессией. Статус операций ведётся в [реестре](API-REGISTRY.md).

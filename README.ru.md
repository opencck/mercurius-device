# mercurius-device

[English](README.md) | **Русский** | [中文](README.cn.md)

Серверная сторона протокола устройств [Меркуриуса (Меркурия)](https://github.com/opencck/mercurius) для AMPHP v3. Устройство —
машина с клиентом [mercurius-connect](https://github.com/opencck/mercurius-connect), позже клиент для рабочего
стола — опознаётся по ключу ECDSA P-256. После рукопожатия, доказывающего оба ключа, один WebSocket несёт JSON-RPC
в обе стороны и двоичные кадры потоков, у каждого потока — своё кредитное окно.

- `DeviceKey` — ключи P-256, подписи DER в base64, отпечатки `SHA256:`.
- `Handshake`, `Hello`, `LinkParams` — разобрать `hello` устройства, отправить подписанный вызов, проверить ответ.
- `Frame`, `FrameCodec` — двоичные кадры с проверкой каждого поля.
- `Session`, `Stream`, `Transport` — запросы и уведомления в обе стороны, потоки с окнами; управление идёт раньше
  данных, поэтому застрявший поток не задерживает запрос.

Компонент зависит только от `amphp/amp` и `ext-openssl`; приложение оборачивает свой WebSocket в `Transport`.

Формат протокола описан один раз — в [BRIEF.md клиента](https://github.com/opencck/mercurius-connect/blob/master/BRIEF.md);
компонент проверяется на тех же образцах кадров и векторах рукопожатия, что и клиент на Go.

## Использование

```php
$pending = Handshake::challenge($helloJson, $serverKey, Handshake::audience($url), new LinkParams());
// отправить $pending->json, прочитать ответ
if (!Handshake::verifyAuth($authJson, $pending, $serverKey->fingerprint(), Handshake::audience($url))) { /* отказ */ }
$session = new Session($transport, new LinkParams(), fn(string $method, mixed $params, Session $s): mixed => throw new MethodNotFound());
\Amp\async($session->run(...));
$result = $session->request('ping', []);
```

## Проверки

```
composer install
composer check   # PHPUnit, PHPStan max, Psalm уровня 1
```

## Лицензия

MIT

# mercurius-device

**English** | [Русский](README.ru.md) | [中文](README.cn.md)

The server side of the [Mercurius](https://github.com/opencck/mercurius) device protocol for AMPHP v3. A device —
a machine running the connect client [mercurius-connect](https://github.com/opencck/mercurius-connect), later the desktop
client — is known by its ECDSA P-256 key. After a handshake that proves both keys, one WebSocket carries JSON-RPC
both ways and binary frames of streams, each stream with its own credit window.

- `DeviceKey` — P-256 keys, DER signatures in base64, `SHA256:` fingerprints.
- `Handshake`, `Hello`, `LinkParams` — read a device's hello, send the signed challenge, check the answer.
- `Frame`, `FrameCodec` — binary frames, every field checked.
- `Session`, `Stream`, `Transport` — requests and notifications both ways, streams with windows; control goes before
  data, so a stuck stream never delays a request.

The package depends only on `amphp/amp` and `ext-openssl`; the application wraps its WebSocket in `Transport`.

The wire format is described once, in the [client's BRIEF.md](https://github.com/opencck/mercurius-connect/blob/master/BRIEF.md)
(in Russian); this package is checked against the same frame samples and handshake vectors as the Go client.

## Use

```php
$pending = Handshake::challenge($helloJson, $serverKey, Handshake::audience($url), new LinkParams());
// send $pending->json, read the answer
if (!Handshake::verifyAuth($authJson, $pending, $serverKey->fingerprint(), Handshake::audience($url))) { /* deny */ }
$session = new Session($transport, new LinkParams(), fn(string $method, mixed $params, Session $s): mixed => throw new MethodNotFound());
\Amp\async($session->run(...));
$result = $session->request('ping', []);
```

## Checks

```
composer install
composer check   # PHPUnit, PHPStan max, Psalm level 1
```

## License

MIT

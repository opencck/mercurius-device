# mercurius-device

[English](README.md) | [Русский](README.ru.md) | **中文**

> 本文由模型翻译，尚未经人工审校；如有出入，以英文版为准。

[Mercurius](https://github.com/opencck/mercurius) 设备协议在 AMPHP v3 上的服务器端。设备——运行
[mercurius-connect](https://github.com/opencck/mercurius-connect) 的已连接机器，以后还有桌面客户端——通过其 ECDSA P-256
密钥识别。在证明双方密钥的握手之后，一个 WebSocket 双向承载 JSON-RPC 和流的二进制帧，每个流都有自己的信用窗口。

- `DeviceKey` —— P-256 密钥、base64 编码的 DER 签名、`SHA256:` 指纹。
- `Handshake`、`Hello`、`LinkParams` —— 解析设备的 hello，发送带签名的质询，校验应答。
- `Frame`、`FrameCodec` —— 二进制帧，逐字段校验。
- `Session`、`Stream`、`Transport` —— 双向请求与通知、带窗口的流；控制消息先于数据发送，因此卡住的流不会拖延请求。

本包只依赖 `amphp/amp` 和 `ext-openssl`；应用把自己的 WebSocket 包装为 `Transport`。

线路格式只在 [客户端的 BRIEF.md](https://github.com/opencck/mercurius-connect/blob/master/BRIEF.md)（俄文）中描述一次；本包使用与 Go
客户端相同的帧样例和握手向量进行校验。

## 用法

```php
$pending = Handshake::challenge($helloJson, $serverKey, Handshake::audience($url), new LinkParams());
// 发送 $pending->json，读取应答
if (!Handshake::verifyAuth($authJson, $pending, $serverKey->fingerprint(), Handshake::audience($url))) { /* 拒绝 */ }
$session = new Session($transport, new LinkParams(), fn(string $method, mixed $params, Session $s): mixed => throw new MethodNotFound());
\Amp\async($session->run(...));
$result = $session->request('ping', []);
```

## 检查

```
composer install
composer check   # PHPUnit、PHPStan max、Psalm 1 级
```

## 许可证

MIT

<?php

declare(strict_types=1);

namespace Mercurius\Device\Test;

use Mercurius\Device\DeviceKey;
use Mercurius\Device\Handshake;
use Mercurius\Device\Hello;
use Mercurius\Device\LinkParams;
use Mercurius\Device\ProtocolError;
use PHPUnit\Framework\TestCase;

/**
 * The server side of the handshake: what a hello must hold, what the challenge proves, which signature passes.
 */
final class HandshakeTest extends TestCase {
    private const AUDIENCE = 'https://agent.example';

    private static ?DeviceKey $client = null;
    private static ?DeviceKey $server = null;

    private static function client(): DeviceKey {
        return self::$client ??= DeviceKey::generate();
    }

    private static function server(): DeviceKey {
        return self::$server ??= DeviceKey::generate();
    }

    /** @param array<string, mixed> $override */
    private static function hello(array $override = []): string {
        return json_encode($override + [
            'type' => 'hello',
            'protocol' => ['min' => 1, 'max' => 1],
            'client' => 'mercurius-connect/test',
            'role' => 'machine',
            'key' => self::client()->publicKey,
            'nonce' => base64_encode(random_bytes(32)),
            'info' => ['os' => 'linux', 'arch' => 'amd64', 'host' => 'box', 'user' => 'me'],
            'capabilities' => ['exec'],
        ], JSON_THROW_ON_ERROR);
    }

    public function testHelloIsRead(): void {
        $h = Hello::fromJson(self::hello(['enroll' => 'CODE']));
        self::assertSame('machine', $h->role);
        self::assertSame(self::client()->fingerprint(), $h->fingerprint);
        self::assertSame('CODE', $h->enroll);
        self::assertSame(['exec'], $h->capabilities);
        self::assertSame('linux', $h->info['os']);
    }

    public function testTheCapabilitiesOfMercuriusConnectAreRead(): void {
        // what mercurius-connect sends: a shell per entry (exec:<shell>), then files, screen, net
        $caps = ['exec:bash', 'exec:pwsh', 'exec:cmd', 'files', 'screen', 'net'];
        self::assertSame($caps, Hello::fromJson(self::hello(['capabilities' => $caps]))->capabilities);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badHellos(): iterable {
        yield 'not json' => ['{', 'json'];
        yield 'not hello' => [self::hello(['type' => 'auth']), 'type'];
        yield 'no key' => [self::hello(['key' => '']), 'key'];
        yield 'rsa key' => [self::hello(['key' => (string) file_get_contents(__DIR__ . '/Fixtures/rsa-public.pem')]), 'key'];
        yield 'short nonce' => [self::hello(['nonce' => base64_encode('short')]), 'nonce'];
        yield 'unknown role' => [self::hello(['role' => 'admin']), 'role'];
        yield 'no common version' => [self::hello(['protocol' => ['min' => 2, 'max' => 3]]), 'version'];
        yield 'too big' => [self::hello(['client' => str_repeat('x', Handshake::MAX_MESSAGE)]), 'too_big'];
        yield 'json-rpc before the handshake' => ['{"jsonrpc":"2.0","id":1,"method":"exec","params":{}}', 'type'];
        yield 'too many capabilities' => [self::hello(['capabilities' => array_fill(0, 40, 'x')]), 'capabilities'];
        yield 'capability with a space' => [self::hello(['capabilities' => ['exec: bash']]), 'capabilities'];
        yield 'capability starting with a colon' => [self::hello(['capabilities' => [':exec']]), 'capabilities'];
    }

    /** @dataProvider badHellos */
    public function testBadHello(string $json, string $reason): void {
        try {
            Hello::fromJson($json);
            self::fail('accepted');
        } catch (ProtocolError $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testChallengeProvesTheServerKey(): void {
        $pending = Handshake::challenge(self::hello(), self::server(), self::AUDIENCE, new LinkParams());
        $ch = json_decode($pending->json, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($ch);
        self::assertSame('challenge', $ch['type']);
        self::assertSame(1, $ch['protocol']);
        self::assertSame(['ping' => 25, 'pong' => 10, 'frame' => 32768, 'window' => 262144, 'streams' => 16], $ch['policy']);
        self::assertSame($pending->nonce, $ch['nonce']);
        $data = Handshake::serverData(self::AUDIENCE, $pending->hello->nonce, $pending->nonce, self::client()->fingerprint());
        self::assertIsString($ch['signature']);
        self::assertTrue(DeviceKey::verify(self::server()->publicKey, $data, $ch['signature']));
    }

    public function testAuth(): void {
        $pending = Handshake::challenge(self::hello(), self::server(), self::AUDIENCE, new LinkParams());
        $data = Handshake::clientData(self::AUDIENCE, $pending->nonce, $pending->hello->nonce, self::server()->fingerprint());
        $auth = json_encode(['type' => 'auth', 'signature' => self::client()->sign($data)], JSON_THROW_ON_ERROR);
        self::assertTrue(Handshake::verifyAuth($auth, $pending, self::server()->fingerprint(), self::AUDIENCE));
        self::assertFalse(Handshake::verifyAuth($auth, $pending, self::server()->fingerprint(), 'https://other.example'));
        self::assertFalse(Handshake::verifyAuth('{"type":"auth"}', $pending, self::server()->fingerprint(), self::AUDIENCE));
        self::assertFalse(Handshake::verifyAuth(str_repeat(' ', Handshake::MAX_MESSAGE + 1), $pending, self::server()->fingerprint(), self::AUDIENCE));
    }

    public function testAuthOfAnEarlierConnectionDoesNotPass(): void {
        $hello = self::hello();
        $first = Handshake::challenge($hello, self::server(), self::AUDIENCE, new LinkParams());
        $data = Handshake::clientData(self::AUDIENCE, $first->nonce, $first->hello->nonce, self::server()->fingerprint());
        $auth = json_encode(['type' => 'auth', 'signature' => self::client()->sign($data)], JSON_THROW_ON_ERROR);
        $second = Handshake::challenge($hello, self::server(), self::AUDIENCE, new LinkParams());
        self::assertNotSame($first->nonce, $second->nonce);
        self::assertFalse(Handshake::verifyAuth($auth, $second, self::server()->fingerprint(), self::AUDIENCE));
    }

    public function testReadyCarriesTheReleaseWhenGiven(): void {
        $ready = json_decode(Handshake::ready('7', 'box', 'active', ['version' => 'v1.2.0', 'sha256' => str_repeat('a', 64)]), true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($ready);
        self::assertSame(['version' => 'v1.2.0', 'sha256' => str_repeat('a', 64)], $ready['release']);
        $none = json_decode(Handshake::ready('7', 'box'), true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($none);
        self::assertArrayNotHasKey('release', $none);
    }

    public function testReadyCarriesTheStatus(): void {
        self::assertSame(['type' => 'ready', 'device' => '7', 'name' => 'box', 'status' => 'pending'], json_decode(Handshake::ready('7', 'box', 'pending'), true, 4, JSON_THROW_ON_ERROR));
        $default = json_decode(Handshake::ready('7', 'box'), true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($default);
        self::assertSame('active', $default['status'] ?? null);
    }
}

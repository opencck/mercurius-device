<?php

declare(strict_types=1);

namespace Mercurius\Device\Test;

use Mercurius\Device\DeviceKey;
use Mercurius\Device\Handshake;
use PHPUnit\Framework\TestCase;

/**
 * The handshake vectors of the Go client: the same strings, fingerprints and signatures on both sides.
 */
final class HandshakeVectorsTest extends TestCase {
    /** @var array<string, mixed> */
    private array $v;

    protected function setUp(): void {
        $v = json_decode((string) file_get_contents(__DIR__ . '/Fixtures/handshake.json'), true, 16, JSON_THROW_ON_ERROR);
        assert(is_array($v));
        /** @var array<string, mixed> $v */
        $this->v = $v;
    }

    private function s(string $key): string {
        $value = $this->v[$key];
        assert(is_string($value));
        return $value;
    }

    public function testAudiences(): void {
        $audiences = $this->v['audiences'];
        self::assertIsArray($audiences);
        foreach ($audiences as $in => $want) {
            self::assertIsString($want);
            self::assertSame($want, Handshake::audience((string) $in), (string) $in);
        }
        self::assertSame('', Handshake::audience('no host'));
    }

    public function testFingerprints(): void {
        self::assertSame($this->s('client_fingerprint'), DeviceKey::fingerprintOf($this->s('client_public')));
        self::assertSame($this->s('server_fingerprint'), DeviceKey::fingerprintOf($this->s('server_public')));
        self::assertSame($this->s('server_fingerprint'), DeviceKey::fromPem($this->s('server_private_test_only'))->fingerprint());
    }

    public function testSignedStrings(): void {
        self::assertSame($this->s('server_data'), Handshake::serverData($this->s('audience'), $this->s('client_nonce'), $this->s('server_nonce'), $this->s('client_fingerprint')));
        self::assertSame($this->s('client_data'), Handshake::clientData($this->s('audience'), $this->s('server_nonce'), $this->s('client_nonce'), $this->s('server_fingerprint')));
    }

    public function testGoSignaturesVerify(): void {
        self::assertTrue(DeviceKey::verify($this->s('server_public'), $this->s('server_data'), $this->s('server_signature')));
        self::assertTrue(DeviceKey::verify($this->s('client_public'), $this->s('client_data'), $this->s('client_signature')));
        self::assertFalse(DeviceKey::verify($this->s('client_public'), $this->s('client_data') . 'x', $this->s('client_signature')));
        self::assertFalse(DeviceKey::verify($this->s('server_public'), $this->s('client_data'), $this->s('client_signature')));
    }

    public function testPhpSignatureOfTheServerKey(): void {
        $server = DeviceKey::fromPem($this->s('server_private_test_only'));
        $sig = $server->sign($this->s('server_data'));
        self::assertTrue(DeviceKey::verify($this->s('server_public'), $this->s('server_data'), $sig));
    }
}

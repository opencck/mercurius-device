<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * The server side of the handshake. The server proves its key first — over the device's random number, its own
 * and the device's fingerprint — and the device then signs the server's number. Both signed strings name the
 * server's address, so an answer given to one server is no good at another; the server's number is new on every
 * connection, so an old answer is no good either.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства
 */
final class Handshake {
    public const SUBPROTOCOL = 'mercurius-device.1';
    public const VERSION = 1;
    /** A message before "ready": nobody is known yet, so nobody gets room. */
    public const MAX_MESSAGE = 262144;

    /**
     * The address in one spelling: ws and wss are http and https, the host in lower case, a port only when it is
     * not the default. The same rule as AgentIdentity::audience of opencck/mercurius-peer and the Go client.
     */
    public static function audience(string $url): string {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['host'])) {
            return '';
        }
        $scheme = match (strtolower($parts['scheme'] ?? 'https')) {
            'ws', 'http' => 'http',
            default => 'https',
        };
        $port = $parts['port'] ?? null;
        $default = $scheme === 'http' ? 80 : 443;
        return $scheme . '://' . strtolower($parts['host']) . ($port === null || $port === $default ? '' : ':' . $port);
    }

    public static function serverData(string $audience, string $clientNonce, string $serverNonce, string $clientFingerprint): string {
        return implode("\n", ['mercurius-device-server', $audience, $clientNonce, $serverNonce, $clientFingerprint]);
    }

    public static function clientData(string $audience, string $serverNonce, string $clientNonce, string $serverFingerprint): string {
        return implode("\n", ['mercurius-device-client', $audience, $serverNonce, $clientNonce, $serverFingerprint]);
    }

    /**
     * Reads the hello and makes the challenge for it.
     *
     * @throws ProtocolError a hello that does not hold
     */
    public static function challenge(string $helloJson, DeviceKey $server, string $audience, LinkParams $policy): Pending {
        $hello = Hello::fromJson($helloJson);
        $nonce = base64_encode(random_bytes(32));
        $json = json_encode([
            'type' => 'challenge',
            'protocol' => self::VERSION,
            'key' => $server->publicKey,
            'nonce' => $nonce,
            'signature' => $server->sign(self::serverData($audience, $hello->nonce, $nonce, $hello->fingerprint)),
            'policy' => $policy->toArray(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return new Pending($hello, $json, $nonce);
    }

    /** Whether the device signed this connection's number with the key of its hello. */
    public static function verifyAuth(string $authJson, Pending $pending, string $serverFingerprint, string $audience): bool {
        if (strlen($authJson) > self::MAX_MESSAGE) {
            return false;
        }
        try {
            /** @var mixed $m */
            $m = json_decode($authJson, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        $signature = is_array($m) && ($m['type'] ?? null) === 'auth' ? ($m['signature'] ?? null) : null;
        if (!is_string($signature)) {
            return false;
        }
        return DeviceKey::verify($pending->hello->key, self::clientData($audience, $pending->nonce, $pending->hello->nonce, $serverFingerprint), $signature);
    }

    /** The answer that ends a handshake that passed; status "pending" — the device waits for the owner's decision. */
    /**
     * @param array{version: string, sha256: string}|null $release the client version the server expects for this machine
     *        and the SHA-256 of its binary: the client offers `update`; older clients skip the field
     */
    public static function ready(string $device, string $name, string $status = 'active', ?array $release = null): string {
        $ready = ['type' => 'ready', 'device' => $device, 'name' => $name, 'status' => $status];
        if ($release !== null) {
            $ready['release'] = $release;
        }
        return json_encode($ready, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** The answer that ends one that did not; the connection then closes with 4001. */
    public static function denied(string $code, string $message): string {
        return json_encode(['type' => 'denied', 'code' => $code, 'message' => $message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}

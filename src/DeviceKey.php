<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * An ECDSA P-256 key: of a device (made on the device, here only its public part) or of the server, which signs
 * its side of every handshake. Signatures are DER in base64 over SHA-256 — what Go's ecdsa.SignASN1 makes.
 *
 * The same crypto as AgentIdentity of opencck/mercurius-peer; this package does not depend on it, so the code is
 * repeated here with its own signed strings (Handshake).
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства
 */
final class DeviceKey {
    private function __construct(
        private readonly \OpenSSLAsymmetricKey $private,
        public readonly string $publicKey,
        #[\SensitiveParameter] private readonly string $pem,
    ) {}

    /** The private key in PEM, for the application to keep in its vault. */
    public function privatePem(): string {
        return $this->pem;
    }

    public static function fromPem(#[\SensitiveParameter] string $pem): self {
        $key = openssl_pkey_get_private($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $public = $details === false ? null : ($details['key'] ?? null);
        if ($key === false || !is_string($public) || self::fingerprintOf($public) === null) {
            throw new \DomainException('not a P-256 private key');
        }
        return new self($key, $public, $pem);
    }

    public static function generate(): self {
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $env = getenv('OPENSSL_CONF');
        // where OpenSSL finds no config of its own (PHP on Windows), the one next to PHP is used
        $configs = array_filter([is_string($env) ? $env : null, dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf'], static fn(?string $f): bool => $f !== null && is_file($f));
        foreach ([null, ...$configs] as $config) {
            $key = openssl_pkey_new($config === null ? $options : $options + ['config' => $config]);
            $pem = '';
            if ($key !== false && openssl_pkey_export($key, $pem, null, $config === null ? null : ['config' => $config]) && self::string($pem) !== '') {
                return self::fromPem(self::string($pem));
            }
        }
        throw new \DomainException('could not make a P-256 key');
    }

    public function fingerprint(): string {
        return self::fingerprintOf($this->publicKey) ?? throw new \DomainException('not a P-256 key');
    }

    /** base64 of the DER signature */
    public function sign(string $data): string {
        $signature = '';
        if (!openssl_sign($data, $signature, $this->private, OPENSSL_ALGO_SHA256) || self::string($signature) === '') {
            throw new \DomainException('could not sign');
        }
        return base64_encode(self::string($signature));
    }

    public static function verify(string $publicKey, string $data, string $signature): bool {
        if (self::fingerprintOf($publicKey) === null) {
            return false;
        }
        $key = openssl_pkey_get_public($publicKey);
        $raw = base64_decode($signature, true);
        return $key !== false && $raw !== false && $raw !== '' && openssl_verify($data, $raw, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** "SHA256:" and the hex of the DER public key; null when it is not a P-256 key. */
    public static function fingerprintOf(string $publicKey): ?string {
        if ($publicKey === '') {
            return null;
        }
        $key = @openssl_pkey_get_public($publicKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false) {
            return null;
        }
        $ec = $details['ec'] ?? null;
        $pem = $details['key'] ?? null;
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || !is_array($ec) || ($ec['curve_name'] ?? null) !== 'prime256v1' || !is_string($pem)) {
            return null;
        }
        $der = base64_decode(preg_replace('~-----[^-]+-----|\s+~', '', $pem) ?? '', true);
        return $der === false ? null : 'SHA256:' . hash('sha256', $der);
    }

    /** An output of OpenSSL by reference: the analysers type it differently. */
    private static function string(mixed $value): string {
        return is_string($value) ? $value : '';
    }
}

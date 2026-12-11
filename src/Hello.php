<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * The first message of a device, checked field by field before anything else: nobody is known yet, so nothing is
 * taken on trust and nothing is large.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства
 * spec: brief/connections.md#рабочий-каталог-машины — `dir` and `projects`: the folders the client names, words of the
 *       device for showing and for a default; what is allowed, the client decides
 */
final class Hello {
    public const ROLES = ['machine', 'chat'];
    private const MAX_CAPABILITIES = 16;
    /** project folders a client names at most */
    public const MAX_PROJECTS = 100;
    /** bytes of one path */
    public const MAX_PATH = 1024;

    /**
     * @param array{os: string, arch: string, host: string, user: string} $info
     * @param list<string> $capabilities
     * @param array<int, string> $projects project id → the project folder on the machine
     */
    private function __construct(
        public readonly string $role,
        public readonly string $key,
        public readonly string $fingerprint,
        public readonly string $nonce,
        public readonly string $client,
        public readonly array $info,
        public readonly array $capabilities,
        public readonly ?string $enroll,
        /** the machine working folder; null — the client named none */
        public readonly ?string $dir = null,
        public readonly array $projects = [],
    ) {}

    /** @throws ProtocolError */
    public static function fromJson(string $json): self {
        if (strlen($json) > Handshake::MAX_MESSAGE) {
            throw new ProtocolError('too_big');
        }
        try {
            /** @var mixed $m */
            $m = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ProtocolError('json');
        }
        if (!is_array($m) || ($m['type'] ?? null) !== 'hello') {
            throw new ProtocolError('type');
        }
        $p = $m['protocol'] ?? null;
        if (!is_array($p) || !is_int($p['min'] ?? null) || !is_int($p['max'] ?? null) || $p['min'] > Handshake::VERSION || $p['max'] < Handshake::VERSION) {
            throw new ProtocolError('version');
        }
        $role = $m['role'] ?? null;
        if (!is_string($role) || !in_array($role, self::ROLES, true)) {
            throw new ProtocolError('role');
        }
        $key = $m['key'] ?? null;
        $fingerprint = is_string($key) ? DeviceKey::fingerprintOf($key) : null;
        if (!is_string($key) || $fingerprint === null) {
            throw new ProtocolError('key');
        }
        $nonce = $m['nonce'] ?? null;
        $raw = is_string($nonce) ? base64_decode($nonce, true) : false;
        if (!is_string($nonce) || $raw === false || strlen($raw) !== 32) {
            throw new ProtocolError('nonce');
        }
        /** @var mixed $info */
        $info = $m['info'] ?? null;
        if (!is_array($info)) {
            $info = [];
        }
        $text = static fn(mixed $v, int $max): string => is_string($v) ? mb_substr($v, 0, $max) : '';
        $caps = $m['capabilities'] ?? [];
        if (!is_array($caps) || count($caps) > self::MAX_CAPABILITIES || !array_is_list($caps)) {
            throw new ProtocolError('capabilities');
        }
        $capabilities = [];
        foreach ($caps as $c) {
            // names like exec:bash — a kind and its variant (what mercurius-connect sends for each shell)
            if (!is_string($c) || preg_match('/^[a-z][a-z0-9_.:-]{0,31}$/', $c) !== 1) {
                throw new ProtocolError('capabilities');
            }
            $capabilities[] = $c;
        }
        /** @var mixed $enroll */
        $enroll = $m['enroll'] ?? null;
        if ($enroll !== null && (!is_string($enroll) || $enroll === '' || strlen($enroll) > 128)) {
            throw new ProtocolError('enroll');
        }
        $enroll = is_string($enroll) ? $enroll : null;
        /** @var mixed $dir */
        $dir = $m['dir'] ?? null;
        if ($dir !== null && (!is_string($dir) || !self::path($dir))) {
            throw new ProtocolError('dir');
        }
        /** @var mixed $given */
        $given = $m['projects'] ?? [];
        // an empty object may come as [] from a client that keeps a nil map
        if (!is_array($given) || count($given) > self::MAX_PROJECTS || ($given !== [] && array_is_list($given))) {
            throw new ProtocolError('projects');
        }
        $projects = [];
        /** @var mixed $path */
        foreach ($given as $id => $path) {
            // a decimal id: json_decode makes "12" the key 12, anything else stays a string
            if (!is_int($id) || $id < 1 || !is_string($path) || !self::path($path)) {
                throw new ProtocolError('projects');
            }
            $projects[$id] = $path;
        }
        return new self(
            $role,
            $key,
            $fingerprint,
            $nonce,
            $text($m['client'] ?? null, 128),
            ['os' => $text($info['os'] ?? null, 32), 'arch' => $text($info['arch'] ?? null, 32), 'host' => $text($info['host'] ?? null, 255), 'user' => $text($info['user'] ?? null, 255)],
            $capabilities,
            $enroll,
            is_string($dir) ? $dir : null,
            $projects,
        );
    }

    /** A path to show and to start from: not empty, not too long, no control characters. */
    private static function path(string $path): bool {
        return $path !== '' && strlen($path) <= self::MAX_PATH && preg_match('/[\x00-\x1f\x7f]/', $path) !== 1;
    }
}

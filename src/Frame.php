<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * One binary message: type, flags, stream number, payload.
 *
 * spec: brief/connections.md#кадры-и-потоки — data of streams in binary frames, control in JSON-RPC
 */
final class Frame {
    /** Bytes of a stream; FIN or RST may end it. */
    public const DATA = 1;
    /** Widens the sender's window of a stream by a delta. */
    public const CREDIT = 2;
    /** The sender writes no more; reading goes on. */
    public const FIN = 1;
    /** The stream is dropped at once; the payload is the reason. */
    public const RST = 2;
    /** Type, flags and the stream number; no length — one frame is one WebSocket message. */
    public const HEADER = 6;
    public const MAX_RESET_REASON = 64;

    public function __construct(
        public readonly int $type,
        public readonly int $flags,
        public readonly int $stream,
        public readonly string $payload = '',
    ) {}

    public static function data(int $stream, string $payload, int $flags = 0): self {
        return new self(self::DATA, $flags, $stream, $payload);
    }

    public static function credit(int $stream, int $delta): self {
        return new self(self::CREDIT, 0, $stream, pack('N', $delta));
    }

    /**
     * The reason is made printable ASCII of at most 64 bytes, the way the other side checks it: a bad reason would
     * close the whole connection, not just the stream.
     */
    public static function reset(int $stream, string $reason): self {
        $clean = substr(preg_replace('/[^!-~]/', '_', $reason) ?? '', 0, self::MAX_RESET_REASON);
        return new self(self::DATA, self::RST, $stream, $clean === '' ? 'reset' : $clean);
    }

    /** The delta of a credit frame. */
    public function delta(): int {
        return self::u32($this->payload);
    }

    /** A big-endian uint32 from the first four bytes; 0 when there are fewer. */
    public static function u32(string $bytes): int {
        if (strlen($bytes) < 4) {
            return 0;
        }
        $v = unpack('N', $bytes);
        return $v !== false && isset($v[1]) && is_int($v[1]) ? $v[1] : 0;
    }
}

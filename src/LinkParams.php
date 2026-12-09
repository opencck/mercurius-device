<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * The link params: what the server names in the handshake (the field policy) and both sides then hold to — the ping,
 * the frame cap, the window of a stream, the streams at once.
 *
 * spec: brief/connections.md#связь-и-разрывы
 * ref: references/yamux/const.go@98ba9c9:L126-L129 (initialStreamWindow) — 256 KiB per stream
 * ref: references/chisel/main.go@5ee6c74:L169 — keepalive 25 s, under the minute a proxy keeps a silent socket
 */
final class LinkParams {
    /** A text message after the handshake: JSON-RPC carries parameters, not data. */
    public const MAX_TEXT = 1_048_576;
    /** Requests of the other side waiting for our answer. */
    public const MAX_PENDING = 64;

    public function __construct(
        public readonly int $ping = 25,
        public readonly int $pong = 10,
        public readonly int $frame = 32768,
        public readonly int $window = 262144,
        public readonly int $streams = 16,
    ) {
        if ($frame < 1024 || $frame > self::MAX_TEXT || $window < $frame || $window > 16 << 20 || $streams < 1 || $streams > 256
            || $ping < 5 || $ping > 300 || $pong < 1 || $pong > $ping) {
            throw new \InvalidArgumentException('policy out of range');
        }
    }

    /** @return array{ping: int, pong: int, frame: int, window: int, streams: int} */
    public function toArray(): array {
        return ['ping' => $this->ping, 'pong' => $this->pong, 'frame' => $this->frame, 'window' => $this->window, 'streams' => $this->streams];
    }
}

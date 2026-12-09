<?php

declare(strict_types=1);

namespace Mercurius\Device;

use Amp\Cancellation;

/**
 * The transport of a session: one WebSocket in practice. The application wraps its connection; the package does
 * not depend on a WebSocket library.
 *
 * Duties of an implementation: a send that cannot finish in a bounded time (the peer stopped reading) throws instead
 * of waiting for ever; receive limits the size of a message the way the session expects (16 KiB before "ready",
 * then 1 MiB of text or a frame of the link params); during the handshake a binary message is refused, not parsed.
 */
interface Transport {
    public function sendText(string $text): void;

    public function sendBinary(string $bytes): void;

    /**
     * The next message: [binary, data]; null — the connection closed.
     *
     * @return array{bool, string}|null
     */
    public function receive(?Cancellation $cancellation = null): ?array;

    public function close(int $code, string $reason): void;
}

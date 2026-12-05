<?php

declare(strict_types=1);

namespace Mercurius\Device;

use Amp\Cancellation;

/**
 * The transport of a session: one WebSocket in practice. The application wraps its connection; the package does
 * not depend on a WebSocket library.
 */
interface Channel {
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

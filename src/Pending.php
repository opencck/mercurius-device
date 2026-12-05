<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * A handshake between the challenge and the device's answer: what the server needs to check that answer.
 */
final class Pending {
    public function __construct(
        public readonly Hello $hello,
        /** the challenge to send */
        public readonly string $json,
        /** the server's random number of this connection */
        public readonly string $nonce,
    ) {}
}

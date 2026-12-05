<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * Something the other side should never have sent. The connection closes with code 4002 and the reason.
 *
 * spec: brief/connections.md#кадры-и-потоки
 */
final class ProtocolError extends \RuntimeException {
    public function __construct(public readonly string $reason) {
        parent::__construct('protocol error: ' . $reason);
    }
}

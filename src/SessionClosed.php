<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * The session is over: requests waiting for answers and streams waiting for data or credit end with this.
 */
final class SessionClosed extends \RuntimeException {
    public function __construct(string $message = 'session closed', ?\Throwable $previous = null) {
        parent::__construct($message, 0, $previous);
    }
}

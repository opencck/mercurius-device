<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * How a stream the other side reset ends; reason is its code.
 */
final class ResetError extends \RuntimeException {
    public function __construct(public readonly string $reason) {
        parent::__construct('stream reset: ' . $reason);
    }
}

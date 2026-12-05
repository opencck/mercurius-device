<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * What a handler throws for a method it does not know: the other side gets -32601.
 */
final class MethodNotFound extends \RuntimeException {
    public function __construct() {
        parent::__construct('method not found');
    }
}

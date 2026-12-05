<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * A JSON-RPC error: the answer of the other side, or what a handler throws to answer with a code of its own.
 */
final class RpcError extends \RuntimeException {
    public const PARSE = -32700;
    public const INVALID = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const SERVER = -32000;
    public const BUSY = -32005;

    public function __construct(string $message, int $code) {
        parent::__construct($message, $code);
    }
}

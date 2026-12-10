<?php

declare(strict_types=1);

namespace Mercurius\Device;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;

use function Amp\async;

/**
 * JSON-RPC both ways and the streams of one connection whose handshake is done. One writer sends everything:
 * control (JSON-RPC, credit, reset) always before data, and data frames of different streams take turns one frame
 * each, so a stream out of credit or a big transfer never delays a request or another stream. The other side gets
 * a closed list of methods (the handler) and fixed limits: streams from the link params, 64 waiting requests, 1 MiB text.
 *
 * spec: brief/connections.md#кадры-и-потоки
 * ref: references/yamux/session.go@98ba9c9:L480-L530 (send) — one send queue there; here control goes first
 */
final class Session {
    public const CLOSE_NORMAL = 1000;
    public const CLOSE_DENIED = 4001;
    public const CLOSE_PROTOCOL = 4002;
    public const CLOSE_VERSION = 4003;
    public const CLOSE_LINKED = 4009;
    /** the notification that stops a request the caller no longer waits for: {"id": <the id of the request>} */
    public const CANCEL = '$/cancel';
    /** control messages waiting for the writer: a peer that stops reading must not grow our memory */
    public const MAX_CONTROL_BACKLOG = 1024;
    /** an answer echoes the id of its request */
    public const MAX_ID = 64;

    /** @var \SplQueue<array{bool, string}> */
    private \SplQueue $control;
    /** @var \SplQueue<array{string, DeferredFuture<null>}> */
    private \SplQueue $data;
    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $wake = null;
    private bool $closed = false;
    private ?\Throwable $reason = null;
    /** @var array<int, Stream> */
    private array $streams = [];
    /** @var array<int, DeferredFuture<mixed>> */
    private array $pending = [];
    private int $nextId = 0;
    private int $serving = 0;
    private int $dropped = 0;
    /** bytes of control messages queued and not yet written */
    private int $backlogBytes = 0;

    /**
     * @param \Closure(string, mixed, Session): mixed $handler answers a method of the other side; throws
     *        MethodNotFound for a method it does not know, RpcError to answer with a code of its own
     */
    public function __construct(
        private readonly Transport $transport,
        public readonly LinkParams $policy,
        private readonly \Closure $handler,
    ) {
        /** @var \SplQueue<array{bool, string}> $control */
        $control = new \SplQueue();
        /** @var \SplQueue<array{string, DeferredFuture<null>}> $data */
        $data = new \SplQueue();
        $this->control = $control;
        $this->data = $data;
    }

    /**
     * Reads until the connection ends. A frame or message the protocol does not allow closes it with 4002 and is
     * thrown as ProtocolError.
     *
     * @throws ProtocolError
     */
    public function run(): void {
        async($this->writeLoop(...))->ignore();
        try {
            while (($message = $this->transport->receive()) !== null) {
                [$binary, $bytes] = $message;
                if ($binary) {
                    $this->onFrame($bytes);
                } else {
                    $this->onText($bytes);
                }
            }
            $this->fail(self::CLOSE_NORMAL, '', null);
            if ($this->reason instanceof ProtocolError) {
                throw $this->reason;
            }
        } catch (ProtocolError $e) {
            $this->fail(self::CLOSE_PROTOCOL, $e->reason, $e);
            throw $e;
        } catch (\Throwable $e) {
            $this->fail(self::CLOSE_NORMAL, '', $e);
        }
    }

    public function close(): void {
        $this->fail(self::CLOSE_NORMAL, '', null);
    }

    public function isClosed(): bool {
        return $this->closed;
    }

    /**
     * Bytes of control messages (requests, answers, notifications) handed to the session and not yet written to the
     * transport, the one the writer is sending included: a caller bounds its own sending by it, since a peer that
     * stops reading would otherwise grow the queue up to MAX_CONTROL_BACKLOG messages of any size.
     */
    public function backlog(): int {
        return $this->backlogBytes;
    }

    /** Frames for streams that are not open — legal after a reset, so counted, not fatal. */
    public function dropped(): int {
        return $this->dropped;
    }

    private function fail(int $code, string $reason, ?\Throwable $cause): void {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->reason = $cause;
        $this->backlogBytes = 0;
        try {
            $this->transport->close($code, $reason);
        } catch (\Throwable) {
            // the connection is already gone
        }
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $d) {
            $d->error(new SessionClosed('session closed', $cause));
        }
        foreach ($this->streams as $s) {
            $s->sessionClosed();
        }
        while (!$this->data->isEmpty()) {
            [, $done] = $this->data->dequeue();
            $done->error(new SessionClosed('session closed', $cause));
        }
        $this->signal();
    }

    /** @internal why the session ended, for the streams */
    public function closedError(): SessionClosed {
        return new SessionClosed('session closed', $this->reason);
    }

    private function signal(): void {
        $w = $this->wake;
        $this->wake = null;
        $w?->complete();
    }

    private function writeLoop(): void {
        while (!$this->closed) {
            if (!$this->control->isEmpty()) {
                [$binary, $bytes] = $this->control->dequeue();
                $this->send($binary, $bytes, null);
                $this->backlogBytes = max(0, $this->backlogBytes - strlen($bytes));
                continue;
            }
            if (!$this->data->isEmpty()) {
                [$bytes, $done] = $this->data->dequeue();
                $this->send(true, $bytes, $done);
                continue;
            }
            /** @var DeferredFuture<null> $wake */
            $wake = new DeferredFuture();
            $this->wake = $wake;
            $wake->getFuture()->await();
        }
    }

    /** @param DeferredFuture<null>|null $done */
    private function send(bool $binary, string $bytes, ?DeferredFuture $done): void {
        try {
            $binary ? $this->transport->sendBinary($bytes) : $this->transport->sendText($bytes);
        } catch (\Throwable $e) {
            $done?->error(new SessionClosed('session closed', $e));
            $this->fail(self::CLOSE_NORMAL, '', $e);
            return;
        }
        $done?->complete();
    }

    /** @internal queues a control message: it goes before any data */
    public function sendControl(bool $binary, string $bytes): void {
        if ($this->closed) {
            throw $this->closedError();
        }
        if ($this->control->count() >= self::MAX_CONTROL_BACKLOG) {
            $e = new ProtocolError('backlog');
            $this->fail(self::CLOSE_PROTOCOL, $e->reason, $e);
            throw $e;
        }
        $this->control->enqueue([$binary, $bytes]);
        $this->backlogBytes += strlen($bytes);
        $this->signal();
    }

    /**
     * @internal hands one data frame to the writer and waits until it is sent: a stream has one frame queued at most.
     * Once queued, the frame goes: the wait is not cancellable, so the caller always knows what was sent.
     */
    public function sendData(string $bytes): void {
        if ($this->closed) {
            throw $this->closedError();
        }
        /** @var DeferredFuture<null> $done */
        $done = new DeferredFuture();
        $this->data->enqueue([$bytes, $done]);
        $this->signal();
        $done->getFuture()->await();
    }

    /**
     * Registers a stream whose number a request named. Both sides call it: the opener before it sends the request,
     * the other side when it accepts it.
     *
     * @throws \OverflowException as many streams as the link params allow are open
     * @throws \LogicException the number is in use
     */
    public function openStream(int $id): Stream {
        if ($this->closed) {
            throw $this->closedError();
        }
        if ($id < 1 || $id > 0xffffffff) {
            throw new \InvalidArgumentException('stream number out of range');
        }
        if (isset($this->streams[$id])) {
            throw new \LogicException('stream number in use');
        }
        if (count($this->streams) >= $this->policy->streams) {
            throw new \OverflowException('streams limit reached');
        }
        return $this->streams[$id] = new Stream($this, $id, $this->policy);
    }

    public function stream(int $id): ?Stream {
        return $this->streams[$id] ?? null;
    }

    /** @internal */
    public function forget(int $id): void {
        unset($this->streams[$id]);
    }

    /** @throws ProtocolError */
    private function onFrame(string $bytes): void {
        $frame = FrameCodec::decode($bytes, $this->policy->frame);
        $stream = $this->streams[$frame->stream] ?? null;
        if ($stream === null) {
            $this->dropped++;
            return;
        }
        if ($frame->type === Frame::CREDIT) {
            $stream->addCredit($frame->delta());
            return;
        }
        $stream->receive($frame);
    }

    /** @throws ProtocolError */
    private function onText(string $text): void {
        if (strlen($text) > LinkParams::MAX_TEXT) {
            throw new ProtocolError('text_too_big');
        }
        try {
            /** @var mixed $m */
            $m = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ProtocolError('jsonrpc');
        }
        if (!is_array($m) || ($m['jsonrpc'] ?? null) !== '2.0') {
            throw new ProtocolError('jsonrpc');
        }
        /** @var mixed $id */
        $id = $m['id'] ?? null;
        if ($id !== null && !is_int($id) && !is_string($id)) {
            throw new ProtocolError('jsonrpc');
        }
        if (is_string($id) && strlen($id) > self::MAX_ID) {
            throw new ProtocolError('jsonrpc_id');
        }
        if (isset($m['method']) && is_string($m['method']) && $m['method'] !== '') {
            if ($this->serving >= LinkParams::MAX_PENDING) {
                if ($id !== null) {
                    $this->reply($id, null, new RpcError('too many requests', RpcError::BUSY));
                }
                return;
            }
            $this->serving++;
            $method = $m['method'];
            /** @var mixed $params */
            $params = $m['params'] ?? null;
            async(fn() => $this->serve($id, $method, $params))->ignore();
            return;
        }
        if ($id === null) {
            throw new ProtocolError('jsonrpc');
        }
        $d = is_int($id) ? ($this->pending[$id] ?? null) : null;
        if ($d === null) {
            $this->dropped++;
            return;
        }
        unset($this->pending[$id]);
        /** @var mixed $error */
        $error = $m['error'] ?? null;
        if (is_array($error)) {
            $message = isset($error['message']) && is_string($error['message']) ? $error['message'] : 'error';
            $code = isset($error['code']) && is_int($error['code']) ? $error['code'] : RpcError::SERVER;
            $d->error(new RpcError($message, $code));
            return;
        }
        $d->complete($m['result'] ?? null);
    }

    private function serve(int|string|null $id, string $method, mixed $params): void {
        try {
            /** @var mixed $result */
            $result = ($this->handler)($method, $params, $this);
            $error = null;
        } catch (MethodNotFound) {
            $result = null;
            $error = new RpcError('method not found', RpcError::METHOD_NOT_FOUND);
        } catch (RpcError $e) {
            $result = null;
            $error = $e;
        } catch (\Throwable $e) {
            $result = null;
            $error = new RpcError($e->getMessage(), RpcError::SERVER);
        } finally {
            $this->serving--;
        }
        if ($id !== null && !$this->closed) {
            $this->reply($id, $result, $error);
        }
    }

    private function reply(int|string $id, mixed $result, ?RpcError $error): void {
        $message = $error !== null
            ? ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $error->getCode(), 'message' => $error->getMessage()]]
            : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        try {
            $this->sendControl(false, json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\JsonException) {
            $this->sendControl(false, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => RpcError::SERVER, 'message' => 'result does not encode']], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Calls a method of the other side and returns its result.
     *
     * @throws RpcError the other side answered with an error
     * @throws SessionClosed
     * @throws \Amp\CancelledException
     */
    public function request(string $method, mixed $params, float $timeout = 30.0, ?Cancellation $cancellation = null): mixed {
        if ($this->closed) {
            throw $this->closedError();
        }
        $id = ++$this->nextId;
        /** @var DeferredFuture<mixed> $d */
        $d = new DeferredFuture();
        $this->pending[$id] = $d;
        try {
            $this->sendControl(false, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $limit = new TimeoutCancellation($timeout);
            return $d->getFuture()->await($cancellation === null ? $limit : new CompositeCancellation($limit, $cancellation));
        } catch (\Amp\CancelledException $e) {
            // nobody waits for the answer any more: the other side stops the work instead of finishing it for nothing
            if (!$this->closed) {
                try {
                    $this->notify(self::CANCEL, ['id' => $id]);
                } catch (\Throwable) {
                    // the connection is going (a full backlog closes it): the work stops with it; the caller still
                    // hears of its own cancellation
                }
            }
            throw $e;
        } finally {
            unset($this->pending[$id]);
        }
    }

    /** A notification: no answer comes. */
    public function notify(string $method, mixed $params): void {
        $this->sendControl(false, json_encode(['jsonrpc' => '2.0', 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

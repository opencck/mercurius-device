<?php

declare(strict_types=1);

namespace Mercurius\Device\Test\Support;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Mercurius\Device\Transport;
use Mercurius\Device\Frame;

/**
 * One end of a connection held in memory. Counts the data bytes it sends, for the window tests.
 */
final class MemoryTransport implements Transport {
    /** @var \SplQueue<array{bool, string}> */
    private \SplQueue $inbox;
    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $waiter = null;
    private ?self $peer = null;
    private bool $closed = false;
    public ?int $code = null;
    public string $reason = '';
    public int $dataSent = 0;
    /** @var (\Closure(int): void)|null */
    public ?\Closure $onData = null;

    private function __construct() {
        /** @var \SplQueue<array{bool, string}> $q */
        $q = new \SplQueue();
        $this->inbox = $q;
    }

    /** @return array{self, self} */
    public static function pair(): array {
        $a = new self();
        $b = new self();
        $a->peer = $b;
        $b->peer = $a;
        return [$a, $b];
    }

    /** a transport whose peer stopped reading: sends wait for ever */
    public bool $stuck = false;

    public function sendText(string $text): void {
        if ($this->stuck) {
            (new DeferredFuture())->getFuture()->await();
        }
        $this->deliver([false, $text]);
    }

    public function sendBinary(string $bytes): void {
        if (strlen($bytes) >= Frame::HEADER && ord($bytes[0]) === Frame::DATA && (ord($bytes[1]) & Frame::RST) === 0) {
            $this->dataSent += strlen($bytes) - Frame::HEADER;
            if ($this->onData !== null) {
                ($this->onData)(strlen($bytes) - Frame::HEADER);
            }
        }
        $this->deliver([true, $bytes]);
    }

    /** @param array{bool, string} $message */
    private function deliver(array $message): void {
        if ($this->closed || $this->peer === null) {
            throw new \RuntimeException('closed');
        }
        $this->peer->inbox->enqueue($message);
        $this->peer->wake();
    }

    private function wake(): void {
        $w = $this->waiter;
        $this->waiter = null;
        $w?->complete();
    }

    public function receive(?Cancellation $cancellation = null): ?array {
        while (true) {
            if (!$this->inbox->isEmpty()) {
                return $this->inbox->dequeue();
            }
            if ($this->closed) {
                return null;
            }
            /** @var DeferredFuture<null> $waiter */
            $waiter = new DeferredFuture();
            $this->waiter = $waiter;
            $waiter->getFuture()->await($cancellation);
        }
    }

    public function close(int $code, string $reason): void {
        if ($this->closed) {
            return;
        }
        $this->code = $code;
        $this->reason = $reason;
        $this->closed = true;
        $this->wake();
        if ($this->peer !== null && !$this->peer->closed) {
            $this->peer->closed = true;
            $this->peer->wake();
        }
    }
}

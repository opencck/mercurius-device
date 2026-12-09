<?php

declare(strict_types=1);

namespace Mercurius\Device;

use Amp\Cancellation;
use Amp\DeferredFuture;

/**
 * One flow of bytes in each direction with its own window. The sender never has more than the window in flight;
 * the receiver returns credit for what its owner has read, not for what merely arrived, so a slow owner slows the
 * sender instead of filling memory.
 *
 * spec: brief/connections.md#кадры-и-потоки
 * ref: references/yamux/stream.go@98ba9c9:L276-L314 (sendWindowUpdate) — credit once half the window is consumed
 */
final class Stream {
    private int $sendWindow;
    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $creditWaiter = null;
    /** @var list<string> */
    private array $received = [];
    private int $receiveRoom;
    private int $consumed = 0;
    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $readWaiter = null;
    private bool $remoteFin = false;
    private ?ResetError $remoteReset = null;
    private bool $localFin = false;
    private bool $localReset = false;
    private bool $sessionClosed = false;
    private int $sent = 0;

    public function __construct(private readonly Session $session, public readonly int $id, private readonly LinkParams $policy) {
        $this->sendWindow = $policy->window;
        $this->receiveRoom = $policy->window;
    }

    private function wakeCredit(): void {
        $w = $this->creditWaiter;
        $this->creditWaiter = null;
        $w?->complete();
    }

    private function wakeRead(): void {
        $w = $this->readWaiter;
        $this->readWaiter = null;
        $w?->complete();
    }

    /** @internal @throws ProtocolError credit above the window: the other side returns only what was sent */
    public function addCredit(int $delta): void {
        if ($this->sendWindow + $delta > $this->policy->window) {
            throw new ProtocolError('credit');
        }
        $this->sendWindow += $delta;
        $this->wakeCredit();
    }

    /** @internal @throws ProtocolError data beyond the window */
    public function receive(Frame $frame): void {
        if (($frame->flags & Frame::RST) !== 0) {
            $this->remoteReset = new ResetError($frame->payload);
            $this->session->forget($this->id);
            $this->wakeRead();
            $this->wakeCredit();
            return;
        }
        if ($this->remoteFin) {
            $this->reset('after_fin');
            return;
        }
        $size = strlen($frame->payload);
        if ($size > $this->receiveRoom) {
            throw new ProtocolError('window');
        }
        $this->receiveRoom -= $size;
        if ($size > 0) {
            $this->received[] = $frame->payload;
        }
        if (($frame->flags & Frame::FIN) !== 0) {
            $this->remoteFin = true;
            if ($this->localFin) {
                $this->session->forget($this->id);
            }
        }
        $this->wakeRead();
    }

    /** @internal */
    public function sessionClosed(): void {
        $this->sessionClosed = true;
        $this->wakeRead();
        $this->wakeCredit();
    }

    /** Bytes of this stream handed to the connection: after a cancelled write, what did go. */
    public function sent(): int {
        return $this->sent;
    }

    /**
     * Sends the bytes frame by frame, waiting for credit when the window is spent. A cancellation stops the wait for
     * credit; a frame already queued is sent regardless, and sent() counts it.
     *
     * @throws SessionClosed
     * @throws ResetError the other side reset the stream
     * @throws \Amp\CancelledException
     */
    public function write(string $bytes, ?Cancellation $cancellation = null): void {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            if ($this->sessionClosed) {
                throw $this->session->closedError();
            }
            if ($this->localFin || $this->localReset) {
                throw new \LogicException('stream closed for writing');
            }
            if ($this->remoteReset !== null) {
                throw $this->remoteReset;
            }
            if ($this->sendWindow === 0) {
                /** @var DeferredFuture<null> $waiter */
                $waiter = new DeferredFuture();
                $this->creditWaiter = $waiter;
                $waiter->getFuture()->await($cancellation);
                continue;
            }
            $cancellation?->throwIfRequested();
            $n = min($length - $offset, $this->policy->frame, $this->sendWindow);
            $this->sendWindow -= $n;
            $this->session->sendData(FrameCodec::encode(Frame::data($this->id, substr($bytes, $offset, $n))));
            $this->sent += $n;
            $offset += $n;
        }
    }

    /**
     * The next chunk; null after the other side's FIN. Everything that arrived is read before a reset or the end of
     * the session is reported. One reader and one writer per stream: a second waiter would replace the first.
     *
     * @throws ResetError
     * @throws SessionClosed
     */
    public function read(?Cancellation $cancellation = null): ?string {
        while (true) {
            if ($this->received !== []) {
                $chunk = array_shift($this->received);
                $this->consumed += strlen($chunk);
                if ($this->consumed >= intdiv($this->policy->window, 2) && $this->remoteReset === null && !$this->remoteFin && !$this->localReset && !$this->sessionClosed) {
                    $credit = $this->consumed;
                    $this->consumed = 0;
                    $this->receiveRoom += $credit;
                    $this->session->sendControl(true, FrameCodec::encode(Frame::credit($this->id, $credit)));
                }
                return $chunk;
            }
            if ($this->remoteReset !== null) {
                throw $this->remoteReset;
            }
            if ($this->localReset) {
                throw new \LogicException('the stream was reset by this side');
            }
            if ($this->remoteFin) {
                return null;
            }
            if ($this->sessionClosed || $this->session->isClosed()) {
                throw $this->session->closedError();
            }
            /** @var DeferredFuture<null> $waiter */
            $waiter = new DeferredFuture();
            $this->readWaiter = $waiter;
            $waiter->getFuture()->await($cancellation);
        }
    }

    /** FIN: this side writes no more; reading goes on. */
    public function closeWrite(): void {
        if ($this->localFin || $this->localReset) {
            return;
        }
        $this->localFin = true;
        $this->session->sendData(FrameCodec::encode(Frame::data($this->id, '', Frame::FIN)));
        if ($this->remoteFin || $this->remoteReset !== null) {
            $this->session->forget($this->id);
        }
    }

    /** Drops the stream at once with a reason code; whatever is in flight is thrown away on arrival. */
    public function reset(string $reason): void {
        if ($this->localReset) {
            return;
        }
        $this->localReset = true;
        $this->session->forget($this->id);
        $this->wakeCredit();
        $this->wakeRead();
        if (!$this->sessionClosed) {
            $this->session->sendControl(true, FrameCodec::encode(Frame::reset($this->id, $reason)));
        }
    }
}

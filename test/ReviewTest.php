<?php

declare(strict_types=1);

namespace Mercurius\Device\Test;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Amp\TimeoutCancellation;
use Mercurius\Device\Frame;
use Mercurius\Device\FrameCodec;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\LinkParams;
use Mercurius\Device\ProtocolError;
use Mercurius\Device\Session;
use Mercurius\Device\Test\Support\MemoryTransport;

use function Amp\async;
use function Amp\delay;

/**
 * What the review of the protocol found: local reset, a peer that stops reading, long ids, cancelled writes.
 */
final class ReviewTest extends AsyncTestCase {
    /** @return \Closure(string, mixed, Session): mixed */
    private static function handler(): \Closure {
        return static function (string $m, mixed $p, Session $s): mixed {
            throw new MethodNotFound();
        };
    }

    /** @return array{Session, Session, MemoryTransport, MemoryTransport} */
    private static function pair(): array {
        [$ca, $cb] = MemoryTransport::pair();
        $p = new LinkParams(frame: 16384, window: 65536, streams: 4);
        $a = new Session($ca, $p, self::handler());
        $b = new Session($cb, $p, self::handler());
        async($a->run(...))->ignore();
        async($b->run(...))->ignore();
        return [$a, $b, $ca, $cb];
    }

    public function testReadAfterLocalResetDoesNotHang(): void {
        [$a, $b] = self::pair();
        $st = $a->openStream(1);
        $b->openStream(1);
        $read = async(static fn(): ?string => $st->read());
        delay(0.02);
        $st->reset('cancelled');
        try {
            $read->await(new TimeoutCancellation(0.5));
            self::fail('read returned data');
        } catch (CancelledException $e) {
            self::fail('the reader hangs after a local reset');
        } catch (\LogicException $e) {
            self::assertStringContainsString('reset', $e->getMessage());
        }
        $again = async(static fn(): ?string => $st->read());
        $a->close();
        try {
            $again->await(new TimeoutCancellation(0.5));
            self::fail('read after reset returned');
        } catch (CancelledException) {
            self::fail('a read after reset hangs, even after the session closed');
        } catch (\LogicException|\Mercurius\Device\SessionClosed $e) {
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testAPeerThatStopsReadingCannotGrowTheQueue(): void {
        [$ca, $cb] = MemoryTransport::pair();
        $s = new Session($ca, new LinkParams(), self::handler());
        $run = async($s->run(...));
        $ca->stuck = true;
        for ($i = 0; $i < Session::MAX_CONTROL_BACKLOG + 50; $i++) {
            $cb->sendText('{"jsonrpc":"2.0","id":' . $i . ',"method":"nope","params":{}}');
        }
        try {
            $run->await(new TimeoutCancellation(2));
            self::fail('session survived');
        } catch (ProtocolError $e) {
            self::assertSame('backlog', $e->reason);
            self::assertSame(Session::CLOSE_PROTOCOL, $ca->code);
        }
    }

    public function testALongIdIsAViolation(): void {
        [$ca, $cb] = MemoryTransport::pair();
        $s = new Session($ca, new LinkParams(), self::handler());
        $run = async($s->run(...));
        $cb->sendText('{"jsonrpc":"2.0","id":"' . str_repeat('i', 65) . '","method":"nope","params":{}}');
        try {
            $run->await(new TimeoutCancellation(2));
            self::fail('accepted');
        } catch (ProtocolError $e) {
            self::assertSame('jsonrpc_id', $e->reason);
        }
    }

    public function testACancelledWriteKeepsTheWindowAndSaysWhatWent(): void {
        [$a, $b] = self::pair();
        $w = $a->openStream(1);
        $r = $b->openStream(1);
        $cancelled = new DeferredCancellation();
        $cancelled->cancel();
        for ($i = 0; $i < 10; $i++) {
            try {
                $w->write(str_repeat('c', 16384), $cancelled->getCancellation());
            } catch (CancelledException) {
            }
        }
        self::assertSame(0, $w->sent());
        async(static function () use ($w): void {
            $w->write(str_repeat('d', 65536));
            $w->closeWrite();
        })->ignore();
        $total = 0;
        while (($chunk = $r->read(new TimeoutCancellation(3))) !== null) {
            $total += strlen($chunk);
        }
        self::assertSame(65536, $total);
        self::assertSame(65536, $w->sent());
        $a->close();
    }

    public function testResetReasonIsCleaned(): void {
        $bytes = FrameCodec::encode(Frame::reset(1, 'bad reason, ünïcode ' . str_repeat('x', 100)));
        $f = FrameCodec::decode($bytes, 32768);
        self::assertSame(Frame::RST, $f->flags);
        self::assertLessThanOrEqual(64, strlen($f->payload));
        self::assertSame('reset', FrameCodec::decode(FrameCodec::encode(Frame::reset(1, '')), 32768)->payload);
    }
}

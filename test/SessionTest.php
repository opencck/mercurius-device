<?php

declare(strict_types=1);

namespace Mercurius\Device\Test;

use Amp\PHPUnit\AsyncTestCase;
use Amp\TimeoutCancellation;
use Mercurius\Device\Frame;
use Mercurius\Device\FrameCodec;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\LinkParams;
use Mercurius\Device\ProtocolError;
use Mercurius\Device\ResetError;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Device\SessionClosed;
use Mercurius\Device\Test\Support\MemoryTransport;

use function Amp\async;
use function Amp\delay;

/**
 * The PHP session: the same behaviour as the Go one — requests both ways, windows, control before data, limits.
 */
final class SessionTest extends AsyncTestCase {
    private static function policy(int $window = 65536, int $streams = 4): LinkParams {
        return new LinkParams(frame: 16384, window: $window, streams: $streams);
    }

    /** @return \Closure(string, mixed, Session): mixed */
    private static function echo(): \Closure {
        return static function (string $method, mixed $params, Session $s): mixed {
            return match ($method) {
                'echo' => $params,
                'fail' => throw new \RuntimeException('it failed'),
                default => throw new MethodNotFound(),
            };
        };
    }

    /**
     * @param (\Closure(string, mixed, Session): mixed)|null $ha
     * @param (\Closure(string, mixed, Session): mixed)|null $hb
     * @return array{Session, Session, MemoryTransport, MemoryTransport}
     */
    private static function pair(?LinkParams $p = null, ?\Closure $ha = null, ?\Closure $hb = null): array {
        [$ca, $cb] = MemoryTransport::pair();
        $p ??= self::policy();
        $a = new Session($ca, $p, $ha ?? self::echo());
        $b = new Session($cb, $p, $hb ?? self::echo());
        async($a->run(...))->ignore();
        async($b->run(...))->ignore();
        return [$a, $b, $ca, $cb];
    }

    public function testRequestBothWays(): void {
        [$a, $b] = self::pair();
        self::assertSame(['x' => 1], $a->request('echo', ['x' => 1]));
        self::assertSame(['x' => 2], $b->request('echo', ['x' => 2]));
        try {
            $a->request('fail', []);
            self::fail('no error');
        } catch (RpcError $e) {
            self::assertSame(RpcError::SERVER, $e->getCode());
            self::assertSame('it failed', $e->getMessage());
        }
        try {
            $a->request('nope', []);
            self::fail('no error');
        } catch (RpcError $e) {
            self::assertSame(RpcError::METHOD_NOT_FOUND, $e->getCode());
        }
        $a->notify('echo', []);
        $a->close();
    }

    /** A cancelled request tells the other side, so it stops the work: $/cancel with the id of the request. */
    public function testACancelledRequestSendsCancel(): void {
        /** @var \Amp\DeferredFuture<mixed> $seen */
        $seen = new \Amp\DeferredFuture();
        $handler = static function (string $method, mixed $params, Session $s) use ($seen): mixed {
            if ($method === '$/cancel') {
                $seen->complete($params);
                return null;
            }
            delay(5);
            return null;
        };
        [$a] = self::pair(hb: $handler);
        try {
            $a->request('slow', [], 30.0, new TimeoutCancellation(0.05));
            self::fail('not cancelled');
        } catch (\Amp\CancelledException) {
            // expected
        }
        self::assertSame(['id' => 1], $seen->getFuture()->await(new TimeoutCancellation(1)));
        $a->close();
    }

    public function testStreamWindow(): void {
        $p = self::policy();
        [$a, $b, $ca] = self::pair($p);
        $consumed = 0;
        $over = 0;
        $ca->onData = static function () use ($ca, &$consumed, &$over, $p): void {
            if ($ca->dataSent - $consumed > $p->window) {
                $over = $ca->dataSent - $consumed;
            }
        };
        $w = $a->openStream(1);
        $r = $b->openStream(1);
        $payload = str_repeat('0123456789abcdef', 65536);
        async(static function () use ($w, $payload): void {
            $w->write($payload);
            $w->closeWrite();
        })->ignore();
        $got = '';
        while (($chunk = $r->read(new TimeoutCancellation(10))) !== null) {
            $got .= $chunk;
            $consumed += strlen($chunk);
        }
        self::assertSame(strlen($payload), strlen($got));
        self::assertSame($payload, $got);
        self::assertSame(0, $over, "bytes in flight over the window: $over");
        $a->close();
    }

    public function testSlowStreamDoesNotBlockControl(): void {
        [$a, $b] = self::pair();
        $stuck = $a->openStream(1);
        $b->openStream(1); // never read
        async(static fn() => $stuck->write(str_repeat('x', 1 << 20)))->ignore();
        delay(0.05);
        $start = microtime(true);
        self::assertSame(1, $a->request('echo', 1, 1.0));
        self::assertLessThan(1.0, microtime(true) - $start);
        $w = $a->openStream(2);
        $r = $b->openStream(2);
        async(static function () use ($w): void {
            $w->write('moving');
            $w->closeWrite();
        })->ignore();
        self::assertSame('moving', $r->read(new TimeoutCancellation(1)));
        $a->close();
    }

    /** @return iterable<string, array{string, int}> */
    public static function violations(): iterable {
        yield 'window' => [FrameCodec::encode(Frame::data(1, str_repeat("\0", 16384))), 3];
        yield 'credit' => [FrameCodec::encode(Frame::credit(1, 0xffffffff)), 1];
        yield 'type' => ["\x09\x00\x00\x00\x00\x01", 1];
        yield 'too_big' => [FrameCodec::encode(Frame::data(1, str_repeat("\0", 17 * 1024))), 1];
    }

    /** @dataProvider violations */
    public function testProtocolViolationClosesWith4002(string $frame, int $times): void {
        [$ca, $cb] = MemoryTransport::pair();
        $s = new Session($ca, self::policy(window: 32768), self::echo());
        $s->openStream(1);
        $run = async($s->run(...));
        for ($i = 0; $i < $times; $i++) {
            $cb->sendBinary($frame);
        }
        try {
            $run->await(new TimeoutCancellation(2));
            self::fail('session survived');
        } catch (ProtocolError) {
            self::assertSame(Session::CLOSE_PROTOCOL, $ca->code);
        }
    }

    public function testUnknownStreamIsDropped(): void {
        [$a, , , $cb] = self::pair();
        $cb->sendBinary(FrameCodec::encode(Frame::data(77, 'x')));
        self::assertSame(1, $a->request('echo', 1, 1.0));
        self::assertSame(1, $a->dropped());
        $a->close();
    }

    public function testLimits(): void {
        [$a] = self::pair();
        for ($i = 1; $i <= 4; $i++) {
            $a->openStream($i);
        }
        try {
            $a->openStream(5);
            self::fail('fifth stream opened');
        } catch (\OverflowException) {
        }
        try {
            $a->openStream(1);
            self::fail('same number twice');
        } catch (\LogicException) {
        }
        $a->close();

        /** @var \Amp\DeferredFuture<null> $release */
        $release = new \Amp\DeferredFuture();
        $slow = static function (string $method, mixed $params, Session $s) use ($release): mixed {
            $release->getFuture()->await();
            return 1;
        };
        [$a] = self::pair(hb: $slow);
        for ($i = 0; $i < LinkParams::MAX_PENDING; $i++) {
            async(static fn(): mixed => $a->request('wait', []))->ignore();
        }
        delay(0.05);
        try {
            $a->request('wait', [], 1.0);
            self::fail('65th request accepted');
        } catch (RpcError $e) {
            self::assertSame(RpcError::BUSY, $e->getCode());
        }
        $release->complete();
        $a->close();

        [$ca, $cb] = MemoryTransport::pair();
        $s = new Session($ca, self::policy(), self::echo());
        $run = async($s->run(...));
        $cb->sendText('{"jsonrpc":"2.0","method":"x","params":"' . str_repeat('a', LinkParams::MAX_TEXT) . '"}');
        try {
            $run->await(new TimeoutCancellation(2));
            self::fail('oversized text accepted');
        } catch (ProtocolError $e) {
            self::assertSame('text_too_big', $e->reason);
        }
    }

    public function testResetReadsBufferedFirst(): void {
        [$a, $b] = self::pair();
        $w = $a->openStream(1);
        $r = $b->openStream(1);
        $w->write('partial');
        $w->reset('cancelled');
        delay(0.05);
        self::assertSame('partial', $r->read(new TimeoutCancellation(1)));
        try {
            $r->read(new TimeoutCancellation(1));
            self::fail('no reset');
        } catch (ResetError $e) {
            self::assertSame('cancelled', $e->reason);
        }
        $a->close();
    }

    public function testCancelledReadKeepsCredit(): void {
        $p = self::policy();
        [$a, $b] = self::pair($p);
        $w = $a->openStream(1);
        $r = $b->openStream(1);
        $total = 4 * $p->window;
        async(static function () use ($w, $total): void {
            $w->write(str_repeat('y', $total));
            $w->closeWrite();
        })->ignore();
        try {
            $r->read(new TimeoutCancellation(0.001));
        } catch (\Amp\CancelledException) {
        }
        $read = 0;
        while (($chunk = $r->read(new TimeoutCancellation(5))) !== null) {
            $read += strlen($chunk);
        }
        self::assertGreaterThanOrEqual($total - $p->frame, $read);
        $a->close();
    }

    public function testBacklogCountsTheBytesOfControlWaitingForTheWriter(): void {
        [$a, , $ca] = self::pair();
        $backlog = static fn(): int => $a->backlog();
        self::assertSame(0, $backlog());
        $ca->stuck = true;
        $a->notify('one', 'x'); // taken by the writer, which then waits on the transport for ever: still not sent
        delay(0.01);
        $a->notify('two', str_repeat('y', 1000));
        $a->notify('three', str_repeat('z', 2000));
        self::assertSame(
            strlen('{"jsonrpc":"2.0","method":"one","params":"x"}')
            + strlen('{"jsonrpc":"2.0","method":"two","params":"' . str_repeat('y', 1000) . '"}')
            + strlen('{"jsonrpc":"2.0","method":"three","params":"' . str_repeat('z', 2000) . '"}'),
            $backlog(),
        );
        $a->close();
        self::assertSame(0, $backlog());
    }

    public function testWriterFailsWhenChannelCloses(): void {
        [$a, $b, $ca] = self::pair();
        $w = $a->openStream(1);
        $b->openStream(1); // never read
        $write = async(static fn() => $w->write(str_repeat('z', 1 << 20)));
        delay(0.05);
        $ca->close(1000, '');
        $this->expectException(SessionClosed::class);
        $write->await(new TimeoutCancellation(2));
    }
}

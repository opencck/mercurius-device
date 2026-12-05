<?php

declare(strict_types=1);

namespace Mercurius\Device\Test;

use Mercurius\Device\Frame;
use Mercurius\Device\FrameCodec;
use Mercurius\Device\ProtocolError;
use PHPUnit\Framework\TestCase;

/**
 * The frame samples of the Go client: both sides must read and write the same bytes.
 */
final class FrameCodecTest extends TestCase {
    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function cases(): iterable {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/Fixtures/frames.json'), true, 16, JSON_THROW_ON_ERROR);
        assert(is_array($doc) && is_array($doc['cases']) && is_int($doc['max_data']));
        foreach ($doc['cases'] as $case) {
            assert(is_array($case));
            $name = $case['name'] ?? null;
            assert(is_string($name));
            /** @var array<string, mixed> $case */
            yield $name => [$case, $doc['max_data']];
        }
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $case
     */
    public function testFixture(array $case, int $defaultMax): void {
        $hex = $case['hex'] ?? null;
        self::assertIsString($hex);
        $raw = hex2bin($hex);
        self::assertIsString($raw);
        $max = isset($case['max_data']) && is_int($case['max_data']) ? $case['max_data'] : $defaultMax;
        if ($case['valid'] !== true) {
            try {
                FrameCodec::decode($raw, $max);
                self::fail('decoded an invalid frame');
            } catch (ProtocolError $e) {
                self::assertSame($case['reason'], $e->reason);
            }
            return;
        }
        $f = FrameCodec::decode($raw, $max);
        self::assertSame($case['type'], $f->type);
        self::assertSame($case['flags'], $f->flags);
        self::assertSame($case['stream'], $f->stream);
        self::assertSame($case['payload_hex'], bin2hex($f->payload));
        self::assertSame($case['hex'], bin2hex(FrameCodec::encode($f)));
        if ($f->type === Frame::CREDIT) {
            self::assertSame($case['delta'], $f->delta());
            self::assertSame($case['hex'], bin2hex(FrameCodec::encode(Frame::credit($f->stream, $f->delta()))));
        }
    }
}

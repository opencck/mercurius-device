<?php

declare(strict_types=1);

namespace Mercurius\Device;

/**
 * Bytes of a frame and back. Every field is checked: what the protocol does not define is a violation, not a guess.
 * The same samples as the Go client (test/Fixtures/frames.json) hold both sides to one layout.
 *
 * spec: brief/connections.md#кадры-и-потоки
 * ref: references/yamux/session.go@98ba9c9:L568-L571 (handleStreamMessage) — an unknown type ends the session;
 *      unlike yamux there is no length field and a data frame has its own cap, far below the window
 */
final class FrameCodec {
    public static function encode(Frame $f): string {
        return chr($f->type) . chr($f->flags) . pack('N', $f->stream) . $f->payload;
    }

    /** @throws ProtocolError */
    public static function decode(string $b, int $maxData): Frame {
        if (strlen($b) < Frame::HEADER) {
            throw new ProtocolError('short');
        }
        $type = ord($b[0]);
        $flags = ord($b[1]);
        $stream = Frame::u32(substr($b, 2, 4));
        $payload = substr($b, Frame::HEADER);
        if ($type === Frame::DATA) {
            if (($flags & ~(Frame::FIN | Frame::RST)) !== 0 || $flags === (Frame::FIN | Frame::RST)) {
                throw new ProtocolError('flags');
            }
        } elseif ($type === Frame::CREDIT) {
            if ($flags !== 0) {
                throw new ProtocolError('credit_flags');
            }
        } else {
            throw new ProtocolError('type');
        }
        if ($stream === 0) {
            throw new ProtocolError('stream');
        }
        $frame = new Frame($type, $flags, $stream, $payload);
        if ($type === Frame::CREDIT) {
            if (strlen($payload) !== 4) {
                throw new ProtocolError('credit_size');
            }
            if ($frame->delta() === 0) {
                throw new ProtocolError('credit_zero');
            }
            return $frame;
        }
        if (($flags & Frame::RST) !== 0) {
            if (strlen($payload) > Frame::MAX_RESET_REASON || preg_match('/[^\x21-\x7e]/', $payload) === 1) {
                throw new ProtocolError('rst_reason');
            }
            return $frame;
        }
        if (strlen($payload) > $maxData) {
            throw new ProtocolError('too_big');
        }
        return $frame;
    }
}

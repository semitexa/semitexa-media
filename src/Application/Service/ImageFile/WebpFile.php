<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

use Semitexa\Media\Domain\Exception\MediaProcessingException;

/** Every chunk inside the length the file declares, and the header of each picture in it. */
final class WebpFile
{
    /** @param callable(): void $rest called between two steps, so other requests get their turn */
    public static function read(string $bytes, callable $rest): ImageFacts
    {
        $end = 8 + self::uint($bytes, 4, 4);
        if ($end > strlen($bytes)) {
            throw self::damaged('it is cut off');
        }
        $canvas = $orientation = $first = null;
        // Counted, not kept: a file may hold any number of them.
        $pictures = $frames = $drawn = 0;
        for ($at = 12; $at + 8 <= $end; $at += 8 + $length + ($length & 1)) {
            $rest();
            $type = substr($bytes, $at, 4);
            $length = self::uint($bytes, $at + 4, 4);
            $data = $at + 8;
            if ($length > $end - $data) {
                // Behind a still picture nothing is missed; an animation lacks a frame.
                if ($pictures > 0 && $type !== 'ANMF') {
                    break;
                }
                throw self::damaged('it is cut off');
            }
            if ($type === 'VP8X' && $length >= 10) {
                $canvas = [1 + self::uint($bytes, $data + 4, 3), 1 + self::uint($bytes, $data + 7, 3)];
            } elseif ($type === 'VP8 ' || $type === 'VP8L' || $type === 'ANMF') {
                $picture = $type === 'ANMF' ? self::frame($bytes, $data, $length, $canvas, $rest) : self::picture($bytes, $type, $data, $length);
                if ($pictures === 0 && $canvas !== null && $type !== 'ANMF' && $picture !== $canvas) {
                    throw self::damaged('its picture has another size than it says');
                }
                $first ??= $picture;
                $pictures++;
                $frames += $type === 'ANMF' ? 1 : 0;
                $drawn += $picture[0] * $picture[1];
            } elseif ($type === 'EXIF') {
                $exif = substr($bytes, $data, $length);
                $orientation = ExifOrientation::of(str_starts_with($exif, "Exif\0\0") ? substr($exif, 6) : $exif);
            }
        }
        if ($first === null) {
            throw self::damaged('it has no picture');
        }
        [$width, $height] = $canvas ?? $first;

        // An animation is drawn on a canvas of its own for every frame: of 2^24 by 2^24, a few thousand are no integer any more.
        return new ImageFacts($width, $height, (int) min(PHP_INT_MAX >> 1, max($drawn, $width * $height * $pictures)), $orientation, max(1, $frames));
    }

    /**
     * The picture of one animation frame: of the size the frame says, inside the canvas.
     *
     * @param array{int, int}|null $canvas
     * @param callable(): void $rest
     * @return array{int, int}
     */
    private static function frame(string $bytes, int $data, int $size, ?array $canvas, callable $rest): array
    {
        $end = $data + $size;
        for ($at = $data + 16; $canvas !== null && $at + 8 <= $end; $at += 8 + $length + ($length & 1)) {
            $rest();
            $type = substr($bytes, $at, 4);
            $length = self::uint($bytes, $at + 4, 4);
            if ($length > $end - $at - 8) {
                break;
            }
            if ($type === 'VP8 ' || $type === 'VP8L') {
                $picture = self::picture($bytes, $type, $at + 8, $length);
                if ($picture !== [1 + self::uint($bytes, $data + 6, 3), 1 + self::uint($bytes, $data + 9, 3)]
                    || 2 * self::uint($bytes, $data, 3) + $picture[0] > $canvas[0]
                    || 2 * self::uint($bytes, $data + 3, 3) + $picture[1] > $canvas[1]) {
                    break;
                }

                return $picture;
            }
        }

        throw self::damaged('a frame is not whole');
    }

    /** @return array{int, int} */
    private static function picture(string $bytes, string $type, int $at, int $length): array
    {
        if ($type === 'VP8L' && $length > 5 && $bytes[$at] === "\x2F") {
            $sizes = self::uint($bytes, $at + 1, 4);
            if ($sizes >> 29 === 0) {
                return [1 + ($sizes & 0x3FFF), 1 + ($sizes >> 14 & 0x3FFF)];
            }
        }
        if ($type === 'VP8 ' && $length > 10 && substr($bytes, $at + 3, 3) === "\x9D\x01\x2A") {
            $tag = self::uint($bytes, $at, 3);
            $width = self::uint($bytes, $at + 6, 2) & 0x3FFF;
            $height = self::uint($bytes, $at + 8, 2) & 0x3FFF;
            // A key frame, and its first partition inside the chunk.
            if (($tag & 1) === 0 && $tag >> 5 <= $length - 10 && $width > 0 && $height > 0) {
                return [$width, $height];
            }
        }

        throw self::damaged('its picture has no header');
    }

    private static function uint(string $bytes, int $at, int $size): int
    {
        for ($value = 0, $i = 0; $i < $size; $i++) {
            $value |= ord($bytes[$at + $i] ?? "\0") << 8 * $i;
        }

        return $value;
    }

    private static function damaged(string $how): MediaProcessingException
    {
        return new MediaProcessingException("The WebP is damaged: {$how}.");
    }
}

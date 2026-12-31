<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

use Semitexa\Media\Domain\Exception\MediaProcessingException;

final class BmpFile
{
    /** Rows of plain pixels, whose length is known. */
    private const PLAIN = [0, 3, 6];
    /** Rows packed by run length. */
    private const PACKED = [1, 2];

    /**
     * @param callable(int, int, int): void $allow told width, height and pixels before a row is looked at; throws when it is too much
     * @param callable(): void $rest called between two steps, so other requests get their turn
     */
    public static function read(string $bytes, callable $allow, callable $rest): ImageFacts
    {
        $end = strlen($bytes);
        if ($end < 26) {
            throw self::damaged('it is cut off');
        }
        $declared = self::uint($bytes, 2, 4);
        $pixelsAt = self::uint($bytes, 10, 4);
        $old = self::uint($bytes, 14, 4) === 12;
        if (!$old && $end < 54) {
            throw self::damaged('it is cut off');
        }
        $width = $old ? self::uint($bytes, 18, 2) : self::int32($bytes, 18);
        $height = $old ? self::uint($bytes, 20, 2) : abs(self::int32($bytes, 22));
        $bits = self::uint($bytes, $old ? 24 : 28, 2);
        $kind = $old ? 0 : self::uint($bytes, 30, 4);
        $planes = self::uint($bytes, $old ? 22 : 26, 2);
        if ($width < 1 || $height < 1 || $planes !== 1 || !in_array($bits, [1, 2, 4, 8, 16, 24, 32], true) || !in_array($kind, [...self::PLAIN, ...self::PACKED], true)) {
            throw self::damaged('its header names a picture that cannot be');
        }
        $allow($width, $height, $width * $height);
        $plain = in_array($kind, self::PLAIN, true);
        $needed = $plain ? intdiv($width * $bits + 31, 32) * 4 * $height : 1;
        if (($declared !== 0 && $declared !== $end) || $pixelsAt + $needed > $end) {
            throw self::damaged('it is not as long as it says');
        }
        if (!$old && $bits <= 8 && $plain) {
            self::assertColours($bytes, $pixelsAt, $width, $height, $bits, self::uint($bytes, 46, 4), $rest);
        }

        return new ImageFacts($width, $height, $width * $height);
    }

    /**
     * Every pixel names a colour the palette has; 0 colours means a whole palette.
     *
     * @param callable(): void $rest
     */
    private static function assertColours(string $bytes, int $at, int $width, int $height, int $bits, int $colours, callable $rest): void
    {
        if ($colours > 1 << $bits) {
            throw self::damaged('its palette cannot be');
        }
        if ($colours === 0 || $colours === 1 << $bits) {
            return;
        }
        // A row is filled up to four bytes, and its last byte may hold fewer pixels than fit: neither is a pixel.
        $whole = intdiv($width * $bits, 8);
        $over = $width * $bits % 8;
        $seen = [];
        for ($row = 0, $next = intdiv($width * $bits + 31, 32) * 4; $row < $height; $row++, $at += $next) {
            $rest();
            $seen += count_chars(substr($bytes, $at, $whole), 1);
            if ($over > 0) {
                $seen[ord($bytes[$at + $whole]) & 0xFF << 8 - $over] = 1;
            }
        }
        foreach (array_keys($seen) as $byte) {
            for ($shift = 0; $shift < 8; $shift += $bits) {
                if (($byte >> $shift & (1 << $bits) - 1) >= $colours) {
                    throw self::damaged('a pixel has a colour the palette does not');
                }
            }
        }
    }

    private static function uint(string $bytes, int $at, int $size): int
    {
        for ($value = 0, $i = 0; $i < $size; $i++) {
            $value |= ord($bytes[$at + $i]) << 8 * $i;
        }

        return $value;
    }

    private static function int32(string $bytes, int $at): int
    {
        $value = self::uint($bytes, $at, 4);

        return $value >= 1 << 31 ? $value - (1 << 32) : $value;
    }

    private static function damaged(string $how): MediaProcessingException
    {
        return new MediaProcessingException("The BMP is damaged: {$how}.");
    }
}

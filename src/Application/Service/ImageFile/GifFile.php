<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

use Semitexa\Media\Domain\Exception\MediaProcessingException;

/**
 * Every block and every frame. A frame's codes are followed without drawing
 * them: together they have to fill the frame, with colours its palette has.
 */
final class GifFile
{
    /**
     * @param callable(int, int, int): void $allow told width, height and pixels so far, before a frame is followed; throws when it is too much
     * @param callable(): void $rest called between two steps, so other requests get their turn
     */
    public static function read(string $bytes, callable $allow, callable $rest): ImageFacts
    {
        $end = strlen($bytes);
        if ($end < 13) {
            throw self::damaged('it is cut off');
        }
        $width = self::u16($bytes, 6);
        $height = self::u16($bytes, 8);
        $pixels = $frames = 0;
        $tables = [];
        $shared = self::colours(ord($bytes[10]));
        $at = 13 + 3 * $shared;
        // The closing byte is often lost and never missed; a frame has to be there.
        while ($at < $end && $bytes[$at] !== ';') {
            if ($bytes[$at] === '!') {
                self::blocks($bytes, $at + 2, $at, false, $rest);
            } elseif ($bytes[$at] === ',' && $at + 10 < $end) {
                $across = self::u16($bytes, $at + 5);
                $down = self::u16($bytes, $at + 7);
                $area = $across * $down;
                if ($area < 1) {
                    throw self::damaged('a frame has no size');
                }
                $allow($width, $height, $pixels += $area);
                // A frame may be larger than the animation says it is, and is drawn whole.
                $allow($across, $down, $pixels);
                $frames++;
                $own = self::colours(ord($bytes[$at + 9]));
                $at += 10 + 3 * $own;
                $bits = $at < $end ? ord($bytes[$at]) : 0;
                // Pixels by code. A decoder never empties its table, and a damaged file
                // may name a code from before the last clear, or one never set: two.
                if ($bits < 1 || $bits > 11) {
                    throw self::damaged('a frame is not whole');
                }
                $tables[$bits] ??= array_fill(0, (1 << $bits) + 2, 1) + array_fill(0, 4096, 2);
                if (!self::fills(self::blocks($bytes, $at + 1, $at, true, $rest), $bits, $area, $own ?: $shared ?: 256, $tables[$bits], $rest)) {
                    throw self::damaged('a frame is not whole');
                }
            } else {
                throw self::damaged('its parts are not in order');
            }
        }
        if ($pixels === 0 || $width < 1 || $height < 1) {
            throw self::damaged('it has no picture');
        }

        return new ImageFacts($width, $height, max($pixels, $width * $height), frames: $frames);
    }

    /**
     * The data of the blocks that begin at $from, joined if it is asked for; $at is moved behind them.
     *
     * @param callable(): void $rest
     */
    private static function blocks(string $bytes, int $from, int &$at, bool $joined, callable $rest): string
    {
        $end = strlen($bytes);
        $data = '';
        while ($from < $end && ($size = ord($bytes[$from])) > 0) {
            if ($from + $size >= $end) {
                throw self::damaged('it is cut off');
            }
            if ($joined) {
                $data .= substr($bytes, $from + 1, $size);
            }
            $from += $size + 1;
            $rest();
        }
        if ($from >= $end) {
            throw self::damaged('it is cut off');
        }
        $at = $from + 1;

        return $data;
    }

    /** The palette's size, 0 without one. */
    private static function colours(int $flags): int
    {
        return $flags & 0x80 ? 2 << ($flags & 7) : 0;
    }

    /**
     * Whether the LZW codes in $data make $area pixels of a palette of $colours.
     *
     * @param array<int, int> $lengths pixels by code, before the first one
     * @param callable(): void $rest
     */
    private static function fills(string $data, int $bits, int $area, int $colours, array $lengths, callable $rest): bool
    {
        $clear = 1 << $bits;
        $next = $clear + 2;
        $width = $bits + 1;
        $before = null;
        $pixels = $held = $heldBits = $codes = 0;
        for ($i = 0, $end = strlen($data); $pixels < $area;) {
            while ($heldBits < $width) {
                if ($i === $end) {
                    return false;
                }
                $held |= ord($data[$i++]) << $heldBits;
                $heldBits += 8;
            }
            if ((++$codes & 0xFFF) === 0) {
                $rest();
            }
            $code = $held & (1 << $width) - 1;
            $held >>= $width;
            $heldBits -= $width;
            if ($code === $clear) {
                $next = $clear + 2;
                $width = $bits + 1;
                $before = null;
                continue;
            }
            if ($code === $clear + 1 || ($code < $clear && $code >= $colours) || ($before === null && $code > $clear)) {
                return false;
            }
            // A code the table does not hold yet is the last one and its first pixel again.
            $length = $before === null || $code < $next ? $lengths[$code] : $lengths[$before] + 1;
            if ($length > 4096) {
                return false;
            }
            $pixels += $length;
            if ($before !== null && $next < 4096) {
                // Made of itself, which only a damaged file asks for, it never ends.
                $lengths[$next] = $before === $next ? 1 << 30 : $lengths[$before] + 1;
                $next++;
                if ($next === 1 << $width && $width < 12) {
                    $width++;
                }
            }
            $before = $code;
        }

        return true;
    }

    private static function u16(string $bytes, int $at): int
    {
        return ord($bytes[$at]) | ord($bytes[$at + 1]) << 8;
    }

    private static function damaged(string $how): MediaProcessingException
    {
        return new MediaProcessingException("The GIF is damaged: {$how}.");
    }
}

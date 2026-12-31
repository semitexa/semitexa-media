<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

use Semitexa\Media\Domain\Exception\MediaProcessingException;

/**
 * Every box to the end of the file, and the size after the turn the file asks
 * for its picture: a decoder gives the picture already turned.
 */
final class AvifFile
{
    private const UPRIGHT = 1;

    /** @param int $width as PHP reads it, before the turn */
    public static function read(string $bytes, int $width, int $height): ImageFacts
    {
        ['meta' => $meta, 'mdat' => $data] = self::boxes($bytes, [0, strlen($bytes)], ['meta', 'mdat']);
        if ($width < 1 || $height < 1 || $meta === null || $data === null) {
            throw self::damaged('it has no picture');
        }
        // meta is a box with a version, four bytes before what is in it.
        ['pitm' => $primary, 'iprp' => $properties] = self::boxes($bytes, [$meta[0] + 4, $meta[1]], ['pitm', 'iprp']);
        if ($primary !== null && $properties !== null && self::isTurned($bytes, self::number($bytes, $primary[0] + 4, $primary[1], self::isLong($bytes, $primary) ? 4 : 2), $properties)) {
            [$width, $height] = [$height, $width];
        }

        return new ImageFacts($width, $height, $width * $height, self::UPRIGHT);
    }

    /**
     * Whether the properties given to $item have a quarter turn among them.
     *
     * @param array{int, int} $properties
     */
    private static function isTurned(string $bytes, int $item, array $properties): bool
    {
        ['ipco' => $list, 'ipma' => $given] = self::boxes($bytes, $properties, ['ipco', 'ipma']);
        if ($list === null || $given === null) {
            return false;
        }
        [$at, $end] = $given;
        $idSize = self::isLong($bytes, $given) ? 4 : 2;
        $indexSize = (self::number($bytes, $at, $end, 4) & 1) + 1;
        $entries = self::number($bytes, $at + 4, $end, 4);
        for ($at += 8; $entries > 0 && $at < $end; $entries--) {
            $id = self::number($bytes, $at, $end, $idSize);
            $count = self::number($bytes, $at + $idSize, $end, 1);
            for ($at += $idSize + 1; $count > 0; $count--, $at += $indexSize) {
                // The highest bit says whether a decoder has to know the property.
                $index = self::number($bytes, $at, $end, $indexSize) & ($indexSize === 1 ? 0x7F : 0x7FFF);
                if ($id === $item && $index > 0 && self::isQuarterTurn($bytes, $list, $index)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array{int, int} $list */
    private static function isQuarterTurn(string $bytes, array $list, int $index): bool
    {
        for ([$at, $end] = $list; $at < $end; $at = $next) {
            [$from, $next] = self::box($bytes, $at, $end);
            if (--$index === 0) {
                return substr($bytes, $at + 4, 4) === 'irot' && (self::number($bytes, $from, $next, 1) & 1) === 1;
            }
        }

        return false;
    }

    /**
     * Where the contents of the wanted boxes begin and end; the others are only
     * walked over, since a file may have any number of them.
     *
     * @template T of string
     * @param array{int, int} $within
     * @param list<T> $wanted
     * @return array<T, array{int, int}|null>
     */
    private static function boxes(string $bytes, array $within, array $wanted): array
    {
        $found = array_fill_keys($wanted, null);
        for ([$at, $end] = $within; $at < $end; $at = $next) {
            [$from, $next] = self::box($bytes, $at, $end);
            $type = substr($bytes, $at + 4, 4);
            if (array_key_exists($type, $found)) {
                $found[$type] ??= [$from, $next];
            }
        }

        return $found;
    }

    /** @return array{int, int} where the contents of the box at $at begin, and where the next box does */
    private static function box(string $bytes, int $at, int $end): array
    {
        $length = self::number($bytes, $at, $end, 4);
        $from = $at + 8;
        if ($length === 1) {
            $length = self::number($bytes, $at + 8, $end, 8);
            $from = $at + 16;
        } elseif ($length === 0) {
            $length = $end - $at;
        }
        if ($length < $from - $at || $length > $end - $at) {
            throw self::damaged('it is cut off');
        }

        return [$from, $at + $length];
    }

    /** @param array{int, int} $box one with a version: its first byte, and above 0 item numbers have four bytes */
    private static function isLong(string $bytes, array $box): bool
    {
        return self::number($bytes, $box[0], $box[1], 1) > 0;
    }

    private static function number(string $bytes, int $at, int $end, int $size): int
    {
        if ($at + $size > $end) {
            throw self::damaged('it is cut off');
        }
        for ($value = 0, $i = 0; $i < $size; $i++) {
            $value = $value << 8 | ord($bytes[$at + $i]);
        }

        return $value;
    }

    private static function damaged(string $how): MediaProcessingException
    {
        return new MediaProcessingException("The AVIF is damaged: {$how}.");
    }
}

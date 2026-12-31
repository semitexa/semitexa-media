<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

use Semitexa\Media\Domain\Exception\MediaProcessingException;

/**
 * Every chunk to IEND, the checksums of the ones a decoder needs, and the
 * picture's rows unpacked piece by piece: enough of them, each with a filter
 * that exists. Nothing is kept, so a large picture takes time and no memory.
 */
final class PngFile
{
    /** Bits of a pixel by colour type; the depths each type may have. */
    private const TYPES = [0 => [1, [1, 2, 4, 8, 16]], 2 => [3, [8, 16]], 3 => [1, [1, 2, 4, 8]], 4 => [2, [8, 16]], 6 => [4, [8, 16]]];
    /** x and y of the first pixel, x and y step, of the seven passes of an interlaced picture. */
    private const PASSES = [[0, 0, 8, 8], [4, 0, 8, 8], [0, 4, 4, 8], [2, 0, 4, 4], [0, 2, 2, 4], [1, 0, 2, 2], [0, 1, 1, 2]];
    private const PIECE = 8192;

    /**
     * @param callable(int, int, int): void $allow told width, height and pixels before a row is unpacked; throws when it is too much
     * @param callable(): void $rest called between two steps, so other requests get their turn
     */
    public static function read(string $bytes, callable $allow, callable $rest): ImageFacts
    {
        $end = strlen($bytes);
        $width = $height = 0;
        $orientation = null;
        $palette = false;
        $rows = [];
        $row = 0;
        // Bytes to the next row's filter; behind the last one, what is still missing of it.
        $toFilter = 0;
        $inflate = null;
        for ($at = 8; ; $at += $length + 12) {
            $rest();
            if ($at + 12 > $end) {
                throw self::damaged('it is cut off');
            }
            $length = self::u32($bytes, $at);
            $type = substr($bytes, $at + 4, 4);
            if ($length > $end - $at - 12) {
                throw self::damaged('it is cut off');
            }
            if (($at === 8) !== ($type === 'IHDR') || !ctype_alpha($type)) {
                throw self::damaged('its parts are not in order');
            }
            $needed = ctype_upper($type[0]);
            if ($needed && !in_array($type, ['IHDR', 'PLTE', 'IDAT', 'IEND'], true)) {
                throw self::damaged('it has a part no decoder knows');
            }
            if ($needed && hash('crc32b', substr($bytes, $at + 4, $length + 4), true) !== substr($bytes, $at + 8 + $length, 4)) {
                throw self::damaged('a checksum does not match');
            }
            if ($type === 'IHDR') {
                if ($length !== 13) {
                    throw self::damaged('its header names a picture that cannot be');
                }
                $width = self::u32($bytes, $at + 8);
                $height = self::u32($bytes, $at + 12);
                [$depth, $colour, $compression, $filter, $interlace] = array_map(ord(...), str_split(substr($bytes, $at + 16, 5)));
                [$channels, $depths] = self::TYPES[$colour] ?? [0, []];
                // The format has no longer side, and the pixels of two such are still an integer.
                if ($width < 1 || $height < 1 || max($width, $height) > 0x7FFFFFFF || !in_array($depth, $depths, true) || $compression + $filter !== 0 || $interlace > 1) {
                    throw self::damaged('its header names a picture that cannot be');
                }
                $allow($width, $height, $width * $height);
                $palette = $colour !== 3;
                $rows = self::rows($width, $height, $channels * $depth, $interlace === 1);
            } elseif ($type === 'PLTE') {
                $palette = true;
            } elseif ($type === 'eXIf') {
                $orientation = ExifOrientation::of(substr($bytes, $at + 8, $length));
            } elseif ($type === 'IDAT') {
                $inflate ??= inflate_init(ZLIB_ENCODING_DEFLATE) ?: throw self::damaged('it cannot be unpacked');
                for ($from = 0; $from < $length && (isset($rows[$row]) || $toFilter > 0); $from += self::PIECE) {
                    $rest();
                    $part = inflate_get_status($inflate) === ZLIB_STREAM_END ? '' : @inflate_add($inflate, substr($bytes, $at + 8 + $from, min(self::PIECE, $length - $from)));
                    if ($part === false) {
                        throw self::damaged('its picture cannot be unpacked');
                    }
                    for ($size = strlen($part); $toFilter < $size && isset($rows[$row]);) {
                        if (ord($part[$toFilter]) > 4) {
                            throw self::damaged('its picture is not one');
                        }
                        $toFilter += 1 + $rows[$row][0];
                        if (--$rows[$row][1] === 0) {
                            $row++;
                        }
                    }
                    $toFilter -= $size;
                }
            } elseif ($type === 'IEND') {
                if (!$palette || $inflate === null || isset($rows[$row]) || $toFilter > 0) {
                    throw self::damaged('its picture is not whole');
                }

                return new ImageFacts($width, $height, $width * $height, $orientation);
            }
        }
    }

    /** @return list<array{int, int}> bytes of a row without its filter, and how many such rows follow each other */
    private static function rows(int $width, int $height, int $bits, bool $interlaced): array
    {
        $rows = [];
        foreach ($interlaced ? self::PASSES : [[0, 0, 1, 1]] as [$x, $y, $stepX, $stepY]) {
            $across = intdiv($width - $x + $stepX - 1, $stepX);
            $down = intdiv($height - $y + $stepY - 1, $stepY);
            if ($across > 0 && $down > 0) {
                $rows[] = [intdiv($across * $bits + 7, 8), $down];
            }
        }

        return $rows;
    }

    private static function u32(string $bytes, int $at): int
    {
        return ord($bytes[$at]) << 24 | ord($bytes[$at + 1]) << 16 | ord($bytes[$at + 2]) << 8 | ord($bytes[$at + 3]);
    }

    private static function damaged(string $how): MediaProcessingException
    {
        return new MediaProcessingException("The PNG is damaged: {$how}.");
    }
}

<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

use Semitexa\Media\Domain\Exception\MediaProcessingException;

/**
 * Every box to the end of the file, and the size after the turn the file asks
 * for: a decoder gives the picture already turned.
 */
final class AvifFile
{
    private const UPRIGHT = 1;

    /** @param int $width as PHP reads it, before the turn */
    public static function read(string $bytes, int $width, int $height): ImageFacts
    {
        $boxes = self::boxes($bytes, 0, strlen($bytes));
        if ($width < 1 || $height < 1 || !isset($boxes['meta'], $boxes['mdat'])) {
            throw new MediaProcessingException('The AVIF is damaged: it has no picture.');
        }
        // meta is a box with a version, four bytes before what is in it.
        $properties = self::inner($bytes, self::inner($bytes, $boxes['meta'], 4)['iprp'] ?? null)['ipco'] ?? null;
        $turn = self::inner($bytes, $properties)['irot'] ?? null;
        if ($turn !== null && $turn[1] > $turn[0] && (ord($bytes[$turn[0]]) & 1) === 1) {
            [$width, $height] = [$height, $width];
        }

        return new ImageFacts($width, $height, $width * $height, self::UPRIGHT);
    }

    /**
     * @param array{int, int}|null $box
     * @return array<string, array{int, int}>
     */
    private static function inner(string $bytes, ?array $box, int $skip = 0): array
    {
        return $box === null ? [] : self::boxes($bytes, $box[0] + $skip, $box[1]);
    }

    /** @return array<string, array{int, int}> where the contents of the last box of each type begin and end */
    private static function boxes(string $bytes, int $at, int $end): array
    {
        $boxes = [];
        while ($at < $end) {
            $head = 8;
            $length = $at + $head <= $end ? self::uint($bytes, $at, 4) : 0;
            if ($length === 1 && $at + 16 <= $end) {
                $head = 16;
                $length = self::uint($bytes, $at + 8, 8);
            } elseif ($length === 0 && $at + $head <= $end) {
                $length = $end - $at;
            }
            if ($length < $head || $length > $end - $at) {
                throw new MediaProcessingException('The AVIF is damaged: it is cut off.');
            }
            $boxes[substr($bytes, $at + 4, 4)] = [$at + $head, $at + $length];
            $at += $length;
        }

        return $boxes;
    }

    private static function uint(string $bytes, int $at, int $size): int
    {
        for ($value = 0, $i = 0; $i < $size; $i++) {
            $value = $value << 8 | ord($bytes[$at + $i]);
        }

        return $value;
    }
}

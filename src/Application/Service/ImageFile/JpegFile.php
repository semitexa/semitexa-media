<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

use Semitexa\Media\Domain\Exception\MediaProcessingException;

/**
 * Every marker the picture is drawn from, and what each scan needs for it: a
 * size, the tables it names, parameters that can be. A photo cut off or changed
 * inside a scan is taken, as every decoder takes it: a part of it comes out grey.
 */
final class JpegFile
{
    private const PROGRESSIVE = [0xC2, 0xCA];
    private const ARITHMETIC = [0xC9, 0xCA];
    /** Quantisation, Huffman and arithmetic tables, frames, scan, height, restart interval, comment; the profiles E0 to EF beside them. */
    private const KNOWN = [0xC0, 0xC1, 0xC2, 0xC4, 0xC9, 0xCA, 0xCC, 0xDA, 0xDB, 0xDC, 0xDD, 0xFE];

    /** @var array{type: int, width: int, height: int, tables: array<int, int>}|null components' quantisation tables by component id */
    private ?array $frame = null;
    /** @var array<int, true> */
    private array $quantisation = [];
    /** @var array<int, true> by class and number, as the file has them in one byte */
    private array $huffman = [];
    private ?int $orientation = null;
    private bool $whole = false;

    private function __construct(
        private readonly string $bytes,
        private readonly \Closure $rest,
    ) {}

    /** @param \Closure(): void $rest called between two steps, so other requests get their turn */
    public static function read(string $bytes, \Closure $rest): ImageFacts
    {
        return (new self($bytes, $rest))->facts();
    }

    private function facts(): ImageFacts
    {
        $end = strlen($this->bytes);
        $scans = 0;
        for ($at = 2; ($at = $this->nextMarker($at)) < $end; $at += $length) {
            $marker = ord($this->bytes[$at++]);
            if ($marker === 0xD9) {
                break;
            }
            $length = 0;
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue;
            }
            $profile = $marker >> 4 === 0xE;
            // One scan held the whole picture; only a profile is still read behind it.
            if ($this->whole && !$profile) {
                break;
            }
            if (!$profile && !in_array($marker, self::KNOWN, true)) {
                throw self::damaged(sprintf('it has a part no decoder knows (%02X)', $marker));
            }
            $length = $at + 2 <= $end ? $this->u16($at) : 0;
            if ($length < 2 || $at + $length > $end) {
                throw self::damaged('a part of it has a length that cannot be');
            }
            $this->segment($marker, $at + 2, $length - 2);
            $scans += $marker === 0xDA ? 1 : 0;
        }
        if ($this->frame === null || $scans === 0) {
            throw self::damaged('it ends before its picture');
        }

        return new ImageFacts($this->frame['width'], $this->frame['height'], $this->frame['width'] * $this->frame['height'], $this->orientation);
    }

    /** Behind the FF of the next marker; FF 00 is a byte of the picture, and FF may stand several times. */
    private function nextMarker(int $at): int
    {
        while (($at = strpos($this->bytes, "\xFF", $at)) !== false) {
            ($this->rest)();
            $at += strspn($this->bytes, "\xFF", $at);
            if (($this->bytes[$at] ?? '') !== "\0") {
                return $at;
            }
        }

        return strlen($this->bytes);
    }

    private function segment(int $marker, int $at, int $length): void
    {
        match ($marker) {
            0xDA => $this->scan($at, $length),
            0xC4 => $this->huffmanTables($at, $at + $length),
            0xDB => $this->quantisationTables($at, $at + $length),
            0xC0, 0xC1, 0xC2, 0xC9, 0xCA => $this->frame($marker, $at, $length),
            0xE1 => $this->exif($at, $length),
            0xDD => $length === 2 ?: throw self::damaged('a part of it has a length that cannot be'),
            default => null,
        };
    }

    private function frame(int $marker, int $at, int $length): void
    {
        $components = $length >= 6 ? ord($this->bytes[$at + 5]) : 0;
        if ($this->frame !== null || $components < 1 || $components > 4 || $length !== 6 + 3 * $components || $this->bytes[$at] !== "\x08") {
            throw self::damaged('its frame header names a picture that cannot be');
        }
        $tables = [];
        for ($i = $at + 6; $i < $at + $length; $i += 3) {
            $sampling = ord($this->bytes[$i + 1]);
            if ($sampling >> 4 < 1 || $sampling >> 4 > 4 || ($sampling & 15) < 1 || ($sampling & 15) > 4) {
                throw self::damaged('its frame header names a picture that cannot be');
            }
            $tables[ord($this->bytes[$i])] = ord($this->bytes[$i + 2]);
        }
        $this->frame = ['type' => $marker, 'width' => $this->u16($at + 3), 'height' => $this->u16($at + 1), 'tables' => $tables];
        if ($this->frame['width'] < 1 || $this->frame['height'] < 1) {
            throw self::damaged('it has no size');
        }
    }

    private function scan(int $at, int $length): void
    {
        $components = $length > 0 ? ord($this->bytes[$at]) : 0;
        if ($this->frame === null || $components < 1 || $components > 4 || $length !== 4 + 2 * $components) {
            throw self::damaged('a scan has no frame or no header');
        }
        [$first, $last, $steps] = [ord($this->bytes[$at + $length - 3]), ord($this->bytes[$at + $length - 2]), ord($this->bytes[$at + $length - 1])];
        $progressive = in_array($this->frame['type'], self::PROGRESSIVE, true);
        $this->whole = !$progressive && $components === count($this->frame['tables']);
        $refines = $steps >> 4 > 0;
        if ($progressive && (($first === 0 ? $last !== 0 : $last < $first || $last > 63 || $components > 1)
            || ($refines && ($steps & 15) !== ($steps >> 4) - 1) || ($steps & 15) > 13)) {
            throw self::damaged('a scan has parameters that cannot be');
        }
        for ($i = 0; $i < $components; $i++) {
            $id = ord($this->bytes[$at + 1 + 2 * $i]);
            $tables = ord($this->bytes[$at + 2 + 2 * $i]);
            $needed = match (true) {
                in_array($this->frame['type'], self::ARITHMETIC, true) => [],
                // Tables 0 and 1 of each class are the standard's own when the file has none.
                !$progressive => array_filter([$tables >> 4, 0x10 | $tables & 15], static fn (int $table): bool => ($table & 15) > 1),
                $first > 0 => [0x10 | $tables & 15],
                default => $refines ? [] : [$tables >> 4],
            };
            if (!isset($this->frame['tables'][$id], $this->quantisation[$this->frame['tables'][$id]]) || array_diff($needed, array_keys($this->huffman)) !== []) {
                throw self::damaged('a scan names a component or a table the file does not have');
            }
        }
    }

    private function huffmanTables(int $at, int $end): void
    {
        while ($at < $end) {
            $lengths = $at + 17 <= $end ? array_map(ord(...), str_split(substr($this->bytes, $at + 1, 16))) : [257];
            $codes = array_sum($lengths);
            $number = ord($this->bytes[$at]);
            // Codes of n bits left free by the shorter ones; each step doubles them, and the one of all ones is never used.
            $free = 1;
            foreach ($lengths as $count) {
                $free = $free < 1 ? 0 : 2 * $free - $count;
            }
            if ($codes > 256 || $free < 1 || $at + 17 + $codes > $end || ($number & 0xEF) > 3
                // A table of first values (class 0) names sizes of up to 15 bits.
                || ($number < 0x10 && strspn($this->bytes, implode('', array_map(chr(...), range(0, 15))), $at + 17, $codes) < $codes)) {
                throw self::damaged('a table cannot be');
            }
            $this->huffman[$number] = true;
            $at += 17 + $codes;
        }
    }

    private function quantisationTables(int $at, int $end): void
    {
        while ($at < $end) {
            $head = ord($this->bytes[$at]);
            $at += 1 + ($head >> 4 > 0 ? 128 : 64);
            if ($at > $end || ($head & 15) > 3) {
                throw self::damaged('a table cannot be');
            }
            $this->quantisation[$head & 15] = true;
        }
    }

    private function exif(int $at, int $length): void
    {
        if ($this->orientation === null && substr($this->bytes, $at, 6) === "Exif\0\0") {
            $this->orientation = ExifOrientation::of(substr($this->bytes, $at + 6, max(0, $length - 6)));
        }
    }

    private function u16(int $at): int
    {
        return ord($this->bytes[$at]) << 8 | ord($this->bytes[$at + 1]);
    }

    private static function damaged(string $how): MediaProcessingException
    {
        return new MediaProcessingException("The JPEG is damaged: {$how}.");
    }
}

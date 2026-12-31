<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

/** The orientation tag of an EXIF block, which is a small TIFF file. */
final class ExifOrientation
{
    private const TAG = 0x0112;
    private const SHORT = 3;

    /** @return int|null 1 to 8; null when the block has no such tag or cannot be read, as a picture without EXIF */
    public static function of(string $tiff): ?int
    {
        $order = substr($tiff, 0, 4);
        if (strlen($tiff) < 14 || ($order !== "II*\0" && $order !== "MM\0*")) {
            return null;
        }
        $little = $order[0] === 'I';
        $u16 = static fn (int $at): int => $little ? ord($tiff[$at]) | ord($tiff[$at + 1]) << 8 : ord($tiff[$at]) << 8 | ord($tiff[$at + 1]);
        $directory = $little ? $u16(4) | $u16(6) << 16 : $u16(4) << 16 | $u16(6);
        if ($directory + 2 > strlen($tiff)) {
            return null;
        }
        $entries = $u16($directory);
        for ($i = 0, $at = $directory + 2; $i < $entries && $at + 12 <= strlen($tiff); $i++, $at += 12) {
            if ($u16($at) === self::TAG) {
                $value = $u16($at + 8);

                return $u16($at + 2) === self::SHORT && $value >= 1 && $value <= 8 ? $value : null;
            }
        }

        return null;
    }
}

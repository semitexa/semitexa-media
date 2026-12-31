<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

/** Which of the six formats a file is, by its first bytes, and its size as PHP reads it. */
final class Signature
{
    public const MIME_TYPES = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG  => 'image/png',
        IMAGETYPE_GIF  => 'image/gif',
        IMAGETYPE_WEBP => 'image/webp',
        IMAGETYPE_AVIF => 'image/avif',
        IMAGETYPE_BMP  => 'image/bmp',
    ];

    /**
     * getimagesizefromstring() knows more formats than these, and unpacks a
     * packed Flash film whole to read its size: 200 KB sent as a JPEG took all
     * the memory of the web server's worker and ended it. So it is asked only
     * about a file that begins as one of the six.
     *
     * @return array{type: int, width: int, height: int}|null
     */
    public static function read(string $bytes): ?array
    {
        $type = match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF")                                       => IMAGETYPE_JPEG,
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n")                                   => IMAGETYPE_PNG,
            str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')        => IMAGETYPE_GIF,
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP'            => IMAGETYPE_WEBP,
            substr($bytes, 4, 4) === 'ftyp'                                               => IMAGETYPE_AVIF,
            str_starts_with($bytes, 'BM')                                                 => IMAGETYPE_BMP,
            default                                                                       => null,
        };
        $info = $type === null ? false : @getimagesizefromstring($bytes);

        return $info === false || $info[2] !== $type ? null : ['type' => $type, 'width' => $info[0], 'height' => $info[1]];
    }
}

<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Media\Application\Service\ImageFile\AvifFile;
use Semitexa\Media\Application\Service\ImageFile\BmpFile;
use Semitexa\Media\Application\Service\ImageFile\GifFile;
use Semitexa\Media\Application\Service\ImageFile\JpegFile;
use Semitexa\Media\Application\Service\ImageFile\PngFile;
use Semitexa\Media\Application\Service\ImageFile\WebpFile;
use Semitexa\Media\Domain\Contract\ImageReaderInterface;
use Semitexa\Media\Domain\Exception\MediaProcessingException;
use Semitexa\Media\Domain\Model\ImageMetadata;

/**
 * Size, type and orientation of an uploaded picture, read by PHP alone: a
 * request needs no imagick, and no picture is drawn in it. The structure of the
 * file is followed to its end, so one that is cut off, changed or made up is
 * refused here. media:work draws it, and refuses what only drawing can show.
 */
#[SatisfiesServiceContract(of: ImageReaderInterface::class)]
final class ImageFileReader implements ImageReaderInterface
{
    /** What the image's ImageMagick lets a side be: media:work could make no variant of a longer one. */
    private const MAX_SIDE = 16_000;

    private const MIME_TYPES = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG  => 'image/png',
        IMAGETYPE_GIF  => 'image/gif',
        IMAGETYPE_WEBP => 'image/webp',
        IMAGETYPE_AVIF => 'image/avif',
        IMAGETYPE_BMP  => 'image/bmp',
    ];

    /** Width x height x frames; ImagickImageProcessor holds the same limit before it draws. */
    #[Config(env: 'MEDIA_MAX_IMAGE_PIXELS', default: 100_000_000)]
    protected int $maxPixels = 100_000_000;

    public function read(string $bytes): ImageMetadata
    {
        // Zero is not "no limit": it would refuse every image with a message
        // blaming the image. Name the misconfiguration instead.
        if ($this->maxPixels < 1) {
            throw new \LogicException(sprintf('MEDIA_MAX_IMAGE_PIXELS must be a positive integer, got %d.', $this->maxPixels));
        }
        if ($bytes === '') {
            throw new MediaProcessingException('Cannot process empty image bytes.');
        }
        $info = @getimagesizefromstring($bytes);
        $mimeType = $info === false ? null : self::MIME_TYPES[$info[2]] ?? null;
        if ($info === false || $mimeType === null) {
            throw new MediaProcessingException('Not an image in a supported format (JPEG, PNG, GIF, WebP, AVIF or BMP).');
        }

        $facts = match ($info[2]) {
            IMAGETYPE_JPEG => JpegFile::read($bytes),
            IMAGETYPE_PNG  => PngFile::read($bytes, $this->allow(...)),
            IMAGETYPE_GIF  => GifFile::read($bytes, $this->allow(...)),
            IMAGETYPE_WEBP => WebpFile::read($bytes),
            IMAGETYPE_BMP  => BmpFile::read($bytes),
            default        => AvifFile::read($bytes, $info[0], $info[1]),
        };
        $this->allow($facts->width, $facts->height, $facts->pixels);

        return new ImageMetadata(
            width:       $facts->width,
            height:      $facts->height,
            mimeType:    $mimeType,
            sha256:      hash('sha256', $bytes),
            byteSize:    strlen($bytes),
            orientation: match ($facts->orientation) {
                // The names ImagickImageProcessor gives them.
                1       => 'landscape',
                5, 6, 8 => 'portrait',
                default => null,
            },
        );
    }

    private function allow(int $width, int $height, int $pixels): void
    {
        if ($pixels > $this->maxPixels) {
            throw new MediaProcessingException(sprintf(
                'Image declares %dx%d (%d pixels over all frames), above the %d-pixel limit (MEDIA_MAX_IMAGE_PIXELS).',
                $width,
                $height,
                $pixels,
                $this->maxPixels,
            ));
        }
        if (max($width, $height) > self::MAX_SIDE) {
            throw new MediaProcessingException(sprintf('Image declares %dx%d, and a side may have %d pixels.', $width, $height, self::MAX_SIDE));
        }
    }
}

<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Media\Application\Service\ImageFile\AvifFile;
use Semitexa\Media\Application\Service\ImageFile\BmpFile;
use Semitexa\Media\Application\Service\ImageFile\GifFile;
use Semitexa\Media\Application\Service\ImageFile\ImageFacts;
use Semitexa\Media\Application\Service\ImageFile\JpegFile;
use Semitexa\Media\Application\Service\ImageFile\PngFile;
use Semitexa\Media\Application\Service\ImageFile\Signature;
use Semitexa\Media\Application\Service\ImageFile\WebpFile;
use Semitexa\Media\Domain\Contract\ImageReaderInterface;
use Semitexa\Media\Domain\Exception\MediaProcessingException;
use Semitexa\Media\Domain\Model\ImageMetadata;
use Swoole\Coroutine;
use Swoole\Event;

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

    /** Nanoseconds a file is followed before other requests get their turn. */
    private const WITHOUT_A_REST = 20_000_000;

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
        $file = Signature::read($bytes);
        if ($file === null) {
            throw new MediaProcessingException('Not an image in a supported format (JPEG, PNG, GIF, WebP, AVIF or BMP).');
        }

        $rest = self::rest();
        $facts = match ($file['type']) {
            IMAGETYPE_JPEG => JpegFile::read($bytes, $rest),
            IMAGETYPE_PNG  => PngFile::read($bytes, $this->allow(...), $rest),
            IMAGETYPE_GIF  => GifFile::read($bytes, $this->allow(...), $rest),
            IMAGETYPE_WEBP => WebpFile::read($bytes, $rest),
            IMAGETYPE_BMP  => BmpFile::read($bytes, $this->allow(...), $rest),
            default        => AvifFile::read($bytes, $file['width'], $file['height'], $rest),
        };
        $this->allow($facts->width, $facts->height, $facts->pixels);
        if ($facts->frames > ImageFacts::MAX_FRAMES) {
            throw new MediaProcessingException(sprintf('The animation has %d frames, and may have %d.', $facts->frames, ImageFacts::MAX_FRAMES));
        }

        return new ImageMetadata(
            width:       $facts->width,
            height:      $facts->height,
            mimeType:    Signature::MIME_TYPES[$file['type']],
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

    /**
     * Called between two steps of a file. Following 32 MB made up to be slow
     * takes up to 13 seconds, in which the worker served nobody else. Not a
     * sleep: its millisecond counts from before the work, so each rest took as
     * long as the work, and a sound file twice its time.
     */
    private static function rest(): \Closure
    {
        $since = hrtime(true);

        return static function () use (&$since): void {
            if (hrtime(true) - $since > self::WITHOUT_A_REST && Coroutine::getCid() > 0) {
                $reading = Coroutine::getCid();
                $waits = true;
                Event::defer(static function () use ($reading, &$waits): void {
                    /** @var bool $waits false where the request was cancelled: it goes on by itself, and nobody is to be woken */
                    if ($waits) {
                        Coroutine::resume($reading);
                    }
                });
                try {
                    Coroutine::yield();
                } finally {
                    $waits = false;
                }
                $since = hrtime(true);
            }
        };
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

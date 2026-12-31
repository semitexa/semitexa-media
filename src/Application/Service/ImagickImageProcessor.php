<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service;

use Semitexa\Core\Attribute\CliOnly;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Media\Application\Service\ImageFile\ImageFacts;
use Semitexa\Media\Application\Service\ImageFile\Signature;
use Semitexa\Media\Domain\Contract\ImageProcessorInterface;
use Semitexa\Media\Domain\Exception\MediaProcessingException;
use Semitexa\Media\Domain\Enum\OutputFormat;
use Semitexa\Media\Domain\Enum\ResizeMode;
use Semitexa\Media\Domain\Model\ImageMetadata;
use Semitexa\Media\Domain\Model\ImageTransformPreset;

#[CliOnly]
#[SatisfiesServiceContract(of: ImageProcessorInterface::class)]
final class ImagickImageProcessor implements ImageProcessorInterface
{
    /**
     * Pixels (width x height x frames) an image may DECLARE before it is
     * decoded. A few KB of PNG can declare 100000x100000; decoding it
     * allocates the whole pixel buffer before any collection size check
     * runs, and takes the long-lived worker down with it.
     */
    #[Config(env: 'MEDIA_MAX_IMAGE_PIXELS', default: 100_000_000)]
    protected int $maxPixels = 100_000_000;

    public function isAvailable(): bool
    {
        return class_exists(\Imagick::class);
    }

    public function inspect(string $bytes): ImageMetadata
    {
        $imagick = $this->createImagick($bytes);

        try {
            $width       = $imagick->getImageWidth();
            $height      = $imagick->getImageHeight();
            $mimeType    = $this->resolveImagickMimeType($imagick->getImageFormat());
            $orientation = $this->resolveOrientation($imagick);
            $sha256      = hash('sha256', $bytes);

            return new ImageMetadata(
                width:       $width,
                height:      $height,
                mimeType:    $mimeType,
                sha256:      $sha256,
                byteSize:    strlen($bytes),
                orientation: $orientation,
            );
        } catch (MediaProcessingException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new MediaProcessingException("Imagick inspect failed: {$e->getMessage()}", $e);
        } finally {
            $imagick->clear();
        }
    }

    public function transform(string $bytes, ImageTransformPreset $preset): string
    {
        $imagick = $this->createImagick($bytes);

        try {
            // Auto-orient based on EXIF before any resize
            $imagick->autoOrient();

            $this->applyResize($imagick, $preset);

            if ($preset->stripMetadata) {
                $imagick->stripImage();
            }

            $result = $this->encode($imagick, $preset);
        } catch (MediaProcessingException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new MediaProcessingException("Imagick transform failed: {$e->getMessage()}", $e);
        } finally {
            $imagick->clear();
        }

        return $result;
    }

    private function applyResize(\Imagick $imagick, ImageTransformPreset $preset): void
    {
        $srcWidth  = $imagick->getImageWidth();
        $srcHeight = $imagick->getImageHeight();
        $dstWidth  = $preset->width  ?? $srcWidth;
        $dstHeight = $preset->height ?? $srcHeight;

        if ($srcWidth === $dstWidth && $srcHeight === $dstHeight) {
            return;
        }

        match ($preset->mode) {
            ResizeMode::Fit     => $this->resizeFit($imagick, $dstWidth, $dstHeight),
            ResizeMode::Cover   => $this->resizeCover($imagick, $dstWidth, $dstHeight),
            ResizeMode::Contain => $this->resizeContain($imagick, $dstWidth, $dstHeight, $preset->backgroundFill),
        };
    }

    private function resizeFit(\Imagick $imagick, int $width, int $height): void
    {
        $imagick->thumbnailImage($width, $height, true);
    }

    private function resizeCover(\Imagick $imagick, int $width, int $height): void
    {
        $srcWidth  = $imagick->getImageWidth();
        $srcHeight = $imagick->getImageHeight();

        $scaleX = $width  / $srcWidth;
        $scaleY = $height / $srcHeight;
        $scale  = max($scaleX, $scaleY);

        $scaledWidth  = (int) round($srcWidth  * $scale);
        $scaledHeight = (int) round($srcHeight * $scale);

        $imagick->resizeImage($scaledWidth, $scaledHeight, \Imagick::FILTER_LANCZOS, 1);

        $offsetX = (int) round(($scaledWidth  - $width)  / 2);
        $offsetY = (int) round(($scaledHeight - $height) / 2);

        $imagick->cropImage($width, $height, $offsetX, $offsetY);
        $imagick->setImagePage($width, $height, 0, 0);
    }

    private function resizeContain(\Imagick $imagick, int $width, int $height, ?string $backgroundFill): void
    {
        $imagick->thumbnailImage($width, $height, true);

        $actualWidth  = $imagick->getImageWidth();
        $actualHeight = $imagick->getImageHeight();

        if ($actualWidth === $width && $actualHeight === $height) {
            return;
        }

        $background = $backgroundFill ?? '#ffffff';
        $canvas     = new \Imagick();
        $canvas->newImage($width, $height, new \ImagickPixel($background));
        $canvas->setImageFormat($imagick->getImageFormat());

        $offsetX = (int) round(($width  - $actualWidth)  / 2);
        $offsetY = (int) round(($height - $actualHeight) / 2);

        $canvas->compositeImage($imagick, \Imagick::COMPOSITE_OVER, $offsetX, $offsetY);

        $imagick->clear();
        $imagick->addImage($canvas);
        $canvas->clear();
    }

    private function encode(\Imagick $imagick, ImageTransformPreset $preset): string
    {
        $format  = strtoupper($preset->format->value === 'jpeg' ? 'JPEG' : strtoupper($preset->format->value));
        $quality = $preset->quality;

        // JPEG has no alpha: left to the encoder, a transparent pixel comes out
        // black, so a logo uploaded as PNG got a black box. Flatten onto the fill.
        if ($preset->format === OutputFormat::Jpeg && $imagick->getImageAlphaChannel()) {
            $imagick->setImageBackgroundColor(new \ImagickPixel($preset->backgroundFill ?? '#ffffff'));
            $flattened = $imagick->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);

            try {
                return $this->blob($flattened, $format, $quality);
            } finally {
                $flattened->clear();
            }
        }

        return $this->blob($imagick, $format, $quality);
    }

    private function blob(\Imagick $imagick, string $format, int $quality): string
    {
        $imagick->setImageFormat($format);
        $imagick->setImageCompressionQuality($quality);

        return $imagick->getImageBlob();
    }

    private function resolveImagickMimeType(string $format): string
    {
        return match (strtolower($format)) {
            'jpeg', 'jpg' => 'image/jpeg',
            'png'         => 'image/png',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            // ImageMagick names a BMP by its header version: BMP3 is what
            // most tools write, and image/bmp3 matched no declared type.
            'bmp', 'bmp2', 'bmp3' => 'image/bmp',
            'tiff', 'tif', 'tiff64' => 'image/tiff',
            default       => 'image/' . strtolower($format),
        };
    }

    private function resolveOrientation(\Imagick $imagick): ?string
    {
        try {
            $orientation = $imagick->getImageOrientation();

            return match ($orientation) {
                \Imagick::ORIENTATION_TOPLEFT     => 'landscape',
                \Imagick::ORIENTATION_LEFTTOP,
                \Imagick::ORIENTATION_RIGHTTOP,
                \Imagick::ORIENTATION_LEFTBOTTOM  => 'portrait',
                default                           => null,
            };
        } catch (\Throwable) {
            return null;
        }
    }

    private function createImagick(string $bytes): \Imagick
    {
        if (!$this->isAvailable()) {
            throw new MediaProcessingException('Imagick extension is not available.');
        }

        if ($bytes === '') {
            throw new MediaProcessingException('Cannot process empty image bytes.');
        }

        self::assertWebRasterFormat($bytes);
        $this->assertDeclaredSizeWithinLimit($bytes);

        try {
            $imagick = new \Imagick();
            $imagick->readImageBlob($bytes);

            return $imagick;
        } catch (\ImagickException $e) {
            throw new MediaProcessingException("Failed to read image: {$e->getMessage()}", $e);
        }
    }

    /**
     * ImageMagick picked a decoder by sniffing the bytes, among the 215 the
     * image builds in (XPM, PCX, PNM…, under its default open policy), and
     * an upload declared image/jpeg went through whichever matched. Only the
     * formats a web page shows reach it now, told by their signature: no
     * ImageMagick decoder has seen the bytes yet. They are the ones the image's
     * ImageMagick reads and its policy.xml allows; it has no TIFF coder.
     */
    private static function assertWebRasterFormat(string $bytes): void
    {
        if (Signature::read($bytes) === null) {
            throw new MediaProcessingException('Not an image in a supported format (JPEG, PNG, GIF, WebP, AVIF or BMP).');
        }
    }

    /** Reads only the header (pingImageBlob), so an oversized image is refused before any pixel is allocated. */
    private function assertDeclaredSizeWithinLimit(string $bytes): void
    {
        // Zero is not "no limit": it would refuse every image with a message
        // blaming the image. Name the misconfiguration instead.
        if ($this->maxPixels < 1) {
            throw new \LogicException(sprintf(
                'MEDIA_MAX_IMAGE_PIXELS must be a positive integer, got %d.',
                $this->maxPixels,
            ));
        }

        try {
            $probe = new \Imagick();
            $probe->pingImageBlob($bytes);
            $pixels = $width = $height = 0;
            $frames = $probe->getNumberImages();
            if ($frames > ImageFacts::MAX_FRAMES) {
                throw new MediaProcessingException(sprintf('The animation has %d frames, and may have %d.', $frames, ImageFacts::MAX_FRAMES));
            }
            foreach ($probe as $frame) {
                $width = max($width, $frame->getImageWidth());
                $height = max($height, $frame->getImageHeight());
                $pixels += $frame->getImageWidth() * $frame->getImageHeight();
            }
            $probe->clear();
        } catch (\ImagickException $e) {
            throw new MediaProcessingException("Failed to read image: {$e->getMessage()}", $e);
        }

        if ($pixels > $this->maxPixels) {
            throw new MediaProcessingException(sprintf(
                'Image declares %dx%d (%d pixels over all frames), above the %d-pixel limit (MEDIA_MAX_IMAGE_PIXELS).',
                $width,
                $height,
                $pixels,
                $this->maxPixels,
            ));
        }
    }
}

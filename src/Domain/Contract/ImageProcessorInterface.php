<?php

declare(strict_types=1);

namespace Semitexa\Media\Domain\Contract;

use Semitexa\Core\Attribute\CliOnly;
use Semitexa\Media\Domain\Model\ImageMetadata;
use Semitexa\Media\Domain\Model\ImageTransformPreset;

/** Draws a picture, so never in a request: that reads one with ImageReaderInterface, and media:work draws its variants. */
#[CliOnly]
interface ImageProcessorInterface
{
    /**
     * Extract image metadata from raw bytes.
     *
     * @throws \Semitexa\Media\Domain\Exception\MediaProcessingException on corrupt or unsupported input
     */
    public function inspect(string $bytes): ImageMetadata;

    /**
     * Apply a transform preset to image bytes and return the resulting bytes.
     *
     * @throws \Semitexa\Media\Domain\Exception\MediaProcessingException on processing failure
     */
    public function transform(string $bytes, ImageTransformPreset $preset): string;

    public function isAvailable(): bool;
}

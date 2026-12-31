<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service\ImageFile;

/** What a picture file says of itself, and what its structure confirms. */
final readonly class ImageFacts
{
    /**
     * @param int $pixels width x height, over all frames of an animated file
     * @param int|null $orientation the EXIF tag, 1 to 8; null when the file has none
     */
    public function __construct(
        public int $width,
        public int $height,
        public int $pixels,
        public ?int $orientation = null,
    ) {}
}

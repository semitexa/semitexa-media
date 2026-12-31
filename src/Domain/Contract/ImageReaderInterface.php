<?php

declare(strict_types=1);

namespace Semitexa\Media\Domain\Contract;

use Semitexa\Media\Domain\Model\ImageMetadata;

/**
 * Reads what an uploaded picture is, in the request that takes it: size, type,
 * orientation, hash. It draws nothing; ImageProcessorInterface does, in media:work.
 */
interface ImageReaderInterface
{
    /** @throws \Semitexa\Media\Domain\Exception\MediaProcessingException on a damaged file or a format it does not take */
    public function read(string $bytes): ImageMetadata;
}

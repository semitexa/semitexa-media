<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Media\Domain\Contract\ImageReaderInterface;
use Semitexa\Media\Domain\Exception\MediaIngestException;
use Semitexa\Media\Domain\Model\ImageMetadata;

#[AsService]
final class MediaMetadataExtractor
{
    #[InjectAsReadonly]
    protected ImageReaderInterface $imageReader;

    /**
     * Extract metadata from raw image bytes.
     *
     * @throws MediaIngestException
     */
    public function extract(string $bytes, string $mimeType): ImageMetadata
    {
        if ($bytes === '') {
            throw new MediaIngestException('Image bytes are empty.');
        }

        try {
            return $this->imageReader->read($bytes);
        } catch (\Throwable $e) {
            throw new MediaIngestException("Failed to inspect image: {$e->getMessage()}", $e);
        }
    }

    /**
     * Compute SHA-256 hash of raw bytes.
     */
    public function computeHash(string $bytes): string
    {
        return hash('sha256', $bytes);
    }
}

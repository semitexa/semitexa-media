<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\OrmManager;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Media\Domain\Model\MediaAsset;
use Semitexa\Media\Configuration\MediaConfig;
use Semitexa\Media\Domain\Contract\MediaAssetRepositoryInterface;
use Semitexa\Media\Domain\Contract\MediaQuotaManagerInterface;
use Semitexa\Media\Domain\Exception\MediaIngestException;
use Semitexa\Media\Domain\Model\MediaCollection;
use Semitexa\Media\Domain\Enum\MediaAssetStatus;
use Semitexa\Media\Domain\Model\MediaAssetReference;
use Semitexa\Storage\Contract\StorageObjectStoreInterface;
use Semitexa\Storage\Value\StoredObjectDescriptor;

#[AsService]
final class MediaIngestService
{
    #[InjectAsReadonly]
    protected MediaConfig $config;

    #[InjectAsReadonly(optional: true)]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected MediaCollectionPolicyResolver $collectionResolver;

    #[InjectAsReadonly]
    protected MediaMetadataExtractor $metadataExtractor;

    #[InjectAsReadonly]
    protected MediaAssetFactory $assetFactory;

    #[InjectAsReadonly]
    protected MediaAssetRepositoryInterface $assetRepository;

    #[InjectAsReadonly]
    protected MediaVariantPlanner $variantPlanner;

    #[InjectAsReadonly]
    protected MediaQueueDispatcher $queueDispatcher;

    #[InjectAsReadonly]
    protected MediaQuotaManagerInterface $quotaManager;

    #[InjectAsReadonly]
    protected StorageObjectStoreInterface $storage;

    #[InjectAsReadonly]
    protected LoggerInterface $logger;

    public function ingestUploadedImage(
        string $contents,
        string $originalName,
        string $mimeType,
        string $collectionKey,
        string $tenantId,
        ?string $createdBy = null,
    ): MediaAssetReference {
        if ($contents === '') {
            throw new MediaIngestException('Image contents are empty.');
        }

        $collection = $this->collectionResolver->resolve($collectionKey, $tenantId);

        $this->validateMimeType($mimeType, $collection);
        $this->validateByteSize(strlen($contents), $collection);

        $metadata = $this->metadataExtractor->extract($contents, $mimeType);
        $this->assertBytesAreTheDeclaredType($metadata->mimeType, $mimeType);

        $this->validateDimensions($metadata->width, $metadata->height, $collection);

        $pathBuilder  = new OriginalStoragePathBuilder();
        $assetId      = $this->generateAssetId();
        $storagePath  = $pathBuilder->build($tenantId, $collectionKey, $assetId, $mimeType);

        $this->storage->put($storagePath, $contents, $mimeType);
        $this->removeIfRolledBack($storagePath);
        $this->reserveOrRemove($tenantId, $collection, $metadata->byteSize, $storagePath);

        $resource = $this->assetFactory->createFromUpload(
            metadata:        $metadata,
            originalFilename: $originalName,
            storagePath:     $storagePath,
            storageDriver:   $this->config->storageDriver(),
            collection:      $collection,
            tenantId:        $tenantId,
            createdBy:       $createdBy,
        );
        // Pin the pre-generated ID (readonly resource — rebuild the row).
        $resource = $this->assetRepository->save($resource->with(['id' => $assetId]));

        $this->markReady($resource);

        $variantResources = $this->variantPlanner->plan(
            $assetId,
            $tenantId,
            $collection,
            $this->config->variantMaxAttempts(),
        );

        foreach ($variantResources as $variant) {
            try {
                $this->queueDispatcher->dispatch($assetId, $variant);
            } catch (\Throwable $e) {
                // Log dispatch failure but do not fail ingest — variants can be retried
                $this->logger->error('Media queue dispatch failed', [
                    'asset_id' => $assetId,
                    'variant_key' => $variant->getVariantKey(),
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return new MediaAssetReference(
            assetId:       $assetId,
            collectionKey: $collectionKey,
            originalUrl:   $this->storage->url($storagePath),
        );
    }

    public function ingestStoredObject(
        StoredObjectDescriptor $object,
        string $collectionKey,
        string $tenantId,
        ?string $originalName = null,
        ?string $createdBy = null,
    ): MediaAssetReference {
        $mimeType = $object->mimeType ?? 'application/octet-stream';
        $fileName = $originalName ?? basename($object->path);

        $collection = $this->collectionResolver->resolve($collectionKey, $tenantId);

        $this->validateMimeType($mimeType, $collection);

        $contents = $this->readWithinLimit($object, $collection);
        if ($contents === null) {
            throw new MediaIngestException("Stored object not found at path '{$object->path}'.");
        }

        $this->validateByteSize(strlen($contents), $collection);

        $metadata = $this->metadataExtractor->extract($contents, $mimeType);
        $this->assertBytesAreTheDeclaredType($metadata->mimeType, $mimeType);

        $this->validateDimensions($metadata->width, $metadata->height, $collection);

        $assetId     = $this->generateAssetId();
        $pathBuilder = new OriginalStoragePathBuilder();
        $storagePath = $pathBuilder->build($tenantId, $collectionKey, $assetId, $mimeType);

        // Copy to canonical media path
        $this->storage->put($storagePath, $contents, $mimeType);
        $this->removeIfRolledBack($storagePath);
        $this->reserveOrRemove($tenantId, $collection, $metadata->byteSize, $storagePath);

        $resource = $this->assetFactory->createFromUpload(
            metadata:        $metadata,
            originalFilename: $fileName,
            storagePath:     $storagePath,
            storageDriver:   $object->driver,
            collection:      $collection,
            tenantId:        $tenantId,
            createdBy:       $createdBy,
        );
        $resource = $this->assetRepository->save($resource->with(['id' => $assetId]));

        $this->markReady($resource);

        $variantResources = $this->variantPlanner->plan(
            $assetId,
            $tenantId,
            $collection,
            $this->config->variantMaxAttempts(),
        );

        foreach ($variantResources as $variant) {
            try {
                $this->queueDispatcher->dispatch($assetId, $variant);
            } catch (\Throwable $e) {
                $this->logger->error('Media queue dispatch failed', [
                    'asset_id' => $assetId,
                    'variant_key' => $variant->getVariantKey(),
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return new MediaAssetReference(
            assetId:       $assetId,
            collectionKey: $collectionKey,
            originalUrl:   $this->storage->url($storagePath),
        );
    }

    /**
     * The type the bytes are, not only the one declared: an upload said
     * image/jpeg and was whatever it was, stored and served as declared.
     */
    private function assertBytesAreTheDeclaredType(string $detected, string $declared): void
    {
        if (self::canonicalMime($detected) !== self::canonicalMime($declared)) {
            throw new MediaIngestException("The file was declared '{$declared}' but is '{$detected}'.");
        }
    }

    private static function canonicalMime(string $mimeType): string
    {
        $mimeType = strtolower(trim(explode(';', $mimeType, 2)[0]));

        return match ($mimeType) {
            'image/jpg', 'image/pjpeg' => 'image/jpeg',
            'image/x-png' => 'image/png',
            'image/x-ms-bmp', 'image/x-bmp' => 'image/bmp',
            default => $mimeType,
        };
    }

    private function validateMimeType(string $mimeType, MediaCollection $collection): void
    {
        if (!$collection->isMimeTypeAllowed($mimeType)) {
            throw new MediaIngestException(
                "MIME type '{$mimeType}' is not allowed in collection '{$collection->getCollectionKey()}'."
            );
        }
    }

    /**
     * The stored object's bytes, refused by size before they are read. The
     * whole object was loaded first and measured after, so an object of
     * gigabytes filled the worker's memory before the collection's limit said
     * no. A size the descriptor or stat() gives refuses an oversized object
     * unread; either way the object is then read through a stream up to one
     * byte past the limit, since a recorded size can be stale (the object
     * replaced after it was described).
     */
    private function readWithinLimit(StoredObjectDescriptor $object, MediaCollection $collection): ?string
    {
        $limit = $collection->getMaxOriginalBytes();
        if ($limit === null) {
            return $this->storage->get($object->path);
        }

        $size = $object->size ?? $this->storage->stat($object->path)?->size;
        if ($size !== null) {
            $this->validateByteSize($size, $collection);
        }

        $stream = $this->storage->readStream($object->path);
        if (!is_resource($stream)) {
            return null;
        }
        try {
            $contents = stream_get_contents($stream, $limit + 1);
        } finally {
            fclose($stream);
        }
        if ($contents === false) {
            throw new MediaIngestException("Stored object at path '{$object->path}' could not be read.");
        }
        if (strlen($contents) > $limit) {
            throw new MediaIngestException(
                "File size exceeds the maximum of {$limit} bytes for collection '{$collection->getCollectionKey()}'."
            );
        }

        return $contents;
    }

    private function validateByteSize(int $byteSize, MediaCollection $collection): void
    {
        if ($collection->getMaxOriginalBytes() !== null && $byteSize > $collection->getMaxOriginalBytes()) {
            throw new MediaIngestException(
                "File size {$byteSize} bytes exceeds the maximum of {$collection->getMaxOriginalBytes()} bytes for collection '{$collection->getCollectionKey()}'."
            );
        }
    }

    private function validateDimensions(int $width, int $height, MediaCollection $collection): void
    {
        if ($collection->getMaxWidth() !== null && $width > $collection->getMaxWidth()) {
            throw new MediaIngestException(
                "Image width {$width}px exceeds the maximum of {$collection->getMaxWidth()}px for collection '{$collection->getCollectionKey()}'."
            );
        }

        if ($collection->getMaxHeight() !== null && $height > $collection->getMaxHeight()) {
            throw new MediaIngestException(
                "Image height {$height}px exceeds the maximum of {$collection->getMaxHeight()}px for collection '{$collection->getCollectionKey()}'."
            );
        }
    }

    private function markReady(MediaAsset $resource): void
    {
        $this->assetRepository->save($resource->with([
            'status' => MediaAssetStatus::Ready->value,
            'readyAt' => new \DateTimeImmutable(),
        ]));
    }

    /**
     * Inside the caller's transaction, the stored original goes again if it
     * rolls back: the asset row went with the rollback, and the file stayed in
     * storage for good, referenced by nothing.
     */
    /**
     * The quota is taken after the upload is stored: taken before, the
     * tenant's quota row stayed locked, inside a caller's transaction, through
     * the whole storage write (an S3 PUT), and every other upload of the
     * tenant waited on it. Over the quota, the stored file is removed.
     */
    private function reserveOrRemove(string $tenantId, MediaCollection $collection, int $byteSize, string $storagePath): void
    {
        try {
            $this->quotaManager->checkAndReserve($tenantId, $collection, $byteSize);
        } catch (\Throwable $e) {
            try {
                $this->storage->delete($storagePath);
            } catch (\Throwable) {
                // Its rollback work (removeIfRolledBack) tries again, if any.
            }
            throw $e;
        }
    }

    private function removeIfRolledBack(string $storagePath): void
    {
        if (!isset($this->orm)) {
            return;
        }
        $this->orm->getTransactionManager()->afterRollback(function () use ($storagePath): void {
            $this->storage->delete($storagePath);
        });
    }

    private function generateAssetId(): string
    {
        return \Semitexa\Orm\Application\Service\Uuid7::generate();
    }
}

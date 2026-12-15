<?php

declare(strict_types=1);

namespace Semitexa\Media\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Media\Application\Service\MediaCollectionPolicyResolver;
use Semitexa\Media\Application\Service\MediaCollectionRegistry;
use Semitexa\Media\Application\Service\MediaIngestService;
use Semitexa\Media\Application\Service\MediaMetadataExtractor;
use Semitexa\Media\Domain\Contract\ImageProcessorInterface;
use Semitexa\Media\Domain\Exception\MediaIngestException;
use Semitexa\Storage\Contract\StorageObjectStoreInterface;
use Semitexa\Storage\Value\StoredObjectDescriptor;
use Semitexa\Storage\Value\StoredObjectMetadata;

/**
 * ingestStoredObject() loaded the whole object and measured it after: an
 * object of gigabytes filled the worker's memory before the collection's
 * limit said no (tk-media-ingest-reads-whole-object-before-size-check).
 */
final class IngestRefusesBySizeBeforeReadingTest extends TestCase
{
    #[Test]
    public function an_object_the_descriptor_says_is_too_big_is_refused_unread(): void
    {
        $store = new IngestRecordingStore();
        $store->size = 5_000;

        $this->expectRefusal($store, new StoredObjectDescriptor('local', 'in/big.png', null, 5_000, 'image/png', null));
        // verify:accept-test-change the descriptor's size refuses it: the store is not asked anything, get() included
        self::assertSame([], $store->calls);
    }

    #[Test]
    public function an_object_stat_says_is_too_big_is_refused_unread(): void
    {
        $store = new IngestRecordingStore();
        $store->size = 5_000;

        $this->expectRefusal($store, new StoredObjectDescriptor('local', 'in/big.png', null, null, 'image/png', null));
        self::assertSame(['stat'], $store->calls);
    }

    #[Test]
    public function an_object_of_unknown_size_is_read_no_further_than_one_byte_past_the_limit(): void
    {
        $store = new IngestRecordingStore();
        $store->size = null;
        $store->bytes = str_repeat('x', 100_000);

        $this->expectRefusal($store, new StoredObjectDescriptor('local', 'in/big.png', null, null, 'image/png', null));
        self::assertSame(['stat', 'readStream'], $store->calls);
        self::assertGreaterThan(1_024, IngestCountingStream::$read);
        self::assertLessThan(20_000, IngestCountingStream::$read, 'a few stream chunks, not the 100,000-byte object');
    }

    /** A recorded size can be stale: the object replaced after it was described (CodeRabbit, media#41). */
    #[Test]
    public function a_recorded_size_that_fits_does_not_unbound_the_read(): void
    {
        $store = new IngestRecordingStore();
        $store->bytes = str_repeat('x', 100_000);

        $this->expectRefusal($store, new StoredObjectDescriptor('local', 'in/replaced.png', null, 512, 'image/png', null));
        self::assertSame(['readStream'], $store->calls);
        // The content refused it: more than the 1,024-byte limit was read, and no more than a few chunks.
        self::assertGreaterThan(1_024, IngestCountingStream::$read);
        self::assertLessThan(20_000, IngestCountingStream::$read);
    }

    /** id-media-ingest-limit-edge-tests: the limit is a maximum, not a bound one below it. */
    #[Test]
    public function an_object_of_exactly_the_limit_is_read_whole_and_inspected(): void
    {
        $store = new IngestRecordingStore();
        $store->bytes = str_repeat('x', 1_024);

        $inspected = $this->expectInspected($store, new StoredObjectDescriptor('local', 'in/exact.png', null, 1_024, 'image/png', null), 'avatars');

        self::assertSame(1_024, $inspected, 'every byte, none refused');
        self::assertSame(['readStream'], $store->calls);
    }

    #[Test]
    public function a_collection_with_no_limit_reads_the_object_whole(): void
    {
        $store = new IngestRecordingStore();
        $store->bytes = str_repeat('x', 100_000);

        $inspected = $this->expectInspected($store, new StoredObjectDescriptor('local', 'in/big.png', null, 100_000, 'image/png', null), 'banners');

        self::assertSame(100_000, $inspected);
        self::assertSame(['get'], $store->calls, 'no size asked, no bounded stream');
    }

    #[Test]
    public function a_missing_object_is_said_so_with_a_limit_or_without(): void
    {
        foreach (['avatars' => ['stat', 'readStream'], 'banners' => ['get']] as $collection => $calls) {
            $store = new IngestRecordingStore();
            $store->missing = true;
            try {
                $this->service($store)->ingestStoredObject(new StoredObjectDescriptor('local', 'in/gone.png', null, null, 'image/png', null), $collection, 'tenant-a');
                self::fail("a missing object was ingested into {$collection}");
            } catch (MediaIngestException $e) {
                self::assertStringContainsString("Stored object not found at path 'in/gone.png'.", $e->getMessage(), $collection);
            }
            self::assertSame($calls, $store->calls, $collection);
        }
    }

    private string $bytesBefore = '';

    private int $readBefore = 0;

    protected function setUp(): void
    {
        $this->bytesBefore = IngestCountingStream::$bytes;
        $this->readBefore = IngestCountingStream::$read;
    }

    /** Only what this test changed is undone: the wrapper if it registered it, the counters as they were. */
    protected function tearDown(): void
    {
        if (IngestRecordingStore::$registeredWrapper) {
            stream_wrapper_unregister('ingestcount');
            IngestRecordingStore::$registeredWrapper = false;
        }
        IngestCountingStream::$bytes = $this->bytesBefore;
        IngestCountingStream::$read = $this->readBefore;
    }

    private function expectRefusal(IngestRecordingStore $store, StoredObjectDescriptor $object): void
    {
        $service = $this->service($store);
        try {
            $service->ingestStoredObject($object, 'avatars', 'tenant-a');
            self::fail('an oversized object was accepted');
        } catch (MediaIngestException $e) {
            self::assertStringContainsString('exceeds the maximum of 1024 bytes', $e->getMessage());
        }
    }

    /** The bytes the ingest handed to inspection, which stops the ingest there. */
    private function expectInspected(IngestRecordingStore $store, StoredObjectDescriptor $object, string $collection): int
    {
        $service = $this->service($store);
        $inspected = null;
        $processor = self::createStub(ImageProcessorInterface::class);
        $processor->method('inspect')->willReturnCallback(static function (string $bytes) use (&$inspected): never {
            $inspected = strlen($bytes);
            throw new \RuntimeException('stop here');
        });
        $extractor = (new \ReflectionClass(MediaMetadataExtractor::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($extractor, 'imageProcessor'))->setValue($extractor, $processor);
        (new \ReflectionProperty($service, 'metadataExtractor'))->setValue($service, $extractor);
        try {
            $service->ingestStoredObject($object, $collection, 'tenant-a');
            self::fail('the ingest went past inspection');
        } catch (MediaIngestException $e) {
            self::assertStringContainsString('Failed to inspect image: stop here', $e->getMessage());
        }
        self::assertIsInt($inspected, 'inspection was reached');

        return $inspected;
    }

    private function service(IngestRecordingStore $store): MediaIngestService
    {
        $registry = (new \ReflectionClass(MediaCollectionRegistry::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($registry, 'providersLoaded'))->setValue($registry, true);
        $registry->register([
            'collectionKey' => 'avatars',
            'allowedMimeTypes' => ['image/png'],
            'transformPresets' => [],
            'maxOriginalBytes' => 1_024,
        ]);
        $registry->register([
            'collectionKey' => 'banners',
            'allowedMimeTypes' => ['image/png'],
            'transformPresets' => [],
        ]);
        $resolver = (new \ReflectionClass(MediaCollectionPolicyResolver::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($resolver, 'registry'))->setValue($resolver, $registry);

        $service = new MediaIngestService();
        (new \ReflectionProperty($service, 'collectionResolver'))->setValue($service, $resolver);
        (new \ReflectionProperty($service, 'storage'))->setValue($service, $store);

        return $service;
    }
}

final class IngestRecordingStore implements StorageObjectStoreInterface
{
    /** @var list<string> */
    public array $calls = [];

    public ?int $size = null;

    public string $bytes = '';

    public bool $missing = false;

    public static bool $registeredWrapper = false;

    public function put(string $path, string $contents, string $mimeType): void
    {
        $this->calls[] = 'put';
    }

    public function get(string $path): ?string
    {
        $this->calls[] = 'get';

        return $this->missing ? null : $this->bytes;
    }

    public function delete(string $path): bool
    {
        return true;
    }

    public function exists(string $path): bool
    {
        return true;
    }

    public function url(string $path): string
    {
        return '/' . $path;
    }

    public function stat(string $path): StoredObjectMetadata
    {
        $this->calls[] = 'stat';

        return new StoredObjectMetadata($path, true, $this->size);
    }

    /** @return resource|null */
    public function readStream(string $path)
    {
        $this->calls[] = 'readStream';
        if ($this->missing) {
            return null;
        }
        IngestCountingStream::$bytes = $this->bytes;
        IngestCountingStream::$read = 0;
        if (!in_array('ingestcount', stream_get_wrappers(), true)) {
            stream_wrapper_register('ingestcount', IngestCountingStream::class);
            self::$registeredWrapper = true;
        }

        $stream = fopen('ingestcount://object', 'rb');

        return $stream !== false ? $stream : throw new \RuntimeException('the counting stream did not open');
    }

    public function describe(string $path): ?StoredObjectDescriptor
    {
        return null;
    }
}

/** A stream over a string that counts the bytes handed out. */
final class IngestCountingStream
{
    public static string $bytes = '';

    public static int $read = 0;

    /** @var resource|null */
    public $context;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$bytes, $this->position, $count);
        $this->position += strlen($chunk);
        self::$read += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$bytes);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_close(): void
    {
    }
}

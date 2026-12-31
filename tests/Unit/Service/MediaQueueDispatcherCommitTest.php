<?php

declare(strict_types=1);

namespace Semitexa\Media\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Queue\QueueTransportFactoryInterface;
use Semitexa\Core\Queue\QueueTransportInterface;
use Semitexa\Core\Queue\QueueTransportRegistry;
use Semitexa\Core\Queue\WorkWaits;
use Semitexa\Core\Support\EnvFileCache;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Media\Application\Service\MediaQueueDispatcher;
use Semitexa\Media\Configuration\MediaConfig;
use Semitexa\Media\Domain\Model\MediaVariant;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/**
 * Published inside the caller's transaction, a broker handed the message to
 * a worker before the asset row was visible: dropped as "asset not found",
 * the variant was never made, and a rollback left the message behind.
 */
final class MediaQueueDispatcherCommitTest extends TestCase
{
    #[Test]
    public function a_variant_message_leaves_once_the_transaction_commits_and_never_after_a_rollback(): void
    {
        $published = new \ArrayObject();
        // Put back, not cleared, at the end: what was registered before is there for the tests after.
        $registry = [];
        foreach ((new \ReflectionClass(QueueTransportRegistry::class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            $registry[$property->getName()] = $property->getValue();
        }
        QueueTransportRegistry::reset();
        QueueTransportRegistry::register('test-broker', new class ($published) implements QueueTransportFactoryInterface {
            public function __construct(private \ArrayObject $published) {}
            public function create(): QueueTransportInterface
            {
                return new class ($this->published) implements QueueTransportInterface {
                    public function __construct(private \ArrayObject $published) {}
                    public function publish(string $queueName, string $payload): void { $this->published->append($queueName); }
                    public function consume(string $queueName, callable $callback): void {}
                };
            }
        });
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $config = new MediaConfig();
        foreach (['workerQueue' => 'media', 'workerTransport' => 'test-broker'] as $name => $value) {
            (new \ReflectionProperty(MediaConfig::class, $name))->setValue($config, $value);
        }
        $dispatcher = new MediaQueueDispatcher();
        (new \ReflectionProperty(MediaQueueDispatcher::class, 'config'))->setValue($dispatcher, $config);
        (new \ReflectionProperty(MediaQueueDispatcher::class, 'orm'))->setValue($dispatcher, $orm);
        $variant = new MediaVariant('v1', 't1', 'a1', 'thumb', 'queued');

        try {
            $orm->getTransactionManager()->run(function () use ($dispatcher, $variant, $published): void {
                $dispatcher->dispatch('a1', $variant);
                self::assertCount(0, $published, 'not before the commit');
            });
            self::assertSame(['media'], $published->getArrayCopy());

            try {
                $orm->getTransactionManager()->run(function () use ($dispatcher, $variant): void {
                    $dispatcher->dispatch('a1', $variant);
                    throw new \RuntimeException('rolled back');
                });
            } catch (\RuntimeException) {
            }
            self::assertCount(1, $published, 'a rollback publishes nothing');

            $dispatcher->dispatch('a1', $variant);
            self::assertCount(2, $published, 'outside a transaction it goes at once');
        } finally {
            foreach ($registry as $name => $value) {
                (new \ReflectionProperty(QueueTransportRegistry::class, $name))->setValue(null, $value);
            }
        }
    }

    /**
     * With EVENTS_ASYNC=0 the row is the job, and a worker that starts when
     * there is work learns of it from a file: written before the commit, it
     * woke the worker to a table without the row.
     */
    #[Test]
    public function a_worker_that_sleeps_is_told_once_the_row_can_be_seen(): void
    {
        $setting = getenv('WORKER_ON_DEMAND');
        $cwd = (string) getcwd();
        $statics = [];
        foreach ([EnvFileCache::class, ProjectRoot::class] as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                $statics[] = [$property, $property->isInitialized() ? $property->getValue() : null];
            }
        }
        $project = sys_get_temp_dir() . '/semitexa-media-tells-' . bin2hex(random_bytes(6));
        mkdir($project . '/src/modules', 0o777, true);
        file_put_contents($project . '/composer.json', '{}');
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $config = new MediaConfig();
        (new \ReflectionProperty(MediaConfig::class, 'workerTransport'))->setValue($config, 'in-memory');
        $dispatcher = new MediaQueueDispatcher();
        (new \ReflectionProperty(MediaQueueDispatcher::class, 'config'))->setValue($dispatcher, $config);
        (new \ReflectionProperty(MediaQueueDispatcher::class, 'orm'))->setValue($dispatcher, $orm);
        $variant = new MediaVariant('v1', 't1', 'a1', 'thumb', 'queued');
        $told = $project . '/var/run/work/' . WorkWaits::file('media:work');

        try {
            putenv('WORKER_ON_DEMAND=60');
            chdir($project);
            ProjectRoot::reset();
            self::assertSame($project, ProjectRoot::get(), 'the project is the one made here');

            try {
                $orm->getTransactionManager()->run(function () use ($dispatcher, $variant): void {
                    $dispatcher->dispatch('a1', $variant);
                    throw new \RuntimeException('rolled back');
                });
            } catch (\RuntimeException) {
            }
            self::assertFileDoesNotExist($told, 'no row, no work');

            $orm->getTransactionManager()->run(function () use ($dispatcher, $variant, $told): void {
                $dispatcher->dispatch('a1', $variant);
                self::assertFileDoesNotExist($told, 'not before the commit');
            });
            self::assertFileExists($told);

            unlink($told);
            $dispatcher->dispatch('a1', $variant);
            self::assertFileExists($told, 'outside a transaction at once');
        } finally {
            putenv($setting === false ? 'WORKER_ON_DEMAND' : "WORKER_ON_DEMAND={$setting}");
            chdir($cwd);
            foreach ($statics as [$property, $value]) {
                $property->setValue(null, $value);
            }
            foreach ([$told, $project . '/composer.json'] as $file) {
                is_file($file) && unlink($file);
            }
            foreach (['/var/run/work', '/var/run', '/var', '/src/modules', '/src', ''] as $dir) {
                is_dir($project . $dir) && rmdir($project . $dir);
            }
        }
    }
}

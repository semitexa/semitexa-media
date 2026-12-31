<?php

declare(strict_types=1);

namespace Semitexa\Media\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Queue\QueueTransportFactoryInterface;
use Semitexa\Core\Queue\QueueTransportRegistry;
use Semitexa\Core\Queue\Transport\InMemoryTransport;
use Semitexa\Media\Application\Service\MediaQueueDispatcher;
use Semitexa\Media\Application\Service\MediaWorker;
use Semitexa\Media\Configuration\MediaConfig;
use Semitexa\Media\Domain\Contract\MediaAssetRepositoryInterface;
use Semitexa\Media\Domain\Contract\MediaVariantRepositoryInterface;
use Semitexa\Media\Domain\Model\MediaVariant;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * EVENTS_ASYNC=0: the message of a variant to make went into a queue no other
 * process can read, and the variant waited for somebody to run media:drain.
 * Its row is the job now, and media:work takes it from there.
 */
final class MediaWorkerWithoutAQueueTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $env = [];
    /** @var array<int, callable|int> */
    private array $signals = [];
    private bool $async = false;
    /** @var array<int, int> */
    private array $blocked = [];

    protected function setUp(): void
    {
        foreach (['EVENTS_ASYNC', 'EVENTS_TRANSPORT'] as $key) {
            $this->env[$key] = getenv($key);
            putenv($key);
        }
        putenv('EVENTS_ASYNC=0');
        // media:work takes them over, as a process of its own may. Without pcntl it leaves them.
        if (function_exists('pcntl_async_signals')) {
            $this->async = pcntl_async_signals();
            pcntl_sigprocmask(SIG_SETMASK, [], $this->blocked);
            pcntl_sigprocmask(SIG_SETMASK, $this->blocked);
            foreach ([SIGTERM, SIGINT] as $signal) {
                $this->signals[$signal] = pcntl_signal_get_handler($signal);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
        foreach ($this->signals as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals($this->async);
            // pcntl_signal() lets through the signal it is given.
            pcntl_sigprocmask(SIG_SETMASK, $this->blocked);
        }
    }

    #[Test]
    public function until_idle_takes_every_variant_that_waits_and_ends(): void
    {
        $waiting = ['small', 'large', 'square'];
        $taken = [];
        $variants = self::createStub(MediaVariantRepositoryInterface::class);
        $variants->method('claimNext')->willReturnCallback(function () use (&$waiting, &$taken): ?MediaVariant {
            $key = array_shift($waiting);

            return $key === null ? null : new MediaVariant("v-{$key}", 't1', 'a1', $taken[] = $key, 'processing');
        });
        $variants->method('markFailedIfOwned')->willReturn(true);
        $worker = $this->worker($variants);

        $worker->run(null, null, untilIdle: true);

        self::assertSame(['small', 'large', 'square'], $taken);
        self::assertSame([], $waiting);
    }

    /** It would end at once, or never, and nobody would know which. */
    #[Test]
    public function until_idle_with_a_queue_is_refused(): void
    {
        $variants = $this->createMock(MediaVariantRepositoryInterface::class);
        $variants->expects(self::never())->method('claimNext');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("variants go to 'database'");
        $this->worker($variants)->run('database', null, untilIdle: true);
    }

    /** The message would stay in this process's memory for good. */
    #[Test]
    public function nothing_is_published_where_nobody_reads(): void
    {
        $registry = [];
        foreach ((new \ReflectionClass(QueueTransportRegistry::class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            $registry[$property->getName()] = $property->getValue();
        }
        $transport = $this->createMock(InMemoryTransport::class);
        $transport->expects(self::never())->method('publish');
        $factory = self::createStub(QueueTransportFactoryInterface::class);
        $factory->method('create')->willReturn($transport);
        $dispatcher = new MediaQueueDispatcher();
        (new \ReflectionProperty($dispatcher, 'config'))->setValue($dispatcher, self::config());

        try {
            QueueTransportRegistry::reset();
            // Now, or the first look into it would put its own in-memory transport over this one.
            QueueTransportRegistry::initialize();
            QueueTransportRegistry::register('in-memory', $factory);
            $dispatcher->dispatch('a1', new MediaVariant('v1', 't1', 'a1', 'thumb', 'queued'));
        } finally {
            foreach ($registry as $name => $value) {
                (new \ReflectionProperty(QueueTransportRegistry::class, $name))->setValue(null, $value);
            }
        }
    }

    private function worker(MediaVariantRepositoryInterface $variants): MediaWorker
    {
        $worker = new MediaWorker();
        // The asset is gone, so each variant is failed and nothing has to be drawn.
        foreach (['config' => self::config(), 'variantRepository' => $variants, 'assetRepository' => self::createStub(MediaAssetRepositoryInterface::class)] as $name => $value) {
            (new \ReflectionProperty($worker, $name))->setValue($worker, $value);
        }
        $worker->setOutput(new BufferedOutput());

        return $worker;
    }

    private static function config(): MediaConfig
    {
        $config = new MediaConfig();
        foreach (['workerQueue' => 'media', 'workerTransport' => ''] as $name => $value) {
            (new \ReflectionProperty(MediaConfig::class, $name))->setValue($config, $value);
        }

        return $config;
    }
}

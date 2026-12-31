<?php

declare(strict_types=1);

namespace Semitexa\Media\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\AsWorkerProcessSource;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\WorkerProcessSourceInterface;
use Semitexa\Core\Queue\QueueConfig;
use Semitexa\Core\Queue\WorkerProcess;
use Semitexa\Media\Configuration\MediaConfig;

/**
 * media:work on the queue MediaQueueDispatcher publishes variant jobs to;
 * without one (EVENTS_ASYNC=0) it takes the queued variants from their table.
 */
#[AsService]
#[AsWorkerProcessSource]
final class MediaWorkerProcesses implements WorkerProcessSourceInterface
{
    #[InjectAsReadonly]
    protected MediaConfig $config;

    public function workerProcesses(): array
    {
        $transport = $this->config->workerTransport() ?: QueueConfig::defaultTransport();
        if (QueueConfig::isProcessLocal($transport)) {
            return [new WorkerProcess(['media:work'])];
        }

        $queue = $this->config->workerQueue();

        return [new WorkerProcess(['media:work', $transport, $queue], reads: [$transport, $queue])];
    }
}

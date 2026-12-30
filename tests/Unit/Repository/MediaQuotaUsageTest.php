<?php

declare(strict_types=1);

namespace Semitexa\Media\Tests\Unit\Repository;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Media\Application\Db\MySQL\Model\MediaQuotaUsageResource;
use Semitexa\Media\Application\Db\MySQL\Repository\MediaQuotaUsageRepository;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/**
 * Every upload counts itself here, and a file that could not be counted is removed again. On SQLite the
 * statement was a syntax error, so no file could be uploaded, and the package had no test of it.
 */
final class MediaQuotaUsageTest extends TestCase
{
    private string $tenant;
    private ?OrmManager $orm = null;

    protected function setUp(): void
    {
        $this->tenant = 'quota-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->orm?->getAdapter()->execute('DELETE FROM media_quota_usage WHERE tenant_id = :t', ['t' => $this->tenant]);
        $this->orm = null;
    }

    /** @return iterable<string, array{string}> */
    public static function databases(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'MySQL' => ['mysql'];
    }

    #[Test]
    #[DataProvider('databases')]
    public function a_bucket_counts_what_is_uploaded_and_taken_away(string $driver): void
    {
        $quota = $this->quota($driver);

        $quota->incrementUsage($this->tenant, 'images', 100);
        self::assertSame([1, 100], $this->usage($quota, 'images'), 'the first file makes the row');

        $quota->incrementUsage($this->tenant, 'images', 9_000_000_000);
        self::assertSame([2, 9_000_000_100], $this->usage($quota, 'images'), 'the second adds to it');

        $quota->incrementUsage($this->tenant, 'documents', 7);
        self::assertSame([[2, 9_000_000_100], [1, 7]], [$this->usage($quota, 'images'), $this->usage($quota, 'documents')], 'each bucket for itself');

        $quota->decrementUsage($this->tenant, 'images', 100);
        self::assertSame([1, 9_000_000_000], $this->usage($quota, 'images'));
        $quota->decrementUsage($this->tenant, 'images', 9_000_000_001);
        self::assertSame([0, 0], $this->usage($quota, 'images'), 'never below zero');
        $quota->decrementUsage($this->tenant, 'images', 1);
        self::assertSame([0, 0], $this->usage($quota, 'images'));
    }

    /** What the recalculation does: the row an upload made is read, changed and stored again. */
    #[Test]
    #[DataProvider('databases')]
    public function a_row_an_upload_made_is_found_and_stored_again(string $driver): void
    {
        $quota = $this->quota($driver);
        $quota->incrementUsage($this->tenant, 'images', 100);

        $row = $quota->findByBucket($this->tenant, 'images');
        self::assertNotNull($row);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/', $row->getId());
        $quota->save($row->with(['originalBytes' => 250]));

        self::assertSame([1, 250], $this->usage($quota, 'images'));
        self::assertSame(1, (int) $this->orm?->getAdapter()->execute('SELECT COUNT(*) AS n FROM media_quota_usage WHERE tenant_id = :t', ['t' => $this->tenant])->rows[0]['n'], 'one row, not a second one');
    }

    /** @return array{int, int} files, bytes */
    private function usage(MediaQuotaUsageRepository $quota, string $bucket): array
    {
        $row = $quota->findByBucket($this->tenant, $bucket) ?? self::fail("No row of {$bucket}.");

        return [$row->getAssetCount(), $row->getOriginalBytes()];
    }

    private function quota(string $driver): MediaQuotaUsageRepository
    {
        $this->orm = $driver === 'sqlite'
            ? new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true))
            : new OrmManager();
        self::assertSame($driver, $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
        $models = $this->createStub(ClassDiscovery::class);
        $models->method('findClassesWithAttribute')->willReturn([MediaQuotaUsageResource::class]);
        $table = (new SchemaCollector($models, $driver))->collect();
        $exists = $driver === 'mysql' && $this->orm->getAdapter()->execute("SHOW TABLES LIKE 'media_quota_usage'")->rows !== [];
        if (!$exists) {
            $diff = $this->orm->getSchemaComparator()->compare($table);
            foreach ((new SyncEngine($this->orm->getAdapter()))->buildPlan($diff)->getOperations() as $made) {
                if (str_contains($made->sql, 'media_quota_usage')) {
                    $this->orm->getAdapter()->execute($made->sql);
                }
            }
        }
        $quota = new MediaQuotaUsageRepository();
        (new \ReflectionProperty(MediaQuotaUsageRepository::class, 'orm'))->setValue($quota, $this->orm);

        return $quota;
    }
}

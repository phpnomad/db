<?php

namespace PHPNomad\Database\Tests\Unit\Traits;

use PHPNomad\Cache\Interfaces\BulkCacheStrategy;
use PHPNomad\Cache\Interfaces\CachePolicy;
use PHPNomad\Cache\Interfaces\DisablesCacheReads;
use PHPNomad\Cache\Services\CacheableService;
use PHPNomad\Database\Interfaces\ClauseBuilder;
use PHPNomad\Database\Interfaces\QueryStrategy;
use PHPNomad\Database\Interfaces\Table;
use PHPNomad\Database\Providers\DatabaseServiceProvider;
use PHPNomad\Database\Services\TableSchemaService;
use PHPNomad\Database\Tests\TestCase;
use PHPNomad\Datastore\Interfaces\DataModel;
use PHPNomad\Datastore\Interfaces\ModelAdapter;
use PHPNomad\Events\Interfaces\EventStrategy;
use PHPNomad\Logger\Interfaces\LoggerStrategy;

require_once __DIR__ . '/WithDatastoreHandlerMethodsTest.php';

final class CollectionCacheReadTest extends TestCase
{
    /** @return array<string, array{int, bool, int}> */
    public function collectionStates(): array
    {
        return [
            'warm' => [100, false, 1],
            'mixed' => [80, false, 2],
            'cold' => [0, false, 2],
            'cache disabled' => [0, true, 1],
        ];
    }

    /** @dataProvider collectionStates */
    public function testWhereReturnsOrderedCompoundModelsWithoutReadingThemBack(
        int $warmCount,
        bool $disabled,
        int $queryCount
    ): void {
        $records = [];
        $warmValues = [];
        foreach (range(100, 1) as $position) {
            // Two tenants have the same record numbers.
            $tenant = $position % 2 + 1;
            $id = intdiv($position + 1, 2);
            $records[] = ['tenant' => (string)$tenant, 'id' => (string)$id, 'position' => $position];
            if ($position <= $warmCount) {
                $warmValues["$tenant/$id"] = new CollectionRecord($tenant, $id, $position);
            }
        }

        $policy = $this->createMock(CollectionReadPolicy::class);
        $policy->method('readsDisabled')->willReturn($disabled);
        $policy->method('shouldCache')->willReturn(!$disabled);
        $policy->method('getCacheKey')->willReturnCallback(static function (array $context): string {
            return $context['modelKey'];
        });

        $strategy = $this->createMock(BulkCacheStrategy::class);
        $strategy->expects(self::never())->method('exists');
        $strategy->expects(self::never())->method('get');
        $strategy->expects(self::never())->method('set');
        $strategy->expects(self::exactly($disabled ? 0 : 1))->method('getMultiple')
            ->willReturnCallback(static function (array $keys) use ($warmValues): array {
                self::assertCount(100, $keys);
                return array_intersect_key($warmValues, array_flip($keys));
            });
        $strategy->expects(self::exactly($disabled || $warmCount === 100 ? 0 : 1))->method('setMultiple')
            ->willReturnCallback(static function (array $values) use ($warmCount): void {
                self::assertCount(100 - $warmCount, $values);
                // Deliberately do not persist the values. The caller already has them.
            });

        $queries = $this->createMock(QueryStrategy::class);
        $builder = new CollectionQueryBuilder();
        $queries->expects(self::exactly($queryCount))->method('query')
            ->willReturnCallback(static function (CollectionQueryBuilder $query) use ($records, $warmCount, $disabled): array {
                if ($disabled) {
                    self::assertSame(['*'], $query->fields);
                    self::assertSame(17, $query->pageOffset);
                    return $records;
                }
                if ($query->fields === ['tenant', 'id']) {
                    self::assertSame(17, $query->pageOffset);
                    return array_map(static fn(array $row) => ['tenant' => $row['tenant'], 'id' => $row['id']], $records);
                }
                self::assertSame(['*'], $query->fields);
                self::assertSame(0, $query->pageOffset);
                $missing = array_values(array_filter($records, static fn(array $row) => $row['position'] > $warmCount));
                $clause = $query->clause;
                if (!$clause instanceof CollectionClauseBuilder) {
                    self::fail('The full-row query must restrict the collection to its missing identities.');
                }
                self::assertEqualsCanonicalizing(array_map(static fn(array $row) =>
                    ['tenant' => $row['tenant'], 'id' => $row['id']], $missing
                ), $clause->missingIds);
                // An IN query can return missing rows in a different order from the identity query.
                return array_reverse($missing);
            });

        $events = $this->createMock(EventStrategy::class);
        $provider = new DatabaseServiceProvider(
            $this->createMock(LoggerStrategy::class),
            $queries,
            $builder,
            new CollectionClauseBuilder(),
            new CacheableService($events, $strategy, $policy),
            $events
        );
        $table = $this->createMock(Table::class);
        $table->method('getFieldsForIdentity')->willReturn(['tenant', 'id']);
        $adapter = $this->createMock(ModelAdapter::class);
        $adapter->method('toModel')->willReturnCallback(static fn(array $row) =>
            new CollectionRecord((int)$row['tenant'], (int)$row['id'], $row['position'])
        );
        $handler = new CollectionDatastoreHandler(
            $provider,
            $table,
            $this->createMock(TableSchemaService::class),
            CollectionRecord::class,
            $adapter
        );

        $result = $handler->where([], 100, 17, 'position', 'DESC');
        self::assertSame(range(100, 1), array_map(static fn(CollectionRecord $record) => $record->position, $result));
    }
}

interface CollectionReadPolicy extends CachePolicy, DisablesCacheReads
{
}

final class CollectionDatastoreHandler extends DummyDatastoreHandler
{
    /** @return array{modelKey: string} */
    protected function getCacheContextForItem(array $identities): array
    {
        return ['modelKey' => $identities['tenant'] . '/' . $identities['id']];
    }
}

final class CollectionRecord implements DataModel
{
    public function __construct(private int $tenant, private int $id, public int $position)
    {
    }

    public function getIdentity(): array
    {
        // Adapters can construct the associative identity in a different order than the SQL driver.
        return ['id' => $this->id, 'tenant' => $this->tenant];
    }
}

final class CollectionQueryBuilder extends DummyQueryBuilder
{
    /** @var array<array-key, string> */
    public array $fields = [];
    public int $pageOffset = 0;
    public ?ClauseBuilder $clause = null;

    public function reset()
    {
        $this->pageOffset = 0;
        $this->clause = null;
        return $this;
    }

    public function where(?ClauseBuilder $clauseBuilder)
    {
        $this->clause = $clauseBuilder;
        return $this;
    }

    public function offset(int $offset)
    {
        $this->pageOffset = $offset;
        return $this;
    }


    public function select(string $field, string ...$fields)
    {
        $this->fields = array_merge([$field], $fields);
        return $this;
    }
}

final class CollectionClauseBuilder extends DummyClauseBuilder
{
    /** @var array<mixed> */
    public array $missingIds = [];

    public function andWhere($field, string $operator, ...$values)
    {
        if ($operator === 'IN') {
            $this->missingIds = $values;
        }
        return $this;
    }
}

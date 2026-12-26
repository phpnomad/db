<?php

namespace PHPNomad\Database\Tests\Unit\Abstracts;

use Mockery;
use PHPNomad\Database\Abstracts\JunctionTable;
use PHPNomad\Database\Factories\Column;
use PHPNomad\Database\Tests\TestCase;

class JunctionTableTest extends TestCase
{
    /**
     * Both columns form the primary key, which is never nullable in the
     * database. A definition that does not say so differs from the stored
     * columns every time the two are compared.
     */
    public function testDeclaresItsKeyColumnsAsTheDatabaseStoresThem(): void
    {
        $junction = Mockery::mock(JunctionTable::class)->makePartial();
        $junction->shouldReceive('getLeftColumnName')->andReturn('programId');
        $junction->shouldReceive('getRightColumnName')->andReturn('distributorId');

        $this->assertSame(
            [['programId', 'BIGINT', ['NOT NULL']], ['distributorId', 'BIGINT', ['NOT NULL']]],
            array_map(
                static fn (Column $column): array => [$column->getName(), $column->getType(), $column->getAttributes()],
                $junction->getColumns()
            )
        );
    }
}

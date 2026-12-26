<?php

namespace PHPNomad\Database\Tests\Unit\Factories\Columns;

use PHPNomad\Database\Factories\Columns\PrimaryKeyFactory;
use PHPNomad\Database\Tests\TestCase;

class PrimaryKeyFactoryTest extends TestCase
{
    /**
     * A primary key is never nullable in the database. A definition that does
     * not say so differs from the stored column every time the two are compared.
     */
    public function testDeclaresTheKeyAsTheDatabaseStoresIt(): void
    {
        $column = (new PrimaryKeyFactory())->toColumn();

        $this->assertSame('id', $column->getName());
        $this->assertSame('BIGINT', $column->getType());
        $this->assertSame(['NOT NULL', 'AUTO_INCREMENT', 'PRIMARY KEY'], $column->getAttributes());
    }
}

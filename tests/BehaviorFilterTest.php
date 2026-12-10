<?php

namespace ipl\Tests\Orm;

use ipl\Sql\Connection;
use ipl\Sql\Test\Databases;
use ipl\Stdlib\Filter;
use ipl\Stdlib\Filter\Rule;
use ipl\Tests\Orm\Lib\Model\Machine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BehaviorFilterTest extends TestCase
{
    use Databases;

    protected const UUIDS = [
        1 => '0f3b6a1e-5d2c-4b8a-9e7f-1a2b3c4d5e6f',
        2 => '9c8d7e6f-5a4b-4c3d-8e2f-1a0b9c8d7e6f',
        3 => 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d',
    ];

    #[DataProvider('databases')]
    public function testBinaryFiltersAcceptHexAndUuids(Connection $db): void
    {
        $this->insertMachines($db);

        $this->assertMachines($db, [1], Filter::equal('uuid', static::UUIDS[1]));
        $this->assertMachines($db, [1], Filter::equal('uuid', str_replace('-', '', static::UUIDS[1])));
        $this->assertMachines($db, [1, 3], Filter::equal('uuid', [static::UUIDS[1], static::UUIDS[3]]));
        $this->assertMachines($db, [2, 3, 4], Filter::unequal('uuid', static::UUIDS[1]));
        $this->assertMachines($db, [], Filter::equal('uuid', 'abc'));
    }

    #[DataProvider('databases')]
    public function testBinaryFiltersWithoutHexCompareText(Connection $db): void
    {
        $this->insertMachines($db);

        $this->assertMachines($db, [3], Filter::equal('label', 'cafe'));
        $this->assertMachines($db, [1, 3], Filter::equal('label', ['Web-1', 'cafe']));
        $this->assertMachines($db, [1], Filter::like('label', 'Web*'));
        $this->assertMachines($db, [2], Filter::like('label', '*100%*'));
        $this->assertMachines($db, [], Filter::like('label', 'db%*'));
        $this->assertMachines($db, [4], Filter::unlike('label', '*'));
        $this->assertMachines($db, [2], Filter::equal('label', "db 100%*\x00\xff"));
        $this->assertMachines($db, [1, 3, 4], Filter::unequal('label', "db 100%*\x00\xff"));
        $this->assertMachines($db, [2], Filter::like('label', "*\x00*"));
        $this->assertMachines($db, [2], Filter::like('label', "*\xff"));
        $this->assertMachines($db, [1, 3, 4], Filter::unlike('label', "*\x00\xff"));
    }

    /**
     * Assert that the given filter selects exactly the machines with the given IDs
     *
     * @param Connection $db
     * @param list<int> $expected
     * @param Rule $filter
     *
     * @return void
     */
    protected function assertMachines(Connection $db, array $expected, Rule $filter): void
    {
        $machines = Machine::on($db)
            ->columns(['id'])
            ->orderBy('id')
            ->filter($filter);

        $this->assertSame(
            $expected,
            array_map(fn(Machine $m): int => (int) $m['id'], iterator_to_array($machines, false)),
            sprintf('Machines for %s', var_export($filter, true)),
        );
    }

    protected function insertMachines(Connection $db): void
    {
        $binary = fn(?string $bytes): ?string => $bytes === null || $db->getConfig()->db !== 'pgsql'
            ? $bytes
            : sprintf('\\x%s', bin2hex($bytes));

        foreach (
            [
                [1, 'Web-1'],
                [2, "db 100%*\x00\xff"],
                [3, 'cafe'],
                [4, null],
            ] as [$id, $label]
        ) {
            $uuid = static::UUIDS[$id] ?? null;
            $db->insert('machine', [
                'id'    => $id,
                'uuid'  => $binary($uuid === null ? null : hex2bin(str_replace('-', '', $uuid))),
                'label' => $binary($label),
            ]);
        }
    }

    protected function createSchema(Connection $db, string $driver): void
    {
        if ($driver === 'pgsql') {
            $db->prepexec('CREATE TABLE machine (id INT PRIMARY KEY, uuid bytea, label bytea)');
        } else {
            $db->prepexec('CREATE TABLE machine (id INT PRIMARY KEY, uuid BINARY(16), label VARBINARY(255))');
        }
    }

    protected function dropSchema(Connection $db, string $driver): void
    {
        $db->prepexec('DROP TABLE IF EXISTS machine');
    }
}

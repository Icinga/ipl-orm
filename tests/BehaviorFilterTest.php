<?php

namespace ipl\Tests\Orm;

use ipl\Sql\Connection;
use ipl\Sql\Test\Databases;
use ipl\Stdlib\Filter;
use ipl\Stdlib\Filter\Rule;
use ipl\Tests\Orm\Lib\Model\Machine;
use ipl\Tests\Orm\Lib\Model\MachineState;
use ipl\Tests\Orm\Lib\Model\Office;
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
    public function testEnumFiltersIgnoreCase(Connection $db): void
    {
        $this->insertMachines($db);

        $this->assertMachines($db, [1], Filter::equal('state', 'RUNNING'));
        $this->assertMachines($db, [1, 3], Filter::equal('state', ['Running', 'STOPPED']));
        $this->assertMachines($db, [1], Filter::equal('state', MachineState::Running));
        $this->assertMachines($db, [2, 3, 4], Filter::unequal('state', 'Running'));
        $this->assertMachines($db, [1], Filter::like('state', 'RUNNING'));
        $this->assertMachines($db, [2, 3, 4], Filter::unlike('state', 'RUNNING'));
        $this->assertMachines($db, [1, 2, 3], Filter::like('state', '*'));
        $this->assertMachines($db, [4], Filter::unlike('state', '*'));
    }

    #[DataProvider('databases')]
    public function testEnumFiltersWithWildcardsAreMatchedByTheDatabase(Connection $db): void
    {
        $this->insertMachines($db);

        $this->assertMachines($db, [2], Filter::like('state', 'p*'));
        $this->assertMachines($db, [1, 2], Filter::like('state', '*ing'));
        $this->assertMachines($db, [3, 4], Filter::unlike('state', '*ing'));
        $this->assertMachines($db, [], Filter::like('state', 'P*'));
    }

    #[DataProvider('databases')]
    public function testEnumFiltersThatMatchNoCaseSendNoValue(Connection $db): void
    {
        $this->insertMachines($db);

        $this->assertMachines($db, [], Filter::equal('state', 'unknown'));
        $this->assertMachines($db, [], Filter::equal('state', ['unknown', 'other']));
        $this->assertMachines($db, [], Filter::like('state', 'x*'));
        $this->assertMachines($db, [1, 2, 3, 4], Filter::unequal('state', 'unknown'));
        $this->assertMachines($db, [1, 2, 3, 4], Filter::unlike('state', 'x*'));
        $this->assertMachines($db, [1], Filter::any(Filter::equal('state', 'unknown'), Filter::equal('id', 1)));
    }

    #[DataProvider('databases')]
    public function testNegatedEnumFilterTargetingAToManyRelation(Connection $db): void
    {
        $this->insertMachines($db);

        $offices = Office::on($db)
            ->columns(['office.city'])
            ->orderBy('office.id')
            ->filter(Filter::unequal('machine.state', 'STOPPED'));

        $this->assertSame(['London'], array_column(iterator_to_array($offices), 'city'));
    }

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

        $db->insert('office', ['id' => 1, 'city' => 'London']);
        $db->insert('office', ['id' => 2, 'city' => 'Paris']);
        foreach (
            [
                [1, 1, 'running', 'Web-1'],
                [2, 1, 'pending', "db 100%*\x00\xff"],
                [3, 2, 'stopped', 'cafe'],
                [4, 2, null, null],
            ] as [$id, $officeId, $state, $label]
        ) {
            $uuid = static::UUIDS[$id] ?? null;
            $db->insert('machine', [
                'id'        => $id,
                'office_id' => $officeId,
                'uuid'      => $binary($uuid === null ? null : hex2bin(str_replace('-', '', $uuid))),
                'state'     => $state,
                'label'     => $binary($label),
            ]);
        }
    }

    protected function createSchema(Connection $db, string $driver): void
    {
        $db->prepexec('CREATE TABLE office (id INT PRIMARY KEY, city VARCHAR(255))');
        if ($driver === 'pgsql') {
            $db->prepexec("CREATE TYPE machine_state AS ENUM ('running', 'pending', 'stopped')");
            // Icinga schemas define LIKE for enum columns, which PostgreSQL does not support itself.
            $db->prepexec(
                'CREATE FUNCTION anynonarrayliketext(anynonarray, text) RETURNS bool'
                . ' LANGUAGE sql STABLE STRICT AS $$ SELECT $1::text LIKE $2 $$',
            );
            $db->prepexec(
                'CREATE OPERATOR ~~ (LEFTARG = anynonarray, RIGHTARG = text, PROCEDURE = anynonarrayliketext)',
            );
            $db->prepexec(
                'CREATE FUNCTION anynonarraynotliketext(anynonarray, text) RETURNS bool'
                . ' LANGUAGE sql STABLE STRICT AS $$ SELECT NOT ($1 LIKE $2) $$',
            );
            $db->prepexec(
                'CREATE OPERATOR !~~ (LEFTARG = anynonarray, RIGHTARG = text, PROCEDURE = anynonarraynotliketext)',
            );
            $db->prepexec(
                'CREATE TABLE machine (id INT PRIMARY KEY, office_id INT, uuid bytea, state machine_state,'
                . ' label bytea)',
            );
        } else {
            $db->prepexec(
                'CREATE TABLE machine (id INT PRIMARY KEY, office_id INT, uuid BINARY(16),'
                . " state ENUM('running', 'pending', 'stopped') COLLATE utf8mb4_bin, label VARBINARY(255))",
            );
        }
    }

    protected function dropSchema(Connection $db, string $driver): void
    {
        $db->prepexec('DROP TABLE IF EXISTS machine');
        $db->prepexec('DROP TABLE IF EXISTS office');
        if ($driver === 'pgsql') {
            $db->prepexec('DROP TYPE IF EXISTS machine_state');
            $db->prepexec('DROP OPERATOR IF EXISTS !~~ (anynonarray, text)');
            $db->prepexec('DROP OPERATOR IF EXISTS ~~ (anynonarray, text)');
            $db->prepexec('DROP FUNCTION IF EXISTS anynonarraynotliketext(anynonarray, text)');
            $db->prepexec('DROP FUNCTION IF EXISTS anynonarrayliketext(anynonarray, text)');
        }
    }
}

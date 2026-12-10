<?php

namespace ipl\Tests\Orm\Lib\Model;

use ipl\Orm\Behavior\Binary;
use ipl\Orm\Behaviors;
use ipl\Orm\Model;

class Machine extends Model
{
    public function getTableName(): string
    {
        return 'machine';
    }

    public function getKeyName(): string
    {
        return 'id';
    }

    public function getColumns(): array
    {
        return [
            'uuid',
            'label',
        ];
    }

    public function createBehaviors(Behaviors $behaviors): void
    {
        $behaviors->add(new Binary(['uuid']));
        $behaviors->add(new Binary(['label'], hexFilters: false));
    }
}

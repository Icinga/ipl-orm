<?php

namespace ipl\Tests\Orm\Lib\Model;

use ipl\Orm\Behavior\Binary;
use ipl\Orm\Behavior\EnumCast;
use ipl\Orm\Behaviors;
use ipl\Orm\Model;
use ipl\Orm\Relations;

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
            'office_id',
            'uuid',
            'state',
            'label',
        ];
    }

    public function createBehaviors(Behaviors $behaviors): void
    {
        $behaviors->add(new Binary(['uuid']));
        $behaviors->add(new Binary(['label'], hexFilters: false));
        $behaviors->add(new EnumCast(MachineState::class, ['state'], caseInsensitive: true));
    }

    public function createRelations(Relations $relations): void
    {
        $relations->belongsTo('office', Office::class);
    }
}

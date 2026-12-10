<?php

namespace ipl\Tests\Orm\Lib\Model;

enum MachineState: string
{
    case Running = 'running';
    case Pending = 'pending';
    case Stopped = 'stopped';
}

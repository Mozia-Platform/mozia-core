<?php

namespace App\Enums;

enum LifecycleHookPhase: string
{
    case Before = 'before';
    case After = 'after';
}

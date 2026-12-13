<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Enums;

/** Why a pre-flight check stopped an AI call (2.0). */
enum BlockKind: string
{
    case Budget = 'budget';
    case KillSwitch = 'kill_switch';
    case Policy = 'policy';
    case Approval = 'approval';
    case Guardrail = 'guardrail';
}

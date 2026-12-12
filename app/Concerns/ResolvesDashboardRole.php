<?php

namespace App\Concerns;

use App\Enums\RoleEnum;

trait ResolvesDashboardRole
{
    public static function defaultDashboardRoute(?string $role): string
    {
        return match ($role) {
            RoleEnum::ADMIN, RoleEnum::DEVELOPER => 'dashboard.admin',
            // User & RS: dashboard RS (widget kotor/bersih/register + detail linen).
            RoleEnum::RS, RoleEnum::USER => 'dashboard.rs',
            default => 'dashboard.laundry',
        };
    }
}

<?php

namespace App\Providers;

use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Models\AdminUser;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn ($user = null): bool => self::staffMaySee());
    }

    public static function staffMaySee(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof AdminUser && $admin->can(AdminPermission::SystemMaintain->value);
    }
}

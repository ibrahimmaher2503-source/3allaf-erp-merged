<?php

declare(strict_types=1);

namespace App\Modules\Platform\Support;

use App\Models\User;
use App\Modules\Platform\Models\Store;

final class AuthenticatedLanding
{
    public function destination(User $user): string
    {
        if (($scopeSetup = $this->scopeSetupDestination($user)) !== null) {
            return $scopeSetup;
        }

        $dashboard = $user->can('dashboard_reports.view');
        if ($user->can('pos_sales.view') && ! $user->hasGlobalApplicationAccess()) {
            $cashierOnly = $user->roles()->where('roles.status', 'active')->pluck('roles.code')->all() === ['cashier'];
            if ($cashierOnly || ! $dashboard) {
                if (Store::query()->visibleTo($user)->activeSellingOutlet()->exists()) {
                    return route('pos');
                }
                if ($cashierOnly) {
                    return route('home');
                }
                // A sales viewer without an outlet can still use sales reports.
                return route('sales.invoices');
            }
        }

        if ($dashboard) {
            return route('dashboard');
        }

        // Use the same permission-filtered links as the user's sidebar.
        foreach (app(ApplicationNavigation::class)->for($user, app()->getLocale()) as $group) {
            foreach ($group['items'] ?? [] as $item) {
                if (! empty($item['route']) && ! empty($item['url']) && $item['url'] !== '#') {
                    return $item['url'];
                }
            }
        }

        return route('home');
    }

    public function scopeSetupDestination(User $user): ?string
    {
        if (! app(UserManagementScope::class)->canManageGlobalRoles($user)
            || ! $user->can('users_roles_permissions.view')
            || Store::query()->visibleTo($user)->where('status', 'active')->exists()) {
            return null;
        }

        return route('admin.authorization-baseline', [
            'setup' => 'true',
            'setup_step' => 'users-scopes',
        ]);
    }
}

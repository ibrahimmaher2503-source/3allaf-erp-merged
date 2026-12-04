<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $permissions = [
            ['code' => 'pricing_lists.view', 'module' => 'pricing_lists', 'action' => 'view', 'sensitivity' => 'normal'],
            ['code' => 'pricing_lists.manage', 'module' => 'pricing_lists', 'action' => 'manage', 'sensitivity' => 'sensitive'],
            ['code' => 'pricing_lists.approve', 'module' => 'pricing_lists', 'action' => 'approve', 'sensitivity' => 'sensitive'],
            ['code' => 'pricing_lists.overrides', 'module' => 'pricing_lists', 'action' => 'override', 'sensitivity' => 'sensitive'],
            ['code' => 'pricing_lists.assign', 'module' => 'pricing_lists', 'action' => 'assign', 'sensitivity' => 'sensitive'],
        ];

        foreach ($permissions as $permission) {
            DB::table('permissions')->insertOrIgnore([
                'code' => $permission['code'],
                'module' => $permission['module'],
                'action' => $permission['action'],
                'sensitivity' => $permission['sensitivity'],
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('code', array_column($permissions, 'code'))
            ->where('status', 'active')
            ->pluck('id');

        if ($permissionIds->isEmpty()) {
            return;
        }

        $roleIds = DB::table('roles')
            ->whereIn('code', ['system-administrator', 'company-owner'])
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        // These permissions predate the repair and may already carry role grants.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permisos = [
            'cancelar_pedido',
            'aplicar_descuento',
            'cambiar_precio_pedido',
        ];

        foreach ($permisos as $nombre) {
            Permission::firstOrCreate(['name' => $nombre, 'guard_name' => 'web']);
        }

        $administrador = Role::query()->where('name', 'administrador')->where('guard_name', 'web')->first();
        if ($administrador) {
            $administrador->givePermissionTo($permisos);
        }

        $cajero = Role::query()->where('name', 'cajero')->where('guard_name', 'web')->first();
        if ($cajero) {
            $cajero->revokePermissionTo($permisos);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $administrador = Role::query()->where('name', 'administrador')->where('guard_name', 'web')->first();
        if ($administrador) {
            $administrador->revokePermissionTo(['aplicar_descuento', 'cambiar_precio_pedido']);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};

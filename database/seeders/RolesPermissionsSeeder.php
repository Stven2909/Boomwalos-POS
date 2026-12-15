<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            'crear_pedido',
            'cobrar_pedido',
            'cancelar_pedido',
            'aplicar_descuento',
            'cambiar_precio_pedido',
            'gestionar_productos',
            'gestionar_combos',
            'gestionar_mesas',
            'gestionar_notas_cocina',
            'gestionar_usuarios',
            'gestionar_establecimientos',
            'gestionar_marca',
            'gestionar_configuracion_pos',
            'abrir_caja',
            'cerrar_caja',
            'ver_reportes',
            'ver_impresoras',
            'gestionar_impresoras',
            'gestionar_solicitudes_fiscales',
            'gestionar_configuracion_fiscal',
            'ver_ventas_fiscales',
            'reintentar_sincronizacion_fiscal',
            'solicitar_documento_fiscal',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $administrador = Role::firstOrCreate(['name' => 'administrador', 'guard_name' => 'web']);
        $cajero = Role::firstOrCreate(['name' => 'cajero', 'guard_name' => 'web']);

        $administrador->syncPermissions([
            'crear_pedido',
            'cobrar_pedido',
            'cancelar_pedido',
            'aplicar_descuento',
            'cambiar_precio_pedido',
            'gestionar_productos',
            'gestionar_combos',
            'gestionar_mesas',
            'gestionar_notas_cocina',
            'gestionar_usuarios',
            'gestionar_establecimientos',
            'gestionar_marca',
            'gestionar_configuracion_pos',
            'abrir_caja',
            'cerrar_caja',
            'ver_reportes',
            'ver_impresoras',
            'gestionar_impresoras',
            'gestionar_solicitudes_fiscales',
            'gestionar_configuracion_fiscal',
            'ver_ventas_fiscales',
            'reintentar_sincronizacion_fiscal',
            'solicitar_documento_fiscal',
        ]);

        $cajero->syncPermissions([
            'crear_pedido',
            'cobrar_pedido',
            'abrir_caja',
            'cerrar_caja',
            'ver_impresoras',
        ]);

        // cancelar_pedido, aplicar_descuento y cambiar_precio_pedido quedan exclusivos
        // del rol administrador (en caja el cajero puede solicitar PIN de administrador).
    }
}

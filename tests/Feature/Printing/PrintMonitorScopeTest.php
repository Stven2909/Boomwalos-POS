<?php

namespace Tests\Feature\Printing;

use App\Contracts\EstablishmentContextInterface;
use App\Enums\EstadoImpresion;
use App\Enums\TipoConexionImpresora;
use App\Enums\TipoImpresora;
use App\Enums\TipoTrabajoImpresion;
use App\Filament\Pages\Printing\PrintMonitor;
use App\Models\Establecimiento;
use App\Models\Impresora;
use App\Models\TrabajoImpresion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El monitor de impresión debe listar el CORTE_CAJA del cierre de turno
 * aunque la impresora de tickets sea global (establecimiento_id null),
 * que es el caso por defecto cuando hay una sola impresora de caja.
 */
class PrintMonitorScopeTest extends TestCase
{
    use RefreshDatabase;

    private Establecimiento $establishment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->establishment = Establecimiento::create([
            'nombre' => 'Pupusería Monitor',
            'direccion' => 'Dirección de prueba',
        ]);

        app(EstablishmentContextInterface::class)->set($this->establishment->getKey());
    }

    private function impresora(?int $establecimientoId, string $nombre): Impresora
    {
        return Impresora::create([
            'nombre' => $nombre,
            'tipo' => TipoImpresora::TICKET,
            'conexion' => TipoConexionImpresora::PDF,
            'establecimiento_id' => $establecimientoId,
            'activa' => true,
        ]);
    }

    private function corte(Impresora $impresora): TrabajoImpresion
    {
        return TrabajoImpresion::create([
            'impresora_id' => $impresora->getKey(),
            'tipo_trabajo' => TipoTrabajoImpresion::CORTE_CAJA,
            'estado' => EstadoImpresion::PENDIENTE,
            'contenido' => 'CORTE DE CAJA',
        ]);
    }

    private function idsVisibles(): array
    {
        return (new PrintMonitor)->getJobsProperty()->pluck('id')->all();
    }

    public function test_corte_en_impresora_global_se_ve_en_la_sucursal_activa(): void
    {
        $trabajo = $this->corte($this->impresora(null, 'Cajero Virtual'));

        $this->assertContains($trabajo->getKey(), $this->idsVisibles());
    }

    public function test_corte_en_impresora_de_la_sucursal_activa_se_ve(): void
    {
        $trabajo = $this->corte($this->impresora($this->establishment->getKey(), 'Cajero Sucursal'));

        $this->assertContains($trabajo->getKey(), $this->idsVisibles());
    }

    public function test_corte_de_otra_sucursal_no_se_ve(): void
    {
        $otra = Establecimiento::create([
            'nombre' => 'Otra sucursal',
            'direccion' => 'Dirección de prueba',
        ]);

        $trabajo = $this->corte($this->impresora($otra->getKey(), 'Cajero Otra'));

        $this->assertNotContains($trabajo->getKey(), $this->idsVisibles());
    }
}

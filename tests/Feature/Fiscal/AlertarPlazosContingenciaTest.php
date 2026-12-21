<?php

namespace Tests\Feature\Fiscal;

use App\Application\Printing\RenderDteTicket;
use App\Enums\EstadoColaVentaFiscal;
use App\Enums\EstadoVentaFiscal;
use App\Enums\MetodoPago;
use App\Enums\TipoPedido;
use App\Models\Categoria;
use App\Models\ConfiguracionFiscal;
use App\Models\Establecimiento;
use App\Models\EventoAuditoria;
use App\Models\Impresora;
use App\Models\Producto;
use App\Models\SesionCaja;
use App\Models\User;
use App\Models\VentaFiscalPos;
use App\Services\CobroService;
use App\Services\PedidoService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AlertarPlazosContingenciaTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Establecimiento $establishment;

    private Producto $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);

        $this->cashier = User::factory()->create([
            'usuario' => '61',
            'password' => '1234',
        ]);
        $this->cashier->assignRole('cajero');

        $this->establishment = Establecimiento::create([
            'nombre' => 'Los Boomwalos Restaurante',
            'direccion' => 'Los Planes de Renderos',
        ]);

        $category = Categoria::create(['nombre' => 'Pupusas']);
        $this->product = Producto::create([
            'categoria_id' => $category->getKey(),
            'nombre' => 'Pupusa de frijol',
            'precio' => 1.50,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->cashier->getKey(),
            'monto_inicial' => 0,
            'fecha_apertura' => now(),
        ]);

        Impresora::create([
            'nombre' => 'Ticket',
            'tipo' => 'TICKET',
            'activa' => true,
            'configuracion' => ['driver' => 'queue'],
        ]);

        ConfiguracionFiscal::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'razon_social' => 'INVERSIONES TICAS S. A. DE C. V.',
            'nit' => '06141601141064',
            'ambiente' => '00',
            'codigo_establecimiento' => 'M001',
            'codigo_punto_venta' => 'P001',
            'fiscal_habilitada' => true,
            'cliente_key' => 'est-alert',
            'cliente_secret' => 'secret-alert',
            'intentos_maximos' => 3,
        ]);

        config(['fiscal.url' => 'http://127.0.0.1:1', 'fiscal.probe_timeout' => 1]);
    }

    private function crearVentaEnContingencia(int $horasAtras, bool $sellada = false): VentaFiscalPos
    {
        $service = app(PedidoService::class);
        $pedido = $service->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $service->addProduct($pedido, $this->product, $this->cashier);

        $pago = app(CobroService::class)->charge($pedido->fresh(), MetodoPago::EFECTIVO, '5.00', $this->cashier);
        $venta = VentaFiscalPos::where('pago_id', $pago->getKey())->firstOrFail();

        $inicio = now()->subHours($horasAtras);
        $venta->update([
            'estado' => $sellada ? EstadoVentaFiscal::SINCRONIZADO->value : EstadoVentaFiscal::NO->value,
            'fecha_emision' => $inicio,
        ]);

        $venta->cola()->update([
            'contingencia' => true,
            'contingencia_desde' => $inicio,
            'estado' => $sellada ? EstadoColaVentaFiscal::ENVIADO->value : EstadoColaVentaFiscal::PENDIENTE->value,
        ]);

        return $venta->fresh('cola');
    }

    public function test_alertas_de_contingencia_clasifican_18h_24h_72h_sin_duplicar_ni_tocar_selladas(): void
    {
        Queue::fake();

        $ventaReciente = $this->crearVentaEnContingencia(5);
        $venta18h = $this->crearVentaEnContingencia(19);
        $venta24h = $this->crearVentaEnContingencia(30);
        $venta72h = $this->crearVentaEnContingencia(80);
        $ventaSellada = $this->crearVentaEnContingencia(96, sellada: true);

        $this->artisan('fiscal:contingencia:alertar')
            ->expectsOutputToContain('18h: 1 | 24h: 1 | 72h (Informe Técnico): 1')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('evento_auditorias', [
            'entidad_tipo' => VentaFiscalPos::class,
            'entidad_id' => $ventaReciente->getKey(),
        ]);

        $this->assertDatabaseMissing('evento_auditorias', [
            'entidad_tipo' => VentaFiscalPos::class,
            'entidad_id' => $ventaSellada->getKey(),
        ]);

        $this->assertDatabaseHas('evento_auditorias', [
            'entidad_tipo' => VentaFiscalPos::class,
            'entidad_id' => $venta18h->getKey(),
            'tipo_evento' => 'contingencia_alerta_18h',
        ]);

        $this->assertDatabaseHas('evento_auditorias', [
            'entidad_tipo' => VentaFiscalPos::class,
            'entidad_id' => $venta24h->getKey(),
            'tipo_evento' => 'contingencia_alerta_24h',
        ]);

        $evento72 = EventoAuditoria::query()
            ->where('entidad_tipo', VentaFiscalPos::class)
            ->where('entidad_id', $venta72h->getKey())
            ->where('tipo_evento', 'contingencia_alerta_72h_informe_tecnico')
            ->firstOrFail();

        $this->assertStringContainsString('dte_events.codigo_generacion', (string) ($evento72->payload['accion_recomendada'] ?? ''));
        $this->assertStringContainsString('posfact:contingencia:informe-presentado {codigoEvento}', (string) ($evento72->payload['accion_recomendada'] ?? ''));

        // Segunda corrida no duplica registros de auditoría para el mismo nivel.
        $this->artisan('fiscal:contingencia:alertar')->assertExitCode(0);
        $this->assertSame(3, EventoAuditoria::where('entidad_tipo', VentaFiscalPos::class)->count());
    }

    public function test_venta_fiscal_persiste_ambiente_y_reimpresion_lo_respeta_si_cambia_config(): void
    {
        Queue::fake();

        $venta = $this->crearVentaEnContingencia(1, sellada: true);
        $this->assertSame('00', $venta->ambiente);

        // Simulamos cambio posterior de configuración del establecimiento a producción ('01').
        ConfiguracionFiscal::query()->update(['ambiente' => '01']);

        $venta->update([
            'codigo_generacion' => '33333333-4444-5555-6666-777777777777',
            'numero_control' => 'DTE-01-M001P001-000000000000099',
            'sello_recepcion' => 'SELLO-PRUEBA-00',
        ]);

        $render = app(RenderDteTicket::class)->render($venta->fresh());
        $this->assertStringContainsString('ambiente=00', $render);
    }

    public function test_ccf_rechaza_actividad_fuera_de_cat019_y_distrito_fuera_de_formato_en_cobro_service(): void
    {
        Queue::fake();

        $service = app(PedidoService::class);
        $pedido = $service->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $service->addProduct($pedido, $this->product, $this->cashier);

        try {
            app(CobroService::class)->charge(
                $pedido->fresh(),
                MetodoPago::EFECTIVO,
                '5.00',
                $this->cashier,
                null,
                [
                    'tipo_dte' => '03',
                    'receptor' => [
                        'nit' => '06141203181110',
                        'nrc' => '1234567',
                        'nombre' => 'Empresa Formato S.A.',
                        'codActividad' => '62', // inexistente en CAT-019
                        'descActividad' => 'Programación',
                        'departamento' => '06',
                        'municipio' => '23',
                        'distrito' => '14',
                        'direccion' => 'San Salvador',
                    ],
                ],
            );
            $this->fail('Debió rechazar codActividad inexistente en CAT-019.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ccf', $e->errors());
        }

        try {
            app(CobroService::class)->charge(
                $pedido->fresh(),
                MetodoPago::EFECTIVO,
                '5.00',
                $this->cashier,
                null,
                [
                    'tipo_dte' => '03',
                    'receptor' => [
                        'nit' => '06141203181110',
                        'nrc' => '1234567',
                        'nombre' => 'Empresa Formato S.A.',
                        'codActividad' => '62010',
                        'descActividad' => 'Desarrollo de software', // descripción no oficial
                        'departamento' => '06',
                        'municipio' => '23',
                        'distrito' => '14',
                        'direccion' => 'San Salvador',
                    ],
                ],
            );
            $this->fail('Debió rechazar descripción de actividad distinta a la oficial de CAT-019.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ccf', $e->errors());
        }

        try {
            app(CobroService::class)->charge(
                $pedido->fresh(),
                MetodoPago::EFECTIVO,
                '5.00',
                $this->cashier,
                null,
                [
                    'tipo_dte' => '03',
                    'receptor' => [
                        'nit' => '06141203181110',
                        'nrc' => '1234567',
                        'nombre' => 'Empresa Formato S.A.',
                        'codActividad' => '62010',
                        'descActividad' => 'Programación Informática',
                        'departamento' => '06',
                        'municipio' => '23',
                        'distrito' => '1', // inválido: debe ser 2 dígitos
                        'direccion' => 'San Salvador',
                    ],
                ],
            );
            $this->fail('Debió rechazar distrito de 1 dígito.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ccf', $e->errors());
        }

        $this->assertDatabaseCount('pagos', 0);
    }
}

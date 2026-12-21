<?php

namespace Tests\Feature\Fiscal;

use App\Application\Fiscal\FiscalApiException;
use App\Application\Fiscal\InvalidacionCcfService;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InvalidacionCcfTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Establecimiento $establishment;

    private Producto $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);

        $this->admin = User::factory()->create([
            'usuario' => '91',
            'password' => '1234',
        ]);
        $this->admin->assignRole('administrador');

        $this->establishment = Establecimiento::create([
            'nombre' => 'Los Boomwalos Restaurante',
            'direccion' => 'Los Planes de Renderos',
        ]);

        $category = Categoria::create(['nombre' => 'Pupusas']);
        $this->product = Producto::create([
            'categoria_id' => $category->getKey(),
            'nombre' => 'Pupusa mixta',
            'precio' => 3.00,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->admin->getKey(),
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
            'cliente_key' => 'est-inv',
            'cliente_secret' => 'secret-inv',
            'intentos_maximos' => 3,
        ]);

        config(['fiscal.url' => 'https://apifact.test', 'fiscal.probe_timeout' => 1]);
    }

    private function crearVentaSellada(string $tipoDte = '01', ?Carbon $fecha = null): VentaFiscalPos
    {
        $service = app(PedidoService::class);
        $pedido = $service->startOrder(TipoPedido::PARA_LLEVAR, $this->admin);
        $service->addProduct($pedido, $this->product, $this->admin);

        $pago = app(CobroService::class)->charge($pedido->fresh(), MetodoPago::EFECTIVO, '5.00', $this->admin);
        $venta = VentaFiscalPos::where('pago_id', $pago->getKey())->firstOrFail();

        $venta->update([
            'estado' => EstadoVentaFiscal::SINCRONIZADO->value,
            'codigo_generacion' => '11111111-1111-4111-8111-111111111111',
            'numero_control' => 'DTE-01-M001P001-000000000000011',
            'sello_recepcion' => str_repeat('S', 40),
            'fecha_emision' => $fecha ?? now(),
            'sincronizado_at' => $fecha ?? now(),
        ]);

        $payload = (array) $venta->cola->payload_envio;
        $payload['tipoDte'] = $tipoDte;
        $venta->cola->update([
            'payload_envio' => $payload,
            'estado' => EstadoColaVentaFiscal::ENVIADO->value,
        ]);

        return $venta->fresh(['cola', 'pedido']);
    }

    private function datosInvalidacionValidos(): array
    {
        return [
            'motivo' => 'Cliente solicitó Crédito Fiscal posterior al cobro',
            'nombre_responsable' => 'Carlos Administrador',
            'tip_doc_responsable' => '13',
            'num_doc_responsable' => '012345678',
            'nombre_solicita' => 'María Representante',
            'tip_doc_solicita' => '13',
            'num_doc_solicita' => '098765432',
        ];
    }

    private function datosCcfValidos(): array
    {
        return [
            'nit' => '0614-120318-111-0',
            'nrc' => '123456-7',
            'nombre' => 'Empresa Cliente S.A. de C.V.',
            'nombre_comercial' => 'Empresa Cliente',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Programación Informática',
            'departamento' => '06',
            'municipio' => '23',
            'distrito' => '14',
            'direccion' => 'Colonia Escalón, San Salvador',
            'telefono' => '22334455',
            'correo' => 'facturas@cliente.example',
        ];
    }

    public function test_invalida_asincrono_sondea_hasta_sealed_emite_03_y_reasigna_tracking(): void
    {
        Queue::fake();

        $fechaOriginal = Carbon::create(2026, 12, 10, 11, 30, 0, 'America/El_Salvador');
        $venta = $this->crearVentaSellada('01', $fechaOriginal);
        $uuidEvento = 'EEEEEEEE-EEEE-4EEE-8EEE-EEEEEEEEEEEE';
        $uuidCcf = '22222222-2222-4222-8222-222222222222';
        $controlCcf = 'DTE-03-M001P001-000000000000001';
        $selloCcf = str_repeat('C', 40);

        $llamadas = [];
        $pollCount = 0;

        Http::fake(function (Request $request) use (&$llamadas, &$pollCount, $uuidEvento, $uuidCcf, $controlCcf, $selloCcf) {
            $llamadas[] = [$request->method(), $request->url(), $request->data()];

            // Realista: POST /eventos responde 202 con NO_SEAL (encolado).
            if ($request->method() === 'POST' && str_contains($request->url(), '/eventos')) {
                return Http::response([
                    'codigoGeneracion' => $uuidEvento,
                    'tipoEvento' => 'INVALIDACION',
                    'estadoFiscal' => 'NO_SEAL',
                ], 202);
            }

            // Polling GET /eventos: 1.er sondeo NO_SEAL, 2.º sondeo SEALED.
            if ($request->method() === 'GET' && str_contains($request->url(), '/eventos')) {
                $pollCount++;

                return Http::response([
                    'data' => [[
                        'codigo_generacion' => $uuidEvento,
                        'tipo_evento' => 'INVALIDACION',
                        'estado_fiscal' => $pollCount >= 2 ? 'SEALED' : 'NO_SEAL',
                    ]],
                ], 200);
            }

            if (str_contains($request->url(), '/pos/emitir')) {
                return Http::response([
                    'codigoGeneracion' => $uuidCcf,
                    'numeroControl' => $controlCcf,
                    'selloRecepcion' => $selloCcf,
                    'estadoFiscal' => 'SEALED',
                ], 200);
            }

            if (str_contains($request->url(), '/reasignar')) {
                return Http::response([
                    'success' => true,
                    'codigo_generacion' => $uuidCcf,
                ], 200);
            }

            return Http::response([], 404);
        });

        $actualizada = app(InvalidacionCcfService::class)->invalidarYReemitirCcf(
            $venta,
            $this->datosInvalidacionValidos(),
            $this->datosCcfValidos(),
            $this->admin,
            guardarFrecuente: true,
            maxPollAttempts: 5,
            pollSleepMs: 0,
        );

        $this->assertSame(2, $pollCount);
        $this->assertCount(5, $llamadas); // POST eventos, GET eventos x2, POST emitir, POST reasignar
        $this->assertSame(2, $llamadas[0][2]['tipoAnulacion']);
        $this->assertSame('03', $llamadas[3][2]['tipoDte']);
        $this->assertSame('14', $llamadas[3][2]['cliente']['distrito']);
        $this->assertSame($uuidCcf, $llamadas[4][2]['codigo_generacion']);

        $this->assertSame($uuidCcf, $actualizada->codigo_generacion);
        $this->assertSame($controlCcf, $actualizada->numero_control);
        $this->assertSame('03', $actualizada->cola->payload_envio['tipoDte']);
        $this->assertArrayNotHasKey('_reemision_ccf_fecha', $actualizada->cola->payload_envio);

        $auditoria = EventoAuditoria::query()
            ->where('entidad_tipo', VentaFiscalPos::class)
            ->where('entidad_id', $venta->getKey())
            ->where('tipo_evento', 'dte_invalidado_y_reemitido_ccf')
            ->firstOrFail();

        $this->assertSame($fechaOriginal->toIso8601String(), $auditoria->payload['fecha_emision_original']);
        $this->assertTrue($auditoria->payload['portal_reasignado']);
    }

    public function test_reintento_tras_fallo_en_reasignar_envia_misma_fecha_emision_sin_409(): void
    {
        Queue::fake();

        $venta = $this->crearVentaSellada('01');
        $uuidCcf = '33333333-3333-4333-8333-333333333333';
        $fechasEmitidas = [];
        $intentoReasignar = 0;

        Http::fake(function (Request $request) use (&$fechasEmitidas, &$intentoReasignar, $uuidCcf) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/eventos')) {
                return Http::response(['tipoEvento' => 'INVALIDACION', 'estadoFiscal' => 'SEALED'], 202);
            }

            if (str_contains($request->url(), '/pos/emitir')) {
                $fechasEmitidas[] = $request->data()['fecha_emision'] ?? null;

                return Http::response([
                    'codigoGeneracion' => $uuidCcf,
                    'numeroControl' => 'DTE-03-M001P001-000000000000002',
                    'selloRecepcion' => str_repeat('D', 40),
                    'estadoFiscal' => 'SEALED',
                ], 200);
            }

            if (str_contains($request->url(), '/reasignar')) {
                $intentoReasignar++;
                if ($intentoReasignar === 1) {
                    return Http::response(['error' => 'TEMP_ERROR'], 503);
                }

                return Http::response(['success' => true, 'codigo_generacion' => $uuidCcf], 200);
            }

            return Http::response([], 404);
        });

        // Intento 1: /reasignar falla con 503.
        try {
            app(InvalidacionCcfService::class)->invalidarYReemitirCcf(
                $venta,
                $this->datosInvalidacionValidos(),
                $this->datosCcfValidos(),
                $this->admin,
                maxPollAttempts: 2,
                pollSleepMs: 0,
            );
            $this->fail('Debió propagar el 503 de /reasignar.');
        } catch (FiscalApiException $e) {
            $this->assertSame(503, $e->status);
        }

        // Avanzamos el reloj 10 segundos antes del reintento.
        Carbon::setTestNow(now()->addSeconds(10));

        try {
            $actualizada = app(InvalidacionCcfService::class)->invalidarYReemitirCcf(
                $venta->fresh(['cola', 'pedido']),
                $this->datosInvalidacionValidos(),
                $this->datosCcfValidos(),
                $this->admin,
                maxPollAttempts: 2,
                pollSleepMs: 0,
            );

            // Ambas llamadas a /pos/emitir enviaron exactamente la MISMA fecha_emision determinista.
            $this->assertCount(2, $fechasEmitidas);
            $this->assertSame($fechasEmitidas[0], $fechasEmitidas[1]);
            $this->assertSame($uuidCcf, $actualizada->codigo_generacion);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_404_en_reasignar_no_aborta_ccf_ya_emitido(): void
    {
        Queue::fake();

        $venta = $this->crearVentaSellada('01');
        $uuidCcf = '44444444-4444-4444-8444-444444444444';

        Http::fake(function (Request $request) use ($uuidCcf) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/eventos')) {
                return Http::response(['tipoEvento' => 'INVALIDACION', 'estadoFiscal' => 'SEALED'], 202);
            }
            if (str_contains($request->url(), '/pos/emitir')) {
                return Http::response([
                    'codigoGeneracion' => $uuidCcf,
                    'numeroControl' => 'DTE-03-M001P001-000000000000003',
                    'selloRecepcion' => str_repeat('E', 40),
                    'estadoFiscal' => 'SEALED',
                ], 200);
            }
            if (str_contains($request->url(), '/reasignar')) {
                return Http::response(['error' => 'PEDIDO_NO_ENCONTRADO'], 404);
            }

            return Http::response([], 404);
        });

        $actualizada = app(InvalidacionCcfService::class)->invalidarYReemitirCcf(
            $venta,
            $this->datosInvalidacionValidos(),
            $this->datosCcfValidos(),
            $this->admin,
            maxPollAttempts: 2,
            pollSleepMs: 0,
        );

        $this->assertSame($uuidCcf, $actualizada->codigo_generacion);
        $auditoria = EventoAuditoria::query()
            ->where('entidad_id', $venta->getKey())
            ->where('tipo_evento', 'dte_invalidado_y_reemitido_ccf')
            ->firstOrFail();
        $this->assertFalse($auditoria->payload['portal_reasignado']);
    }

    public function test_invalidacion_01_a_03_conserva_propina_desde_cola_payload_envio(): void
    {
        Queue::fake();

        $venta = $this->crearVentaSellada('01');
        $payloadOriginal = $venta->cola->payload_envio;
        $payloadOriginal['propina'] = 1.60;
        $venta->cola->update(['payload_envio' => $payloadOriginal]);

        $uuidCcf = '55555555-5555-4555-8555-555555555555';
        $payloadCcfCapturado = null;

        Http::fake(function (Request $request) use ($uuidCcf, &$payloadCcfCapturado) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/eventos')) {
                return Http::response(['tipoEvento' => 'INVALIDACION', 'estadoFiscal' => 'SEALED'], 202);
            }
            if (str_contains($request->url(), '/pos/emitir')) {
                $payloadCcfCapturado = json_decode($request->body(), true);

                return Http::response([
                    'codigoGeneracion' => $uuidCcf,
                    'numeroControl' => 'DTE-03-M001P001-000000000000004',
                    'selloRecepcion' => str_repeat('F', 40),
                    'estadoFiscal' => 'SEALED',
                ], 200);
            }
            if (str_contains($request->url(), '/reasignar')) {
                return Http::response(['reasignado' => true], 200);
            }

            return Http::response([], 404);
        });

        $actualizada = app(InvalidacionCcfService::class)->invalidarYReemitirCcf(
            $venta->fresh(['cola', 'pedido']),
            $this->datosInvalidacionValidos(),
            $this->datosCcfValidos(),
            $this->admin,
            maxPollAttempts: 2,
            pollSleepMs: 0,
        );

        $this->assertSame($uuidCcf, $actualizada->codigo_generacion);
        $this->assertNotNull($payloadCcfCapturado);
        $this->assertSame('03', $payloadCcfCapturado['tipoDte']);
        $this->assertEquals(1.60, (float) ($payloadCcfCapturado['propina'] ?? 0));
    }

    public function test_si_sondeo_agota_intentos_o_rechaza_nunca_emite_ccf(): void
    {
        Queue::fake();

        $venta = $this->crearVentaSellada('01');
        $emitirLlamado = false;

        Http::fake(function (Request $request) use (&$emitirLlamado) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/eventos')) {
                return Http::response(['tipoEvento' => 'INVALIDACION', 'estadoFiscal' => 'NO_SEAL'], 202);
            }
            if ($request->method() === 'GET' && str_contains($request->url(), '/eventos')) {
                return Http::response([
                    'data' => [['tipo_evento' => 'INVALIDACION', 'estado_fiscal' => 'NO_SEAL']],
                ], 200);
            }
            if (str_contains($request->url(), '/pos/emitir')) {
                $emitirLlamado = true;
            }

            return Http::response([], 200);
        });

        try {
            app(InvalidacionCcfService::class)->invalidarYReemitirCcf(
                $venta,
                $this->datosInvalidacionValidos(),
                $this->datosCcfValidos(),
                $this->admin,
                maxPollAttempts: 2,
                pollSleepMs: 0,
            );
            $this->fail('No debió continuar si el sondeo agotó intentos sin SEALED.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('invalidacion', $e->errors());
            $this->assertStringContainsString('reintento es seguro', collect($e->errors())->flatten()->first());
        }

        $this->assertFalse($emitirLlamado);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $venta->fresh()->codigo_generacion);
    }

    public function test_bloquea_plazos_vencidos_y_documentos_ficticios_antes_de_llamar_api(): void
    {
        Queue::fake();
        Http::fake();

        Carbon::setTestNow(Carbon::create(2026, 12, 20, 10, 0, 0, 'America/El_Salvador'));

        try {
            $ventaReciente = $this->crearVentaSellada('01', now());
            $invalidacionFicticia = $this->datosInvalidacionValidos();
            $invalidacionFicticia['num_doc_responsable'] = '000000000';

            try {
                app(InvalidacionCcfService::class)->invalidarYReemitirCcf(
                    $ventaReciente,
                    $invalidacionFicticia,
                    $this->datosCcfValidos(),
                    $this->admin,
                    maxPollAttempts: 1,
                    pollSleepMs: 0,
                );
                $this->fail('Debió bloquear responsable ficticio 000000000.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('responsable', $e->errors());
            }

            $ventaVieja01 = $this->crearVentaSellada('01', Carbon::create(2026, 9, 10, 12, 0, 0, 'America/El_Salvador'));
            try {
                app(InvalidacionCcfService::class)->validarPlazo($ventaVieja01, '01');
                $this->fail('Debió bloquear FE 01 fuera de 3 meses.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('plazo', $e->errors());
            }

            $ventaVieja03 = $this->crearVentaSellada('03', Carbon::create(2026, 11, 25, 12, 0, 0, 'America/El_Salvador'));
            try {
                app(InvalidacionCcfService::class)->validarPlazo($ventaVieja03, '03');
                $this->fail('Debió bloquear CCF 03 fuera de 10 días hábiles.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('Nota de Crédito', collect($e->errors())->flatten()->first());
            }

            Http::assertNothingSent();
        } finally {
            Carbon::setTestNow();
        }
    }
}

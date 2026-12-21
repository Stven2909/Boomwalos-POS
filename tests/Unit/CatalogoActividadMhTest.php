<?php

namespace Tests\Unit;

use App\Support\CatalogoActividadMh;
use Tests\TestCase;

class CatalogoActividadMhTest extends TestCase
{
    public function test_comando_de_verificacion_contra_el_xlsx_esta_en_verde(): void
    {
        $this->artisan('catalogo:actividad:verificar')
            ->expectsOutputToContain('Catálogo de actividad económica MH (CAT-019) verificado correctamente.')
            ->expectsOutputToContain('774 actividades únicas, 79 con cero inicial y 111 filas de grupo ignoradas; descripciones de 5 a 144 caracteres.')
            ->assertSuccessful();
    }

    public function test_catalogo_conserva_codigos_como_texto_y_cardinalidades_oficiales(): void
    {
        $actividades = CatalogoActividadMh::actividades();

        $this->assertCount(774, $actividades);
        $this->assertSame('01111', $actividades[0]['codigo']);
        $this->assertSame('Cultivo de cereales excepto arroz y para forrajes', $actividades[0]['nombre']);
        $this->assertSame('10006', $actividades[773]['codigo']);
        $this->assertSame('Comerciante', $actividades[773]['nombre']);

        $codigos = array_column($actividades, 'codigo');

        $this->assertCount(774, array_unique($codigos));
        $this->assertCount(79, array_filter($codigos, fn (string $codigo): bool => str_starts_with($codigo, '0')));
        $this->assertSame([], array_values(array_filter(
            $actividades,
            fn (array $actividad): bool => ! is_string($actividad['codigo'])
                || ! is_string($actividad['nombre'])
                || preg_match('/^\d{5}$/', $actividad['codigo']) !== 1,
        )));
        $this->assertSame(144, max(array_map(fn (array $actividad): int => mb_strlen($actividad['nombre'], 'UTF-8'), $actividades)));

        $this->assertTrue(CatalogoActividadMh::existe('01111'));
        $this->assertTrue(CatalogoActividadMh::existe('10006'));
        $this->assertSame('Restaurantes', CatalogoActividadMh::descripcion('56101'));
        $this->assertSame('Pupusería', CatalogoActividadMh::descripcion('56106'));
        $this->assertFalse(CatalogoActividadMh::existe('47110'));
        $this->assertFalse(CatalogoActividadMh::existe('00000'));
        $this->assertSame('Catálogo MH CAT-019 publicado el 01/07/2026', CatalogoActividadMh::version());
    }

    public function test_busca_por_codigo_o_descripcion_sin_distinguir_mayusculas_ni_acentos(): void
    {
        $sinAcentos = CatalogoActividadMh::buscar('programacion informatica', 10);
        $this->assertContains('62010', array_column($sinAcentos, 'codigo'));
        $this->assertSame('Programación Informática', CatalogoActividadMh::descripcion('62010'));

        $mayusculas = CatalogoActividadMh::buscar('PUPUSERIA', 10);
        $this->assertContains('56106', array_column($mayusculas, 'codigo'));

        $porCodigo = CatalogoActividadMh::buscar('01111', 10);
        $this->assertSame('01111', $porCodigo[0]['codigo']);
        $this->assertSame('01111 — Cultivo de cereales excepto arroz y para forrajes', $porCodigo[0]['etiqueta']);

        $porDescripcion = CatalogoActividadMh::buscar('restaurantes', 10);
        $this->assertContains('56101', array_column($porDescripcion, 'codigo'));

        $this->assertCount(5, CatalogoActividadMh::buscar('', 5));
        $this->assertSame([], CatalogoActividadMh::buscar('zzzz-no-existe', 10));
        $this->assertSame(0, CatalogoActividadMh::coincidencias('zzzz-no-existe'));
        $this->assertGreaterThanOrEqual(1, CatalogoActividadMh::coincidencias('programacion informatica'));
    }

    public function test_valida_la_pareja_codigo_y_descripcion_oficial(): void
    {
        $this->assertTrue(CatalogoActividadMh::esOficial('62010', 'Programación Informática'));
        $this->assertFalse(CatalogoActividadMh::esOficial('62010', 'Programación informática'));
        $this->assertFalse(CatalogoActividadMh::esOficial('62010', 'Desarrollo de software'));
        $this->assertNull(CatalogoActividadMh::validar('62010', 'Programación Informática'));

        $descripcionDistinta = CatalogoActividadMh::validar('62010', 'Desarrollo de software');
        $this->assertIsString($descripcionDistinta);
        $this->assertStringContainsString('no coincide', $descripcionDistinta);
        $this->assertStringContainsString('Programación Informática', $descripcionDistinta);

        $inexistente = CatalogoActividadMh::validar('47110', 'Comercio al por menor');
        $this->assertIsString($inexistente);
        $this->assertStringContainsString('no existe', $inexistente);

        $vacio = CatalogoActividadMh::validar('', '');
        $this->assertIsString($vacio);
        $this->assertStringContainsString('Selecciona una actividad', $vacio);
    }

    public function test_verificador_falla_si_el_catalogo_versionado_es_alterado(): void
    {
        $original = resource_path(CatalogoActividadMh::ARCHIVO);
        $catalogo = json_decode((string) file_get_contents($original), true, 512, JSON_THROW_ON_ERROR);
        $catalogo['actividades'][0]['nombre'] = 'DESCRIPCIÓN ALTERADA';

        $directorioTemporal = storage_path('framework/testing');
        $this->assertTrue(is_dir($directorioTemporal) || mkdir($directorioTemporal, 0777, true));
        $temporal = tempnam($directorioTemporal, 'cat-actividad-');
        $this->assertIsString($temporal);
        file_put_contents($temporal, json_encode($catalogo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        try {
            $this->artisan('catalogo:actividad:verificar', ['--catalogo' => $temporal])
                ->expectsOutputToContain('no coincide exactamente con el XLSX')
                ->assertFailed();
        } finally {
            @unlink($temporal);
        }
    }
}

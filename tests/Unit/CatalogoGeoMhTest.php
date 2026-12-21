<?php

namespace Tests\Unit;

use App\Console\Commands\CatalogoGeoVerificar;
use App\Support\CatalogoGeoMh;
use ReflectionMethod;
use Tests\TestCase;

class CatalogoGeoMhTest extends TestCase
{
    public function test_comando_de_verificacion_contra_el_xlsx_esta_en_verde(): void
    {
        $this->artisan('catalogo:geo:verificar')
            ->expectsOutputToContain('Catálogo geográfico MH verificado correctamente.')
            ->expectsOutputToContain('Manual Funcional MH (Anexo 1, págs. 9–14): jerarquía completa verificada — 14 departamentos, 44 municipios, 262 distritos.')
            ->expectsOutputToContain('Alias versionados aceptados contra el Manual: 37.')
            ->assertSuccessful();
    }

    public function test_catalogo_tiene_cardinalidades_oficiales_y_excluye_extranjero_por_defecto(): void
    {
        $departamentos = CatalogoGeoMh::departamentos();

        $this->assertCount(14, $departamentos);
        $this->assertNotContains('00', array_column($departamentos, 'codigo'));

        $municipios = 0;
        $distritos = 0;

        foreach ($departamentos as $departamento) {
            $listaMunicipios = CatalogoGeoMh::municipios($departamento['codigo']);
            $municipios += count($listaMunicipios);

            foreach ($listaMunicipios as $municipio) {
                $distritos += count(CatalogoGeoMh::distritos($departamento['codigo'], $municipio['codigo']));
            }
        }

        $this->assertSame(44, $municipios);
        $this->assertSame(262, $distritos);

        $this->assertCount(15, CatalogoGeoMh::departamentos(true));
        $this->assertCount(1, CatalogoGeoMh::municipios('00', true));
        $this->assertCount(1, CatalogoGeoMh::distritos('00', '00', true));
        $this->assertSame([], CatalogoGeoMh::municipios('00'));
        $this->assertSame([], CatalogoGeoMh::distritos('00', '00'));
    }

    public function test_version_y_etiquetas_legibles(): void
    {
        $this->assertSame('Catálogo MH publicado el 01/07/2026', CatalogoGeoMh::version());
        $this->assertSame('06 — San Salvador', CatalogoGeoMh::etiqueta('06', 'San Salvador'));

        $municipiosSanSalvador = CatalogoGeoMh::municipios('06');

        $this->assertContains(
            ['codigo' => '23', 'nombre' => 'San Salvador Centro', 'etiqueta' => '23 — San Salvador Centro'],
            $municipiosSanSalvador,
        );
    }

    public function test_valida_combinaciones_con_contexto_jerarquico(): void
    {
        $this->assertTrue(CatalogoGeoMh::existe('06', '23', '14'));
        $this->assertTrue(CatalogoGeoMh::existe('06', '23', '14', false));
        $this->assertTrue(CatalogoGeoMh::existe('06', '23'));
        $this->assertTrue(CatalogoGeoMh::existe('06'));

        $this->assertFalse(CatalogoGeoMh::existe('06', '14', '14'));
        $this->assertFalse(CatalogoGeoMh::existe('06', '23', '01'));
        $this->assertFalse(CatalogoGeoMh::existe('06', '20', '14'));
        $this->assertFalse(CatalogoGeoMh::existe('06', '23', '14X'));
        $this->assertFalse(CatalogoGeoMh::existe('99'));
        $this->assertFalse(CatalogoGeoMh::existe(''));
    }

    public function test_cabanas_intercambia_los_municipios_completos(): void
    {
        $municipios = [];

        foreach (CatalogoGeoMh::municipios('09') as $municipio) {
            $municipios[$municipio['codigo']] = [
                'nombre' => $municipio['nombre'],
                'distritos' => array_column(CatalogoGeoMh::distritos('09', $municipio['codigo']), 'codigo'),
            ];
        }

        $this->assertSame('Cabañas Este', $municipios['10']['nombre']);
        $this->assertSame(['02', '05', '06', '08', '09'], $municipios['10']['distritos']);
        $this->assertSame('Cabañas Oeste', $municipios['11']['nombre']);
        $this->assertSame(['01', '03', '04', '07'], $municipios['11']['distritos']);

        $this->assertTrue(CatalogoGeoMh::existe('09', '10', '06')); // Sensuntepeque
        $this->assertTrue(CatalogoGeoMh::existe('09', '11', '03')); // Ilobasco
        $this->assertFalse(CatalogoGeoMh::existe('09', '10', '03')); // Ilobasco no es Este
        $this->assertFalse(CatalogoGeoMh::existe('09', '11', '06')); // Sensuntepeque no es Oeste
    }

    public function test_politica_del_formulario_excluye_el_codigo_00(): void
    {
        $this->assertTrue(CatalogoGeoMh::existe('00', '00', '00', true));
        $this->assertFalse(CatalogoGeoMh::existe('00', '00', '00', false));

        $this->assertSame(
            [
                'departamento' => '',
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => 'departamento',
            ],
            CatalogoGeoMh::depurar('00', '00', '00'),
        );
    }

    public function test_depurar_conserva_el_primer_nivel_valido_y_limpia_desde_el_invalido(): void
    {
        $this->assertSame(
            [
                'departamento' => '06',
                'municipio' => '23',
                'distrito' => '14',
                'primer_nivel_invalido' => null,
            ],
            CatalogoGeoMh::depurar('06', '23', '14'),
        );

        // Departamento inválido: limpia los tres niveles.
        $this->assertSame(
            [
                'departamento' => '',
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => 'departamento',
            ],
            CatalogoGeoMh::depurar('99', '23', '14'),
        );

        // Municipio inválido bajo el departamento: conserva departamento.
        $this->assertSame(
            [
                'departamento' => '06',
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => 'municipio',
            ],
            CatalogoGeoMh::depurar('06', '14', '14'),
        );

        // Distrito inválido bajo el municipio: conserva departamento y municipio.
        $this->assertSame(
            [
                'departamento' => '06',
                'municipio' => '23',
                'distrito' => '',
                'primer_nivel_invalido' => 'distrito',
            ],
            CatalogoGeoMh::depurar('06', '23', '01'),
        );

        // Niveles vacíos no se reportan como inválidos.
        $this->assertSame(
            [
                'departamento' => '06',
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => null,
            ],
            CatalogoGeoMh::depurar('06', '', ''),
        );

        $this->assertSame(
            [
                'departamento' => '06',
                'municipio' => '23',
                'distrito' => '',
                'primer_nivel_invalido' => null,
            ],
            CatalogoGeoMh::depurar('06', '23', ''),
        );

        // Distrito sin municipio: el nivel inválido es municipio y se limpia el distrito.
        $this->assertSame(
            [
                'departamento' => '06',
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => 'municipio',
            ],
            CatalogoGeoMh::depurar('06', '', '14'),
        );
    }

    public function test_comando_falla_si_la_transcripcion_del_manual_esta_alterada(): void
    {
        $original = base_path('docs/evidencia/catalogos-mh/anexo1-manual-700-DGII-MN-2026-010.json');
        $anexo = json_decode((string) file_get_contents($original), true, 512, JSON_THROW_ON_ERROR);
        $anexo['departamentos'][0]['municipios'][0]['distritos'][0]['nombre'] = 'DISTRITO ALTERADO';

        $directorioTemporal = storage_path('framework/testing');
        $this->assertTrue(is_dir($directorioTemporal) || mkdir($directorioTemporal, 0777, true));
        $temporal = tempnam($directorioTemporal, 'anexo-manual-');
        $this->assertIsString($temporal);
        file_put_contents($temporal, json_encode($anexo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        try {
            $this->artisan('catalogo:geo:verificar', ['--anexo' => $temporal])
                ->expectsOutputToContain('El SHA-256 de la transcripción del Anexo 1 no coincide con manual_anexo_sha256.')
                ->assertFailed();
        } finally {
            @unlink($temporal);
        }
    }

    public function test_verificacion_del_anexo_detecta_un_distrito_alterado_aunque_el_hash_no_se_use(): void
    {
        $anexo = json_decode(
            (string) file_get_contents(base_path('docs/evidencia/catalogos-mh/anexo1-manual-700-DGII-MN-2026-010.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $anexo['departamentos'][0]['municipios'][0]['distritos'][0]['nombre'] = 'DISTRITO ALTERADO';

        $verificacion = json_decode(
            (string) file_get_contents(resource_path('catalogos/cat-geo-mh-2026-07-01-verificacion.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $departamentos = array_values(array_filter(
            CatalogoGeoMh::datos()['departamentos'],
            fn (array $departamento): bool => ! CatalogoGeoMh::esExtranjero($departamento),
        ));

        $comando = $this->app->make(CatalogoGeoVerificar::class);
        $metodo = new ReflectionMethod(CatalogoGeoVerificar::class, 'verificarManual');
        $metodo->setAccessible(true);
        $errores = [];
        $argumentos = [$anexo, $departamentos, $verificacion, &$errores];
        $metodo->invokeArgs($comando, $argumentos);

        $this->assertNotEmpty($errores);
        $this->assertTrue(collect($errores)->contains(
            fn (string $error): bool => str_contains($error, 'Anexo 1 01/13/03') && str_contains($error, 'no coincide'),
        ));
    }
}

<?php

namespace App\Console\Commands;

use App\Support\CatalogoGeoMh;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;
use ZipArchive;

class CatalogoGeoVerificar extends Command
{
    protected $signature = 'catalogo:geo:verificar
                            {--archivo= : Ruta al XLSX oficial (por defecto, la copia canónica en docs/evidencia/catalogos-mh)}
                            {--manual= : Ruta al PDF del Manual Funcional MH (por defecto, la copia canónica en docs/evidencia/catalogos-mh)}
                            {--anexo= : Ruta a la transcripción JSON del Anexo 1 (por defecto, la copia canónica en docs/evidencia/catalogos-mh)}';

    protected $description = 'Verifica el catálogo geográfico MH del POS contra el XLSX oficial y su lista versionada de alias.';

    private const XLSX_CANONICO = 'docs/evidencia/catalogos-mh/catalogos-facturacion-electronica-2026-07-01.xlsx';

    private const MANUAL_PDF = 'docs/evidencia/catalogos-mh/700-DGII-MN-2026-010.pdf';

    private const MANUAL_ANEXO = 'docs/evidencia/catalogos-mh/anexo1-manual-700-DGII-MN-2026-010.json';

    private const VERIFICACION = 'catalogos/cat-geo-mh-2026-07-01-verificacion.json';

    public function handle(): int
    {
        $archivo = (string) ($this->option('archivo') ?: base_path(self::XLSX_CANONICO));

        if (! is_file($archivo)) {
            $this->error("No se encontró el XLSX oficial: {$archivo}");

            return self::FAILURE;
        }

        $rutaCatalogo = resource_path(CatalogoGeoMh::ARCHIVO);
        $rutaVerificacion = resource_path(self::VERIFICACION);
        $rutaManual = (string) ($this->option('manual') ?: base_path(self::MANUAL_PDF));
        $rutaAnexo = (string) ($this->option('anexo') ?: base_path(self::MANUAL_ANEXO));

        try {
            $catalogoContenido = @file_get_contents($rutaCatalogo);
            $verificacionContenido = @file_get_contents($rutaVerificacion);
            $anexoContenido = @file_get_contents($rutaAnexo);

            if ($catalogoContenido === false || $verificacionContenido === false || $anexoContenido === false) {
                throw new RuntimeException('Falta el catálogo, su archivo de verificación o la transcripción del Anexo 1 del manual.');
            }

            $catalogo = json_decode($catalogoContenido, true, 512, JSON_THROW_ON_ERROR);
            $verificacion = json_decode($verificacionContenido, true, 512, JSON_THROW_ON_ERROR);
            $anexo = json_decode($anexoContenido, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException|RuntimeException $exception) {
            $this->error('No se pudo leer el catálogo, su archivo de verificación o la transcripción del Anexo 1 del manual: '.$exception->getMessage());

            return self::FAILURE;
        }

        $errores = [];
        $sha256 = hash_file('sha256', $archivo) ?: '';
        $shaManual = is_file($rutaManual) ? (hash_file('sha256', $rutaManual) ?: '') : '';

        if (! is_file($rutaManual)) {
            $errores[] = 'No se encontró el Manual Funcional MH: '.self::MANUAL_PDF.'.';
        } elseif (! hash_equals((string) ($verificacion['manual_pdf_sha256'] ?? ''), $shaManual)) {
            $errores[] = 'El SHA-256 del Manual Funcional MH no coincide con manual_pdf_sha256.';
        }

        if (! hash_equals((string) ($verificacion['manual_pdf_sha256'] ?? ''), (string) ($anexo['fuente']['sha256'] ?? ''))) {
            $errores[] = 'La transcripción del Anexo 1 no cita el mismo manual_pdf_sha256.';
        }

        $shaAnexo = hash_file('sha256', $rutaAnexo) ?: '';

        if (! hash_equals((string) ($verificacion['manual_anexo_sha256'] ?? ''), $shaAnexo)) {
            $errores[] = 'El SHA-256 de la transcripción del Anexo 1 no coincide con manual_anexo_sha256.';
        }

        if (! hash_equals((string) ($verificacion['catalogo_sha256'] ?? ''), $sha256)) {
            $errores[] = 'El SHA-256 del XLSX no coincide con catalogo_sha256 del archivo de verificación.';
        }

        if (! hash_equals((string) ($catalogo['meta']['archivo']['sha256'] ?? ''), $sha256)) {
            $errores[] = 'El SHA-256 del XLSX no coincide con meta.archivo.sha256 del catálogo.';
        }

        try {
            $filas = $this->leerXlsx($archivo);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $cat012Todos = $this->extraerCatalogo($filas, 'CAT-012');
        $cat013Todos = $this->extraerCatalogo($filas, 'CAT-013');
        $cat008Todos = $this->extraerCatalogo($filas, 'CAT-008');

        foreach (['CAT-012' => $cat012Todos, 'CAT-013' => $cat013Todos, 'CAT-008' => $cat008Todos] as $nombre => $entradas) {
            $ceros = array_values(array_filter($entradas, fn (array $e): bool => $e['codigo'] === '00'));
            if (count($ceros) !== 1) {
                $errores[] = "{$nombre}: se esperaba exactamente una fila 00 y se encontraron ".count($ceros).'.';
            }
        }

        $cat012 = $this->sinExtranjero($cat012Todos);
        $cat013 = $this->sinExtranjero($cat013Todos);
        $cat008 = $this->sinExtranjero($cat008Todos);

        foreach (['CAT-012' => [$cat012, 14], 'CAT-013' => [$cat013, 44], 'CAT-008' => [$cat008, 262]] as $nombre => [$entradas, $esperado]) {
            if (count($entradas) !== $esperado) {
                $errores[] = "{$nombre}: se esperaban {$esperado} filas nacionales y se encontraron ".count($entradas).'.';
            }
        }

        $oficial012 = $this->indexarPorCodigo($cat012);
        $conteosMunicipios = $verificacion['municipios_por_departamento'] ?? [];
        $conteosDistritos = $verificacion['distritos_por_departamento'] ?? [];

        if (array_sum($conteosMunicipios) !== 44) {
            $errores[] = 'municipios_por_departamento no suma 44.';
        }

        if (array_sum($conteosDistritos) !== 262) {
            $errores[] = 'distritos_por_departamento no suma 262.';
        }

        $oficial013 = $this->dividirPorDepartamento($cat013, $conteosMunicipios, 'CAT-013', $errores);
        $oficial008 = $this->dividirPorDepartamento($cat008, $conteosDistritos, 'CAT-008', $errores);

        $departamentosJson = array_values(array_filter(
            $catalogo['departamentos'] ?? [],
            fn (array $d): bool => ! CatalogoGeoMh::esExtranjero($d),
        ));

        if (count($departamentosJson) !== 14) {
            $errores[] = 'El catálogo debe tener 14 departamentos nacionales.';
        }

        $aliasPorClave = [];
        foreach ($verificacion['alias'] ?? [] as $alias) {
            $aliasPorClave[$alias['departamento'].'/'.$alias['codigo']][] = $alias;
        }

        $diferenciasReales = [];

        foreach ($departamentosJson as $departamento) {
            $depCodigo = (string) ($departamento['codigo'] ?? '');
            $depNombre = (string) ($departamento['nombre'] ?? '');

            if (! isset($oficial012[$depCodigo])) {
                $errores[] = "CAT-012: el departamento {$depCodigo} no existe en el XLSX.";

                continue;
            }

            if ($this->normalizar($depNombre) !== $this->normalizar($oficial012[$depCodigo])) {
                $errores[] = "CAT-012 {$depCodigo}: '{$depNombre}' != '{$oficial012[$depCodigo]}'.";
            }

            $municipiosJson = [];
            foreach ($departamento['municipios'] ?? [] as $municipio) {
                $municipiosJson[(string) $municipio['codigo']] = $municipio;
            }

            $municipiosOficiales = $oficial013[$depCodigo] ?? [];
            $this->compararBloque(
                "CAT-013 {$depCodigo}",
                $municipiosOficiales,
                $municipiosJson,
                $errores,
            );

            $distritosEncontrados = [];

            foreach ($municipiosJson as $municipio) {
                foreach ($municipio['distritos'] ?? [] as $distrito) {
                    $distCodigo = (string) $distrito['codigo'];

                    if (isset($distritosEncontrados[$distCodigo])) {
                        $errores[] = "CAT-008 {$depCodigo}/{$distCodigo}: distrito duplicado en el catálogo.";
                    }

                    $distritosEncontrados[$distCodigo] = $distrito;
                }
            }

            $distritosOficiales = $oficial008[$depCodigo] ?? [];

            if (count($distritosEncontrados) !== count($distritosOficiales)) {
                $errores[] = "CAT-008 {$depCodigo}: el catálogo tiene ".count($distritosEncontrados)
                    .' distritos y el XLSX '.count($distritosOficiales).'.';
            }

            foreach ($distritosEncontrados as $distCodigo => $distrito) {
                $oficial = $distritosOficiales[$distCodigo] ?? null;

                if ($oficial === null) {
                    $errores[] = "CAT-008 {$depCodigo}/{$distCodigo}: no existe en el XLSX.";

                    continue;
                }

                if ($this->normalizar((string) $distrito['nombre']) === $this->normalizar($oficial)) {
                    continue;
                }

                $clave = $depCodigo.'/'.$distCodigo;
                $coincideAlias = false;

                foreach ($aliasPorClave[$clave] ?? [] as $alias) {
                    if ($this->normalizar((string) $alias['xlsx']) === $this->normalizar($oficial)
                        && $this->normalizar((string) $alias['completo']) === $this->normalizar((string) $distrito['nombre'])) {
                        $coincideAlias = true;
                        break;
                    }
                }

                if (! $coincideAlias) {
                    $errores[] = "CAT-008 {$depCodigo}/{$distCodigo}: '{$distrito['nombre']}' no coincide con '{$oficial}' ni con un alias aceptado.";
                }

                $diferenciasReales[$clave] = true;
            }
        }

        $clavesAlias = array_keys($aliasPorClave);
        $clavesReales = array_keys($diferenciasReales);
        sort($clavesAlias);
        sort($clavesReales);

        if ($clavesAlias !== $clavesReales || count($verificacion['alias'] ?? []) !== count($diferenciasReales)) {
            $errores[] = 'La lista versionada de alias no coincide con las diferencias reales de nombres: alias='
                .count($verificacion['alias'] ?? []).', diferencias='.count($diferenciasReales).'.';
        }

        $this->verificarManual($anexo, $departamentosJson, $verificacion, $errores);
        $this->verificarCabanas($departamentosJson, $errores);
        $this->verificarApi($errores);

        if ($errores !== []) {
            foreach ($errores as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->info('Catálogo geográfico MH verificado correctamente.');
        $this->line('XLSX: '.($this->option('archivo') ? $archivo : self::XLSX_CANONICO));
        $this->line('Bytes: '.filesize($archivo).' · SHA-256: '.$sha256);
        $this->line('Conteos verificados: 14 departamentos, 44 municipios, 262 distritos (+ 00/00/00 extranjero).');
        $this->line('Alias versionados aceptados contra el XLSX: '.count($verificacion['alias'] ?? []).'.');
        $this->line('Manual Funcional MH (Anexo 1, págs. 9–14): jerarquía completa verificada — 14 departamentos, 44 municipios, 262 distritos.');
        $this->line('Manual: '.self::MANUAL_PDF.' · SHA-256: '.$shaManual);
        $this->line('Alias versionados aceptados contra el Manual: '.count($verificacion['alias_manual'] ?? []).'.');
        $this->line('Cabañas: 09/10 = Cabañas Este (02,05,06,08,09) · 09/11 = Cabañas Oeste (01,03,04,07).');

        return self::SUCCESS;
    }

    /**
     * Verifica el árbol completo departamento → municipio → distrito, incluida
     * la pertenencia distrito → municipio, contra la transcripción íntegra del
     * Anexo 1 del Manual Funcional MH (páginas 9 a 14).
     *
     * @param  array<string, mixed>  $anexo
     * @param  list<array<string, mixed>>  $departamentosJson
     * @param  array<string, mixed>  $verificacion
     * @param  list<string>  $errores
     */
    private function verificarManual(array $anexo, array $departamentosJson, array $verificacion, array &$errores): void
    {
        $manualDeps = $anexo['departamentos'] ?? null;

        if (! is_array($manualDeps)) {
            $errores[] = 'Anexo 1 del manual: falta la lista de departamentos.';

            return;
        }

        $jsonPorDepartamento = [];

        foreach ($departamentosJson as $departamento) {
            $jsonPorDepartamento[(string) $departamento['codigo']] = $departamento;
        }

        $aliasManualPorClave = [];

        foreach ($verificacion['alias_manual'] ?? [] as $alias) {
            $aliasManualPorClave[(string) $alias['departamento'].'/'.$alias['codigo']][] = $alias;
        }

        $manualPorDepartamento = [];
        $totalMunicipios = 0;
        $totalDistritos = 0;
        $diferenciasManual = [];

        foreach ($manualDeps as $departamento) {
            $depCodigo = (string) ($departamento['codigo'] ?? '');

            if (isset($manualPorDepartamento[$depCodigo])) {
                $errores[] = "Anexo 1: departamento {$depCodigo} duplicado en la transcripción.";
            }

            $manualPorDepartamento[$depCodigo] = $departamento;
            $jsonDepartamento = $jsonPorDepartamento[$depCodigo] ?? null;

            if ($jsonDepartamento === null) {
                $errores[] = "Anexo 1: el departamento {$depCodigo} no existe en el catálogo.";

                continue;
            }

            if ($this->normalizar((string) ($departamento['nombre'] ?? '')) !== $this->normalizar((string) ($jsonDepartamento['nombre'] ?? ''))) {
                $errores[] = "Anexo 1 {$depCodigo}: '{$departamento['nombre']}' no coincide con el departamento del catálogo '{$jsonDepartamento['nombre']}'.";
            }

            $jsonMunicipios = [];

            foreach ($jsonDepartamento['municipios'] ?? [] as $municipio) {
                $jsonMunicipios[(string) $municipio['codigo']] = $municipio;
            }

            $manualMunicipios = [];
            $distritosVistos = [];

            foreach ($departamento['municipios'] ?? [] as $municipio) {
                $munCodigo = (string) ($municipio['codigo'] ?? '');
                $totalMunicipios++;

                if (isset($manualMunicipios[$munCodigo])) {
                    $errores[] = "Anexo 1: municipio {$depCodigo}/{$munCodigo} duplicado en la transcripción.";
                }

                $manualMunicipios[$munCodigo] = $municipio;
                $jsonMunicipio = $jsonMunicipios[$munCodigo] ?? null;

                if ($jsonMunicipio === null) {
                    $errores[] = "Anexo 1: el municipio {$depCodigo}/{$munCodigo} no existe en el catálogo.";

                    continue;
                }

                if ($this->normalizar((string) ($municipio['nombre'] ?? '')) !== $this->normalizar((string) ($jsonMunicipio['nombre'] ?? ''))) {
                    $errores[] = "Anexo 1 {$depCodigo}/{$munCodigo}: '{$municipio['nombre']}' no coincide con el municipio del catálogo '{$jsonMunicipio['nombre']}'.";
                }

                $manualDistritos = [];

                foreach ($municipio['distritos'] ?? [] as $distrito) {
                    $distCodigo = (string) ($distrito['codigo'] ?? '');
                    $clave = $depCodigo.'/'.$distCodigo;

                    if (isset($distritosVistos[$clave])) {
                        $errores[] = "Anexo 1 {$depCodigo}/{$distCodigo}: distrito duplicado en el departamento.";
                    }

                    $distritosVistos[$clave] = true;
                    $manualDistritos[$distCodigo] = $distrito;
                }

                $jsonDistritos = [];

                foreach ($jsonMunicipio['distritos'] ?? [] as $distrito) {
                    $jsonDistritos[(string) $distrito['codigo']] = $distrito;
                }

                $totalDistritos += count($manualDistritos);

                if (count($manualDistritos) !== count($jsonDistritos)) {
                    $errores[] = "Anexo 1 {$depCodigo}/{$munCodigo}: la transcripción tiene ".count($manualDistritos)
                        .' distritos y el catálogo '.count($jsonDistritos).'.';
                }

                foreach ($manualDistritos as $distCodigo => $distritoManual) {
                    $clave = $depCodigo.'/'.$distCodigo;
                    $distritoJson = $jsonDistritos[$distCodigo] ?? null;

                    if ($distritoJson === null) {
                        $errores[] = "Anexo 1 {$depCodigo}/{$munCodigo}/{$distCodigo}: distrito ausente en el municipio del catálogo.";

                        continue;
                    }

                    $manualNombre = $this->normalizar((string) ($distritoManual['nombre'] ?? ''));
                    $catalogoNombre = $this->normalizar((string) ($distritoJson['nombre'] ?? ''));

                    if ($manualNombre === $catalogoNombre) {
                        continue;
                    }

                    $diferenciasManual[$clave] = true;
                    $coincideAlias = false;

                    foreach ($aliasManualPorClave[$clave] ?? [] as $alias) {
                        if ($this->normalizar((string) ($alias['manual'] ?? '')) === $manualNombre
                            && $this->normalizar((string) ($alias['catalogo'] ?? '')) === $catalogoNombre) {
                            $coincideAlias = true;
                            break;
                        }
                    }

                    if (! $coincideAlias) {
                        $pagina = $distritoManual['pagina'] ?? '?';
                        $errores[] = "Anexo 1 {$depCodigo}/{$munCodigo}/{$distCodigo} (pág. {$pagina}): '{$distritoManual['nombre']}' no coincide con '{$distritoJson['nombre']}' ni con un alias aceptado.";
                    }
                }

                foreach ($jsonDistritos as $distCodigo => $distritoJson) {
                    if (! isset($manualDistritos[$distCodigo])) {
                        $errores[] = "Anexo 1 {$depCodigo}/{$munCodigo}/{$distCodigo}: el catálogo tiene '{$distritoJson['nombre']}' pero falta en la transcripción del manual.";
                    }
                }
            }

            foreach ($jsonMunicipios as $munCodigo => $municipioJson) {
                if (! isset($manualMunicipios[$munCodigo])) {
                    $errores[] = "Anexo 1 {$depCodigo}/{$munCodigo}: el catálogo tiene '{$municipioJson['nombre']}' pero falta en la transcripción del manual.";
                }
            }
        }

        foreach ($jsonPorDepartamento as $depCodigo => $departamentoJson) {
            if (! isset($manualPorDepartamento[$depCodigo])) {
                $errores[] = "Anexo 1: el catálogo tiene el departamento {$depCodigo} ('{$departamentoJson['nombre']}') pero falta en la transcripción del manual.";
            }
        }

        if (count($manualPorDepartamento) !== 14 || $totalMunicipios !== 44 || $totalDistritos !== 262) {
            $errores[] = 'Anexo 1: se esperaban 14 departamentos, 44 municipios y 262 distritos; la transcripción tiene '
                .count($manualPorDepartamento).' / '.$totalMunicipios.' / '.$totalDistritos.'.';
        }

        $clavesAlias = array_keys($aliasManualPorClave);
        $clavesReales = array_keys($diferenciasManual);
        sort($clavesAlias);
        sort($clavesReales);

        if ($clavesAlias !== $clavesReales || count($verificacion['alias_manual'] ?? []) !== count($diferenciasManual)) {
            $errores[] = 'La lista versionada de alias del manual no coincide con las diferencias reales de nombres: alias='
                .count($verificacion['alias_manual'] ?? []).', diferencias='.count($diferenciasManual).'.';
        }
    }

    /**
     * @param  array<int, array{codigo: string, nombre: string}>  $oficial
     * @param  array<string, array<string, mixed>>  $json
     * @param  list<string>  $errores
     */
    private function compararBloque(string $etiqueta, array $oficial, array $json, array &$errores): void
    {
        if (count($json) !== count($oficial)) {
            $errores[] = "{$etiqueta}: el catálogo tiene ".count($json).' y el XLSX '.count($oficial).'.';
        }

        foreach ($json as $codigo => $nodo) {
            if (! isset($oficial[$codigo])) {
                $errores[] = "{$etiqueta}/{$codigo}: no existe en el XLSX.";

                continue;
            }

            if ($this->normalizar((string) $nodo['nombre']) !== $this->normalizar($oficial[$codigo])) {
                $errores[] = "{$etiqueta}/{$codigo}: '{$nodo['nombre']}' != '{$oficial[$codigo]}'.";
            }
        }

        foreach ($oficial as $codigo => $nombre) {
            if (! isset($json[$codigo])) {
                $errores[] = "{$etiqueta}/{$codigo}: falta en el catálogo ({$nombre}).";
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $departamentos
     * @param  list<string>  $errores
     */
    private function verificarCabanas(array $departamentos, array &$errores): void
    {
        $cabanas = null;

        foreach ($departamentos as $departamento) {
            if ((string) $departamento['codigo'] === '09') {
                $cabanas = $departamento;
                break;
            }
        }

        if ($cabanas === null) {
            $errores[] = 'No se encontró el departamento 09 (Cabañas) en el catálogo.';

            return;
        }

        $municipios = [];

        foreach ($cabanas['municipios'] ?? [] as $municipio) {
            $municipios[(string) $municipio['codigo']] = $municipio;
        }

        $esperados = [
            '10' => ['nombre' => 'CABAÑAS ESTE', 'distritos' => ['02', '05', '06', '08', '09']],
            '11' => ['nombre' => 'CABAÑAS OESTE', 'distritos' => ['01', '03', '04', '07']],
        ];

        foreach ($esperados as $codigo => $esperado) {
            $municipio = $municipios[$codigo] ?? null;

            if ($municipio === null) {
                $errores[] = "Cabañas: falta el municipio {$codigo}.";

                continue;
            }

            if ($this->normalizar((string) $municipio['nombre']) !== $this->normalizar($esperado['nombre'])) {
                $errores[] = "Cabañas: el municipio {$codigo} se llama '{$municipio['nombre']}' y debe ser '{$esperado['nombre']}'.";
            }

            $distritos = array_map(
                fn (array $d): string => (string) $d['codigo'],
                $municipio['distritos'] ?? [],
            );
            sort($distritos);

            if ($distritos !== $esperado['distritos']) {
                $errores[] = "Cabañas: los distritos de {$codigo} son [".implode(',', $distritos)
                    .'] y deben ser ['.implode(',', $esperado['distritos']).'].';
            }
        }

        $combinaciones = [
            ['09', '10', '06', true],
            ['09', '11', '03', true],
            ['09', '10', '03', false],
            ['09', '11', '06', false],
        ];

        foreach ($combinaciones as [$dep, $mun, $dis, $esperado]) {
            if (CatalogoGeoMh::existe($dep, $mun, $dis, true) !== $esperado) {
                $errores[] = "Cabañas: la combinación {$dep}/{$mun}/{$dis} debería ser "
                    .($esperado ? 'válida' : 'inválida').' según el catálogo.';
            }
        }
    }

    /**
     * @param  list<string>  $errores
     */
    private function verificarApi(array &$errores): void
    {
        $combinaciones = [
            ['06', '23', '14', true],
            ['06', '14', '14', false],
            ['06', '23', '01', false],
            ['06', '20', '14', false],
            ['00', '00', '00', true],
        ];

        foreach ($combinaciones as [$dep, $mun, $dis, $esperado]) {
            if (CatalogoGeoMh::existe($dep, $mun, $dis, true) !== $esperado) {
                $errores[] = "CatalogoGeoMh: {$dep}/{$mun}/{$dis} debería ser "
                    .($esperado ? 'válido' : 'inválido').'.';
            }
        }

        if (CatalogoGeoMh::existe('00', '00', '00', false) !== false) {
            $errores[] = 'CatalogoGeoMh: 00/00/00 debe quedar excluido de la política nacional.';
        }

        $codigos = array_column(CatalogoGeoMh::departamentos(), 'codigo');

        if (in_array('00', $codigos, true)) {
            $errores[] = 'CatalogoGeoMh::departamentos() debe excluir 00 por defecto.';
        }

        $codigosConExtranjero = array_column(CatalogoGeoMh::departamentos(true), 'codigo');

        if (! in_array('00', $codigosConExtranjero, true)) {
            $errores[] = 'CatalogoGeoMh::departamentos(true) debe incluir 00.';
        }

        if (CatalogoGeoMh::depurar('06', '14', '14')['primer_nivel_invalido'] !== 'municipio') {
            $errores[] = 'CatalogoGeoMh::depurar() debe reportar municipio como primer nivel inválido en 06/14/14.';
        }
    }

    /**
     * @param  list<array{codigo: string, nombre: string}>  $entradas
     * @param  array<string, int>  $conteos
     * @param  list<string>  $errores
     * @return array<string, array<string, string>>
     */
    private function dividirPorDepartamento(array $entradas, array $conteos, string $catalogo, array &$errores): array
    {
        $resultado = [];
        $offset = 0;

        foreach ($conteos as $depCodigo => $cantidad) {
            $bloque = array_slice($entradas, $offset, (int) $cantidad);
            $offset += (int) $cantidad;
            $resultado[(string) $depCodigo] = $this->indexarPorCodigo($bloque);
        }

        if ($offset !== count($entradas)) {
            $errores[] = "{$catalogo}: los conteos por departamento cubren {$offset} filas y el XLSX tiene ".count($entradas).'.';
        }

        return $resultado;
    }

    /**
     * @param  list<array{codigo: string, nombre: string}>  $entradas
     * @return array<string, string>
     */
    private function indexarPorCodigo(array $entradas): array
    {
        $mapa = [];

        foreach ($entradas as $entrada) {
            $mapa[$entrada['codigo']] = $entrada['nombre'];
        }

        return $mapa;
    }

    /**
     * @param  list<array{codigo: string, nombre: string}>  $entradas
     * @return list<array{codigo: string, nombre: string}>
     */
    private function sinExtranjero(array $entradas): array
    {
        return array_values(array_filter($entradas, fn (array $e): bool => $e['codigo'] !== '00'));
    }

    private function normalizar(string $texto): string
    {
        $texto = strtr(trim($texto), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);
        $texto = mb_strtoupper($texto, 'UTF-8');
        $texto = preg_replace('/[^A-Z0-9 ]/', ' ', $texto) ?? '';
        $texto = preg_replace('/\s+/', ' ', $texto) ?? '';

        return trim($texto);
    }

    /**
     * @return list<array<string, string>>
     */
    private function leerXlsx(string $ruta): array
    {
        $zip = new ZipArchive;

        if ($zip->open($ruta) !== true) {
            throw new RuntimeException("No se pudo abrir el XLSX: {$ruta}");
        }

        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');

        if ($sharedXml !== false) {
            $xml = simplexml_load_string($sharedXml);

            if ($xml === false) {
                $zip->close();

                throw new RuntimeException('sharedStrings.xml inválido.');
            }

            foreach ($xml->si as $si) {
                $texto = '';

                foreach ($si->xpath('.//*[local-name()="t"]') ?: [] as $t) {
                    $texto .= (string) $t;
                }

                $shared[] = $texto;
            }
        }

        $hoja = $zip->getFromName('xl/worksheets/sheet1.xml');

        if ($hoja === false) {
            $hoja = $zip->getFromName('xl/worksheets/sheet.xml');
        }

        $zip->close();

        if ($hoja === false) {
            throw new RuntimeException('No se encontró la hoja de cálculo del XLSX.');
        }

        $xml = simplexml_load_string($hoja);

        if ($xml === false) {
            throw new RuntimeException('La hoja de cálculo del XLSX es inválida.');
        }

        $filas = [];

        foreach ($xml->sheetData->row as $row) {
            $celdas = [];

            foreach ($row->c as $c) {
                $referencia = (string) $c['r'];

                if (preg_match('/^([A-Z]+)\d+$/', $referencia, $match) !== 1) {
                    continue;
                }

                $tipo = (string) $c['t'];
                $valor = (string) $c->v;

                if ($tipo === 's') {
                    $valor = $shared[(int) $valor] ?? '';
                } elseif ($tipo === 'inlineStr') {
                    $valor = '';

                    foreach ($c->xpath('.//*[local-name()="t"]') ?: [] as $t) {
                        $valor .= (string) $t;
                    }
                }

                $celdas[$match[1]] = $valor;
            }

            $filas[] = $celdas;
        }

        return $filas;
    }

    /**
     * @param  list<array<string, string>>  $filas
     * @return list<array{codigo: string, nombre: string}>
     */
    private function extraerCatalogo(array $filas, string $catalogo): array
    {
        $entradas = [];
        $actual = null;

        foreach ($filas as $celdas) {
            $columnaA = trim((string) ($celdas['A'] ?? ''));

            if (preg_match('/^CAT-(\d{3})\b/', $columnaA, $match) === 1) {
                $actual = 'CAT-'.$match[1];

                continue;
            }

            if ($actual !== $catalogo) {
                continue;
            }

            if (preg_match('/^\d{1,2}$/', $columnaA) !== 1) {
                continue;
            }

            $codigo = str_pad($columnaA, 2, '0', STR_PAD_LEFT);
            $nombre = trim((string) ($celdas['B'] ?? ''));

            if ($nombre !== '') {
                $entradas[] = ['codigo' => $codigo, 'nombre' => $nombre];
            }
        }

        return $entradas;
    }
}

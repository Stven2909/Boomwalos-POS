<?php

namespace App\Console\Commands;

use App\Support\CatalogoActividadMh;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;
use ZipArchive;

class CatalogoActividadVerificar extends Command
{
    protected $signature = 'catalogo:actividad:verificar
                            {--archivo= : Ruta al XLSX oficial (por defecto, la copia canónica en docs/evidencia/catalogos-mh)}
                            {--catalogo= : Ruta al JSON versionado de CAT-019 (por defecto, el catálogo local de recursos)}';

    protected $description = 'Verifica el catálogo CAT-019 de actividad económica MH del POS contra el XLSX oficial.';

    private const XLSX_CANONICO = 'docs/evidencia/catalogos-mh/catalogos-facturacion-electronica-2026-07-01.xlsx';

    private const ACTIVIDADES_ESPERADAS = 774;

    private const CERO_INICIAL_ESPERADOS = 79;

    private const GRUPOS_ESPERADOS = 111;

    private const DESCRIPCION_MIN = 5;

    private const DESCRIPCION_MAX = 144;

    public function handle(): int
    {
        $archivo = (string) ($this->option('archivo') ?: base_path(self::XLSX_CANONICO));
        $rutaCatalogo = (string) ($this->option('catalogo') ?: resource_path(CatalogoActividadMh::ARCHIVO));

        if (! is_file($archivo)) {
            $this->error("No se encontró el XLSX oficial: {$archivo}");

            return self::FAILURE;
        }

        $catalogoContenido = @file_get_contents($rutaCatalogo);

        if ($catalogoContenido === false) {
            $this->error("No se pudo leer el catálogo CAT-019 versionado: {$rutaCatalogo}");

            return self::FAILURE;
        }

        try {
            $catalogo = json_decode($catalogoContenido, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->error('El catálogo CAT-019 no contiene JSON válido: '.$exception->getMessage());

            return self::FAILURE;
        }

        $errores = [];
        $sha256 = hash_file('sha256', $archivo) ?: '';
        $bytes = filesize($archivo) ?: 0;

        if (! is_array($catalogo) || ! isset($catalogo['actividades']) || ! is_array($catalogo['actividades'])) {
            $this->error('El catálogo CAT-019 no tiene la lista de actividades esperada.');

            return self::FAILURE;
        }

        $meta = is_array($catalogo['meta'] ?? null) ? $catalogo['meta'] : [];
        $archivoMeta = is_array($meta['archivo'] ?? null) ? $meta['archivo'] : [];

        if (($meta['catalogo'] ?? null) !== 'CAT-019') {
            $errores[] = 'meta.catalogo debe ser CAT-019.';
        }

        if (! hash_equals((string) ($archivoMeta['sha256'] ?? ''), $sha256)) {
            $errores[] = 'El SHA-256 del XLSX no coincide con meta.archivo.sha256 del catálogo CAT-019.';
        }

        if ((int) ($archivoMeta['bytes'] ?? 0) !== $bytes) {
            $errores[] = 'El tamaño del XLSX ('.$bytes.' bytes) no coincide con meta.archivo.bytes del catálogo CAT-019.';
        }

        try {
            $filas = $this->leerXlsx($archivo);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $extraccion = $this->extraerCatalogo($filas, $errores);
        $oficial = $extraccion['actividades'];
        $grupos = $extraccion['grupos'];

        if (count($oficial) !== self::ACTIVIDADES_ESPERADAS) {
            $errores[] = 'CAT-019: se esperaban '.self::ACTIVIDADES_ESPERADAS.' actividades y el XLSX contiene '.count($oficial).'.';
        }

        if ($grupos !== self::GRUPOS_ESPERADOS) {
            $errores[] = 'CAT-019: se esperaban '.self::GRUPOS_ESPERADOS.' filas de grupo sin código y el XLSX contiene '.$grupos.'.';
        }

        $cerosOficial = count(array_filter($oficial, fn (array $actividad): bool => str_starts_with($actividad['codigo'], '0')));

        if ($cerosOficial !== self::CERO_INICIAL_ESPERADOS) {
            $errores[] = 'CAT-019: se esperaban '.self::CERO_INICIAL_ESPERADOS.' códigos con cero inicial y el XLSX contiene '.$cerosOficial.'.';
        }

        $longitudes = array_map(fn (array $actividad): int => mb_strlen($actividad['nombre'], 'UTF-8'), $oficial);
        $min = $longitudes === [] ? 0 : min($longitudes);
        $max = $longitudes === [] ? 0 : max($longitudes);

        if ($min !== self::DESCRIPCION_MIN || $max !== self::DESCRIPCION_MAX) {
            $errores[] = 'CAT-019: las descripciones deben medir entre '.self::DESCRIPCION_MIN.' y '.self::DESCRIPCION_MAX.' caracteres; el XLSX tiene '.$min.' a '.$max.'.';
        }

        $json = $catalogo['actividades'];

        if (! array_is_list($json)) {
            $errores[] = 'El catálogo CAT-019 versionado debe ser una lista de objetos, no un mapa asociativo.';
        }

        if (count($json) !== count($oficial)) {
            $errores[] = 'El catálogo CAT-019 versionado tiene '.count($json).' actividades y el XLSX '.count($oficial).'.';
        }

        $vistosJson = [];

        foreach ($json as $indice => $actividad) {
            if (! is_array($actividad) || ! isset($actividad['codigo'], $actividad['nombre'])
                || ! is_string($actividad['codigo']) || ! is_string($actividad['nombre'])) {
                $errores[] = "Catálogo CAT-019, elemento {$indice}: se esperaba un objeto con codigo y nombre de texto.";

                continue;
            }

            $codigo = $actividad['codigo'];
            $nombre = $actividad['nombre'];

            if (preg_match('/^\d{5}$/', $codigo) !== 1) {
                $errores[] = "Catálogo CAT-019, código '{$codigo}': debe ser texto de 5 dígitos.";
            }

            if (isset($vistosJson[$codigo])) {
                $errores[] = "Catálogo CAT-019: código duplicado {$codigo}.";
            }

            $vistosJson[$codigo] = true;
            $esperado = $oficial[$indice] ?? null;

            if ($esperado === null) {
                $errores[] = "Catálogo CAT-019, elemento {$indice}: no existe en el XLSX.";

                continue;
            }

            if ($codigo !== $esperado['codigo'] || $nombre !== $esperado['nombre']) {
                $errores[] = "Catálogo CAT-019, elemento {$indice}: '{$codigo} / {$nombre}' no coincide exactamente con el XLSX '{$esperado['codigo']} / {$esperado['nombre']}'.";
            }
        }

        $conteos = is_array($meta['conteos'] ?? null) ? $meta['conteos'] : [];
        $conteosEsperados = [
            'actividades' => count($oficial),
            'codigos_unicos' => count($vistosJson),
            'codigos_con_cero_inicial' => $cerosOficial,
            'filas_grupo_ignoradas' => $grupos,
            'descripcion_min' => $min,
            'descripcion_max' => $max,
        ];

        foreach ($conteosEsperados as $clave => $valor) {
            if ((int) ($conteos[$clave] ?? -1) !== $valor) {
                $errores[] = "meta.conteos.{$clave} no coincide con el XLSX ({$valor}).";
            }
        }

        $this->verificarApi($oficial, $errores);

        if ($errores !== []) {
            foreach ($errores as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->info('Catálogo de actividad económica MH (CAT-019) verificado correctamente.');
        $this->line('XLSX: '.($this->option('archivo') ? $archivo : self::XLSX_CANONICO));
        $this->line('Bytes: '.$bytes.' · SHA-256: '.$sha256);
        $this->line('Conteos verificados: '.self::ACTIVIDADES_ESPERADAS.' actividades únicas, '.self::CERO_INICIAL_ESPERADOS.' con cero inicial y '.self::GRUPOS_ESPERADOS.' filas de grupo ignoradas; descripciones de '.$min.' a '.$max.' caracteres.');
        $this->line('Catálogo local: '.($this->option('catalogo') ? $rutaCatalogo : CatalogoActividadMh::ARCHIVO).' ('.filesize($rutaCatalogo).' bytes).');

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string, string>>  $filas
     * @param  list<string>  $errores
     * @return array{actividades: list<array{codigo: string, nombre: string}>, grupos: int}
     */
    private function extraerCatalogo(array $filas, array &$errores): array
    {
        $actividades = [];
        $vistos = [];
        $grupos = 0;
        $enBloque = false;
        $primeraFilaBloque = false;

        foreach ($filas as $numero => $celdas) {
            $columnaA = trim((string) ($celdas['A'] ?? ''));
            $columnaB = trim((string) ($celdas['B'] ?? ''));

            if (preg_match('/^CAT-(\d{3})\b/', $columnaA, $match) === 1) {
                $enBloque = $match[1] === '019';
                $primeraFilaBloque = $enBloque;

                continue;
            }

            if (! $enBloque) {
                continue;
            }

            if ($primeraFilaBloque) {
                $primeraFilaBloque = false;

                continue;
            }

            if (preg_match('/^\d{5}$/', $columnaA) === 1) {
                if ($columnaB === '') {
                    $errores[] = 'CAT-019 fila '.($numero + 1).": la actividad {$columnaA} no tiene descripción.";

                    continue;
                }

                if (isset($vistos[$columnaA])) {
                    $errores[] = "CAT-019: código duplicado {$columnaA} en el XLSX.";

                    continue;
                }

                $vistos[$columnaA] = true;
                $actividades[] = [
                    'codigo' => $columnaA,
                    'nombre' => $columnaB,
                ];

                continue;
            }

            if ($columnaA === '' && $columnaB !== '') {
                $grupos++;

                continue;
            }

            if ($columnaA === '' && $columnaB === '') {
                continue;
            }

            $errores[] = 'CAT-019 fila '.($numero + 1).": fila inesperada '{$columnaA} / {$columnaB}'.";
        }

        return [
            'actividades' => $actividades,
            'grupos' => $grupos,
        ];
    }

    /**
     * @param  list<array{codigo: string, nombre: string}>  $oficial
     * @param  list<string>  $errores
     */
    private function verificarApi(array $oficial, array &$errores): void
    {
        $actividades = CatalogoActividadMh::actividades();

        if (count($actividades) !== self::ACTIVIDADES_ESPERADAS) {
            $errores[] = 'CatalogoActividadMh::actividades() debe devolver '.self::ACTIVIDADES_ESPERADAS.' actividades.';
        }

        $primeras = array_slice($oficial, 0, 1);
        $primerasLocal = array_slice($actividades, 0, 1);

        if ($primeras !== $primerasLocal) {
            $errores[] = 'CatalogoActividadMh::actividades() no coincide con el inicio del XLSX.';
        }

        if (! CatalogoActividadMh::existe('01111')
            || CatalogoActividadMh::descripcion('01111') !== 'Cultivo de cereales excepto arroz y para forrajes') {
            $errores[] = 'CatalogoActividadMh: 01111 debe existir y conservar su cero inicial en texto.';
        }

        if (! CatalogoActividadMh::existe('62010') || ! CatalogoActividadMh::existe('10006')) {
            $errores[] = 'CatalogoActividadMh: 62010 y 10006 deben existir como códigos de texto.';
        }

        if (CatalogoActividadMh::existe('47110') || CatalogoActividadMh::existe('00000')) {
            $errores[] = 'CatalogoActividadMh: 47110 y 00000 no existen en CAT-019.';
        }

        if (! CatalogoActividadMh::esOficial('62010', 'Programación Informática')
            || CatalogoActividadMh::esOficial('62010', 'Desarrollo de software')) {
            $errores[] = 'CatalogoActividadMh::esOficial() debe exigir coincidencia exacta con la descripción oficial.';
        }

        $busquedaSinAcento = array_column(CatalogoActividadMh::buscar('programacion informatica', 10), 'codigo');

        if (! in_array('62010', $busquedaSinAcento, true)) {
            $errores[] = 'CatalogoActividadMh::buscar() debe encontrar 62010 sin distinguir acentos.';
        }

        $busquedaCero = array_column(CatalogoActividadMh::buscar('01111', 10), 'codigo');

        if (($busquedaCero[0] ?? null) !== '01111') {
            $errores[] = 'CatalogoActividadMh::buscar() debe encontrar primero 01111.';
        }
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
}

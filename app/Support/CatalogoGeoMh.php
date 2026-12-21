<?php

namespace App\Support;

use RuntimeException;

/**
 * Catálogo geográfico del MH para El Salvador (departamento → municipio → distrito).
 *
 * Los códigos se conservan como cadenas de dos caracteres. Las combinaciones
 * siempre se validan con su contexto jerárquico: un municipio pertenece a un
 * departamento y un distrito pertenece a un municipio de ese departamento.
 *
 * El caso 00 / 00 / 00 (extranjeros) existe en el catálogo, pero el modal CCF
 * del POS atiende únicamente receptores nacionales y lo excluye por defecto.
 */
final class CatalogoGeoMh
{
    public const ARCHIVO = 'catalogos/cat-geo-mh-2026-07-01.json';

    /** @var array<string, mixed>|null */
    private static ?array $catalogo = null;

    /**
     * @return array<string, mixed>
     */
    public static function datos(): array
    {
        if (self::$catalogo !== null) {
            return self::$catalogo;
        }

        $ruta = resource_path(self::ARCHIVO);
        $contenido = @file_get_contents($ruta);

        if ($contenido === false) {
            throw new RuntimeException("No se pudo leer el catálogo geográfico MH: {$ruta}");
        }

        $datos = json_decode($contenido, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($datos) || ! isset($datos['departamentos']) || ! is_array($datos['departamentos'])) {
            throw new RuntimeException('El catálogo geográfico MH no tiene la estructura esperada.');
        }

        self::$catalogo = $datos;

        return self::$catalogo;
    }

    public static function version(): string
    {
        $fecha = (string) (self::datos()['meta']['archivo']['fecha_publicacion'] ?? '');

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fecha, $partes) === 1) {
            return "Catálogo MH publicado el {$partes[3]}/{$partes[2]}/{$partes[1]}";
        }

        return 'Catálogo MH';
    }

    /**
     * @return list<array{codigo: string, nombre: string, etiqueta: string}>
     */
    public static function departamentos(bool $incluirExtranjero = false): array
    {
        $opciones = [];

        foreach (self::datos()['departamentos'] as $departamento) {
            if (! $incluirExtranjero && self::esExtranjero($departamento)) {
                continue;
            }

            $opciones[] = self::opcion((string) $departamento['codigo'], (string) $departamento['nombre']);
        }

        return $opciones;
    }

    /**
     * @return list<array{codigo: string, nombre: string, etiqueta: string}>
     */
    public static function municipios(string $departamento, bool $incluirExtranjero = false): array
    {
        $nodo = self::buscarDepartamento($departamento);

        if ($nodo === null || (! $incluirExtranjero && self::esExtranjero($nodo))) {
            return [];
        }

        $opciones = [];

        foreach ($nodo['municipios'] ?? [] as $municipio) {
            if (! $incluirExtranjero && self::esExtranjero($municipio)) {
                continue;
            }

            $opciones[] = self::opcion((string) $municipio['codigo'], (string) $municipio['nombre']);
        }

        return $opciones;
    }

    /**
     * @return list<array{codigo: string, nombre: string, etiqueta: string}>
     */
    public static function distritos(string $departamento, string $municipio, bool $incluirExtranjero = false): array
    {
        $nodo = self::buscarMunicipio($departamento, $municipio);

        if ($nodo === null || (! $incluirExtranjero && self::esExtranjero($nodo))) {
            return [];
        }

        $opciones = [];

        foreach ($nodo['distritos'] ?? [] as $distrito) {
            if (! $incluirExtranjero && self::esExtranjero($distrito)) {
                continue;
            }

            $opciones[] = self::opcion((string) $distrito['codigo'], (string) $distrito['nombre']);
        }

        return $opciones;
    }

    /**
     * Valida una combinación jerárquica. Si se omite municipio valida solo el
     * departamento; si se omite distrito valida departamento + municipio.
     */
    public static function existe(
        string $departamento,
        ?string $municipio = null,
        ?string $distrito = null,
        bool $incluirExtranjero = true,
    ): bool {
        if (! self::esCodigo($departamento)) {
            return false;
        }

        $nodoDepartamento = self::buscarDepartamento($departamento);

        if ($nodoDepartamento === null || (! $incluirExtranjero && self::esExtranjero($nodoDepartamento))) {
            return false;
        }

        if ($municipio === null || $municipio === '') {
            return true;
        }

        if (! self::esCodigo($municipio)) {
            return false;
        }

        $nodoMunicipio = self::buscarMunicipio($departamento, $municipio);

        if ($nodoMunicipio === null || (! $incluirExtranjero && self::esExtranjero($nodoMunicipio))) {
            return false;
        }

        if ($distrito === null || $distrito === '') {
            return true;
        }

        if (! self::esCodigo($distrito)) {
            return false;
        }

        $nodoDistrito = self::buscarDistrito($departamento, $municipio, $distrito);

        if ($nodoDistrito === null || (! $incluirExtranjero && self::esExtranjero($nodoDistrito))) {
            return false;
        }

        return true;
    }

    /**
     * Aplica la política del formulario CCF (solo receptores nacionales):
     * conserva el primer nivel válido y limpia desde el primer nivel inválido
     * hacia abajo.
     *
     * @return array{departamento: string, municipio: string, distrito: string, primer_nivel_invalido: ?string}
     */
    public static function depurar(string $departamento, string $municipio, string $distrito): array
    {
        $departamento = trim($departamento);
        $municipio = trim($municipio);
        $distrito = trim($distrito);

        if ($departamento === '') {
            return [
                'departamento' => '',
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => ($municipio !== '' || $distrito !== '') ? 'departamento' : null,
            ];
        }

        if (! self::existe($departamento, null, null, false)) {
            return [
                'departamento' => '',
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => 'departamento',
            ];
        }

        if ($municipio === '') {
            return [
                'departamento' => $departamento,
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => $distrito !== '' ? 'municipio' : null,
            ];
        }

        if (! self::existe($departamento, $municipio, null, false)) {
            return [
                'departamento' => $departamento,
                'municipio' => '',
                'distrito' => '',
                'primer_nivel_invalido' => 'municipio',
            ];
        }

        if ($distrito === '') {
            return [
                'departamento' => $departamento,
                'municipio' => $municipio,
                'distrito' => '',
                'primer_nivel_invalido' => null,
            ];
        }

        if (! self::existe($departamento, $municipio, $distrito, false)) {
            return [
                'departamento' => $departamento,
                'municipio' => $municipio,
                'distrito' => '',
                'primer_nivel_invalido' => 'distrito',
            ];
        }

        return [
            'departamento' => $departamento,
            'municipio' => $municipio,
            'distrito' => $distrito,
            'primer_nivel_invalido' => null,
        ];
    }

    public static function etiqueta(string $codigo, string $nombre): string
    {
        return "{$codigo} — {$nombre}";
    }

    public static function esExtranjero(array $nodo): bool
    {
        return ($nodo['extranjero'] ?? false) === true;
    }

    private static function esCodigo(string $codigo): bool
    {
        return preg_match('/^\d{2}$/', $codigo) === 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function buscarDepartamento(string $codigo): ?array
    {
        foreach (self::datos()['departamentos'] as $departamento) {
            if ((string) $departamento['codigo'] === $codigo) {
                return $departamento;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function buscarMunicipio(string $departamento, string $municipio): ?array
    {
        $nodo = self::buscarDepartamento($departamento);

        if ($nodo === null) {
            return null;
        }

        foreach ($nodo['municipios'] ?? [] as $item) {
            if ((string) $item['codigo'] === $municipio) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function buscarDistrito(string $departamento, string $municipio, string $distrito): ?array
    {
        $nodo = self::buscarMunicipio($departamento, $municipio);

        if ($nodo === null) {
            return null;
        }

        foreach ($nodo['distritos'] ?? [] as $item) {
            if ((string) $item['codigo'] === $distrito) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return array{codigo: string, nombre: string, etiqueta: string}
     */
    private static function opcion(string $codigo, string $nombre): array
    {
        return [
            'codigo' => $codigo,
            'nombre' => $nombre,
            'etiqueta' => self::etiqueta($codigo, $nombre),
        ];
    }
}

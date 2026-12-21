<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Catálogo MH de Actividad Económica (CAT-019) para receptores CCF.
 *
 * Los códigos se conservan como cadenas de cinco caracteres para no perder
 * ceros iniciales. La selección en el POS valida que la pareja código +
 * descripción pertenezca al catálogo; no acredita que la actividad
 * corresponda al NRC del contribuyente.
 */
final class CatalogoActividadMh
{
    public const ARCHIVO = 'catalogos/cat-actividad-mh-2026-07-01.json';

    public const LIMITE_BUSQUEDA_DEFECTO = 40;

    /** @var array<string, mixed>|null */
    private static ?array $catalogo = null;

    /** @var array<string, string>|null */
    private static ?array $porCodigo = null;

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
            throw new RuntimeException("No se pudo leer el catálogo de actividad económica MH: {$ruta}");
        }

        $datos = json_decode($contenido, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($datos) || ! isset($datos['actividades']) || ! is_array($datos['actividades'])) {
            throw new RuntimeException('El catálogo de actividad económica MH no tiene la estructura esperada.');
        }

        self::$catalogo = $datos;
        self::$porCodigo = null;

        return self::$catalogo;
    }

    public static function version(): string
    {
        $fecha = (string) (self::datos()['meta']['archivo']['fecha_publicacion'] ?? '');

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fecha, $partes) === 1) {
            return "Catálogo MH CAT-019 publicado el {$partes[3]}/{$partes[2]}/{$partes[1]}";
        }

        return 'Catálogo MH CAT-019';
    }

    /**
     * @return list<array{codigo: string, nombre: string}>
     */
    public static function actividades(): array
    {
        $actividades = [];

        foreach (self::datos()['actividades'] as $actividad) {
            if (! is_array($actividad)
                || ! isset($actividad['codigo'], $actividad['nombre'])
                || ! is_string($actividad['codigo'])
                || ! is_string($actividad['nombre'])) {
                continue;
            }

            $actividades[] = [
                'codigo' => $actividad['codigo'],
                'nombre' => $actividad['nombre'],
            ];
        }

        return $actividades;
    }

    /**
     * Busca por código o descripción sin distinguir mayúsculas ni acentos.
     * Con término vacío devuelve las primeras opciones del catálogo.
     *
     * @return list<array{codigo: string, nombre: string, etiqueta: string}>
     */
    public static function buscar(string $termino, int $limite = self::LIMITE_BUSQUEDA_DEFECTO): array
    {
        if ($limite < 1) {
            return [];
        }

        $tokens = self::tokens($termino);
        $resultado = [];

        foreach (self::actividades() as $actividad) {
            if ($tokens !== [] && ! self::coincide($actividad, $tokens)) {
                continue;
            }

            $resultado[] = [
                'codigo' => $actividad['codigo'],
                'nombre' => $actividad['nombre'],
                'etiqueta' => self::etiqueta($actividad['codigo'], $actividad['nombre']),
            ];

            if (count($resultado) >= $limite) {
                break;
            }
        }

        return $resultado;
    }

    public static function coincidencias(string $termino): int
    {
        $tokens = self::tokens($termino);
        $total = 0;

        foreach (self::actividades() as $actividad) {
            if ($tokens === [] || self::coincide($actividad, $tokens)) {
                $total++;
            }
        }

        return $total;
    }

    public static function existe(string $codigo): bool
    {
        return self::descripcion($codigo) !== null;
    }

    public static function descripcion(string $codigo): ?string
    {
        $mapa = self::porCodigo();

        return $mapa[$codigo] ?? null;
    }

    public static function esOficial(string $codigo, string $descripcion): bool
    {
        $oficial = self::descripcion($codigo);

        return $oficial !== null && $descripcion === $oficial;
    }

    public static function etiqueta(string $codigo, string $nombre): string
    {
        return "{$codigo} — {$nombre}";
    }

    /**
     * Devuelve el mensaje de error si la pareja no es válida contra CAT-019.
     */
    public static function validar(string $codigo, string $descripcion): ?string
    {
        $codigo = trim($codigo);
        $descripcion = trim($descripcion);

        if ($codigo === '' || $descripcion === '') {
            return 'Selecciona una actividad económica completa del catálogo MH CAT-019 (código y descripción).';
        }

        if (! self::existe($codigo)) {
            return 'El código de actividad económica (CAT-019) no existe en el catálogo MH vigente. Selecciona una actividad válida.';
        }

        $oficial = (string) self::descripcion($codigo);

        if ($descripcion !== $oficial) {
            return "La descripción de actividad no coincide con la descripción oficial del código {$codigo} en CAT-019. Descripción oficial: {$oficial}. Aplícala explícitamente o selecciona otra actividad.";
        }

        return null;
    }

    public static function normalizar(string $texto): string
    {
        $texto = Str::ascii(mb_strtolower(trim($texto), 'UTF-8'));
        $texto = preg_replace('/\s+/u', ' ', $texto) ?? '';

        return trim($texto);
    }

    /**
     * @return array<string, string>
     */
    private static function porCodigo(): array
    {
        if (self::$porCodigo !== null) {
            return self::$porCodigo;
        }

        $mapa = [];

        foreach (self::datos()['actividades'] as $actividad) {
            if (is_array($actividad) && isset($actividad['codigo'], $actividad['nombre'])) {
                $mapa[(string) $actividad['codigo']] = (string) $actividad['nombre'];
            }
        }

        self::$porCodigo = $mapa;

        return self::$porCodigo;
    }

    /**
     * @return list<string>
     */
    private static function tokens(string $termino): array
    {
        $normalizado = self::normalizar($termino);

        if ($normalizado === '') {
            return [];
        }

        return array_values(array_filter(explode(' ', $normalizado), fn (string $token): bool => $token !== ''));
    }

    /**
     * @param  array{codigo: string, nombre: string}  $actividad
     * @param  list<string>  $tokens
     */
    private static function coincide(array $actividad, array $tokens): bool
    {
        $nombre = self::normalizar($actividad['nombre']);

        foreach ($tokens as $token) {
            if (! str_contains($actividad['codigo'], $token) && ! str_contains($nombre, $token)) {
                return false;
            }
        }

        return true;
    }
}

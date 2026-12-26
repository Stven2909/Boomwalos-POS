<?php

namespace App\Services;

use App\Contracts\EstablishmentContextInterface;
use App\Models\Configuracion;
use Illuminate\Support\Facades\Cache;

class ConfiguracionService
{
    /** @var array<int, array<string, mixed>> */
    private array $branchConfigs = [];

    public function __construct(private readonly EstablishmentContextInterface $establishmentContext) {}

    private const TIPOS = [
        'pos.montos_rapidos_efectivo' => 'array',
        'pos.flujos_operativos' => 'array',
        'moneda.simbolo' => 'string',
        'impresion.ticket_activo' => 'boolean',
        'gaveta.modo' => 'string',
        'gaveta.exigir_confirmacion' => 'boolean',
        'gaveta.impresora_id' => 'integer',
    ];

    public function get(string $clave, mixed $default = null): mixed
    {
        $establecimientoId = $this->establishmentId();
        $configs = $this->loadBranchConfigs($establecimientoId);

        if (array_key_exists($clave, $configs) && $configs[$clave] !== null) {
            return $configs[$clave];
        }

        return $default;
    }

    public function set(string $clave, mixed $valor): void
    {
        $this->validate($clave, $valor);

        $establecimientoId = $this->establishmentId();

        Configuracion::query()->updateOrCreate(
            ['establecimiento_id' => $establecimientoId, 'clave' => $clave],
            ['valor' => $valor],
        );

        if (array_key_exists($establecimientoId, $this->branchConfigs)) {
            $this->branchConfigs[$establecimientoId][$clave] = $valor;
        }

        Cache::forget($this->cacheKey($establecimientoId, $clave));
    }

    public function has(string $clave): bool
    {
        $establecimientoId = $this->establishmentId();

        return array_key_exists($clave, $this->loadBranchConfigs($establecimientoId));
    }

    public function forget(string $clave): void
    {
        $establecimientoId = $this->establishmentId();

        unset($this->branchConfigs[$establecimientoId][$clave]);
        Cache::forget($this->cacheKey($establecimientoId, $clave));
    }

    /** @return array<string, mixed> */
    private function loadBranchConfigs(int $establecimientoId): array
    {
        if (! array_key_exists($establecimientoId, $this->branchConfigs)) {
            $this->branchConfigs[$establecimientoId] = Configuracion::query()
                ->where('establecimiento_id', $establecimientoId)
                ->get(['clave', 'valor'])
                ->mapWithKeys(fn (Configuracion $row): array => [$row->clave => $row->valor])
                ->all();
        }

        return $this->branchConfigs[$establecimientoId];
    }

    private function validate(string $clave, mixed $valor): void
    {
        $tipoEsperado = self::TIPOS[$clave] ?? null;

        if ($tipoEsperado === null) {
            return;
        }

        $coincide = match ($tipoEsperado) {
            'array' => is_array($valor),
            'string' => is_string($valor),
            'boolean' => is_bool($valor),
            'integer' => is_int($valor),
            'number' => is_int($valor) || is_float($valor),
            default => true,
        };

        if (! $coincide) {
            throw new \InvalidArgumentException(
                "La configuración [{$clave}] debe ser de tipo {$tipoEsperado}.",
            );
        }
    }

    private function cacheKey(int $establecimientoId, string $clave): string
    {
        return "configuracion:{$establecimientoId}:{$clave}";
    }

    private function establishmentId(): int
    {
        return $this->establishmentContext->id();
    }
}

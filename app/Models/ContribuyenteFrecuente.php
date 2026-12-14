<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContribuyenteFrecuente extends Model
{
    protected $table = 'contribuyentes_frecuentes';

    protected $fillable = [
        'establecimiento_id',
        'nit',
        'nrc',
        'nombre',
        'nombre_comercial',
        'cod_actividad',
        'desc_actividad',
        'departamento',
        'municipio',
        'distrito',
        'complemento',
        'telefono',
        'correo',
    ];

    public function establecimiento(): BelongsTo
    {
        return $this->belongsTo(Establecimiento::class);
    }

    /**
     * Busca contribuyentes frecuentes por NIT, NRC o razón social dentro del establecimiento.
     *
     * @return Collection<int, self>
     */
    public static function buscar(int $establecimientoId, string $termino, int $limit = 10): Collection
    {
        $clean = trim($termino);

        if ($clean === '') {
            return new Collection;
        }

        $digits = preg_replace('/\D/', '', $clean) ?: '';
        $likeName = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $clean).'%';

        return self::query()
            ->where('establecimiento_id', $establecimientoId)
            ->where(function ($query) use ($clean, $digits, $likeName): void {
                $query->where('nit', 'like', "%{$clean}%")
                    ->orWhere('nrc', 'like', "%{$clean}%")
                    ->orWhere('nombre', 'like', $likeName);

                if ($digits !== '' && $digits !== $clean) {
                    $query->orWhere('nit', 'like', "%{$digits}%")
                        ->orWhere('nrc', 'like', "%{$digits}%");
                }
            })
            ->orderBy('nombre')
            ->limit($limit)
            ->get();
    }

    /**
     * Convierte el registro al arreglo `cliente` esperado por ApiFact para CCF (DTE-03),
     * preservando `distrito` explícito según fe-ccf-v4.json.
     *
     * @return array<string, mixed>
     */
    public function toReceptorArray(): array
    {
        return [
            'nit' => preg_replace('/\D/', '', (string) $this->nit),
            'nrc' => preg_replace('/\D/', '', (string) $this->nrc),
            'nombre' => trim((string) $this->nombre),
            'nombreComercial' => trim((string) ($this->nombre_comercial ?: $this->nombre)),
            'codActividad' => trim((string) $this->cod_actividad),
            'descActividad' => trim((string) $this->desc_actividad),
            'departamento' => trim((string) $this->departamento),
            'municipio' => trim((string) $this->municipio),
            'distrito' => trim((string) $this->distrito),
            'direccion' => trim((string) $this->complemento),
            'telefono' => $this->telefono ? trim((string) $this->telefono) : null,
            'correo' => $this->correo ? strtolower(trim((string) $this->correo)) : null,
        ];
    }
}

<?php

namespace App\Models;

use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoLineaPedido;
use App\Enums\OrigenPedido;
use App\Enums\TipoPedido;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

class Pedido extends Model
{
    protected $fillable = [
        'numero_seguimiento',
        'tipo_pedido',
        'mesa_id',
        'pedido_origen_id',
        'nombre_cliente',
        'comentario_cocina',
        'correo_cliente',
        'establecimiento_id',
        'usuario_id',
        'origen_pedido',
        'codigo_corto',
        'fecha_codigo',
        'estado_comercial',
        'descuento_tipo',
        'descuento_valor',
        'descuento_monto',
        'descuento_motivo',
        'descuento_aplicado_por_id',
        'propina_activa',
        'propina_porcentaje',
        'propina_monto',
    ];

    protected function casts(): array
    {
        return [
            'tipo_pedido' => TipoPedido::class,
            'origen_pedido' => OrigenPedido::class,
            'estado_comercial' => EstadoComercialPedido::class,
            'codigo_corto' => 'integer',
            'fecha_codigo' => 'date',
            'descuento_valor' => 'decimal:2',
            'descuento_monto' => 'decimal:2',
            'propina_activa' => 'boolean',
            'propina_porcentaje' => 'decimal:2',
            'propina_monto' => 'decimal:2',
        ];
    }

    public function mesa(): BelongsTo
    {
        // withTrashed: los pedidos históricos siguen mostrando la mesa aunque esté soft-deleted.
        return $this->belongsTo(Mesa::class)->withTrashed();
    }

    public function pedidoOrigen(): BelongsTo
    {
        return $this->belongsTo(self::class, 'pedido_origen_id');
    }

    public function esCuentaSeparada(): bool
    {
        return $this->pedido_origen_id !== null;
    }

    public function etiquetaCuentaSeparada(): ?string
    {
        if (! $this->esCuentaSeparada()) {
            return null;
        }

        $codigoOrigen = $this->pedidoOrigen?->codigoCortoLabel();

        return $codigoOrigen
            ? "Cuenta separada (de {$codigoOrigen})"
            : 'Cuenta separada';
    }

    public function establecimiento(): BelongsTo
    {
        return $this->belongsTo(Establecimiento::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function tandas(): HasMany
    {
        return $this->hasMany(TandaPedido::class);
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(DetallePedido::class);
    }

    public function pago(): HasOne
    {
        return $this->hasOne(Pago::class);
    }

    public function trabajosImpresion(): HasMany
    {
        return $this->hasMany(TrabajoImpresion::class);
    }

    public function documentosFiscales(): HasMany
    {
        return $this->hasMany(DocumentoFiscal::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->estado_comercial, [
            EstadoComercialPedido::ABIERTO,
            EstadoComercialPedido::PENDIENTE_COBRO,
            EstadoComercialPedido::COBRADO,
        ], true);
    }

    public function isUnpaid(): bool
    {
        return in_array($this->estado_comercial, [
            EstadoComercialPedido::ABIERTO,
            EstadoComercialPedido::PENDIENTE_COBRO,
        ], true);
    }

    public function codigoCortoLabel(): string
    {
        return $this->codigo_corto !== null ? '#'.$this->codigo_corto : '';
    }

    public function nombreClienteLabel(): string
    {
        $nombre = trim((string) $this->nombre_cliente);

        return $nombre !== '' ? $nombre : 'Sin nombre';
    }

    public function subtotal(): float
    {
        if ($this->relationLoaded('detalles')) {
            return round((float) $this->detalles
                ->where('estado_linea', EstadoLineaPedido::ACTIVA)
                ->sum(fn (DetallePedido $detalle): float => (float) $detalle->precio_unitario * $detalle->cantidad), 2);
        }

        return round((float) $this->detalles()
            ->where('estado_linea', EstadoLineaPedido::ACTIVA)
            ->sum(DB::raw('cantidad * precio_unitario')), 2);
    }

    public function descuentoMonto(): float
    {
        $subtotal = $this->subtotal();
        if ($subtotal <= 0.0) {
            return 0.0;
        }

        $tipo = strtoupper((string) ($this->descuento_tipo ?? ''));
        $valor = (float) ($this->descuento_valor ?? 0.0);

        if ($valor <= 0.0 || $tipo === '') {
            return 0.0;
        }

        $calculado = $tipo === 'PORCENTAJE'
            ? round($subtotal * ($valor / 100.0), 2)
            : round($valor, 2);

        return round(min($subtotal, max(0.0, $calculado)), 2);
    }

    public function descuentoLabel(): ?string
    {
        if ($this->descuentoMonto() <= 0.0) {
            return null;
        }

        if (strtoupper((string) $this->descuento_tipo) === 'PORCENTAJE') {
            $pct = rtrim(rtrim(number_format((float) $this->descuento_valor, 2, '.', ''), '0'), '.');

            return "{$pct}%";
        }

        return 'Fijo';
    }

    public function consumoNeto(): float
    {
        return round(max(0.0, $this->subtotal() - $this->descuentoMonto()), 2);
    }

    public function propinaActiva(): bool
    {
        return (bool) ($this->propina_activa ?? false) && (float) ($this->propina_porcentaje ?? 0.0) > 0.0;
    }

    public function propinaPorcentaje(): float
    {
        return round((float) ($this->propina_porcentaje ?? 0.0), 2);
    }

    public function propinaMonto(): float
    {
        if (! $this->propinaActiva()) {
            return 0.0;
        }

        $base = $this->consumoNeto();
        if ($base <= 0.0) {
            return 0.0;
        }

        return round($base * ($this->propinaPorcentaje() / 100.0), 2);
    }

    public function propinaLabel(): string
    {
        $pct = rtrim(rtrim(number_format($this->propinaPorcentaje(), 2, '.', ''), '0'), '.');

        return "Propina ({$pct}%)";
    }

    public function total(): float
    {
        return round($this->consumoNeto() + $this->propinaMonto(), 2);
    }
}

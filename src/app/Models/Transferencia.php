<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAHogar;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Movimiento de dinero entre efectivo, cuentas y tarjetas: desde una tarjeta es un avance; hacia una tarjeta, un abono
 * (sube su disponible sin estado de cuenta pendiente). Crea sus dos movimientos (salida y entrada) y al eliminarse se
 * borran en cascada.
 */
#[Fillable(['user_id', 'origen_tipo', 'origen_cuenta_id', 'origen_tarjeta_id', 'destino_tipo', 'destino_cuenta_id', 'destino_tarjeta_id', 'descripcion', 'monto', 'fecha'])]
class Transferencia extends Model
{
    use PerteneceAHogar;

    protected $table = 'transferencias';

    protected function casts(): array
    {
        return ['monto' => 'decimal:2', 'fecha' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function origenCuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class, 'origen_cuenta_id');
    }

    public function origenTarjeta(): BelongsTo
    {
        return $this->belongsTo(TarjetaCredito::class, 'origen_tarjeta_id');
    }

    public function destinoCuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class, 'destino_cuenta_id');
    }

    public function destinoTarjeta(): BelongsTo
    {
        return $this->belongsTo(TarjetaCredito::class, 'destino_tarjeta_id');
    }

    /** El crédito que un abono deja en la tarjeta destino. */
    public function abonoTarjeta(): HasOne
    {
        return $this->hasOne(MovimientoTarjeta::class)->where('tipo', 'credito');
    }

    public function movimientosCuenta(): HasMany
    {
        return $this->hasMany(MovimientoCuenta::class);
    }

    public function movimientoEfectivo(): HasOne
    {
        return $this->hasOne(MovimientoEfectivo::class);
    }

    public function nombreOrigen(): string
    {
        return match ($this->origen_tipo) {
            'cuenta' => $this->origenCuenta?->nombre ?? 'Cuenta',
            'tarjeta' => $this->origenTarjeta?->nombre ?? 'Tarjeta',
            default => 'Efectivo',
        };
    }

    public function nombreDestino(): string
    {
        return match ($this->destino_tipo) {
            'cuenta' => $this->destinoCuenta?->nombre ?? 'Cuenta',
            'tarjeta' => 'Tarjeta '.($this->destinoTarjeta?->nombre ?? ''),
            default => 'Efectivo',
        };
    }
}

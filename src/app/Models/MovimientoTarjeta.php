<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAHogar;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Movimiento de una tarjeta. Tipos: compra (con "cuotas" > 1 si es a tasa cero; "dia_cuota" = día del mes en que se
 * cobra cada cuota, sin él una por corte), avance (a efectivo o a una
 * cuenta, vía transferencia), cargo (intereses, seguro, comisión o mora) y credito (devolución o promoción).
 * Un cargo con compromiso_id (mora) se cobra en su propio compromiso y no entra en los cortes. Un crédito con
 * excedente_compromiso_id es lo que se pagó de más en ese compromiso (se gestiona desde el pago).
 * Plan de una compra en cuotas registrada a medio plan: "cuotas_previas" ya se pagaron antes de registrarla (la primera
 * cuota registrada es la cuotas_previas + 1), "plazo_original" es el plazo del banco y "monto_original" el desembolso.
 */
#[Fillable(['user_id', 'contacto_id', 'tarjeta_credito_id', 'categoria_personal_id', 'compromiso_id', 'pago_compromiso_id', 'excedente_compromiso_id', 'cargo_fijo_id', 'transferencia_id', 'tipo', 'descripcion', 'comentario', 'monto', 'fecha', 'cuotas', 'dia_cuota', 'cuotas_previas', 'plazo_original', 'monto_original'])]
class MovimientoTarjeta extends Model
{
    use PerteneceAHogar;

    public const TIPOS = ['compra' => 'Compra', 'avance' => 'Avance', 'cargo' => 'Cargo', 'credito' => 'Crédito'];

    protected $table = 'movimientos_tarjeta';

    protected function casts(): array
    {
        return ['monto' => 'decimal:2', 'fecha' => 'date', 'cuotas' => 'integer', 'dia_cuota' => 'integer', 'cuotas_previas' => 'integer', 'plazo_original' => 'integer', 'monto_original' => 'decimal:2'];
    }

    public function tarjeta(): BelongsTo
    {
        return $this->belongsTo(TarjetaCredito::class, 'tarjeta_credito_id');
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaPersonal::class, 'categoria_personal_id');
    }

    public function compromiso(): BelongsTo
    {
        return $this->belongsTo(Compromiso::class);
    }

    public function transferencia(): BelongsTo
    {
        return $this->belongsTo(Transferencia::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(EstadoCuentaItem::class);
    }

    public function esEnCuotas(): bool
    {
        return $this->tipo === 'compra' && $this->cuotas > 1;
    }

    /** Número de la cuota $n (desde 1) de lo registrado, contado en el plan del banco: con 18 previas, la 1 es la 19. */
    public function numeroCuota(int $n): int
    {
        return (int) $this->cuotas_previas + $n;
    }

    /** Plazo total del plan del banco (36 si se registraron las cuotas 19 a 36). */
    public function plazo(): int
    {
        return max((int) $this->plazo_original, (int) $this->cuotas_previas + (int) $this->cuotas);
    }

    /** Con quién (persona, tienda, empresa…). */
    public function contacto(): BelongsTo
    {
        return $this->belongsTo(Contacto::class);
    }

    /** Compromiso que se pagó con esta tarjeta (ej. el estado de cuenta de otra tarjeta vía NPE). */
    public function pagoCompromiso(): BelongsTo
    {
        return $this->belongsTo(Compromiso::class, 'pago_compromiso_id');
    }
}

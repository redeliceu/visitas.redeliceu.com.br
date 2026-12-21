<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Conferência da matrícula no Sponte (D-065).
 *
 * @property int $id
 * @property int $lead_id
 * @property string $situacao
 * @property string|null $motivo
 * @property int|null $sponte_contrato_id
 * @property string|null $observacao
 * @property Carbon $matriculado_em
 * @property int|null $conferido_por
 * @property Carbon|null $conferido_em
 */
class MatriculaConferencia extends Model
{
    public const PENDENTE = 'pendente';

    public const NO_SPONTE = 'no_sponte';

    public const FORA_DO_SPONTE = 'fora_do_sponte';

    /** Situações que mantêm a matrícula na lista de conferência. */
    public const ABERTAS = [self::PENDENTE, self::FORA_DO_SPONTE];

    public const MOTIVOS = ['Ainda vai assinar', 'Desistiu', 'Outro'];

    /** Dias sem conferência até a matrícula ficar destacada. */
    public const DIAS_ALERTA = 7;

    protected $table = 'matricula_conferencias';

    protected $fillable = [
        'lead_id',
        'situacao',
        'motivo',
        'sponte_contrato_id',
        'observacao',
        'matriculado_em',
        'conferido_por',
        'conferido_em',
    ];

    protected function casts(): array
    {
        return [
            'matriculado_em' => 'datetime',
            'conferido_em' => 'datetime',
        ];
    }

    /**
     * Abre a conferência quando a lead passa a Matriculado, se ainda não
     * houver uma aberta para ela.
     */
    public static function abrirPara(Lead $lead): void
    {
        $exists = static::query()
            ->where('lead_id', $lead->id)
            ->whereIn('situacao', self::ABERTAS)
            ->exists();

        if (! $exists) {
            static::query()->create([
                'lead_id' => $lead->id,
                'situacao' => self::PENDENTE,
                'matriculado_em' => now(),
            ]);
        }
    }

    /**
     * @param  Builder<MatriculaConferencia>  $query
     * @return Builder<MatriculaConferencia>
     */
    public function scopeAbertas(Builder $query): Builder
    {
        return $query->whereIn('situacao', self::ABERTAS);
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return BelongsTo<User, $this> */
    public function conferidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conferido_por');
    }
}

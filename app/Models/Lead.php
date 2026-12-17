<?php

namespace App\Models;

use App\Support\LeadStatuses;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Auth;

class Lead extends Model
{
    protected $fillable = [
        'unidade_id',
        'vendedor_id',
        'data',
        'responsavel',
        'telefone',
        'telefone_secundario',
        'email',
        'aluno',
        'idade',
        'nascimento',
        'serie_id',
        'ciclo_id',
        'turno_id',
        'canal_contato',
        'canal_mkt',
        'status_id',
        'negociando',
        'nao_responde',
        'tipo_matricula',
        'motivo_perda',
        'retorno_data',
        'observacoes',
        'origem',
        'data_matricula',
        'desconto',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'datetime',
            'nascimento' => 'date',
            'idade' => 'integer',
            'retorno_data' => 'datetime',
            'data_matricula' => 'datetime',
            'desconto' => 'decimal:2',
            'negociando' => 'boolean',
            'nao_responde' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // D-066: marcações só valem na situação a que pertencem.
        static::saving(function (Lead $lead): void {
            if (! $lead->isDirty(['status_id', 'negociando', 'nao_responde', 'tipo_matricula', 'motivo_perda'])) {
                return;
            }

            $name = LeadStatuses::canonical(
                $lead->status_id === null ? null : LeadStatus::query()->whereKey($lead->status_id)->value('nome'),
            );

            if ($name !== LeadStatuses::EM_CONTATO) {
                $lead->negociando = false;
                $lead->nao_responde = false;
            }

            if ($name !== LeadStatuses::MATRICULADO) {
                $lead->tipo_matricula = null;
            }

            if ($name !== LeadStatuses::PERDIDO) {
                $lead->motivo_perda = null;
            }
        });

        static::created(function (Lead $lead): void {
            $lead->recordStatusChange(null, $lead->status_id);
            $lead->openEnrollmentCheck();
        });

        static::updated(function (Lead $lead): void {
            if ($lead->wasChanged('status_id')) {
                $lead->recordStatusChange(
                    $lead->getOriginal('status_id'),
                    $lead->status_id,
                );
                $lead->openEnrollmentCheck();
            }
        });
    }

    /**
     * D-065: toda lead que passa a Matriculado (botão, edição ou planilha)
     * entra na conferência de matrícula no Sponte.
     */
    private function openEnrollmentCheck(): void
    {
        if ($this->status_id === null) {
            return;
        }

        $name = LeadStatus::query()->whereKey($this->status_id)->value('nome');

        if ($name === LeadStatuses::MATRICULADO) {
            MatriculaConferencia::abrirPara($this);
        }
    }

    /** @return HasMany<MatriculaConferencia, $this> */
    public function conferenciasMatricula(): HasMany
    {
        return $this->hasMany(MatriculaConferencia::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Relacionamentos
    |--------------------------------------------------------------------------
    */

    /** @return BelongsTo<Unidade, $this> */
    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    /** @return BelongsTo<Vendedor, $this> */
    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
    }

    /** @return BelongsTo<Serie, $this> */
    public function serie(): BelongsTo
    {
        return $this->belongsTo(Serie::class);
    }

    /** @return BelongsTo<Ciclo, $this> */
    public function ciclo(): BelongsTo
    {
        return $this->belongsTo(Ciclo::class);
    }

    /** @return BelongsTo<Turno, $this> */
    public function turno(): BelongsTo
    {
        return $this->belongsTo(Turno::class);
    }

    /** @return BelongsTo<LeadStatus, $this> */
    public function status(): BelongsTo
    {
        return $this->belongsTo(LeadStatus::class, 'status_id');
    }

    /** @return HasMany<LeadStatusHistory, $this> */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(LeadStatusHistory::class)
            ->orderBy('changed_at')
            ->orderBy('id');
    }

    /** @return HasMany<LeadHistory, $this> */
    public function editHistories(): HasMany
    {
        return $this->hasMany(LeadHistory::class)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** @return HasMany<LeadFollowUp, $this> */
    public function followUps(): HasMany
    {
        return $this->hasMany(LeadFollowUp::class)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** @return HasMany<Visita, $this> */
    public function visitas(): HasMany
    {
        return $this->hasMany(Visita::class);
    }

    /** @return HasOne<Agendamento, $this> */
    public function agendamento(): HasOne
    {
        return $this->hasOne(Agendamento::class)->latestOfMany();
    }

    /** @return HasMany<Agendamento, $this> */
    public function agendamentos(): HasMany
    {
        return $this->hasMany(Agendamento::class)
            ->orderByDesc('data')
            ->orderByDesc('horario')
            ->orderByDesc('id');
    }

    /** @return HasMany<Matricula, $this> */
    public function matriculas(): HasMany
    {
        return $this->hasMany(Matricula::class);
    }

    private function recordStatusChange(int|string|null $fromStatusId, int|string|null $toStatusId): void
    {
        if ($fromStatusId === $toStatusId) {
            return;
        }

        $this->statusHistories()->create([
            'from_status_id' => $fromStatusId,
            'to_status_id' => $toStatusId,
            'changed_by' => Auth::id(),
            'changed_at' => now(),
        ]);
    }
}

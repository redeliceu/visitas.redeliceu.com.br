<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property ?string $sellflux_token
 * @property ?string $sellflux_project_id
 * @property ?Carbon $sellflux_token_updated_at
 * @property ?string $planilha_google_id
 * @property ?string $sponte_banco
 * @property ?Carbon $sponte_sincronizada_em
 * @property ?string $sponte_erro
 * @property ?list<int> $planilha_ciclos
 * @property ?Carbon $planilha_importada_em
 * @property ?string $planilha_versao
 * @property ?list<string|null> $planilha_matriculas
 * @property ?int $meta_semanal
 * @property ?int $meta_mensal
 * @property ?float $meta_conv_agendamento
 * @property ?float $meta_conv_visita
 * @property ?float $meta_conv_matricula
 */
class Unidade extends Model
{
    protected $fillable = [
        'nome',
        'ativo',
    ];

    /** Coluna da meta de conversão de cada etapa do funil (D-050). */
    public const CONVERSION_GOALS = [
        'appointments' => 'meta_conv_agendamento',
        'visits' => 'meta_conv_visita',
        'sales' => 'meta_conv_matricula',
    ];

    /**
     * The SellFlux token must never reach a page, even when a whole model is
     * serialized by accident. It is also left out of $fillable on purpose.
     */
    protected $hidden = [
        'sellflux_token',
        'planilha_matriculas',
    ];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
            'meta_semanal' => 'integer',
            'meta_mensal' => 'integer',
            'meta_conv_agendamento' => 'float',
            'meta_conv_visita' => 'float',
            'meta_conv_matricula' => 'float',
            'sellflux_token' => 'encrypted',
            'sellflux_token_updated_at' => 'datetime',
            'planilha_importada_em' => 'datetime',
            'sponte_sincronizada_em' => 'datetime',
            'planilha_ciclos' => 'array',
            'planilha_matriculas' => 'array',
        ];
    }

    /**
     * Matrículas do período segundo a planilha de cada unidade. Unidade ainda
     * sem leitura fica de fora. Matrícula sem data só entra no acumulado.
     *
     * @param  array<int, int|string>  $unitIds
     * @return array<int, int>
     */
    public static function enrollmentsOnSheet(array $unitIds, ?string $start, string $end): array
    {
        return self::query()
            ->whereIn('id', $unitIds)
            ->whereNotNull('planilha_google_id')
            ->whereNotNull('planilha_matriculas')
            ->get(['id', 'planilha_matriculas'])
            ->mapWithKeys(fn (self $unit): array => [$unit->id => count(array_filter(
                $unit->planilha_matriculas ?? [],
                fn (?string $date): bool => $date === null
                    ? $start === null
                    : ($start === null || $date >= $start) && $date <= $end,
            ))])
            ->all();
    }

    /**
     * @return array{appointments: float|null, visits: float|null, sales: float|null}
     */
    public function conversionGoals(): array
    {
        return [
            'appointments' => $this->meta_conv_agendamento,
            'visits' => $this->meta_conv_visita,
            'sales' => $this->meta_conv_matricula,
        ];
    }

    /**
     * @throws DecryptException when the application key changed since it was saved
     */
    public function sellfluxToken(): ?string
    {
        return $this->sellflux_token;
    }

    /**
     * Checks the stored value without decrypting it.
     */
    public function hasSellfluxToken(): bool
    {
        return $this->getRawOriginal('sellflux_token') !== null;
    }

    /** @return HasMany<SellfluxAtendente, $this> */
    public function sellfluxAtendentes(): HasMany
    {
        return $this->hasMany(SellfluxAtendente::class);
    }

    /** @return HasMany<Vendedor, $this> */
    public function vendedores(): HasMany
    {
        return $this->hasMany(Vendedor::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'unidade_user');
    }

    /** @return HasMany<Turma, $this> */
    public function turmas(): HasMany
    {
        return $this->hasMany(Turma::class);
    }

    /** @return HasMany<Lead, $this> */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /** @return HasMany<Visita, $this> */
    public function visitas(): HasMany
    {
        return $this->hasMany(Visita::class);
    }

    /** @return HasMany<Agendamento, $this> */
    public function agendamentos(): HasMany
    {
        return $this->hasMany(Agendamento::class);
    }

    /** @return HasMany<Campanha, $this> */
    public function campanhas(): HasMany
    {
        return $this->hasMany(Campanha::class);
    }

    /** @return HasMany<Matricula, $this> */
    public function matriculas(): HasMany
    {
        return $this->hasMany(Matricula::class);
    }
}

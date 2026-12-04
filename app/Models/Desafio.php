<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $titulo
 * @property string $tipo
 * @property int|null $alvo
 * @property Carbon $inicio
 * @property Carbon $fim
 * @property int $pontos
 * @property string|null $premio
 * @property array<int, int> $unidade_ids
 * @property array<int, int>|null $metas
 * @property string|null $metrica
 * @property Carbon|null $terminou_em
 * @property Carbon|null $congelado_em
 * @property Carbon|null $cancelado_em
 * @property int|null $criado_por
 */
class Desafio extends Model
{
    public const TIPO_CORRIDA = 'corrida';

    public const TIPO_MAIS_MATRICULAS = 'mais_matriculas';

    public const TIPO_MAIS_VISITAS = 'mais_visitas';

    public const TIPO_MELHOR_VENDEDOR = 'melhor_vendedor';

    /** Missão individual: cada escola persegue a própria meta (D-044). */
    public const TIPO_META_UNIDADE = 'meta_unidade';

    public const METRICA_MATRICULAS = 'matriculas';

    public const METRICA_VISITAS = 'visitas';

    /** Métricas que a missão individual pode avaliar (R-76). */
    public const METRICAS = [self::METRICA_MATRICULAS, self::METRICA_VISITAS];

    public const TIPOS = [
        self::TIPO_META_UNIDADE,
        self::TIPO_CORRIDA,
        self::TIPO_MAIS_MATRICULAS,
        self::TIPO_MAIS_VISITAS,
        self::TIPO_MELHOR_VENDEDOR,
    ];

    public const STATUS_AGENDADO = 'agendado';

    public const STATUS_ATIVO = 'ativo';

    public const STATUS_APURACAO = 'em_apuracao';

    public const STATUS_ENCERRADO = 'encerrado';

    public const STATUS_CANCELADO = 'cancelado';

    /** Janela de conferência entre o término e o resultado oficial (R-42). */
    public const JANELA_CONFERENCIA_HORAS = 24;

    /** Pontos por posição conforme o valor do desafio (R-50). */
    public const TABELA_PONTOS = [
        1 => [1, 0, 0],
        3 => [3, 2, 1],
        5 => [5, 3, 1],
    ];

    protected $table = 'desafios';

    protected $fillable = [
        'titulo',
        'tipo',
        'alvo',
        'inicio',
        'fim',
        'pontos',
        'premio',
        'unidade_ids',
        'metas',
        'metrica',
        'terminou_em',
        'congelado_em',
        'cancelado_em',
        'criado_por',
    ];

    protected function casts(): array
    {
        return [
            'alvo' => 'integer',
            'inicio' => 'datetime',
            'fim' => 'datetime',
            'pontos' => 'integer',
            'unidade_ids' => 'array',
            'metas' => 'array',
            'terminou_em' => 'datetime',
            'congelado_em' => 'datetime',
            'cancelado_em' => 'datetime',
        ];
    }

    public function isCorrida(): bool
    {
        return $this->tipo === self::TIPO_CORRIDA;
    }

    /** Missão individual: cada escola contra a própria meta (D-044). */
    public function individual(): bool
    {
        return $this->tipo === self::TIPO_META_UNIDADE;
    }

    /** Meta da escola na missão individual; null nas missões gerais. */
    public function metaDe(?int $unitId): ?int
    {
        if (! $this->individual() || $unitId === null) {
            return null;
        }

        $meta = $this->metas[$unitId] ?? 0;

        return $meta > 0 ? $meta : null;
    }

    public function contaVisitas(): bool
    {
        if ($this->individual()) {
            return $this->metrica === self::METRICA_VISITAS;
        }

        return $this->tipo === self::TIPO_MAIS_VISITAS;
    }

    public function porVendedor(): bool
    {
        return $this->tipo === self::TIPO_MELHOR_VENDEDOR;
    }

    public function status(?CarbonInterface $now = null): string
    {
        $now ??= now();

        if ($this->cancelado_em !== null) {
            return self::STATUS_CANCELADO;
        }

        if ($this->congelado_em !== null) {
            return self::STATUS_ENCERRADO;
        }

        if ($now->lessThan($this->inicio)) {
            return self::STATUS_AGENDADO;
        }

        if ($this->terminou_em !== null || $now->greaterThan($this->fim)) {
            return self::STATUS_APURACAO;
        }

        return self::STATUS_ATIVO;
    }

    /** @return BelongsTo<User, $this> */
    public function criador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'criado_por');
    }

    /** @return HasMany<DesafioResultado, $this> */
    public function resultados(): HasMany
    {
        return $this->hasMany(DesafioResultado::class)->orderBy('posicao');
    }

    /** @return HasMany<DesafioComentario, $this> */
    public function comentarios(): HasMany
    {
        return $this->hasMany(DesafioComentario::class)->latest();
    }

    /** @return HasMany<DesafioReacao, $this> */
    public function reacoes(): HasMany
    {
        return $this->hasMany(DesafioReacao::class);
    }
}

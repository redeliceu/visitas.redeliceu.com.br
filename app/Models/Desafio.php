<?php

namespace App\Models;

use Carbon\CarbonImmutable;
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
 * @property bool $por_vendedor
 * @property string|null $disputa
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

    /** Legado: antes da opção "considerar vendedores"; não pontua unidades. */
    public const TIPO_MELHOR_VENDEDOR = 'melhor_vendedor';

    public const TIPO_CONVERSAO_VISITA_MATRICULA = 'conversao_visita_matricula';

    public const TIPO_CONVERSAO_LEAD_VISITA = 'conversao_lead_visita';

    public const DISPUTA_MATRICULAS = 'matriculas';

    public const DISPUTA_VISITAS = 'visitas';

    public const DISPUTA_CONVERSAO_VISITA_MATRICULA = 'conv_visita_matricula';

    public const DISPUTA_CONVERSAO_LEAD_VISITA = 'conv_lead_visita';

    /** O que a missão individual pode destacar por vendedor. */
    public const DISPUTAS = [
        self::DISPUTA_MATRICULAS,
        self::DISPUTA_VISITAS,
        self::DISPUTA_CONVERSAO_VISITA_MATRICULA,
        self::DISPUTA_CONVERSAO_LEAD_VISITA,
    ];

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
        self::TIPO_CONVERSAO_VISITA_MATRICULA,
        self::TIPO_CONVERSAO_LEAD_VISITA,
    ];

    public const STATUS_AGENDADO = 'agendado';

    public const STATUS_ATIVO = 'ativo';

    public const STATUS_APURACAO = 'em_apuracao';

    public const STATUS_ENCERRADO = 'encerrado';

    public const STATUS_CANCELADO = 'cancelado';

    /** Fuso dos desafios: datas e horários escolhidos valem em Brasília. */
    public const FUSO = 'America/Sao_Paulo';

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
        'por_vendedor',
        'disputa',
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
            'por_vendedor' => 'boolean',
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

    /** O que a contagem principal mede (a meta, na individual). */
    public function disputa(): string
    {
        if ($this->individual()) {
            return $this->metrica === self::METRICA_VISITAS ? self::DISPUTA_VISITAS : self::DISPUTA_MATRICULAS;
        }

        return match ($this->tipo) {
            self::TIPO_MAIS_VISITAS => self::DISPUTA_VISITAS,
            self::TIPO_CONVERSAO_VISITA_MATRICULA => self::DISPUTA_CONVERSAO_VISITA_MATRICULA,
            self::TIPO_CONVERSAO_LEAD_VISITA => self::DISPUTA_CONVERSAO_LEAD_VISITA,
            default => self::DISPUTA_MATRICULAS,
        };
    }

    /** Disputa usada para destacar o vendedor de cada escola na missão individual. */
    public function disputaDestaque(): string
    {
        return $this->disputa ?? $this->disputa();
    }

    public function contaVisitas(): bool
    {
        return $this->disputa() === self::DISPUTA_VISITAS;
    }

    public function conversao(): bool
    {
        return in_array($this->disputa(), [self::DISPUTA_CONVERSAO_VISITA_MATRICULA, self::DISPUTA_CONVERSAO_LEAD_VISITA], true);
    }

    /** Os registros contados são visitas (e não matrículas ou leads). */
    public function registrosSaoVisitas(): bool
    {
        return in_array($this->disputa(), [self::DISPUTA_VISITAS, self::DISPUTA_CONVERSAO_VISITA_MATRICULA], true);
    }

    /** Vendedores disputam entre si no placar (opção "considerar vendedores" ou tipo legado). */
    public function porVendedor(): bool
    {
        return $this->tipo === self::TIPO_MELHOR_VENDEDOR || $this->vendedorPontuaUnidade();
    }

    /** Com a opção marcada numa missão geral, a unidade do vendedor leva os pontos. */
    public function vendedorPontuaUnidade(): bool
    {
        return (bool) $this->por_vendedor && ! $this->individual();
    }

    /** Na individual, a opção só destaca o vendedor de cada escola. */
    public function comDestaque(): bool
    {
        return (bool) $this->por_vendedor && $this->individual();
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

        if ($now->lessThan($this->inicioInstante())) {
            return self::STATUS_AGENDADO;
        }

        if ($this->terminou_em !== null || $now->greaterThan($this->fimInstante())) {
            return self::STATUS_APURACAO;
        }

        return self::STATUS_ATIVO;
    }

    /**
     * Início como instante real (UTC). `inicio` e `fim` guardam a hora de
     * parede de Brasília escolhida no lançamento; os instantes (created_at,
     * terminou_em, congelado_em) seguem em UTC.
     */
    public function inicioInstante(): CarbonImmutable
    {
        return self::instante($this->inicio);
    }

    /** Fim como instante real (UTC); ver inicioInstante(). */
    public function fimInstante(): CarbonImmutable
    {
        return self::instante($this->fim);
    }

    /** Hora de parede de Brasília convertida para o instante em UTC. */
    public static function instante(CarbonInterface $paredeBrasilia): CarbonImmutable
    {
        return CarbonImmutable::parse($paredeBrasilia->format('Y-m-d H:i:s'), self::FUSO)->utc();
    }

    /** Hoje (ou o dia de $now) em Brasília. */
    public static function hojeBrasilia(?CarbonInterface $now = null): CarbonImmutable
    {
        return CarbonImmutable::instance($now ?? now())->setTimezone(self::FUSO)->startOfDay();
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

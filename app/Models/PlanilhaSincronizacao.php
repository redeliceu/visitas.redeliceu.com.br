<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma execução da sincronização diária da planilha Google de uma unidade.
 *
 * @property int $id
 * @property int $unidade_id
 * @property Carbon $executada_em
 * @property string $situacao
 * @property string|null $erro
 * @property int $criadas
 * @property int $completadas
 * @property list<array{linha: int, motivo: string, responsavel: string|null, aluno: string|null, telefone: string|null, status: string|null}> $linhas_irregulares
 */
class PlanilhaSincronizacao extends Model
{
    public const SITUACAO_OK = 'ok';

    public const SITUACAO_ERRO = 'erro';

    /** Quantos dias de histórico ficam guardados. */
    public const DIAS_HISTORICO = 60;

    protected $table = 'planilha_sincronizacoes';

    protected $fillable = [
        'unidade_id',
        'executada_em',
        'situacao',
        'erro',
        'criadas',
        'completadas',
        'linhas_irregulares',
    ];

    protected function casts(): array
    {
        return [
            'executada_em' => 'datetime',
            'criadas' => 'integer',
            'completadas' => 'integer',
            'linhas_irregulares' => 'array',
        ];
    }

    /** @return BelongsTo<Unidade, $this> */
    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }
}

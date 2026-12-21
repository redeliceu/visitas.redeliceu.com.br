<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Contrato do Sponte copiado da base da unidade (D-053). Não guarda dados
 * pessoais: só o necessário para contar matrículas e rematrículas.
 *
 * @property int $unidade_id
 * @property int $contrato_id
 * @property ?int $aluno_id
 * @property ?int $tipo
 * @property ?string $data_matricula
 * @property ?string $situacao
 * @property ?string $chave_nome_nasc
 */
class SponteMatricula extends Model
{
    public const MATRICULA = -1;

    public const REMATRICULA = -2;

    public $timestamps = false;

    protected $table = 'sponte_matriculas';

    protected $guarded = ['id'];

    /**
     * Contratos que entram nos números: ano letivo vigente (pelo início do
     * contrato) e as situações configuradas (hoje, só "Pré Matrícula").
     *
     * @param  Builder<self>  $query
     */
    public function scopeCounted(Builder $query): void
    {
        $year = (int) config('services.sponte.ano_letivo');

        $query
            ->whereIn('situacao', (array) config('services.sponte.situacoes'))
            ->whereDate('data_inicio', '>=', "{$year}-01-01")
            ->whereDate('data_inicio', '<=', "{$year}-12-31");
    }
}

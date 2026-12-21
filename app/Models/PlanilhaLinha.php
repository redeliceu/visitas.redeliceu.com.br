<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Uma linha da planilha da unidade como estava na última sincronização
 * bem-sucedida (D-069). O retrato inteiro da unidade é trocado a cada
 * sincronização: linha apagada ou corrigida na planilha some ou muda aqui.
 *
 * @property int $id
 * @property int $unidade_id
 * @property int $linha
 * @property Carbon|null $data_contato
 * @property Carbon|null $data_visita
 * @property int|null $vendedor_id
 * @property string|null $contato
 * @property string|null $aluno
 * @property string|null $status
 * @property Carbon|null $visita_vista_em
 */
class PlanilhaLinha extends Model
{
    protected $table = 'planilha_linhas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'linha' => 'integer',
            'data_contato' => 'date',
            'data_visita' => 'date',
            'vendedor_id' => 'integer',
            'visita_vista_em' => 'datetime',
        ];
    }
}

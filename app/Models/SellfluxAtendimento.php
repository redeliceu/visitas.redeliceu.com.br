<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Primeira resposta de um atendimento da SellFlux (D-051): quando o cliente
 * escreveu, quando uma pessoa respondeu e quem foi. Nunca guarda o texto das
 * mensagens nem dados do cliente. `concluido` indica que não há mais o que ler.
 *
 * @property int $unidade_id
 * @property int $attendance_id
 * @property string|null $sellflux_user_id
 * @property Carbon $aberto_em
 * @property Carbon|null $perguntado_em
 * @property Carbon|null $respondido_em
 * @property bool $concluido
 * @property Carbon $consultado_em
 */
class SellfluxAtendimento extends Model
{
    protected $table = 'sellflux_atendimentos';

    protected $fillable = [
        'unidade_id',
        'attendance_id',
        'sellflux_user_id',
        'aberto_em',
        'perguntado_em',
        'respondido_em',
        'concluido',
        'consultado_em',
    ];

    protected function casts(): array
    {
        return [
            'aberto_em' => 'datetime',
            'perguntado_em' => 'datetime',
            'respondido_em' => 'datetime',
            'concluido' => 'boolean',
            'consultado_em' => 'datetime',
        ];
    }
}

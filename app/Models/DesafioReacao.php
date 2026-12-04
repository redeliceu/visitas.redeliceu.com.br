<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $desafio_id
 * @property int $user_id
 * @property string $tipo
 */
class DesafioReacao extends Model
{
    public const TIPOS = ['foguete', 'fogo', 'palmas', 'estrela'];

    protected $table = 'desafio_reacoes';

    protected $fillable = [
        'desafio_id',
        'user_id',
        'tipo',
    ];
}

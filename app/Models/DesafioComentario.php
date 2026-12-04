<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $desafio_id
 * @property int $user_id
 * @property string $texto
 */
class DesafioComentario extends Model
{
    protected $table = 'desafio_comentarios';

    protected $fillable = [
        'desafio_id',
        'user_id',
        'texto',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

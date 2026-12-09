<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $desafio_id
 * @property int|null $unidade_id
 * @property int|null $vendedor_id
 * @property string $rotulo
 * @property int $posicao
 * @property int $valor
 * @property int|null $base
 * @property int $pontos
 * @property Carbon|null $alcancado_em
 * @property array<int, array<string, mixed>> $registros
 * @property array{vendedor_id: int, nome: string, valor: int, base: int|null, taxa: float|null}|null $destaque
 */
class DesafioResultado extends Model
{
    protected $table = 'desafio_resultados';

    protected $fillable = [
        'desafio_id',
        'unidade_id',
        'vendedor_id',
        'rotulo',
        'posicao',
        'valor',
        'base',
        'pontos',
        'alcancado_em',
        'registros',
        'destaque',
    ];

    protected function casts(): array
    {
        return [
            'posicao' => 'integer',
            'valor' => 'integer',
            'base' => 'integer',
            'pontos' => 'integer',
            'alcancado_em' => 'datetime',
            'registros' => 'array',
            'destaque' => 'array',
        ];
    }

    /** @return BelongsTo<Desafio, $this> */
    public function desafio(): BelongsTo
    {
        return $this->belongsTo(Desafio::class);
    }
}

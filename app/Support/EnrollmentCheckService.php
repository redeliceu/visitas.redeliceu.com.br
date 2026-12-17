<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\MatriculaConferencia;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Conferência da matrícula no Sponte (D-065): quais conferências cada um vê.
 * Vendedor vê as das próprias leads; gestor e master, as das suas unidades.
 * Só aparecem abertas as de leads que continuam em Matriculado.
 */
class EnrollmentCheckService
{
    public function __construct(
        private readonly UnitAccess $unitAccess,
        private readonly SellerScope $sellerScope,
    ) {}

    /**
     * @return Builder<MatriculaConferencia>
     */
    public function query(User $user, ?int $unitId): Builder
    {
        return MatriculaConferencia::query()->whereHas('lead', function (Builder $leads) use ($user, $unitId): void {
            /** @var Builder<Lead> $leads */
            $this->unitAccess->scope($leads, $user);

            if ($this->sellerScope->applies($user)) {
                $leads->whereIn('vendedor_id', $this->sellerScope->sellerIds($user));
            }

            if ($unitId !== null) {
                $leads->where('unidade_id', $unitId);
            }
        });
    }

    /**
     * @return Builder<MatriculaConferencia>
     */
    public function open(User $user, ?int $unitId): Builder
    {
        return $this->query($user, $unitId)
            ->abertas()
            ->whereHas('lead.status', fn (Builder $status) => $status->where('nome', 'Matriculado'));
    }

    public function openCount(User $user): int
    {
        return $this->open($user, null)->count();
    }
}

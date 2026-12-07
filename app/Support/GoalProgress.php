<?php

namespace App\Support;

use App\Models\User;

/**
 * Números de metas (meta, realizado e restante) vão para o master e para o
 * gestor; o vendedor recebe apenas o percentual (D-048, D-049).
 */
class GoalProgress
{
    /**
     * Telas de metas: só use com dados já limitados às unidades do usuário
     * (UnitAccess). Nos desafios, que cruzam unidades, filtre por unidade.
     */
    public static function showsNumbers(User $user): bool
    {
        return $user->isMaster() || $user->role === User::ROLE_GESTOR;
    }

    /**
     * Percentual da meta, limitado a 100 e arredondado para baixo, para não
     * mostrar 100% antes de a meta ser batida nem entregar o número por casas
     * decimais. Null quando não há meta.
     */
    public static function percent(int $done, ?int $goal): ?int
    {
        if ($goal === null || $goal <= 0) {
            return null;
        }

        return (int) min(100, floor($done * 100 / $goal));
    }
}

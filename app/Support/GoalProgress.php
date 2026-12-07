<?php

namespace App\Support;

use App\Models\User;

/**
 * Números de metas e missões (meta, realizado e restante) são só do master;
 * os demais perfis recebem apenas o percentual (D-048).
 */
class GoalProgress
{
    public static function showsNumbers(User $user): bool
    {
        return $user->isMaster();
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

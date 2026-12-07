<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Tempo útil entre dois instantes: segunda a sexta, das 8h às 18h de Brasília
 * (D-051). Feriados não são descontados.
 */
class BusinessHours
{
    public const TIMEZONE = 'America/Sao_Paulo';

    private const OPENS = 8;

    private const CLOSES = 18;

    public static function secondsBetween(int $from, int $to): int
    {
        if ($to <= $from) {
            return 0;
        }

        $day = CarbonImmutable::createFromTimestamp($from, self::TIMEZONE)->startOfDay();
        $seconds = 0;

        while ($day->getTimestamp() < $to) {
            if ($day->isWeekday()) {
                $seconds += max(0, min($to, $day->setTime(self::CLOSES, 0)->getTimestamp())
                    - max($from, $day->setTime(self::OPENS, 0)->getTimestamp()));
            }

            $day = $day->addDay();
        }

        return (int) $seconds;
    }
}

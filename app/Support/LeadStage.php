<?php

namespace App\Support;

/**
 * Etapas do vendedor: desde a Fase 4 (D-066) as 6 etapas são as próprias
 * situações da lead; os nomes antigos continuam mapeados para o histórico.
 */
final class LeadStage
{
    public const NOVO = 'novo';

    public const CONTATO = 'contato';

    public const AGENDADO = 'agendado';

    public const VISITOU = 'visitou';

    public const MATRICULADO = 'matriculado';

    public const PERDIDO = 'perdido';

    /** Caminho mostrado na barra de etapas (Perdido fica fora do caminho). */
    public const PATH = [
        self::NOVO => 'Novo',
        self::CONTATO => 'Em contato',
        self::AGENDADO => 'Visita agendada',
        self::VISITOU => 'Compareceu',
        self::MATRICULADO => 'Matriculado',
    ];

    public const LABELS = self::PATH + [self::PERDIDO => 'Perdido'];

    private const BY_STATUS = [
        // Situações da D-066.
        'Em contato' => self::CONTATO,
        'Visita agendada' => self::AGENDADO,
        // Situações antigas (histórico e planilha).
        'Novo' => self::NOVO,
        'Atendendo' => self::CONTATO,
        'Em Negociação' => self::CONTATO,
        'Follow-up' => self::CONTATO,
        'Agendado' => self::AGENDADO,
        'Compareceu' => self::VISITOU,
        'Matriculado' => self::MATRICULADO,
        'Aluno' => self::MATRICULADO,
        'Rematrícula' => self::MATRICULADO,
        'Perdido' => self::PERDIDO,
        'Sem Interesse' => self::PERDIDO,
        'Não Responde' => self::PERDIDO,
    ];

    public static function forStatus(?string $status): string
    {
        return self::BY_STATUS[$status ?? ''] ?? self::NOVO;
    }

    /**
     * @return list<string>
     */
    public static function statusesFor(string $stage): array
    {
        return array_keys(array_filter(self::BY_STATUS, fn (string $value): bool => $value === $stage));
    }
}

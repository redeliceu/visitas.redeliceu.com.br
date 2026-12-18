<?php

namespace App\Support;

/**
 * Situações da lead (D-066, Fase 4 da área do vendedor): seis situações de
 * verdade. As situações antigas continuam no banco desativadas, para o
 * histórico seguir legível, e a planilha segue usando os nomes antigos na
 * coluna STATUS: LEGACY traduz cada um para a situação nova e a marcação.
 */
final class LeadStatuses
{
    public const NOVO = 'Novo';

    public const EM_CONTATO = 'Em contato';

    public const VISITA_AGENDADA = 'Visita agendada';

    public const COMPARECEU = 'Compareceu';

    public const MATRICULADO = 'Matriculado';

    public const PERDIDO = 'Perdido';

    /** Ordem das situações ativas. */
    public const ALL = [
        self::NOVO,
        self::EM_CONTATO,
        self::VISITA_AGENDADA,
        self::COMPARECEU,
        self::MATRICULADO,
        self::PERDIDO,
    ];

    public const TIPO_REMATRICULA = 'rematricula';

    public const TIPO_ALUNO = 'aluno';

    /** Motivo de perda: opcional (D-066). */
    public const MOTIVOS_PERDA = [
        'Preço',
        'Distância',
        'Escolheu outra escola',
        'Desistência',
        'Sem interesse',
        'Não responde',
        'Fora da faixa etária / série',
        'Outros',
    ];

    /**
     * Situação antiga → situação nova e marcações da lead.
     *
     * @var array<string, array{0: string, 1: array<string, bool|string>}>
     */
    public const LEGACY = [
        'Atendendo' => [self::EM_CONTATO, []],
        'Follow-up' => [self::EM_CONTATO, []],
        'Em Negociação' => [self::EM_CONTATO, ['negociando' => true]],
        'Não Responde' => [self::EM_CONTATO, ['nao_responde' => true]],
        'Agendado' => [self::VISITA_AGENDADA, []],
        'Aluno' => [self::MATRICULADO, ['tipo_matricula' => self::TIPO_ALUNO]],
        'Rematrícula' => [self::MATRICULADO, ['tipo_matricula' => self::TIPO_REMATRICULA]],
        'Sem Interesse' => [self::PERDIDO, ['motivo_perda' => 'Sem interesse']],
    ];

    /** Situação nova de um nome qualquer (novo ou antigo). */
    public static function canonical(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        if (in_array($name, self::ALL, true)) {
            return $name;
        }

        return self::LEGACY[$name][0] ?? null;
    }

    /**
     * Marcações que acompanham um nome antigo (vazio para os novos).
     *
     * @return array<string, bool|string>
     */
    public static function flags(?string $name): array
    {
        return self::LEGACY[$name ?? ''][1] ?? [];
    }
}

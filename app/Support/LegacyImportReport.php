<?php

namespace App\Support;

/**
 * Markdown report of an import, shared by the manual importer and the daily
 * spreadsheet import. It may hold row values, so it is never logged.
 */
class LegacyImportReport
{
    /**
     * @param  array{
     *     created: int,
     *     updated: int,
     *     sellers_created: int,
     *     sellers_changed: int,
     *     appointments_created: int,
     *     appointments_updated: int,
     *     visits_created: int,
     *     visits_updated: int,
     *     imported_without_date: int,
     *     imported_without_contact: int,
     *     failed_rows: list<string>,
     *     raw_value_warnings: list<string>,
     *     unmatched_series: array<string, int>
     * }  $result
     */
    public static function markdown(array $result, string $unitName, string $title = 'Relatório de importação histórica'): string
    {
        $lines = [
            '# '.$title,
            '',
            '- Data: '.now()->format('d/m/Y H:i:s'),
            '- Unidade: '.$unitName,
            '',
            '## Resultado',
            '',
            '- Leads criadas: '.$result['created'],
            '- Leads atualizadas: '.$result['updated'],
            '- Vendedores criados: '.$result['sellers_created'],
            '- Leads que trocaram de atendente: '.$result['sellers_changed'],
            '- Agendamentos criados: '.$result['appointments_created'],
            '- Agendamentos atualizados: '.$result['appointments_updated'],
            '- Visitas criadas: '.$result['visits_created'],
            '- Visitas atualizadas: '.$result['visits_updated'],
            '- Leads importadas sem Data: '.$result['imported_without_date'],
            '- Leads importadas sem telefone/e-mail: '.$result['imported_without_contact'],
            '',
            '## Linhas que precisam de revisão',
            '',
        ];

        if ($result['failed_rows'] === []) {
            $lines[] = 'Nenhuma linha com falha.';
        } else {
            foreach ($result['failed_rows'] as $failedRow) {
                $lines[] = '- '.str_replace(["\r", "\n"], ' ', $failedRow);
            }
        }

        if ($result['raw_value_warnings'] !== []) {
            $lines = [
                ...$lines,
                '',
                '## Valores inválidos ou sem correspondência preservados nas observações',
                '',
            ];

            foreach ($result['raw_value_warnings'] as $warning) {
                $lines[] = '- '.str_replace(["\r", "\n"], ' ', $warning);
            }
        }

        if ($result['unmatched_series'] !== []) {
            $lines = [
                ...$lines,
                '',
                '## Valores da coluna Turma sem correspondência',
                '',
            ];

            foreach ($result['unmatched_series'] as $seriesName => $count) {
                $lines[] = '- '.$seriesName.': '.$count.' linha(s)';
            }
        }

        return implode("\n", $lines)."\n";
    }
}

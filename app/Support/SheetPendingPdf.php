<?php

namespace App\Support;

use App\Support\Concerns\WritesPdf;
use Carbon\CarbonInterface;

/**
 * PDF "Pendências da Planilha de Atendimento": linhas da Planilha Google que ficaram de fora da última sincronização,
 * para encaminhar a quem corrige a planilha: aluno, linha e o que corrigir.
 */
class SheetPendingPdf
{
    use WritesPdf;

    private const WIDTH = 841.89;

    private const HEIGHT = 595.28;

    private const LEFT = 35;

    private const LINE = 11;

    /** Colunas: título, largura. A última leva o motivo e ocupa o que sobra. */
    private const COLUMNS = [
        ['Linha', 42],
        ['Aluno', 160],
        ['Responsável', 140],
        ['Telefone', 88],
        ['Status', 76],
        ['O que corrigir', 265],
    ];

    private string $stream = '';

    private float $y = 0;

    /**
     * @param  list<array{unidade: string, executada_em: ?CarbonInterface, situacao: string, erro: ?string, linhas: list<array<string, mixed>>}>  $units
     */
    public function generate(array $units, CarbonInterface $generatedAt): string
    {
        $pages = [];
        $this->startPage($generatedAt, true);

        if ($units === []) {
            $this->paragraph('Nenhuma pendência: todas as linhas das planilhas entraram no sistema.', 10, false);
        }

        foreach ($units as $unit) {
            if ($this->y < 120) {
                $pages[] = $this->stream;
                $this->startPage($generatedAt, false);
            }

            $lines = $unit['linhas'];
            usort($lines, static fn (array $a, array $b): int => (int) ($a['linha'] ?? 0) <=> (int) ($b['linha'] ?? 0));
            $this->unitTitle($unit['unidade'], $unit['executada_em'], count($lines));

            if ($unit['situacao'] === 'erro') {
                $this->paragraph('A planilha inteira não foi importada: '.($unit['erro'] ?? 'motivo não informado'), 9, true);
            }

            if ($lines === []) {
                $this->paragraph($unit['situacao'] === 'erro' ? '' : 'Nenhuma pendência.', 9, false);
                $this->y -= 10;

                continue;
            }

            $this->tableHeader();

            foreach ($lines as $line) {
                $cells = $this->cells($line);
                $count = max([1, ...array_map('count', $cells)]);
                $height = $count * self::LINE + 8;

                if ($this->y - $height < 42) {
                    $pages[] = $this->stream;
                    $this->startPage($generatedAt, false);
                    $this->stream .= $this->text('0.04 0.30 0.57', self::LEFT, $this->y, 10, true, $unit['unidade'].' (continuação)', 90);
                    $this->y -= 22;
                    $this->tableHeader();
                }

                $this->row($cells, $height);
            }

            $this->y -= 16;
        }

        $pages[] = $this->stream;

        return $this->encodePdf($pages, self::WIDTH, self::HEIGHT);
    }

    private function startPage(CarbonInterface $generatedAt, bool $first): void
    {
        $this->stream = $this->rectangle(0, self::HEIGHT - 66, self::WIDTH, 66, '0.035 0.29 0.55');
        $this->stream .= $this->text('1 1 1', self::LEFT, self::HEIGHT - 38, 17, true, 'Rede Liceu  |  Pendências da Planilha de Atendimento');
        $this->stream .= $this->text('1 1 1', self::WIDTH - 210, self::HEIGHT - 38, 9, false, 'Gerado em '.$generatedAt->format('d/m/Y H:i'));
        $this->y = self::HEIGHT - 92;

        if ($first) {
            $this->paragraph(
                'Linhas da Planilha Google que não entraram no sistema. Corrija cada uma na própria planilha, conforme a coluna "O que corrigir". '
                .'A planilha é lida a cada 15 minutos e as linhas corrigidas entram sozinhas.',
                9,
                false,
            );
            $this->y -= 8;
        }
    }

    private function unitTitle(string $name, ?CarbonInterface $syncedAt, int $total): void
    {
        $this->stream .= $this->rectangle(self::LEFT, $this->y - 7, self::WIDTH - 70, 24, '0.92 0.95 0.98');
        $this->stream .= $this->text('0.04 0.30 0.57', self::LEFT + 10, $this->y, 11, true, $name, 60);
        $summary = ($total === 1 ? '1 linha pendente' : $total.' linhas pendentes')
            .($syncedAt !== null ? '  |  última sincronização '.$syncedAt->format('d/m/Y H:i') : '');
        $this->stream .= $this->text('0.13 0.20 0.30', 370, $this->y, 8.5, false, $summary, 80);
        $this->y -= 34;
    }

    private function tableHeader(): void
    {
        $this->stream .= $this->rectangle(self::LEFT, $this->y - 7, self::WIDTH - 70, 21, '0.89 0.93 0.97');
        $x = self::LEFT + 5;
        foreach (self::COLUMNS as [$label, $width]) {
            $this->stream .= $this->text('0.13 0.20 0.30', $x, $this->y, 8, true, $label);
            $x += $width;
        }
        $this->y -= 24;
    }

    /**
     * @param  list<list<string>>  $cells
     */
    private function row(array $cells, float $height): void
    {
        $this->stream .= $this->rectangle(self::LEFT, $this->y - $height + 13, self::WIDTH - 70, $height - 1, '0.975 0.98 0.99');
        $x = self::LEFT + 5;
        foreach (self::COLUMNS as $index => [, $width]) {
            foreach ($cells[$index] as $row => $line) {
                $this->stream .= $this->text(
                    '0.13 0.20 0.30',
                    $x,
                    $this->y - $row * self::LINE,
                    8,
                    $index < 2,
                    $line,
                    300,
                );
            }
            $x += $width;
        }
        $this->y -= $height;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<list<string>>
     */
    private function cells(array $line): array
    {
        $values = [
            (string) ($line['linha'] ?? ''),
            (string) ($line['aluno'] ?? '') ?: '(sem nome do aluno)',
            (string) ($line['responsavel'] ?? '') ?: '-',
            (string) ($line['telefone'] ?? '') ?: '-',
            (string) ($line['status'] ?? '') ?: '-',
            (string) ($line['motivo'] ?? ''),
        ];

        return array_map(
            fn (string $value, int $index): array => $this->wrap($value, (int) floor((self::COLUMNS[$index][1] - 10) / 4.2)),
            $values,
            array_keys($values),
        );
    }

    private function paragraph(string $value, float $size, bool $bold): void
    {
        $perLine = (int) floor((self::WIDTH - 70) / ($size * 0.5));

        foreach ($this->wrap($value, $perLine) as $line) {
            if ($line === '') {
                continue;
            }
            $this->stream .= $this->text($bold ? '0.64 0.18 0.18' : '0.13 0.20 0.30', self::LEFT, $this->y, $size, $bold, $line, 400);
            $this->y -= $size + 4;
        }
    }

    /**
     * Quebra por palavras no limite de caracteres da coluna (Helvetica 8 pt).
     *
     * @return list<string>
     */
    private function wrap(string $value, int $limit): array
    {
        $lines = [];
        $current = '';

        foreach (preg_split('/\s+/u', trim($value)) ?: [] as $word) {
            while (mb_strlen($word) > $limit) {
                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                }
                $lines[] = mb_substr($word, 0, $limit);
                $word = mb_substr($word, $limit);
            }

            $candidate = $current === '' ? $word : $current.' '.$word;
            if (mb_strlen($candidate) > $limit) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }

        $lines[] = $current;

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== '')) ?: [''];
    }
}

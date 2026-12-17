<?php

namespace App\Support;

use App\Support\Concerns\WritesPdf;

class CommercialReportPdf
{
    use WritesPdf;

    private const WIDTH = 841.89;

    private const HEIGHT = 595.28;

    private string $stream = '';

    private float $y = 0;

    /**
     * @param  array{inicio: string, fim: string, unidade_id: ?int, vendedor_id: ?int, unidade: string, vendedor: string}  $filters
     * @param  list<array{0: string, 1: list<array<string, int|string>>}>  $groups
     */
    public function generate(array $filters, array $groups): string
    {
        $pages = [];
        $this->startPage($filters);

        foreach ($groups as [$title, $rows]) {
            if ($this->y < 90) {
                $pages[] = $this->stream;
                $this->startPage($filters);
            }

            $this->section($title);
            $this->tableHeader();

            foreach ($rows as $row) {
                if ($this->y < 48) {
                    $pages[] = $this->stream;
                    $this->startPage($filters);
                    $this->stream .= $this->text(
                        '0.04 0.30 0.57',
                        35,
                        $this->y,
                        10,
                        true,
                        $title.' (continuação)',
                    );
                    $this->y -= 23;
                    $this->tableHeader();
                }

                $this->tableRow($row);
            }

            $this->y -= 16;
        }

        $pages[] = $this->stream;

        return $this->encodePdf($pages, self::WIDTH, self::HEIGHT);
    }

    /**
     * @param  array{inicio: string, fim: string, unidade_id: ?int, vendedor_id: ?int, unidade: string, vendedor: string}  $filters
     */
    private function startPage(array $filters): void
    {
        $this->stream = $this->rectangle(0, self::HEIGHT - 66, self::WIDTH, 66, '0.035 0.29 0.55');
        $this->stream .= $this->text('1 1 1', 35, self::HEIGHT - 38, 17, true, 'LICEU  |  RELATORIO COMERCIAL');
        $this->stream .= $this->text(
            '1 1 1',
            self::WIDTH - 210,
            self::HEIGHT - 38,
            9,
            false,
            'Gerado em '.now()->format('d/m/Y H:i'),
        );
        $this->stream .= $this->text('0.13 0.20 0.30', 35, self::HEIGHT - 88, 9, false, 'Periodo: '.$filters['inicio'].' ate '.$filters['fim']);
        $this->stream .= $this->text('0.13 0.20 0.30', 35, self::HEIGHT - 105, 9, false, 'Unidade: '.$filters['unidade']);
        $this->stream .= $this->text('0.13 0.20 0.30', 425, self::HEIGHT - 105, 9, false, 'Vendedor: '.$filters['vendedor']);
        $this->y = self::HEIGHT - 135;
    }

    private function section(string $title): void
    {
        $this->stream .= $this->rectangle(35, $this->y - 7, self::WIDTH - 70, 24, '0.92 0.95 0.98');
        $this->stream .= $this->text('0.04 0.30 0.57', 45, $this->y, 10, true, $title);
        $this->y -= 34;
    }

    private function tableHeader(): void
    {
        $this->stream .= $this->rectangle(35, $this->y - 7, self::WIDTH - 70, 21, '0.89 0.93 0.97');
        $labels = ['Unidade / Vendedor', 'Leads', 'Agend.', 'Visitas', 'Matric.', 'Remat.', 'L/A', 'A/V', 'V/M', 'L/M'];
        $this->writeCells($labels, true);
        $this->y -= 24;
    }

    /**
     * @param  array<string, int|string|null>  $row
     */
    private function tableRow(array $row): void
    {
        $lead = (int) $row['leads'];
        $appointments = (int) $row['appointments'];
        $visits = (int) $row['visits'];
        $sales = (int) $row['sales'];
        $cells = [
            (string) $row['label'],
            (string) $lead,
            (string) $appointments,
            (string) $visits,
            (string) $sales,
            (string) ($row['rematriculas'] ?? '-'),
            $this->percentage($appointments, $lead),
            $this->percentage($visits, $appointments),
            $this->percentage($sales, $visits),
            $this->percentage($sales, $lead),
        ];
        $this->stream .= $this->rectangle(35, $this->y - 7, self::WIDTH - 70, 21, '0.975 0.98 0.99');
        $this->writeCells($cells, false);
        $this->y -= 23;
    }

    /**
     * @param  list<string>  $cells
     */
    private function writeCells(array $cells, bool $bold): void
    {
        $widths = [196, 52, 58, 58, 58, 58, 62, 62, 62, 62];
        $x = 40;
        foreach ($widths as $index => $width) {
            $this->stream .= $this->text(
                '0.13 0.20 0.30',
                $x,
                $this->y,
                $index === 0 ? 8 : 7.5,
                $bold,
                (string) ($cells[$index] ?? ''),
                $index === 0 ? 34 : 9,
            );
            $x += $width;
        }
    }

    private function percentage(int $value, int $total): string
    {
        return $total > 0
            ? number_format(($value / $total) * 100, 1, ',', '.').'%'
            : '0,0%';
    }
}

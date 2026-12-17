<?php

namespace App\Support\Concerns;

/**
 * Primitivas para montar PDFs simples sem biblioteca: texto em Helvetica
 * (WinAnsi, então acentos funcionam), retângulos e a montagem do arquivo.
 */
trait WritesPdf
{
    private function text(
        string $color,
        float $x,
        float $y,
        float $size,
        bool $bold,
        string $value,
        int $maxLength = 100,
    ): string {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
        $encoded = substr($encoded === false ? '' : $encoded, 0, $maxLength);
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $encoded);

        return sprintf(
            "%s rg BT /%s %.1f Tf 1 0 0 1 %.2f %.2f Tm (%s) Tj ET\n",
            $color,
            $bold ? 'F2' : 'F1',
            $size,
            $x,
            $y,
            $escaped,
        );
    }

    private function rectangle(float $x, float $y, float $width, float $height, string $fill): string
    {
        return sprintf("%s rg %.2f %.2f %.2f %.2f re f\n", $fill, $x, $y, $width, $height);
    }

    /**
     * @param  list<string>  $pages
     */
    private function encodePdf(array $pages, float $width, float $height): string
    {
        $objects = [];
        $add = static function (string $object) use (&$objects): int {
            $objects[] = $object;

            return count($objects);
        };
        $catalogId = $add('');
        $pagesId = $add('');
        $regularFontId = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $boldFontId = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
        $pageIds = [];

        foreach ($pages as $index => $content) {
            $content .= $this->text(
                '0.36 0.43 0.51',
                $width - 100,
                20,
                8,
                false,
                'Página '.($index + 1).' / '.count($pages),
            );
            $contentId = $add('<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream');
            $pageIds[] = $add(
                '<< /Type /Page /Parent '.$pagesId.' 0 R /MediaBox [0 0 '.$width.' '.$height.'] '
                .'/Resources << /Font << /F1 '.$regularFontId.' 0 R /F2 '.$boldFontId.' 0 R >> >> '
                .'/Contents '.$contentId.' 0 R >>',
            );
        }

        $objects[$pagesId - 1] = '<< /Type /Pages /Kids ['.implode(' ', array_map(
            static fn (int $id): string => $id.' 0 R',
            $pageIds,
        )).'] /Count '.count($pageIds).' >>';
        $objects[$catalogId - 1] = '<< /Type /Catalog /Pages '.$pagesId.' 0 R >>';

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf('%010d 00000 n ', $offset)."\n";
        }
        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root $catalogId 0 R >>\n";
        $pdf .= "startxref\n$xrefOffset\n%%EOF";

        return $pdf;
    }
}

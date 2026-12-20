<?php

namespace App\Modules\Reporting\Engine;

use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * CSV and Excel files of a report. Rows are written one at a time from a database cursor, so a
 * large report does not have to fit in memory. The Excel file is written with the zip extension;
 * no spreadsheet library is needed.
 */
class ReportExporter
{
    private const NUMERIC = ['money', 'qty', 'int', 'percent'];

    /**
     * @param  list<Column>  $columns
     * @param  list<array{label: string, value: string}>  $heading  title, generated time and filters
     * @param  iterable<array<string, mixed>>  $rows
     * @param  array<string, string|int>  $totals
     */
    public function csv(string $filename, array $columns, array $heading, iterable $rows, array $totals): StreamedResponse
    {
        return response()->streamDownload(function () use ($columns, $heading, $rows, $totals): void {
            $out = fopen('php://output', 'w') ?: throw new RuntimeException('Cannot write the export.');
            fwrite($out, "\xEF\xBB\xBF");

            foreach ($heading as $line) {
                fputcsv($out, [$this->safe($line['label']), $this->safe($line['value'])], escape: '');
            }
            fputcsv($out, [], escape: '');
            fputcsv($out, array_map(fn (Column $c): string => $c->label, $columns), escape: '');

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn (Column $c): string|int => $this->cell($c, $row[$c->key] ?? null), $columns), escape: '');
            }
            if ($totals !== []) {
                fputcsv($out, $this->totalRow($columns, $totals), escape: '');
            }
            fclose($out);
        }, "{$filename}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  list<Column>  $columns
     * @param  list<array{label: string, value: string}>  $heading
     * @param  iterable<array<string, mixed>>  $rows
     * @param  array<string, string|int>  $totals
     */
    public function xlsx(string $filename, array $columns, array $heading, iterable $rows, array $totals): BinaryFileResponse
    {
        $sheetPath = tempnam(sys_get_temp_dir(), 'sheet');
        $bookPath = tempnam(sys_get_temp_dir(), 'book');
        $sheet = $sheetPath !== false ? fopen($sheetPath, 'w') : false;
        if ($sheetPath === false || $bookPath === false || $sheet === false) {
            throw new RuntimeException('Cannot write the export.');
        }

        fwrite($sheet, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
        foreach ($heading as $line) {
            $this->writeRow($sheet, [[$line['label'], 'text', 1], [$line['value'], 'text', 0]]);
        }
        $this->writeRow($sheet, []);
        $this->writeRow($sheet, array_map(fn (Column $c): array => [$c->label, 'text', 1], $columns));

        foreach ($rows as $row) {
            $this->writeRow($sheet, array_map(fn (Column $c): array => [$row[$c->key] ?? null, $c->type, 0], $columns));
        }
        if ($totals !== []) {
            $this->writeRow($sheet, array_map(
                fn (Column $c, string|int $value): array => [$value, $c->total ? $c->type : 'text', 1],
                $columns,
                $this->totalRow($columns, $totals),
            ));
        }
        fwrite($sheet, '</sheetData></worksheet>');
        fclose($sheet);

        $zip = new ZipArchive;
        if ($zip->open($bookPath, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot write the export.');
        }
        foreach ($this->parts() as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($sheetPath);

        return response()->download($bookPath, "{$filename}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function cell(Column $column, mixed $value): string|int
    {
        if ($value === null) {
            return '';
        }

        return in_array($column->type, self::NUMERIC, true) ? $value : $this->safe((string) $value);
    }

    /** Stops a spreadsheet from running text such as a customer name as a formula. */
    private function safe(string $text): string
    {
        return $text !== '' && str_contains("=+-@\t\r", $text[0]) ? "'{$text}" : $text;
    }

    /**
     * @param  list<Column>  $columns
     * @param  array<string, string|int>  $totals
     * @return list<string|int>
     */
    private function totalRow(array $columns, array $totals): array
    {
        $row = [];
        foreach ($columns as $index => $column) {
            $row[] = $totals[$column->key] ?? ($index === 0 ? 'Total' : '');
        }

        return $row;
    }

    /**
     * @param  resource  $sheet
     * @param  list<array{0: mixed, 1: string, 2: int}>  $cells  value, column type, bold
     */
    private function writeRow($sheet, array $cells): void
    {
        $xml = '<row>';
        foreach ($cells as [$value, $type, $bold]) {
            if (in_array($type, self::NUMERIC, true) && is_numeric($value)) {
                $style = in_array($type, ['money', 'percent'], true) ? 2 + $bold : $bold;
                $xml .= "<c s=\"{$style}\"><v>{$value}</v></c>";

                continue;
            }

            $text = (string) preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value);
            $text = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml .= "<c s=\"{$bold}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">{$text}</t></is></c>";
        }
        fwrite($sheet, $xml.'</row>');
    }

    /** @return array<string, string> */
    private function parts(): array
    {
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';

        return [
            '[Content_Types].xml' => $head.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                ."<Override PartName=\"/xl/workbook.xml\" ContentType=\"{$type}.sheet.main+xml\"/><Override PartName=\"/xl/worksheets/sheet1.xml\" ContentType=\"{$type}.worksheet+xml\"/><Override PartName=\"/xl/styles.xml\" ContentType=\"{$type}.styles+xml\"/></Types>",
            '_rels/.rels' => $head."<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"rId1\" Type=\"{$rel}/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
            'xl/workbook.xml' => $head."<workbook xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\" xmlns:r=\"{$rel}\"><sheets><sheet name=\"Report\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>",
            'xl/_rels/workbook.xml.rels' => $head."<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"rId1\" Type=\"{$rel}/worksheet\" Target=\"worksheets/sheet1.xml\"/><Relationship Id=\"rId2\" Type=\"{$rel}/styles\" Target=\"styles.xml\"/></Relationships>",
            'xl/styles.xml' => $head.'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="4"><xf xfId="0"/><xf xfId="0" fontId="1" applyFont="1"/><xf xfId="0" numFmtId="4" applyNumberFormat="1"/><xf xfId="0" numFmtId="4" fontId="1" applyNumberFormat="1" applyFont="1"/></cellXfs></styleSheet>',
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Bot\Export;

use RuntimeException;
use ZipArchive;

/**
 * Minimal pure-PHP OpenXML (.xlsx) workbook generator built on ZipArchive.
 */
final class SimpleXlsx
{
    /**
     * Build binary XLSX bytes for the given sheets.
     *
     * @param  list<array{name: string, rows: list<list<int|float|string>>}>  $sheets
     */
    public static function fromSheets(array $sheets): string
    {
        if ($sheets === []) {
            $sheets = [['name' => 'Sheet1', 'rows' => [['']]]];
        }

        $normalizedSheets = self::normalizeSheetNames($sheets);
        $tmpPath = tempnam(sys_get_temp_dir(), 'xlsx_');
        if ($tmpPath === false) {
            throw new RuntimeException('Unable to allocate temporary file for XLSX export.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to open ZipArchive for XLSX export.');
            }

            $zip->addFromString('[Content_Types].xml', self::contentTypesXml(count($normalizedSheets)));
            $zip->addFromString('_rels/.rels', self::rootRelsXml());
            $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml(count($normalizedSheets)));
            $zip->addFromString('xl/workbook.xml', self::workbookXml($normalizedSheets));
            $zip->addFromString('xl/styles.xml', self::stylesXml());

            foreach ($normalizedSheets as $index => $sheet) {
                $num = $index + 1;
                $zip->addFromString("xl/worksheets/sheet{$num}.xml", self::worksheetXml($sheet['rows']));
            }

            $zip->close();
            $bytes = file_get_contents($tmpPath);
            if ($bytes === false) {
                throw new RuntimeException('Unable to read generated XLSX archive.');
            }

            return $bytes;
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * @param  list<array{name: string, rows: list<list<int|float|string>>}>  $sheets
     * @return list<array{name: string, rows: list<list<int|float|string>>}>
     */
    private static function normalizeSheetNames(array $sheets): array
    {
        $used = [];
        $result = [];
        foreach ($sheets as $index => $sheet) {
            $raw = trim((string) preg_replace('/[\\\\\\/\\?\\*\\[\\]:]+/u', ' ', $sheet['name']));
            $base = $raw !== '' ? $raw : 'Sheet'.($index + 1);
            $candidate = mb_substr($base, 0, 31, 'UTF-8');
            $suffix = 2;
            while (isset($used[mb_strtolower($candidate, 'UTF-8')])) {
                $tail = " ({$suffix})";
                $candidate = mb_substr($base, 0, max(1, 31 - mb_strlen($tail, 'UTF-8')), 'UTF-8').$tail;
                $suffix++;
            }
            $used[mb_strtolower($candidate, 'UTF-8')] = true;
            $result[] = ['name' => $candidate, 'rows' => $sheet['rows']];
        }

        return $result;
    }

    private static function contentTypesXml(int $sheetCount): string
    {
        $overrides = [
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>',
            '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>',
        ];
        for ($i = 1; $i <= $sheetCount; $i++) {
            $overrides[] = "<Override PartName=\"/xl/worksheets/sheet{$i}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .implode('', $overrides)
            .'</Types>';
    }

    private static function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private static function workbookRelsXml(int $sheetCount): string
    {
        $rels = [];
        for ($i = 1; $i <= $sheetCount; $i++) {
            $rels[] = "<Relationship Id=\"rId{$i}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$i}.xml\"/>";
        }
        $styleRid = $sheetCount + 1;
        $rels[] = "<Relationship Id=\"rId{$styleRid}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>";

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .implode('', $rels)
            .'</Relationships>';
    }

    /**
     * @param  list<array{name: string, rows: list<list<int|float|string>>}>  $sheets
     */
    private static function workbookXml(array $sheets): string
    {
        $nodes = [];
        foreach ($sheets as $index => $sheet) {
            $id = $index + 1;
            $name = self::escapeXml($sheet['name']);
            $nodes[] = "<sheet name=\"{$name}\" sheetId=\"{$id}\" r:id=\"rId{$id}\"/>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.implode('', $nodes).'</sheets>'
            .'</workbook>';
    }

    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="2">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'</fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'</cellXfs>'
            .'</styleSheet>';
    }

    /**
     * @param  list<list<int|float|string>>  $rows
     */
    private static function worksheetXml(array $rows): string
    {
        $maxCols = 1;
        foreach ($rows as $row) {
            $maxCols = max($maxCols, count($row));
        }
        $lastCol = self::columnLetters($maxCols);
        $lastRow = max(1, count($rows));

        $rowXml = [];
        foreach ($rows as $rIdx => $row) {
            $rowNum = $rIdx + 1;
            $style = $rowNum === 1 ? ' s="1"' : '';
            $cells = [];
            foreach (array_values($row) as $cIdx => $value) {
                $coord = self::columnLetters($cIdx + 1).$rowNum;
                if (is_int($value) || is_float($value)) {
                    $cells[] = "<c r=\"{$coord}\"{$style}><v>{$value}</v></c>";
                } else {
                    $escaped = self::escapeXml((string) $value);
                    $cells[] = "<c r=\"{$coord}\"{$style} t=\"inlineStr\"><is><t xml:space=\"preserve\">{$escaped}</t></is></c>";
                }
            }
            $rowXml[] = "<row r=\"{$rowNum}\">".implode('', $cells).'</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            ."<dimension ref=\"A1:{$lastCol}{$lastRow}\"/>"
            .'<sheetData>'.implode('', $rowXml).'</sheetData>'
            .'</worksheet>';
    }

    private static function columnLetters(int $index): string
    {
        $letters = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letters = chr(65 + $mod).$letters;
            $index = intdiv($index - 1, 26);
        }

        return $letters;
    }

    private static function escapeXml(string $value): string
    {
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value);

        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

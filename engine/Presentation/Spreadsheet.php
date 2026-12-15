<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

/** @internal Single-sheet XLSX with explicit text cells for formatted display values. */
final class Spreadsheet
{
    private const SHEET = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @param iterable<list<string>> $rows */
    public static function encode(iterable $rows): string
    {
        if (!\class_exists(\ZipArchive::class)) {
            throw new \LogicException('Install ext-zip to export XLSX files.');
        }
        $sheet = '<worksheet xmlns="' . self::SHEET . '"><sheetData>';
        $index = 0;
        foreach ($rows as $row) {
            if (++$index > 1048576 || \count($row) > 16384) {
                throw new \LengthException('Worksheet exceeds Excel limits.');
            }
            $sheet .= '<row r="' . $index . '">';
            foreach ($row as $cell) {
                if (\mb_strlen($cell) > 32767) {
                    throw new \LengthException('Cell exceeds Excel limits.');
                }
                $sheet .= '<c t="inlineStr"><is><t xml:space="preserve">' . \htmlspecialchars($cell, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8') . '</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $path = \tempnam(\sys_get_temp_dir(), 'laika-xlsx-');
        if ($path === false) {
            throw new \RuntimeException('Cannot create spreadsheet.');
        }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Cannot open spreadsheet.');
            }
            $files = [
                '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
                    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
                    <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
                    <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
                </Types>',
                '_rels/.rels' => self::relationship('officeDocument', 'xl/workbook.xml'),
                'xl/workbook.xml' => '<workbook xmlns="' . self::SHEET . '" xmlns:r="' . self::REL . '"><sheets><sheet name="Records" sheetId="1" r:id="rId1"/></sheets></workbook>',
                'xl/_rels/workbook.xml.rels' => self::relationship('worksheet', 'worksheets/sheet1.xml'),
                'xl/worksheets/sheet1.xml' => $sheet . '</sheetData></worksheet>',
            ];
            foreach ($files as $name => $content) {
                if (!$zip->addFromString($name, $content)) {
                    throw new \RuntimeException('Cannot write spreadsheet.');
                }
            }
            if (!$zip->close() || ($bytes = \file_get_contents($path)) === false) {
                throw new \RuntimeException('Cannot finish spreadsheet.');
            }
            return $bytes;
        } finally {
            \unlink($path);
        }
    }

    private static function relationship(string $type, string $target): string
    {
        return '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . self::REL . '/' . $type . '" Target="' . $target . '"/></Relationships>';
    }
}

<?php

declare(strict_types=1);

namespace Shortlink;

final class Xlsx
{
    public static function write(string $path, array $headers, array $rows): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new HttpError(503, 'ZIP_REQUIRED', 'Excel 导出组件不可用。');
        }
        $xml =
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ([$headers, ...$rows] as $index => $row) {
            $xml .= '<row r="' . ($index + 1) . '">';
            foreach ($row as $value) {
                if (is_int($value) || is_float($value)) {
                    $xml .= '<c t="n"><v>' . $value . '</v></c>';
                } else {
                    $text = preg_replace(
                        '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
                        '',
                        (string) $value,
                    );
                    $xml .=
                        '<c t="inlineStr"><is><t xml:space="preserve">' .
                        htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') .
                        '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new HttpError(503, 'EXPORT_FAILED', '无法创建导出文件。');
        }
        $files = [
            '[Content_Types].xml' =>
                '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' =>
                '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' =>
                '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="短链数据" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' =>
                '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => $xml,
        ];
        foreach ($files as $name => $content) {
            if (!$zip->addFromString($name, $content)) {
                $zip->close();
                throw new HttpError(503, 'EXPORT_FAILED', '无法写入导出文件。');
            }
        }
        if (!$zip->close()) {
            throw new HttpError(503, 'EXPORT_FAILED', '无法保存导出文件。');
        }
        @chmod($path, 0600);
    }
}

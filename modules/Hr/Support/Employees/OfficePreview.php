<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Employees;

use ZipArchive;

/**
 * A read-only text preview of a Word or Excel file in an archive folder
 * (ported from hc-hr's ArchivedFilesModule, 2026-12): the first 80
 * paragraphs of a .docx, or the first 30 non-empty rows (12 cells each) of
 * the first sheet of an .xlsx. The file is read as the zip it is, never
 * rendered or executed: no macro, formula or link is followed.
 *
 * hc-hr can also convert to PDF with LibreOffice or Microsoft Office, but
 * keeps that switched off on the web server (a large native parser), so
 * the text preview is what its people see; that is what is ported.
 */
final class OfficePreview
{
    /** @var list<string> */
    public const array EXTENSIONS = ['docx', 'xlsx'];

    /** One XML part larger than this is not read (a zip bomb stays a few kilobytes on disk). */
    private const int MAX_XML_BYTES = 10 * 1024 * 1024;

    /**
     * @return array{available: bool, type?: string, paragraphs?: list<string>, rows?: list<list<string>>}
     */
    public function read(string $path, string $extension): array
    {
        if (! in_array($extension, self::EXTENSIONS, true) || ! class_exists(ZipArchive::class) || ! is_file($path)) {
            return ['available' => false];
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return ['available' => false];
        }

        try {
            return $extension === 'docx' ? $this->docx($zip) : $this->xlsx($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array{available: bool, type: string, paragraphs: list<string>}
     */
    private function docx(ZipArchive $zip): array
    {
        $xml = $this->part($zip, 'word/document.xml') ?? '';
        preg_match_all('/<w:p\b.*?<\/w:p>/s', $xml, $paragraphMatches);

        $paragraphs = [];

        foreach ($paragraphMatches[0] as $paragraph) {
            preg_match_all('/<w:t[^>]*>(.*?)<\/w:t>/s', $paragraph, $textMatches);
            $text = $this->text(implode('', $textMatches[1]));

            if ($text !== '') {
                $paragraphs[] = $text;
            }

            if (count($paragraphs) === 80) {
                break;
            }
        }

        return ['available' => $paragraphs !== [], 'type' => 'docx', 'paragraphs' => $paragraphs];
    }

    /**
     * @return array{available: bool, type: string, rows: list<list<string>>}
     */
    private function xlsx(ZipArchive $zip): array
    {
        $shared = [];
        preg_match_all('/<si\b.*?<\/si>/s', $this->part($zip, 'xl/sharedStrings.xml') ?? '', $stringMatches);

        foreach ($stringMatches[0] as $item) {
            preg_match_all('/<t[^>]*>(.*?)<\/t>/s', $item, $textMatches);
            $shared[] = $this->text(implode('', $textMatches[1]));
        }

        $sheet = null;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);

            if (preg_match('/^xl\/worksheets\/sheet\d+\.xml$/', $name) === 1) {
                $sheet = $name;
                break;
            }
        }

        preg_match_all('/<row\b.*?<\/row>/s', $sheet === null ? '' : ($this->part($zip, $sheet) ?? ''), $rowMatches);
        $rows = [];

        foreach (array_slice($rowMatches[0], 0, 30) as $rowXml) {
            preg_match_all('/<c\b([^>]*)>(.*?)<\/c>/s', $rowXml, $cellMatches, PREG_SET_ORDER);
            $row = [];

            foreach ($cellMatches as $cell) {
                preg_match('/\bt="([^"]+)"/', $cell[1], $typeMatch);
                preg_match('/<v[^>]*>(.*?)<\/v>/s', $cell[2], $valueMatch);
                preg_match('/<is\b.*?<t[^>]*>(.*?)<\/t>.*?<\/is>/s', $cell[2], $inlineMatch);
                $value = $valueMatch[1] ?? '';

                $row[] = match ($typeMatch[1] ?? '') {
                    's' => $shared[(int) $value] ?? '',
                    'inlineStr' => $this->text($inlineMatch[1] ?? ''),
                    default => $this->text($value),
                };
            }

            if (array_filter($row, fn (string $value): bool => $value !== '') !== []) {
                $rows[] = array_slice($row, 0, 12);
            }
        }

        return ['available' => $rows !== [], 'type' => 'xlsx', 'rows' => $rows];
    }

    private function part(ZipArchive $zip, string $entry): ?string
    {
        $stat = $zip->statName($entry);

        if (! is_array($stat) || (int) $stat['size'] > self::MAX_XML_BYTES) {
            return null;
        }

        $contents = $zip->getFromName($entry, self::MAX_XML_BYTES + 1);

        return is_string($contents) && strlen($contents) <= self::MAX_XML_BYTES ? $contents : null;
    }

    private function text(string $value): string
    {
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }
}

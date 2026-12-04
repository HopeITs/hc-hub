<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Assistant;

use DOMDocument;
use ZipArchive;

/**
 * Plain text in and out of Word files, for the proofreader.
 *
 * Reading keeps one line per paragraph and stops at the proofreader's text
 * limit; a Word file is untrusted input, so the XML is read without network
 * access, entities or a doctype. Writing makes a simple .docx: one paragraph
 * per line, in the right direction for Arabic or English. Layout and styles
 * are not copied.
 */
final class WordText
{
    private const int MaxXmlBytes = 20 * 1024 * 1024;

    private const string WordNamespace = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * The text of a .docx, one paragraph per line; null when it is not a readable Word file.
     */
    public function read(string $path, int $limit = Proofreader::MaxChars): ?string
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        $stat = $zip->statName('word/document.xml');
        $xml = $stat !== false && $stat['size'] <= self::MaxXmlBytes ? $zip->getFromName('word/document.xml') : false;
        $zip->close();

        if (! is_string($xml) || stripos($xml, '<!DOCTYPE') !== false) {
            return null;
        }

        $document = new DOMDocument;

        if (! @$document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
            return null;
        }

        $lines = [];
        $length = 0;

        foreach ($document->getElementsByTagNameNS(self::WordNamespace, 'p') as $paragraph) {
            $line = '';

            foreach ($paragraph->getElementsByTagNameNS(self::WordNamespace, '*') as $node) {
                $line .= match ($node->localName) {
                    't' => $node->textContent,
                    'tab' => "\t",
                    'br', 'cr' => ' ',
                    default => '',
                };
            }

            $lines[] = rtrim($line);
            $length += mb_strlen($line) + 1;

            if ($length > $limit) {
                break;
            }
        }

        return mb_substr(trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines))), 0, $limit);
    }

    /**
     * A simple .docx holding the text, as bytes.
     */
    public function write(string $text, bool $rtl): string
    {
        $paragraphs = '';

        foreach (preg_split("/\r?\n/", $text) ?: [] as $line) {
            $direction = $rtl ? '<w:pPr><w:bidi/></w:pPr>' : '';
            $run = $rtl ? '<w:rPr><w:rtl/></w:rPr>' : '';
            $paragraphs .= '<w:p>'.$direction.'<w:r>'.$run.'<w:t xml:space="preserve">'.htmlspecialchars($line, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:t></w:r></w:p>';
        }

        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                .'</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
                .'</Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<w:document xmlns:w="'.self::WordNamespace.'"><w:body>'.$paragraphs.'<w:sectPr/></w:body></w:document>',
        ];

        $path = (string) tempnam(sys_get_temp_dir(), 'proof');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}

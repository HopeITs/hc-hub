<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Policies;

use RuntimeException;

/**
 * Turns a policy file into the Markdown the policy page shows and the search
 * looks through: headings, numbered clauses, bold and tables kept.
 *
 *  - Word: from its own structure (DocxMarkdown), on this server.
 *  - Text: as it is.
 *  - PDF: the HR app had Gemini transcribe it (scanned Arabic, which no PDF
 *    parser keeps in order). The hub has no transcriber for it yet, so a PDF
 *    policy is marked "unavailable" and HR is asked for a Word or text file.
 */
final class PolicyFileReader
{
    public function __construct(private readonly DocxMarkdown $docx) {}

    /** @throws PolicyFileUnavailable|RuntimeException when no text can be read */
    public function read(string $path, string $extension): string
    {
        $text = $this->normalize(match (strtolower($extension)) {
            'docx' => $this->docx->convert($path),
            'txt' => (string) file_get_contents($path),
            'pdf' => throw new PolicyFileUnavailable('PDF policies cannot be read on this server.'),
            default => throw new RuntimeException('Unsupported file type.'),
        });

        if ($text === '') {
            throw new RuntimeException('No text could be read from it.');
        }

        return $text;
    }

    /** Unix line ends, no BOM, no runs of blank lines. */
    private function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }
}

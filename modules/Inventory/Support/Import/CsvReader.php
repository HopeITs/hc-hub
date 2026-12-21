<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use RuntimeException;

/**
 * Reads one CSV export of a legacy sheet tab (shared by the Inventory
 * importers): UTF-8 with or without a byte-order mark, quoted cells that hold
 * newlines, and rows keyed by their trimmed header. Row numbers are the
 * sheet's own (the header is row 1).
 *
 * Columns whose header looks like a credential (pin, puk, pass, password,
 * user, login, "كلمة السر", "كلمة المرور", "الرمز السري") and columns with an
 * empty header are dropped before any row is built: their values are never
 * read into memory. The reader reports the dropped names, never a value.
 *
 * An importer may name headers to keep (`keep:`) when a login-like word is a
 * plain label in its sheet (the licence sheet's "user" is a person's name). That
 * lifts only the looser words (user, username, login): pin, puk, pass,
 * password and the Arabic password headers can never be kept.
 */
final class CsvReader
{
    /** A header that names a credential, in English (whole word) or Arabic. */
    private const string CredentialPattern = '/(?<![a-z])(pin|puk|pass|password|user|username|login)(?![a-z])|كلمة\s*(السر|المرور)|الرمز\s*السري/u';

    /** The part of the credential words that no importer may keep. */
    private const string SecretPattern = '/(?<![a-z])(pin|puk|pass|password)(?![a-z])|كلمة\s*(السر|المرور)|الرمز\s*السري/u';

    /**
     * @param  array<int, string>  $columns  kept header by column index
     * @param  list<string>  $dropped
     */
    private function __construct(
        private readonly string $path,
        private readonly array $columns,
        private readonly array $dropped,
        private readonly int $emptyHeaders,
    ) {}

    /**
     * A header that repeats an earlier one (any case) is named "{header} #2", "#3", … in sheet order, so
     * every cell keeps its own column.
     *
     * @param  list<string>  $keep  headers to keep although they look like a login (compared with key())
     * @param  list<string>  $drop  more header words to drop unread like credentials (whole words, any case)
     *
     * @throws RuntimeException when the file cannot be read or has no header row
     */
    public static function open(string $path, array $keep = [], array $drop = []): self
    {
        $handle = is_file($path) && is_readable($path) ? fopen($path, 'r') : false;

        if ($handle === false) {
            throw new RuntimeException("Cannot read {$path}");
        }

        self::skipBom($handle);
        $headers = self::line($handle);
        fclose($handle);

        if ($headers === null) {
            throw new RuntimeException("{$path} has no header row");
        }

        $keep = array_map(self::key(...), $keep);
        $dropPattern = $drop === [] ? null
            : '/(?<![\p{L}])('.implode('|', array_map(fn (string $word): string => preg_quote(mb_strtolower($word), '/'), $drop)).')(?![\p{L}])/u';
        $columns = [];
        $seen = [];
        $dropped = [];
        $empty = 0;

        foreach ($headers as $index => $header) {
            $header = trim($header);

            if ($header === '') {
                $empty++;
            } elseif (
                ($dropPattern !== null && preg_match($dropPattern, mb_strtolower($header)) === 1)
                || (preg_match(self::CredentialPattern, mb_strtolower($header)) === 1
                    && ! (in_array(self::key($header), $keep, true) && preg_match(self::SecretPattern, mb_strtolower($header)) !== 1))
            ) {
                $dropped[] = $header;
            } else {
                $seen[self::key($header)] = ($seen[self::key($header)] ?? 0) + 1;
                $columns[$index] = $seen[self::key($header)] === 1 ? $header : $header.' #'.$seen[self::key($header)];
            }
        }

        return new self($path, $columns, $dropped, $empty);
    }

    /**
     * A header as compared: lower case, spaces collapsed and trimmed.
     */
    public static function key(string $header): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $header)));
    }

    /**
     * The headers that were kept, in order.
     *
     * @return list<string>
     */
    public function headers(): array
    {
        return array_values($this->columns);
    }

    /**
     * The headers dropped as credentials (names only).
     *
     * @return list<string>
     */
    public function dropped(): array
    {
        return $this->dropped;
    }

    /**
     * How many columns had an empty header and were dropped.
     */
    public function droppedEmpty(): int
    {
        return $this->emptyHeaders;
    }

    /**
     * The data rows by sheet row number (the header is row 1): kept columns
     * only, cells as UTF-8 text, missing cells empty. A line with nothing in
     * its kept columns (blank, or notes beside the list under no header) is
     * skipped.
     *
     * @return iterable<int, array<string, string>>
     */
    public function rows(): iterable
    {
        $handle = fopen($this->path, 'r');

        if ($handle === false) {
            throw new RuntimeException("Cannot read {$this->path}");
        }

        try {
            self::skipBom($handle);
            self::line($handle);

            for ($number = 2; ($cells = self::line($handle)) !== null; $number++) {
                if (count($cells) === 1 && trim($cells[0]) === '') {
                    continue;
                }

                $row = [];

                foreach ($this->columns as $index => $header) {
                    $row[$header] = trim($cells[$index] ?? '');
                }

                if (implode('', $row) !== '') {
                    yield $number => $row;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Moves past a UTF-8 byte-order mark: left in place it would hide a quote
     * that opens the first header.
     *
     * @param  resource  $handle
     */
    private static function skipBom($handle): void
    {
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
    }

    /**
     * One record as UTF-8 cells; null at the end of the file.
     *
     * @param  resource  $handle
     * @return list<string>|null
     */
    private static function line($handle): ?array
    {
        $cells = fgetcsv($handle, escape: '\\');

        if ($cells === false) {
            return null;
        }

        return array_map(function (?string $cell): string {
            $cell = (string) $cell;
            $cell = str_starts_with($cell, "\xEF\xBB\xBF") ? substr($cell, 3) : $cell;

            return mb_check_encoding($cell, 'UTF-8') ? $cell : mb_scrub($cell, 'UTF-8');
        }, $cells);
    }
}

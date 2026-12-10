<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Policies;

use App\Support\ArabicText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Modules\Hr\Models\PolicyDocument;

/**
 * Searches what the policies say. Each readable policy is cut into passages
 * of whole lines (about PASSAGE_CHARS); a search ranks the passages by the
 * typed words they hold, rarer words weighing more, and words standing
 * together as typed adding a bonus.
 *
 * The passages and the word index are built once per set of policies and kept
 * in the cache under a fingerprint of the readable rows (id, updated_at and
 * content length), so a search costs one light query until a policy changes.
 *
 * Ported from the HR app's assistant PolicyLibrary without the part that fed
 * the assistant (contextFor): the hub has no policy assistant.
 */
final class PolicyLibrary
{
    /** Passages are built from whole lines up to about this length. */
    private const PASSAGE_CHARS = 900;

    /** How long a built index may sit in the cache; a changed policy replaces it at once anyway. */
    private const CACHE_SECONDS = 86400;

    /** Share of both words' weights a matching adjacent pair ("annual leave") adds on top of the words themselves. */
    private const PAIR_BONUS = 0.5;

    /**
     * Function words that say nothing about the subject. In a large set their
     * weight is already near zero; in a small one they would outrank a real
     * match ("the" found in one passage out of twenty looks telling).
     */
    private const STOP_WORDS = [
        'the', 'and', 'for', 'are', 'but', 'not', 'was', 'were', 'with', 'from', 'that', 'this', 'these', 'those',
        'what', 'which', 'when', 'where', 'who', 'whom', 'why', 'how', 'does', 'did', 'has', 'have', 'had', 'can',
        'could', 'should', 'would', 'will', 'may', 'might', 'must', 'get', 'got', 'you', 'your', 'our', 'its', 'their',
        'they', 'them', 'any', 'all', 'about', 'into', 'than', 'then', 'there', 'here', 'also', 'per', 'via', 'upon',
        'ما', 'ماذا', 'متي', 'كيف', 'اين', 'هذا', 'هذه', 'ذلك', 'تلك', 'علي', 'الي', 'عند', 'بعد', 'قبل', 'لكن',
        'ايضا', 'ضمن', 'حول', 'منذ', 'حتي', 'انا', 'انت', 'نحن', 'هنا', 'هناك', 'كان', 'يكون', 'ليس',
    ];

    /**
     * @param  bool  $withLinks  a "Link:" line with each policy (or each passage when only passages are
     *                           sent): the assistant's answer can then point at the policy's own page
     */

    /**
     * The passages of one policy's text, in reading order: the same split the index uses, so a
     * result's `position` is the passage to scroll to on the policy's page.
     *
     * @return list<string>
     */
    public function passagesOf(string $content): array
    {
        return $this->split($content);
    }

    /**
     * Where the header search finds a typed term in the policies: for each policy at most one
     * passage (its best), best first, with a short excerpt of the sentence that matches.
     *
     * A typed word counts when a passage holds it as a word (spelling variants meet, as for the
     * assistant) or anywhere inside its text (so «الكترونيات» finds «الإلكترونيات»). A word no
     * policy holds at all («بدي», «please») is left out instead of ruling everything out; of the
     * rest a passage must hold about 60% (two of two, two of three). Rarer words weigh more, and
     * words standing together as typed add a bonus.
     *
     * With $perDocument above 1, a policy's next best passages come along in `more` (position
     * and snippet each), for a results page grouped by policy.
     *
     * @return list<array{id: int, title: string, position: int, text: string, snippet: string, more: list<array{position: int, snippet: string}>}>
     */
    public function search(string $term, int $limit = 4, int $perDocument = 1): array
    {
        $index = $this->index();
        $words = $this->searchWords($term);

        if ($index === null || $words === [] || $limit < 1) {
            return [];
        }

        $passages = $index['passages'];
        $count = count($passages);
        $holds = [];
        $frequency = array_fill(0, count($words), 0);

        foreach ($passages as $p => $passage) {
            foreach ($words as $w => $word) {
                if (isset($passage['words'][$word['stem']]) || str_contains($passage['norm'], $word['core'])) {
                    $holds[$p][] = $w;
                    $frequency[$w]++;
                }
            }
        }

        $weights = [];

        foreach ($frequency as $w => $found) {
            if ($found > 0) {
                $weights[$w] = log(1 + $count / $found);
            }
        }

        if ($weights === []) {
            return [];
        }

        $needed = (int) ceil(count($weights) * 0.6);
        $ranked = [];

        foreach ($holds as $p => $held) {
            if (count($held) < $needed) {
                continue;
            }

            $score = array_sum(array_intersect_key($weights, array_flip($held)));

            foreach ($words as $w => $word) {
                $next = $words[$w + 1] ?? null;

                if ($next !== null && isset($weights[$w], $weights[$w + 1]) && str_contains($passages[$p]['norm'], $word['raw'].' '.$next['raw'])) {
                    $score += self::PAIR_BONUS * ($weights[$w] + $weights[$w + 1]);
                }
            }

            $ranked[$p] = $score;
        }

        arsort($ranked, SORT_NUMERIC);

        $best = [];
        $more = [];
        $seen = [];

        foreach (array_keys($ranked) as $p) {
            $passage = $passages[$p];

            if (isset($seen[$passage['document']])) {
                $at = $seen[$passage['document']];

                if (count($more[$at] ?? []) < $perDocument - 1) {
                    $more[$at][] = ['position' => $passage['position'], 'snippet' => $this->snippet($passage['text'], $words)];
                }

                continue;
            }

            if (count($best) >= $limit) {
                continue;
            }

            $seen[$passage['document']] = count($best);
            $best[] = [
                'id' => $index['documents'][$passage['document']]['id'],
                'title' => $index['documents'][$passage['document']]['title'],
                'position' => $passage['position'],
                'text' => $passage['text'],
                'snippet' => $this->snippet($passage['text'], $words),
            ];

            if (count($best) >= $limit && $perDocument === 1) {
                break;
            }
        }

        $results = [];

        foreach ($best as $at => $row) {
            $results[] = [...$row, 'more' => $more[$at] ?? []];
        }

        return $results;
    }

    /**
     * The spellings of a typed term to mark in a policy's text: each word as typed (folded) and
     * its stem, so «employees» also marks «employee».
     *
     * @return list<string>
     */
    public function highlightTerms(string $term): array
    {
        $terms = [];

        foreach ($this->searchWords($term) as $word) {
            $terms[] = $word['raw'];
            $terms[] = $word['stem'];
            $terms[] = $word['core'];
        }

        return array_values(array_unique($terms));
    }

    /** Markdown without its markers, for an excerpt: «**المادة 3:**» reads «المادة 3:». */
    public static function plain(string $markdown): string
    {
        $text = preg_replace([
            '/^\s{0,3}#{1,6}\s+/mu',       // headings
            '/^\s*(?:[-*+]|\d+[.)])\s+/mu', // list markers
            '/^\s*\|?\s*:?-{3,}.*$/mu',    // a table's rule
            '/\*\*|__/u',                  // bold
        ], '', $markdown) ?? $markdown;

        $text = str_replace('|', ' ', $text);

        return preg_replace('/\\\\([\\\\`*_\[\]<>#.)|-])/u', '$1', $text) ?? $text;
    }

    /**
     * The typed words worth looking for, folded, each with its stem; a word too short or a
     * function word is left out.
     *
     * @return list<array{raw: string, stem: string, core: string}>
     */
    private function searchWords(string $term): array
    {
        $words = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', self::fold($term), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $raw) {
            $stem = $this->tokens($raw)[0] ?? null;

            if ($stem !== null) {
                $words[$raw] = ['raw' => $raw, 'stem' => $stem, 'core' => $this->core($raw, $stem)];
            }
        }

        return array_slice(array_values($words), 0, 6);
    }

    /**
     * The part of a typed word that stays the same when it is inflected, to look for inside the
     * text: «الكترونيات» and «الإلكترونية» meet on «كترون», «leaves» and «leave» on «leave». The
     * article and a plural or feminine ending come off Arabic, never below three letters.
     */
    private function core(string $raw, string $stem): string
    {
        if (preg_match('/^[a-z0-9]+$/', $raw)) {
            return $stem;
        }

        if (str_starts_with($raw, 'ال') && mb_strlen($raw) - 2 >= 3) {
            $raw = mb_substr($raw, 2);
        }

        foreach (['يات', 'ات', 'ية', 'يه', 'ون', 'ين', 'ها', 'ه', 'ي'] as $suffix) {
            if (str_ends_with($raw, $suffix) && mb_strlen($raw) - mb_strlen($suffix) >= 3) {
                return mb_substr($raw, 0, -mb_strlen($suffix));
            }
        }

        return $raw;
    }

    /**
     * The sentence of a passage that holds the most of the typed words, on one line and cut at
     * about 200 characters.
     *
     * @param  list<array{raw: string, stem: string, core: string}>  $words
     */
    private function snippet(string $text, array $words): string
    {
        $best = '';
        $bestScore = -1;

        foreach (preg_split('/(?<=[.!?؟؛])\s+|\R+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
            $folded = self::fold($sentence);
            $stems = $this->words($sentence);
            $score = 0;

            foreach ($words as $word) {
                $score += (isset($stems[$word['stem']]) || str_contains($folded, $word['core'])) ? 1 : 0;
            }

            // A heading says less than the clause under it: it wins only when nothing else matches as well.
            if (preg_match('/^\s*#/u', $sentence)) {
                $score -= 0.5;
            }

            if ($score > $bestScore) {
                $best = trim($sentence);
                $bestScore = $score;
            }
        }

        $best = trim((string) preg_replace('/\s+/u', ' ', self::plain($best !== '' ? $best : $text)));

        return mb_strlen($best) > 200 ? rtrim(mb_substr($best, 0, 200)).'…' : $best;
    }

    /**
     * The parsed policies, from the cache while none of them changed.
     *
     * @return array{documents: list<array{id: int, title: string, heading: string, block: string, words: array<string, true>}>, whole_length: int, passages: list<array{document: int, position: int, text: string, norm: string, words: array<string, true>, pairs: array<string, true>}>, frequency: array<string, int>}|null
     */
    private function index(): ?array
    {
        $rows = PolicyDocument::query()
            ->readable()
            ->toBase()
            ->selectRaw('id, updated_at, length(content) as size')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $fingerprint = md5($rows->map(fn (object $row) => $row->id.'|'.$row->updated_at.'|'.$row->size)->implode(';'));

        // "v2": the index now also carries each policy's id and the folded text of each passage (search).
        return Cache::remember('hr.policies.index.v1.'.$fingerprint, self::CACHE_SECONDS, function () {
            $documents = PolicyDocument::query()
                ->readable()
                ->orderBy('title')
                ->get(['id', 'title', 'content']);

            return $this->build($documents);
        });
    }

    /**
     * @param  Collection<int, PolicyDocument>  $documents
     * @return array{documents: list<array{id: int, title: string, heading: string, block: string, words: array<string, true>}>, whole_length: int, passages: list<array{document: int, position: int, text: string, norm: string, words: array<string, true>, pairs: array<string, true>}>, frequency: array<string, int>}
     */
    private function build(Collection $documents): array
    {
        $indexed = [];
        $wholeLength = 0;
        $passages = [];
        $frequency = [];

        foreach ($documents->values() as $d => $document) {
            $title = trim((string) $document->title);
            $heading = '### '.$title;
            $block = $heading."\n".trim((string) $document->content);
            $titleWords = $this->words($title);

            $indexed[] = ['id' => $document->id, 'title' => $title, 'heading' => $heading, 'block' => $block, 'words' => $titleWords];
            $wholeLength += mb_strlen($block) + 2;

            foreach ($this->split((string) $document->content) as $position => $text) {
                $tokens = $this->tokens($text);
                // The title's words count for every passage of the policy.
                $words = array_fill_keys($tokens, true) + $titleWords;

                foreach (array_keys($words) as $word) {
                    $frequency[$word] = ($frequency[$word] ?? 0) + 1;
                }

                $passages[] = [
                    'document' => $d,
                    'position' => $position,
                    'text' => $text,
                    'norm' => self::fold($title.' '.$text),
                    'words' => $words,
                    'pairs' => $this->pairs($tokens),
                ];
            }
        }

        return ['documents' => $indexed, 'whole_length' => $wholeLength, 'passages' => $passages, 'frequency' => $frequency];
    }

    /**
     * Whole lines gathered into passages of about PASSAGE_CHARS; an overlong line is cut at a space.
     *
     * @return list<string>
     */
    private function split(string $content): array
    {
        $passages = [];
        $current = '';

        foreach ($this->units($content) as $unit) {
            // A table or a list stays whole, however long: cut, a table's rows would lose their
            // header. Only a long paragraph is cut, at a space.
            while (! preg_match('/^(\||\s*(?:[-*+]|\d+[.)])\s)/u', $unit) && mb_strlen($unit) > self::PASSAGE_CHARS) {
                $cut = mb_strrpos(mb_substr($unit, 0, self::PASSAGE_CHARS), ' ') ?: self::PASSAGE_CHARS;
                $passages[] = trim(($current !== '' ? $current."\n\n" : '').mb_substr($unit, 0, $cut));
                $current = '';
                $unit = trim(mb_substr($unit, $cut));
            }

            if ($unit === '') {
                continue;
            }

            if ($current !== '' && mb_strlen($current) + mb_strlen($unit) + 2 > self::PASSAGE_CHARS) {
                $passages[] = $current;
                $current = '';
            }

            // Blank lines between blocks keep them apart when the passage is read as Markdown.
            $current = $current === '' ? $unit : $current."\n\n".$unit;
        }

        if ($current !== '') {
            $passages[] = $current;
        }

        return $passages;
    }

    /**
     * The blocks of a policy's Markdown: what blank lines separate (a paragraph, a heading, a
     * list, a table). A text with no blank lines at all (a policy kept as plain lines) gives one
     * block per line. A list longer than a passage is split between its items, which keep their
     * own numbers.
     *
     * @return list<string>
     */
    private function units(string $content): array
    {
        $content = trim(str_replace(["\r\n", "\r"], "\n", $content));
        $blocks = preg_match('/\n[ \t]*\n/u', $content)
            ? preg_split('/\n[ \t]*\n/u', $content)
            : $this->lineBlocks($content);

        $units = [];

        foreach ($blocks ?: [] as $block) {
            $block = trim($block);

            if ($block === '') {
                continue;
            }

            if (mb_strlen($block) > self::PASSAGE_CHARS && ! str_starts_with($block, '|') && str_contains($block, "\n")) {
                $chunk = '';

                foreach (explode("\n", $block) as $line) {
                    if ($chunk !== '' && mb_strlen($chunk) + mb_strlen($line) + 1 > self::PASSAGE_CHARS) {
                        $units[] = $chunk;
                        $chunk = '';
                    }

                    $chunk = $chunk === '' ? $line : $chunk."\n".$line;
                }

                $units[] = $chunk;

                continue;
            }

            $units[] = $block;
        }

        return $units;
    }

    /**
     * Plain lines as blocks, with consecutive table rows (and list items) kept together.
     *
     * @return list<string>
     */
    private function lineBlocks(string $content): array
    {
        $blocks = [];
        $kind = static fn (string $line): string => match (true) {
            str_starts_with($line, '|') => 'table',
            (bool) preg_match('/^\s*(?:[-*+]|\d+[.)])\s/u', $line) => 'list',
            default => 'line',
        };

        foreach (preg_split('/\n+/u', $content) ?: [] as $line) {
            $line = rtrim($line);
            $last = array_key_last($blocks);

            if ($line !== '' && $last !== null && $kind($line) !== 'line' && $kind($line) === $kind(strtok($blocks[$last], "\n") ?: '')) {
                $blocks[$last] .= "\n".$line;

                continue;
            }

            $blocks[] = trim($line);
        }

        return $blocks;
    }

    /**
     * The distinct words of a text as a set.
     *
     * @return array<string, true>
     */
    private function words(string $text): array
    {
        return array_fill_keys($this->tokens($text), true);
    }

    /**
     * Adjacent word pairs, as "first second" keys.
     *
     * @param  list<string>  $tokens
     * @return array<string, true>
     */
    private function pairs(array $tokens): array
    {
        $pairs = [];

        for ($i = 1, $n = count($tokens); $i < $n; $i++) {
            $pairs[$tokens[$i - 1].' '.$tokens[$i]] = true;
        }

        return $pairs;
    }

    /**
     * The words of a text in order, normalised so spelling variants match.
     * Arabic: no diacritics or tatweel, one alef, ى→ي, ة→ه, and the article
     * (with a joined و/ب/ك/ف) and common endings removed, so "بالإجازات" and
     * "إجازة" meet on "اجاز". English: lowercased, without a possessive 's or
     * a plural ending, so "employee's leaves" meets "employee leave".
     *
     * @return list<string>
     */
    private function tokens(string $text): array
    {
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $text) ?? $text;
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', '’' => "'"]);
        $text = mb_strtolower($text);

        $tokens = [];

        foreach (preg_split("/[^\p{L}\p{N}']+/u", $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = $this->stem(trim($word, "'"));

            if (mb_strlen($word) >= 3 && ! in_array($word, self::STOP_WORDS, true)) {
                $tokens[] = $word;
            }
        }

        return $tokens;
    }

    /** A light stem: enough for matching, never shorter than three letters. */
    private function stem(string $word): string
    {
        if (preg_match('/^[a-z0-9\']+$/', $word)) {
            return $this->stemEnglish($word);
        }

        foreach (['وال', 'بال', 'كال', 'فال', 'لل', 'ال'] as $prefix) {
            if (str_starts_with($word, $prefix) && mb_strlen($word) - mb_strlen($prefix) >= 3) {
                $word = mb_substr($word, mb_strlen($prefix));

                break;
            }
        }

        foreach (['ات', 'ون', 'ين', 'ها', 'ه'] as $suffix) {
            if (str_ends_with($word, $suffix) && mb_strlen($word) - mb_strlen($suffix) >= 3) {
                return mb_substr($word, 0, -mb_strlen($suffix));
            }
        }

        return $word;
    }

    /** Possessive and plural endings off an English word, while three letters stay. */
    private function stemEnglish(string $word): string
    {
        if (str_ends_with($word, "'s")) {
            $word = substr($word, 0, -2);
        }

        $word = str_replace("'", '', $word);

        if (str_ends_with($word, 'ies') && strlen($word) - 2 >= 3) {
            return substr($word, 0, -3).'y';
        }

        if (preg_match('/(ss|x|z|ch|sh)es$/', $word) && strlen($word) - 2 >= 3) {
            return substr($word, 0, -2);
        }

        if (str_ends_with($word, 's') && ! str_ends_with($word, 'ss') && strlen($word) - 1 >= 3) {
            return substr($word, 0, -1);
        }

        return $word;
    }

    /** Folded as search compares it, on one line. */
    private static function fold(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', ArabicText::fold($text)));
    }
}

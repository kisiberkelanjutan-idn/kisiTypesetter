<?php
/**
 * @file plugins/generic/kisiTypesetter/classes/LatinTermFormatter.php
 *
 * Detects Latin expressions and binomial nomenclature that health-science style
 * manuals (AMA 11th ed., ICMJE, Vancouver) require in italics, and splits plain
 * text into italic / roman runs for DOCX and JATS output.
 *
 * The curated term list lives in resources/lexicon/latin_terms.txt so it can be
 * extended without touching PHP code. Detection is whole-word and
 * case-insensitive; abbreviations that biomedical style keeps roman
 * (et al., etc., i.e., e.g., vs.) are deliberately not listed.
 */

namespace APP\plugins\generic\kisiTypesetter\classes;

class LatinTermFormatter
{
    private const LEXICON_FILE = 'latin_terms.txt';

    /** @var string|null Compiled regular expression for all known terms */
    private static $pattern = null;

    /** @var string Lexicon path the cached pattern was built from */
    private static $patternSource = '';

    /** @var bool Whether the lexicon has been read at least once */
    private static $loaded = false;

    /**
     * Split plain text into inline runs.
     *
     * @return array<int, array{text: string, italic: bool}>
     */
    public static function split(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $pattern = self::getPattern();
        if ($pattern === null) {
            return [['text' => $text, 'italic' => false]];
        }

        if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [['text' => $text, 'italic' => false]];
        }

        $runs = [];
        $cursor = 0;
        foreach ($matches[0] as $match) {
            $matched = (string) $match[0];
            $offset = (int) $match[1];
            if ($matched === '') {
                continue;
            }
            if ($offset > $cursor) {
                self::pushRun($runs, substr($text, $cursor, $offset - $cursor), false);
            }
            self::pushRun($runs, $matched, true);
            $cursor = $offset + strlen($matched);
        }
        if ($cursor < strlen($text)) {
            self::pushRun($runs, substr($text, $cursor), false);
        }

        return $runs !== [] ? $runs : [['text' => $text, 'italic' => false]];
    }

    /**
     * Subdivide already-styled runs (e.g. statistical runs with italic/sup flags)
     * so Latin terms inside roman segments become italic without losing flags.
     *
     * @param array<int, array{text: string, italic?: bool, sup?: bool}> $runs
     * @return array<int, array{text: string, italic?: bool, sup?: bool}>
     */
    public static function expandRuns(array $runs): array
    {
        $expanded = [];
        foreach ($runs as $run) {
            $runText = (string) ($run['text'] ?? '');
            if ($runText === '') {
                continue;
            }
            if (!empty($run['italic']) || !empty($run['sup'])) {
                $expanded[] = $run;
                continue;
            }
            foreach (self::split($runText) as $segment) {
                $segmentRun = $run;
                $segmentRun['text'] = $segment['text'];
                $segmentRun['italic'] = $segment['italic'];
                $expanded[] = $segmentRun;
            }
        }
        return $expanded;
    }

    /**
     * Whether the given text contains at least one known Latin term.
     */
    public static function containsTerm(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        $pattern = self::getPattern();
        return $pattern !== null && preg_match($pattern, $text) === 1;
    }

    /**
     * Path of the curated term list.
     */
    public static function lexiconPath(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'lexicon' . DIRECTORY_SEPARATOR . self::LEXICON_FILE;
    }

    /**
     * @param array<int, array{text: string, italic: bool}> $runs
     */
    private static function pushRun(array &$runs, string $text, bool $italic): void
    {
        if ($text === '') {
            return;
        }
        $last = count($runs) - 1;
        if ($last >= 0 && $runs[$last]['italic'] === $italic) {
            $runs[$last]['text'] .= $text;
            return;
        }
        $runs[] = ['text' => $text, 'italic' => $italic];
    }

    private static function getPattern(): ?string
    {
        $file = self::lexiconPath();
        if (self::$loaded && self::$patternSource === $file) {
            return self::$pattern;
        }
        self::$loaded = true;
        self::$patternSource = $file;
        $terms = self::loadTerms($file);
        if ($terms === []) {
            self::$pattern = null;
            return null;
        }

        usort($terms, static function (string $a, string $b): int {
            return mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8');
        });

        $alternatives = [];
        foreach ($terms as $term) {
            $escaped = str_replace(' ', '[\s\x{00A0}]+', preg_quote($term, '~'));
            $alternatives[] = $escaped;
        }

        // Whole-word match: no letter/digit directly before or after the term.
        self::$pattern = '~(?<![\p{L}\p{N}])(?:' . implode('|', $alternatives) . ')(?![\p{L}\p{N}])~iu';
        return self::$pattern;
    }

    /**
     * @return array<int, string>
     */
    private static function loadTerms(string $file): array
    {
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $terms = [];
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $terms[mb_strtolower($line, 'UTF-8')] = $line;
        }
        return array_values($terms);
    }
}

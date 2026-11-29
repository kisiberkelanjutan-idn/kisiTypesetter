<?php
/**
 * @file plugins/generic/kisiTypesetter/classes/LatinTermFormatter.php
 *
 * Detects Latin expressions and binomial nomenclature that health-science style
 * manuals (AMA 11th ed., ICMJE, Vancouver) require in italics, and splits plain
 * text into italic / roman runs for DOCX and JATS output.
 *
 * Detection combines four data sources so new taxa do not need a code change:
 *  1. resources/lexicon/latin_terms*.txt - curated phrases and binomials. Any
 *     extra latin_terms*.txt file dropped in that folder is merged as well, so a
 *     larger export (e.g. from GBIF, ITIS or Catalogue of Life) can be added
 *     without touching PHP.
 *  2. resources/lexicon/taxon_genera.txt - genus names that stay italic even
 *     without a species epithet (e.g. "Diadema sp.").
 *  3. Automatic binomial morphology - "Genus species" and "Genus species
 *     subspecies" are italicized even when the taxon is not listed anywhere.
 *     Later abbreviations ("D. setosum") follow a full binomial in the same text.
 *  4. resources/lexicon/taxon_stopwords.txt - ordinary English/Indonesian words
 *     that look Latin (Data, Table, pada, memiliki, ...) and must stay roman.
 *
 * Detection is whole-word and case-insensitive for the curated list; the
 * automatic rules require a capitalized genus and a lowercase epithet.
 * Abbreviations that biomedical style keeps roman (et al., etc., i.e., e.g.,
 * vs.) are deliberately not listed.
 */

namespace APP\plugins\generic\kisiTypesetter\classes;

class LatinTermFormatter
{
    private const LEXICON_FILE = 'latin_terms.txt';
    private const LEXICON_GLOB = 'latin_terms*.txt';
    private const GENUS_FILE = 'taxon_genera.txt';
    private const STOPWORD_FILE = 'taxon_stopwords.txt';

    /** Genus (capitalized) followed by a lowercase specific epithet. */
    private const BINOMIAL_PATTERN = '~(?<![\p{L}\p{N}])([A-Z][a-z]{2,})[\s\x{00A0}]+([a-z]{3,}(?:-[a-z]+)*)(?![\p{L}\p{N}])~u';

    /** Genus + species + subspecies. */
    private const TRINOMIAL_PATTERN = '~(?<![\p{L}\p{N}])([A-Z][a-z]{2,})[\s\x{00A0}]+([a-z]{3,}(?:-[a-z]+)*)[\s\x{00A0}]+([a-z]{3,}(?:-[a-z]+)*)(?![\p{L}\p{N}])~u';

    /** Abbreviated genus ("D. setosum") used after a full binomial. */
    private const ABBREVIATION_PATTERN = '~(?<![\p{L}\p{N}])([A-Z])\.[\s\x{00A0}]+([a-z]{3,}(?:-[a-z]+)*)(?![\p{L}\p{N}])~u';

    /** Shape of a Latin genus name. */
    private const GENUS_SHAPE = '~^[A-Z][a-z]{2,}(?:a|e|i|o|u|us|um|is|es|ix|ex|yx|on|er|or|os|as|ys)$~u';

    /** Shape of a Latin specific epithet or subspecies name. */
    private const EPITHET_SHAPE = '~^[a-z]+(?:-[a-z]+)*(?:a|ae|us|um|is|e|i|ii|oides|opsis|ensis|ense|atus|ata|atum|osus|osa|osum|ifer|ifera|iferum|cola|ceps|ops|odon|dactylus|dactyla|inus|ina|inum|icus|ica|icum|alis|ale|aris|are|ellus|ella|ellum|anus|ana|anum|as|ax|yx|ox|ens|ans)$~u';

    /** @var string|null Compiled regular expression for all known terms */
    private static $pattern = null;

    /** @var string Lexicon files the cached pattern was built from */
    private static $patternSource = '';

    /** @var bool Whether the lexicon has been read at least once */
    private static $loaded = false;

    /** @var string|null Compiled regular expression for curated genera */
    private static $genusPattern = null;

    /** @var string Genus file the cached pattern was built from */
    private static $genusSource = '';

    /** @var bool Whether the genus list has been read at least once */
    private static $genusLoaded = false;

    /** @var array<string, bool>|null Lowercased words that must stay roman */
    private static $stopwords = null;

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

        $runs = [];
        $cursor = 0;
        foreach (self::findSpans($text) as $span) {
            $offset = $span[0];
            $length = $span[1];
            if ($offset > $cursor) {
                self::pushRun($runs, substr($text, $cursor, $offset - $cursor), false);
            }
            self::pushRun($runs, substr($text, $offset, $length), true);
            $cursor = $offset + $length;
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
     * Whether the given text contains at least one Latin term or binomial.
     */
    public static function containsTerm(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        return self::findSpans($text) !== [];
    }

    /**
     * Path of the main curated term list.
     */
    public static function lexiconPath(): string
    {
        return self::lexiconDir() . DIRECTORY_SEPARATOR . self::LEXICON_FILE;
    }

    /**
     * Italic ranges in the text, sorted and free of overlaps.
     *
     * @return array<int, array{0: int, 1: int}> [byte offset, byte length]
     */
    private static function findSpans(string $text): array
    {
        $spans = [];

        $pattern = self::getPattern();
        if ($pattern !== null && preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $matched = (string) $match[0];
                if ($matched !== '') {
                    $spans[] = [(int) $match[1], strlen($matched)];
                }
            }
        }

        $seen = [];
        self::collectBinomialSpans($text, self::TRINOMIAL_PATTERN, 3, $spans, $seen);
        self::collectBinomialSpans($text, self::BINOMIAL_PATTERN, 2, $spans, $seen);

        if ($seen !== [] && preg_match_all(self::ABBREVIATION_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $initial = (string) $match[1][0];
                $epithet = (string) $match[2][0];
                if (!isset($seen[$initial . '|' . strtolower($epithet)])) {
                    continue;
                }
                if (!self::looksLatinEpithet($epithet)) {
                    continue;
                }
                $spans[] = [(int) $match[0][1], strlen((string) $match[0][0])];
            }
        }

        $genusPattern = self::getGenusPattern();
        if ($genusPattern !== null && preg_match_all($genusPattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $matched = (string) $match[0];
                if ($matched !== '') {
                    $spans[] = [(int) $match[1], strlen($matched)];
                }
            }
        }

        return self::mergeSpans($spans);
    }

    /**
     * @param array<int, array{0: int, 1: int}> $spans
     * @param array<string, bool> $seen
     */
    private static function collectBinomialSpans(string $text, string $regex, int $words, array &$spans, array &$seen): void
    {
        if (!preg_match_all($regex, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return;
        }
        foreach ($matches as $match) {
            $genus = (string) $match[1][0];
            $epithet = (string) $match[2][0];
            if (!self::isLatinBinomial($genus, $epithet)) {
                continue;
            }
            if ($words === 3) {
                $subspecies = (string) $match[3][0];
                if (!self::looksLatinEpithet($subspecies)) {
                    continue;
                }
            }
            $spans[] = [(int) $match[0][1], strlen((string) $match[0][0])];
            $seen[strtoupper($genus[0]) . '|' . strtolower($epithet)] = true;
        }
    }

    private static function isLatinBinomial(string $genus, string $epithet): bool
    {
        if (self::isStopword($genus) || self::isStopword($epithet)) {
            return false;
        }
        return preg_match(self::GENUS_SHAPE, $genus) === 1
            && preg_match(self::EPITHET_SHAPE, $epithet) === 1;
    }

    private static function looksLatinEpithet(string $word): bool
    {
        if (self::isStopword($word)) {
            return false;
        }
        return preg_match(self::EPITHET_SHAPE, $word) === 1;
    }

    /**
     * @param array<int, array{0: int, 1: int}> $spans
     * @return array<int, array{0: int, 1: int}>
     */
    private static function mergeSpans(array $spans): array
    {
        if ($spans === []) {
            return [];
        }
        usort($spans, static function (array $a, array $b): int {
            if ($a[0] === $b[0]) {
                return $b[1] <=> $a[1];
            }
            return $a[0] <=> $b[0];
        });

        $merged = [];
        $lastEnd = -1;
        foreach ($spans as $span) {
            $start = $span[0];
            if ($start < $lastEnd) {
                continue;
            }
            $merged[] = $span;
            $lastEnd = $start + $span[1];
        }
        return $merged;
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

    private static function lexiconDir(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'lexicon';
    }

    /**
     * All curated term files: latin_terms.txt plus any latin_terms*.txt drop-in.
     *
     * @return array<int, string>
     */
    private static function lexiconFiles(): array
    {
        $files = glob(self::lexiconDir() . DIRECTORY_SEPARATOR . self::LEXICON_GLOB) ?: [];
        $files = array_values(array_filter($files, 'is_file'));
        sort($files, SORT_STRING);
        return $files;
    }

    private static function getPattern(): ?string
    {
        $files = self::lexiconFiles();
        $source = implode('|', $files);
        if (self::$loaded && self::$patternSource === $source) {
            return self::$pattern;
        }
        self::$loaded = true;
        self::$patternSource = $source;

        $terms = [];
        foreach ($files as $file) {
            foreach (self::loadTerms($file) as $term) {
                $terms[mb_strtolower($term, 'UTF-8')] = $term;
            }
        }
        if ($terms === []) {
            self::$pattern = null;
            return null;
        }

        usort($terms, static function (string $a, string $b): int {
            return mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8');
        });

        $alternatives = [];
        foreach ($terms as $term) {
            $escaped = str_replace(' ', '[\\s\\x{00A0}]+', preg_quote($term, '~'));
            $alternatives[] = $escaped;
        }

        // Whole-word match: no letter/digit directly before or after the term.
        self::$pattern = '~(?<![\\p{L}\\p{N}])(?:' . implode('|', $alternatives) . ')(?![\\p{L}\\p{N}])~iu';
        return self::$pattern;
    }

    private static function getGenusPattern(): ?string
    {
        $file = self::lexiconDir() . DIRECTORY_SEPARATOR . self::GENUS_FILE;
        if (self::$genusLoaded && self::$genusSource === $file) {
            return self::$genusPattern;
        }
        self::$genusLoaded = true;
        self::$genusSource = $file;

        $genera = self::loadTerms($file);
        if ($genera === []) {
            self::$genusPattern = null;
            return null;
        }

        usort($genera, static function (string $a, string $b): int {
            return mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8');
        });

        $alternatives = [];
        foreach ($genera as $genus) {
            $alternatives[] = preg_quote($genus, '~');
        }

        // Capitalized genus only, optionally followed by "sp." or "spp.".
        self::$genusPattern = '~(?<![\\p{L}\\p{N}])(?:' . implode('|', $alternatives) . ')(?:[\\s\\x{00A0}]+(?:sp|spp)\\.)?(?![\\p{L}\\p{N}])~u';
        return self::$genusPattern;
    }

    private static function isStopword(string $word): bool
    {
        if (self::$stopwords === null) {
            self::$stopwords = [];
            $file = self::lexiconDir() . DIRECTORY_SEPARATOR . self::STOPWORD_FILE;
            foreach (self::loadTerms($file) as $entry) {
                self::$stopwords[mb_strtolower($entry, 'UTF-8')] = true;
            }
        }
        return isset(self::$stopwords[mb_strtolower($word, 'UTF-8')]);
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

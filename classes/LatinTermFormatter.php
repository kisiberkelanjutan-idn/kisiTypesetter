<?php
/**
 * @file plugins/generic/kisiTypesetter/classes/LatinTermFormatter.php
 *
 * Detects Latin expressions and binomial nomenclature that health-science style
 * manuals (AMA 11th ed., ICMJE, Vancouver) require in italics, and splits plain
 * text into italic / roman runs for DOCX and JATS output.
 *
 * Detection combines six data sources so new taxa do not need a code change:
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
 *  5. resources/lexicon/id_valid_words.txt.gz - Indonesian lexicon. Two ordinary
 *     Indonesian words in a row ("Kriteria inklusi", "Fungsi hati", "Masa
 *     inkubasi") are sentence text, never a binomial, however Latin they look.
 *  6. resources/lexicon/en_valid_words.txt.gz - English lexicon. English terms
 *     inside Indonesian article body prose ("quality of life", "self-efficacy")
 *     are also italicized. The rule applies to the body sections only (INTRO,
 *     METHODS, RESULTS, DISCUSSION, CONCLUSIONS and their tables/figures):
 *     abstracts and reference lists are passed `false` so they keep their own
 *     styling. English-only passages keep their own styling, and words absorbed
 *     into Indonesian (data, total, status) stay roman.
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
    private const ID_WORDS_FILE = 'id_valid_words.txt.gz';
    private const EN_WORDS_FILE = 'en_valid_words.txt.gz';

    /** A word token: letters with internal apostrophes and hyphens. */
    private const WORD_PATTERN = '~[\p{L}][\p{L}\'’\-]*~u';

    /** English function words that glue an italic English phrase together. */
    private const ENGLISH_FUNCTION_WORDS = 'a an the and or of to in on at by for from with as is are was were be been being it its this that these those not but nor so than then into onto upon over under up';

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

    /** @var array<string, array<string, bool>> Cached dictionary word sets */
    private static $wordSets = [];

    /** @var bool Whether English words inside Indonesian prose are italicized */
    private static $englishItalics = true;

    /**
     * Split plain text into inline runs.
     *
     * @return array<int, array{text: string, italic: bool}>
     */
    public static function split(string $text, ?bool $withEnglish = null): array
    {
        if ($text === '') {
            return [];
        }

        $runs = [];
        $cursor = 0;
        foreach (self::findSpans($text, $withEnglish) as $span) {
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
     * Enable or disable italic detection for English words. Generators turn it
     * off for English-only articles so their body does not come out entirely
     * italic. The flag only controls the default; passing an explicit
     * `$withEnglish = false` skips English detection for that text (abstracts,
     * reference lists, keyword lines).
     */
    public static function setEnglishItalics(bool $enabled): void
    {
        self::$englishItalics = $enabled;
    }

    /**
     * Subdivide already-styled runs (e.g. statistical runs with bold/italic/sup/sub flags)
     * so Latin terms inside roman segments become italic without losing vertical alignment or bold flags.
     *
     * @param array<int, array{text: string, bold?: bool, italic?: bool, sup?: bool, sub?: bool}> $runs
     * @return array<int, array{text: string, bold?: bool, italic?: bool, sup?: bool, sub?: bool}>
     */
    public static function expandRuns(array $runs): array
    {
        $expanded = [];
        foreach ($runs as $run) {
            $runText = (string) ($run['text'] ?? '');
            if ($runText === '') {
                continue;
            }
            if (!empty($run['italic']) || !empty($run['sup']) || !empty($run['sub'])) {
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
    private static function findSpans(string $text, ?bool $withEnglish = null): array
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

        if ($withEnglish ?? self::$englishItalics) {
            self::collectEnglishSpans($text, $spans);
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
                // "Staphylococcus aureus lalu" is prose: a common Indonesian
                // word after a binomial ends the name instead of extending it.
                if (!self::looksLatinEpithet($subspecies) || self::isCommonIndonesianWord($subspecies)) {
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
        // Two ordinary Indonesian words in a row ("Kriteria inklusi", "Fungsi
        // hati", "Masa inkubasi", "Variabel bebas") are prose, not a taxon.
        if (self::isCommonIndonesianWord($genus) && self::isCommonIndonesianWord($epithet)) {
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
     * English words inside Indonesian prose are foreign terms and are italicized.
     * Capitalized words are skipped so proper nouns and acronyms are untouched.
     * Words absorbed into Indonesian (data, total, status) stay roman because the
     * Indonesian dictionary already contains them.
     *
     * @param array<int, array{0: int, 1: int}> $spans
     */
    private static function collectEnglishSpans(string $text, array &$spans): void
    {
        if (!preg_match_all(self::WORD_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return;
        }
        $group = [];
        $previousEnd = 0;
        foreach ($matches[0] as $match) {
            $word = (string) $match[0];
            $offset = (int) $match[1];
            if (!self::isEnglishWordToken($word)) {
                self::pushEnglishGroup($group, $spans);
                $group = [];
                continue;
            }
            if ($group !== []) {
                $gap = substr($text, $previousEnd, $offset - $previousEnd);
                if (preg_match('~^[ \t\x{00A0}]+$~u', $gap) !== 1) {
                    self::pushEnglishGroup($group, $spans);
                    $group = [];
                }
            }
            $group[] = [$word, $offset];
            $previousEnd = $offset + strlen($word);
        }
        self::pushEnglishGroup($group, $spans);
    }

    /**
     * A group is italic only when it carries at least one content word, so
     * stray function words such as "in" or "the" are never italic on their own.
     *
     * @param array<int, array{0: string, 1: int}> $group
     * @param array<int, array{0: int, 1: int}> $spans
     */
    private static function pushEnglishGroup(array $group, array &$spans): void
    {
        if ($group === []) {
            return;
        }
        $hasContent = false;
        foreach ($group as $token) {
            if (!self::isEnglishFunctionWord(str_replace('’', "'", $token[0])) && mb_strlen($token[0], 'UTF-8') >= 3) {
                $hasContent = true;
                break;
            }
        }
        if (!$hasContent) {
            return;
        }
        $first = $group[0];
        $last = $group[count($group) - 1];
        $start = $first[1];
        $end = $last[1] + strlen($last[0]);
        $spans[] = [$start, $end - $start];
    }

    private static function isEnglishWordToken(string $word): bool
    {
        if ($word === '' || $word !== mb_strtolower($word, 'UTF-8')) {
            return false;
        }
        $lower = str_replace('’', "'", $word);
        // Abbreviations that AMA/ICMJE keep roman, even though they are English.
        if ($lower === 'etc' || $lower === 'ibid') {
            return false;
        }
        if (self::isCommonIndonesianWord($lower)) {
            return false;
        }
        if (self::isEnglishFunctionWord($lower)) {
            return true;
        }
        return self::isEnglishDictionaryWord($lower);
    }

    private static function isEnglishDictionaryWord(string $word): bool
    {
        $words = self::wordSet(self::EN_WORDS_FILE);
        if ($words === []) {
            return false;
        }
        if (isset($words[$word])) {
            return true;
        }
        $parts = preg_split('~[-\']+~u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) < 2) {
            return false;
        }
        foreach ($parts as $part) {
            if (!isset($words[$part]) && !self::isEnglishFunctionWord($part)) {
                return false;
            }
        }
        return true;
    }

    private static function isEnglishFunctionWord(string $word): bool
    {
        static $functionWords = null;
        if ($functionWords === null) {
            $functionWords = [];
            foreach (explode(' ', self::ENGLISH_FUNCTION_WORDS) as $entry) {
                $functionWords[$entry] = true;
            }
        }
        return isset($functionWords[strtolower($word)]);
    }

    private static function isCommonIndonesianWord(string $word): bool
    {
        $words = self::wordSet(self::ID_WORDS_FILE);
        return $words !== [] && isset($words[str_replace('’', "'", mb_strtolower($word, 'UTF-8'))]);
    }

    /**
     * Read a gzipped one-word-per-line dictionary once per request.
     *
     * @return array<string, bool>
     */
    private static function wordSet(string $file): array
    {
        if (isset(self::$wordSets[$file])) {
            return self::$wordSets[$file];
        }
        $words = [];
        $path = self::lexiconDir() . DIRECTORY_SEPARATOR . $file;
        if (is_file($path) && is_readable($path) && function_exists('gzopen')) {
            $handle = @gzopen($path, 'rb');
            if ($handle !== false) {
                while (($line = gzgets($handle)) !== false) {
                    $line = trim(mb_strtolower((string) $line, 'UTF-8'));
                    if ($line !== '') {
                        $words[$line] = true;
                    }
                }
                gzclose($handle);
            }
        }
        self::$wordSets[$file] = $words;
        return $words;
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

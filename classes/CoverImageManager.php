<?php
/**
 * @file plugins/generic/kisiTypesetter/classes/CoverImageManager.php
 *
 * Manages article Cover Image generation and attachment for OJS 3.4 / 3.5
 * (Publication > Issue > Cover Image) adhering to international scholarly
 * publishing standards (PLOS Striking Image & Frontiers Thumbnail/Accessibility):
 *  - Manual selection only: attaches Cover Image strictly when an editor selects
 *    a specific Figure panel (slot 1 or 2) or Table block in Studio.
 *  - No baked-in caption or footnote inside the graphic: renders a clean
 *    single-panel RGB image or clean 3-line scientific table on a pure white
 *    300-DPI-equivalent canvas.
 *  - Accessibility metadata: populates OJS `altText` automatically from the
 *    figure alt text or cleaned caption.
 *  - Always overwrites OJS Publication Cover Image on Save to Galley when a
 *    block is selected in Studio.
 */

namespace APP\plugins\generic\kisiTypesetter\classes;

use APP\facades\Repo;
use PKP\core\Core;
use PKP\db\DAORegistry;

require_once __DIR__ . '/MediaStore.php';
require_once __DIR__ . '/LanguageAuditor.php';

class CoverImageManager
{
    private const SECTION_KEYS = [
        'badan_artikel',
        'pendahuluan',
        'metode',
        'hasil',
        'pembahasan',
        'kesimpulan_saran',
    ];

    /**
     * Find the Figure or Table block explicitly marked `is_cover = true` in Studio.
     * Returns null when the editor has not selected any block as Cover Image.
     */
    public static function extractSelectedCoverSpec(array $articleData): ?array
    {
        $sections = $articleData['sections'] ?? [];
        if (!is_array($sections)) {
            return null;
        }

        foreach (self::SECTION_KEYS as $secKey) {
            $blocks = $sections[$secKey] ?? [];
            if (!is_array($blocks)) {
                continue;
            }
            foreach ($blocks as $idx => $block) {
                if (!is_array($block) || empty($block['is_cover'])) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');
                if ($type !== 'image' && $type !== 'table') {
                    continue;
                }
                $slot = ($type === 'image' && (int) ($block['cover_slot'] ?? 1) === 2) ? 2 : 1;
                return [
                    'type' => $type,
                    'section_key' => $secKey,
                    'block_index' => (int) $idx,
                    'slot' => $slot,
                    'block' => $block,
                    'alt_text' => self::buildAccessibleAltText($block, $articleData, $slot),
                ];
            }
        }

        return null;
    }

    /**
     * Build clean WCAG / Frontiers-compliant altText without leading "Gambar 1." / "Tabel 1." labels.
     */
    public static function buildAccessibleAltText(array $block, array $articleData = [], int $slot = 1): string
    {
        $type = (string) ($block['type'] ?? '');
        $candidate = '';

        if ($type === 'image') {
            $altField = ($slot === 2) ? 'alt2' : 'alt';
            $candidate = trim((string) ($block[$altField] ?? ''));
            if ($candidate === '' && $slot === 2) {
                $candidate = trim((string) ($block['alt'] ?? ''));
            }
        }

        if ($candidate === '') {
            $rawCaption = trim((string) ($block['caption'] ?? ''));
            if ($rawCaption !== '') {
                $candidate = (string) preg_replace(
                    '/^\s*(?:Gambar|Tabel|Figure|Fig\.?|Table|Tbl\.?)\s*\d+[A-Za-z]?\s*[\.:\-–—]\s*/iu',
                    '',
                    $rawCaption
                );
            }
        }

        if ($candidate === '') {
            $candidate = trim((string) ($articleData['title_en'] ?? ''))
                ?: trim((string) ($articleData['title_id'] ?? ''))
                ?: ($type === 'table' ? 'Summary data table' : 'Article figure illustration');
        }

        $candidate = LanguageAuditor::normalizeParagraphSpacing(LanguageAuditor::stripHtmlTagsSafely($candidate));
        $candidate = rtrim($candidate, '.');
        if (mb_strlen($candidate, 'UTF-8') > 240) {
            $candidate = rtrim(mb_substr($candidate, 0, 237, 'UTF-8')) . '...';
        }

        return $candidate;
    }

    /**
     * Compute deterministic hash of table structure so cached client-rendered PNG stays fresh.
     */
    public static function computeTableCoverHash(array $tableBlock): string
    {
        $payload = [
            'rows' => $tableBlock['rows'] ?? [],
            'col_alignments' => $tableBlock['col_alignments'] ?? [],
        ];
        return substr(sha1((string) json_encode($payload, JSON_UNESCAPED_UNICODE)), 0, 20);
    }

    /**
     * Build the final clean RGB Cover Image binary (PNG/JPG) from the selected Figure or Table spec.
     *
     * @return array|null ['binary' => string, 'mime' => string, 'ext' => string, 'alt_text' => string, 'source_label' => string]
     */
    public static function buildCoverPngBinary(array $spec): ?array
    {
        $type = (string) ($spec['type'] ?? '');
        $block = (array) ($spec['block'] ?? []);
        $slot = (int) ($spec['slot'] ?? 1);
        $altText = (string) ($spec['alt_text'] ?? '');

        if ($type === 'image') {
            $suf = ($slot === 2) ? '2' : '';
            $rawBytes = '';
            $rawMime = (string) ($block['mime' . $suf] ?? '');

            $mediaKey = trim((string) ($block['media_key' . $suf] ?? ''));
            if ($mediaKey !== '') {
                $stored = MediaStore::read($mediaKey);
                if ($stored !== null) {
                    $rawBytes = $stored['binary'];
                    $rawMime = $stored['mime'];
                }
            }

            if ($rawBytes === '') {
                $dataUri = trim((string) ($block['data' . $suf] ?? ''));
                if (preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.+)$#is', $dataUri, $m)) {
                    $decoded = base64_decode((string) preg_replace('/\s+/', '', $m[2]), true);
                    if (is_string($decoded) && $decoded !== '') {
                        $rawBytes = $decoded;
                        $rawMime = strtolower(trim($m[1]));
                    }
                }
            }

            if ($rawBytes === '') {
                return null;
            }

            $normalized = self::normalizeFigureBinaryToRgbPng($rawBytes, $rawMime);
            if ($normalized === null) {
                return null;
            }

            return [
                'binary' => $normalized['binary'],
                'mime' => $normalized['mime'],
                'ext' => $normalized['ext'],
                'alt_text' => $altText,
                'source_label' => $slot === 2 ? 'Gambar Panel 2' : 'Gambar',
            ];
        }

        if ($type === 'table') {
            // 1. Prefer high-DPI browser Canvas PNG uploaded via MediaStore when up to date
            $coverKey = trim((string) ($block['cover_media_key'] ?? ''));
            $coverHash = trim((string) ($block['cover_hash'] ?? ''));
            $expectedHash = self::computeTableCoverHash($block);
            if ($coverKey !== '' && ($coverHash === '' || $coverHash === $expectedHash)) {
                $stored = MediaStore::read($coverKey);
                if ($stored !== null && $stored['binary'] !== '') {
                    $norm = self::normalizeFigureBinaryToRgbPng($stored['binary'], $stored['mime']);
                    if ($norm !== null) {
                        return [
                            'binary' => $norm['binary'],
                            'mime' => $norm['mime'],
                            'ext' => $norm['ext'],
                            'alt_text' => $altText,
                            'source_label' => 'Tabel Ilmiah',
                        ];
                    }
                }
            }

            // 2. Pure-PHP GD 300-DPI-equivalent 3-line scientific table renderer (no caption, no footnote)
            $pngBytes = self::renderCleanTableToPng($block);
            if ($pngBytes === null || $pngBytes === '') {
                return null;
            }

            return [
                'binary' => $pngBytes,
                'mime' => 'image/png',
                'ext' => 'png',
                'alt_text' => $altText,
                'source_label' => 'Tabel Ilmiah',
            ];
        }

        return null;
    }

    /**
     * Normalize an arbitrary figure binary onto a clean white (#FFFFFF) RGB canvas as PNG.
     */
    public static function normalizeFigureBinaryToRgbPng(string $binary, string $mime = ''): ?array
    {
        if ($binary === '') {
            return null;
        }

        if (function_exists('imagecreatefromstring') && function_exists('imagepng')) {
            $srcImg = @imagecreatefromstring($binary);
            if ($srcImg !== false) {
                $srcW = max(1, imagesx($srcImg));
                $srcH = max(1, imagesy($srcImg));

                $maxDim = 2400;
                $dstW = $srcW;
                $dstH = $srcH;
                if ($srcW > $maxDim || $srcH > $maxDim) {
                    $ratio = min($maxDim / $srcW, $maxDim / $srcH);
                    $dstW = max(1, (int) round($srcW * $ratio));
                    $dstH = max(1, (int) round($srcH * $ratio));
                }

                $canvas = imagecreatetruecolor($dstW, $dstH);
                if ($canvas !== false) {
                    imagealphablending($canvas, true);
                    $white = imagecolorallocate($canvas, 255, 255, 255);
                    imagefilledrectangle($canvas, 0, 0, $dstW, $dstH, $white);
                    imagecopyresampled($canvas, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

                    ob_start();
                    imagepng($canvas, null, 6);
                    $pngOut = ob_get_clean();

                    imagedestroy($canvas);
                    imagedestroy($srcImg);

                    if (is_string($pngOut) && substr($pngOut, 0, 8) === "\x89PNG\r\n\x1a\n") {
                        return [
                            'binary' => $pngOut,
                            'mime' => 'image/png',
                            'ext' => 'png',
                        ];
                    }
                } else {
                    imagedestroy($srcImg);
                }
            }
        }

        // Fallback if GD unavailable and input is already a web-safe raster format
        $ext = MediaStore::extFromMime($mime);
        if (in_array($ext, ['png', 'jpg', 'gif'], true)) {
            return [
                'binary' => $binary,
                'mime' => MediaStore::mimeFromExt($ext),
                'ext' => $ext,
            ];
        }

        return null;
    }

    /**
     * Render a structured health-science table into a clean RGB PNG card (no caption, no footnote)
     * strictly following PLOS / Frontiers thumbnail guidelines.
     */
    public static function renderCleanTableToPng(array $tableBlock): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            return null;
        }

        $rawRows = $tableBlock['rows'] ?? [];
        if (!is_array($rawRows) || empty($rawRows)) {
            return null;
        }

        // Limit very tall tables to first 14 rows for thumbnail legibility
        $maxRows = 14;
        $truncated = count($rawRows) > $maxRows;
        $rows = array_slice($rawRows, 0, $maxRows);

        $totalCols = 0;
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $sum = 0;
            foreach ($r as $c) {
                $cs = is_array($c) ? max(1, (int) ($c['colspan'] ?? 1)) : 1;
                $sum += $cs;
            }
            if ($sum > $totalCols) {
                $totalCols = $sum;
            }
        }
        if ($totalCols <= 0) {
            return null;
        }

        if ($truncated) {
            $dotsRow = [];
            for ($ci = 0; $ci < $totalCols; $ci++) {
                $dotsRow[] = [
                    'text' => '...',
                    'colspan' => 1,
                    'header' => false,
                    'align' => $ci === 0 ? 'left' : 'center',
                    'row_type' => 'data',
                ];
            }
            $rows[] = $dotsRow;
        }

        $fonts = self::discoverTtfFonts();
        $useTtf = ($fonts['regular'] !== '' && function_exists('imagettftext'));
        $fontSizePt = 16.0;
        $lineHeight = $useTtf ? 28 : 20;
        $cellPadX = 18;
        $cellPadY = 14;
        $outerPad = 44;
        $canvasW = 1600;
        $tableW = $canvasW - ($outerPad * 2);

        // Allocate wider column share for stub column 0
        $colWidths = [];
        if ($totalCols === 1) {
            $colWidths[0] = $tableW;
        } else {
            $stubShare = $totalCols >= 5 ? 0.30 : ($totalCols === 4 ? 0.34 : 0.38);
            $stubW = (int) round($tableW * $stubShare);
            $remW = $tableW - $stubW;
            $otherW = (int) floor($remW / ($totalCols - 1));
            $colWidths[0] = $stubW + ($remW - ($otherW * ($totalCols - 1)));
            for ($ci = 1; $ci < $totalCols; $ci++) {
                $colWidths[$ci] = $otherW;
            }
        }

        $colAligns = is_array($tableBlock['col_alignments'] ?? null) ? $tableBlock['col_alignments'] : [];

        // Pre-wrap text and measure row heights
        $measuredRows = [];
        $tableH = 0;
        foreach ($rows as $rIdx => $r) {
            if (!is_array($r) || empty($r)) {
                continue;
            }
            $firstCell = is_array($r[0]) ? $r[0] : ['text' => (string) $r[0]];
            $rowType = (string) ($firstCell['row_type'] ?? (($rIdx === 0 || !empty($firstCell['header'])) ? 'header' : 'data'));
            $isHeader = ($rowType === 'header');
            $isBoldRow = $isHeader || $rowType === 'group' || $rowType === 'total';

            $colCursor = 0;
            $rowCells = [];
            $maxLinesInRow = 1;

            foreach ($r as $c) {
                if (!is_array($c)) {
                    $c = ['text' => (string) $c];
                }
                if (($c['vmerge'] ?? '') === 'continue') {
                    $csSkip = max(1, (int) ($c['colspan'] ?? 1));
                    $colCursor += $csSkip;
                    continue;
                }
                $cs = max(1, min($totalCols - $colCursor, (int) ($c['colspan'] ?? 1)));
                $spanW = 0;
                for ($k = 0; $k < $cs; $k++) {
                    $spanW += $colWidths[$colCursor + $k] ?? 120;
                }
                $indent = ($colCursor === 0 && $rowType === 'subitem') ? 22 : 0;
                $availW = max(40, $spanW - ($cellPadX * 2) - $indent);
                $text = trim((string) ($c['text'] ?? ''));
                $isBoldCell = $isBoldRow || !empty($c['header']);
                $fontFile = $isBoldCell ? $fonts['bold'] : $fonts['regular'];

                $lines = self::wrapTextToWidth($text, $availW, $fontFile, $fontSizePt, $useTtf);
                if (count($lines) > $maxLinesInRow) {
                    $maxLinesInRow = count($lines);
                }

                $align = (string) ($c['align'] ?? ($colAligns[$colCursor] ?? ($colCursor === 0 ? 'left' : 'center')));
                if ($isHeader && $cs > 1) {
                    $align = 'center';
                }

                $rowCells[] = [
                    'col' => $colCursor,
                    'colspan' => $cs,
                    'width' => $spanW,
                    'indent' => $indent,
                    'lines' => $lines,
                    'align' => $align,
                    'bold' => $isBoldCell,
                ];
                $colCursor += $cs;
                if ($colCursor >= $totalCols) {
                    break;
                }
            }

            $rowH = ($maxLinesInRow * $lineHeight) + ($cellPadY * 2);
            $measuredRows[] = [
                'row_type' => $rowType,
                'is_header' => $isHeader,
                'height' => $rowH,
                'cells' => $rowCells,
            ];
            $tableH += $rowH;
        }

        if (empty($measuredRows)) {
            return null;
        }

        $canvasH = max(220, $tableH + ($outerPad * 2));
        $im = imagecreatetruecolor($canvasW, $canvasH);
        if ($im === false) {
            return null;
        }

        $white = imagecolorallocate($im, 255, 255, 255);
        $headerBg = imagecolorallocate($im, 248, 250, 252);
        $groupBg = imagecolorallocate($im, 252, 253, 254);
        $ink = imagecolorallocate($im, 15, 23, 42);
        $ruleDark = imagecolorallocate($im, 15, 23, 42);
        $ruleSubtle = imagecolorallocate($im, 203, 213, 225);

        imagefilledrectangle($im, 0, 0, $canvasW, $canvasH, $white);

        // Precompute column X offsets
        $colX = [];
        $accX = $outerPad;
        for ($ci = 0; $ci < $totalCols; $ci++) {
            $colX[$ci] = $accX;
            $accX += $colWidths[$ci];
        }

        // Draw rows
        $y = $outerPad;
        $lastHeaderBottomY = null;
        foreach ($measuredRows as $mIdx => $mRow) {
            $rowH = $mRow['height'];
            if ($mRow['is_header']) {
                imagefilledrectangle($im, $outerPad, $y, $outerPad + $tableW, $y + $rowH, $headerBg);
                $lastHeaderBottomY = $y + $rowH;
            } elseif ($mRow['row_type'] === 'group') {
                imagefilledrectangle($im, $outerPad, $y, $outerPad + $tableW, $y + $rowH, $groupBg);
            } elseif ($mRow['row_type'] === 'total' && $mIdx > 0) {
                imagefilledrectangle($im, $outerPad, $y, $outerPad + $tableW, $y + 1, $ruleSubtle);
            }

            foreach ($mRow['cells'] as $cell) {
                $cellLeft = $colX[$cell['col']] ?? $outerPad;
                $cellW = $cell['width'];
                $lines = $cell['lines'];
                $blockTextH = count($lines) * $lineHeight;
                $startTextY = $y + (int) round(($rowH - $blockTextH) / 2);
                $fontFile = $cell['bold'] ? $fonts['bold'] : $fonts['regular'];

                foreach ($lines as $lIdx => $lineStr) {
                    if ($lineStr === '') {
                        continue;
                    }
                    $lineW = self::measureTextWidth($lineStr, $fontFile, $fontSizePt, $useTtf);
                    if ($cell['align'] === 'center') {
                        $tx = $cellLeft + (int) round(($cellW - $lineW) / 2);
                    } elseif ($cell['align'] === 'right') {
                        $tx = $cellLeft + $cellW - $cellPadX - $lineW;
                    } else {
                        $tx = $cellLeft + $cellPadX + $cell['indent'];
                    }
                    $tx = max($cellLeft + 6, $tx);

                    if ($useTtf) {
                        $baselineY = $startTextY + ($lIdx * $lineHeight) + (int) round($fontSizePt * 1.15);
                        @imagettftext($im, $fontSizePt, 0, $tx, $baselineY, $ink, $fontFile, $lineStr);
                    } else {
                        $gdFont = $cell['bold'] ? 5 : 4;
                        $asciiSafe = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $lineStr);
                        imagestring($im, $gdFont, $tx, $startTextY + ($lIdx * $lineHeight), $asciiSafe !== false ? $asciiSafe : $lineStr, $ink);
                    }
                }
            }

            $y += $rowH;
        }

        // Three-line scientific open table rules (top 3px, header bottom 2px, bottom 3px; zero vertical lines)
        imagefilledrectangle($im, $outerPad, $outerPad, $outerPad + $tableW, $outerPad + 2, $ruleDark);
        if ($lastHeaderBottomY !== null) {
            imagefilledrectangle($im, $outerPad, $lastHeaderBottomY - 1, $outerPad + $tableW, $lastHeaderBottomY, $ruleDark);
        }
        imagefilledrectangle($im, $outerPad, $y - 2, $outerPad + $tableW, $y, $ruleDark);

        ob_start();
        imagepng($im, null, 6);
        $pngBytes = ob_get_clean();
        imagedestroy($im);

        if (!is_string($pngBytes) || substr($pngBytes, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return null;
        }

        return $pngBytes;
    }

    /**
     * Save and attach the Cover Image into OJS 3.4 / 3.5 Publication > Issue (`coverImage`),
     * always overwriting any previous Cover Image on that publication.
     */
    public static function applyToOjsPublication($submission, $publication, $context, $user, array $coverAsset): array
    {
        $binary = (string) ($coverAsset['binary'] ?? '');
        $mime = (string) ($coverAsset['mime'] ?? 'image/png');
        $ext = (string) ($coverAsset['ext'] ?? 'png');
        $altText = (string) ($coverAsset['alt_text'] ?? '');

        if ($binary === '' || !$submission || !$publication || !$context) {
            return ['ok' => false, 'error' => 'Argumen Cover Image OJS tidak lengkap.'];
        }

        $contextId = (int) $context->getId();
        $submissionId = (int) $submission->getId();
        $publicationId = (int) $publication->getId();
        $userId = ($user && method_exists($user, 'getId')) ? (int) $user->getId() : 0;

        $locales = self::resolvePublicationCoverLocales($submission, $publication, $context);

        // Primary OJS 3.4 / 3.5 native pipeline: TemporaryFileManager + Repo::publication()->edit()
        if ($userId > 0 && class_exists('\PKP\file\TemporaryFileManager')) {
            try {
                $tfm = new \PKP\file\TemporaryFileManager();
                $tempDir = rtrim((string) $tfm->getBasePath(), '/\\');
                if ($tempDir !== '' && (is_dir($tempDir) || @mkdir($tempDir, 0775, true))) {
                    $tempFileDao = DAORegistry::getDAO('TemporaryFileDAO');
                    if ($tempFileDao) {
                        $coverParams = [];
                        foreach ($locales as $loc) {
                            $serverName = uniqid('kisi_cov_', true) . '.' . $ext;
                            $fullTempPath = $tempDir . DIRECTORY_SEPARATOR . $serverName;
                            if (@file_put_contents($fullTempPath, $binary) === false) {
                                continue;
                            }
                            $tf = $tempFileDao->newDataObject();
                            $tf->setUserId($userId);
                            $tf->setServerFileName($serverName);
                            $tf->setFileType($mime);
                            $tf->setFileSize(strlen($binary));
                            $tf->setOriginalFileName('cover_' . $submissionId . '.' . $ext);
                            $tf->setDateUploaded(Core::getCurrentDate());
                            $tempId = (int) $tempFileDao->insertObject($tf);
                            if ($tempId > 0) {
                                $coverParams[$loc] = [
                                    'temporaryFileId' => $tempId,
                                    'altText' => $altText,
                                ];
                            }
                        }

                        if (!empty($coverParams)) {
                            Repo::publication()->edit($publication, ['coverImage' => $coverParams]);
                            return [
                                'ok' => true,
                                'locales' => array_keys($coverParams),
                                'source_label' => (string) ($coverAsset['source_label'] ?? 'Visual'),
                            ];
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Fall through cleanly to direct PublicFileManager persistence below
            }
        }

        // Fallback direct PublicFileManager + DAO update
        if (class_exists('\APP\file\PublicFileManager')) {
            $pfm = new \APP\file\PublicFileManager();
            $existingCovers = (array) $publication->getData('coverImage');
            $now = class_exists('\PKP\core\Core') ? Core::getCurrentDate() : date('Y-m-d H:i:s');
            $updatedCovers = $existingCovers;
            $writtenLocales = [];

            foreach ($locales as $loc) {
                if (!empty($existingCovers[$loc]['uploadName']) && method_exists($pfm, 'removeContextFile')) {
                    @$pfm->removeContextFile($contextId, (string) $existingCovers[$loc]['uploadName']);
                }
                $uploadName = sprintf('submission_%d_%d_coverImage_%s.%s', $submissionId, $publicationId, preg_replace('/[^A-Za-z0-9_-]/', '', $loc), $ext);
                $tmpSrc = tempnam(sys_get_temp_dir(), 'kisi_pfm_');
                if ($tmpSrc !== false && @file_put_contents($tmpSrc, $binary) !== false) {
                    $copied = method_exists($pfm, 'copyContextFile')
                        ? $pfm->copyContextFile($contextId, $tmpSrc, $uploadName)
                        : false;
                    @unlink($tmpSrc);
                    if ($copied) {
                        $updatedCovers[$loc] = [
                            'altText' => $altText,
                            'dateUploaded' => $now,
                            'uploadName' => $uploadName,
                        ];
                        $writtenLocales[] = $loc;
                    }
                }
            }

            if (!empty($writtenLocales)) {
                $publication->setData('coverImage', $updatedCovers);
                if (isset(Repo::publication()->dao) && method_exists(Repo::publication()->dao, 'update')) {
                    Repo::publication()->dao->update($publication);
                }
                return [
                    'ok' => true,
                    'locales' => $writtenLocales,
                    'source_label' => (string) ($coverAsset['source_label'] ?? 'Visual'),
                ];
            }
        }

        return ['ok' => false, 'error' => 'Gagal menulis file Cover Image ke direktori publik jurnal OJS.'];
    }

    private static function resolvePublicationCoverLocales($submission, $publication, $context): array
    {
        $locales = [];
        try {
            if (method_exists($submission, 'getPublicationLanguages') && method_exists($context, 'getSupportedSubmissionMetadataLocales')) {
                $supported = (array) $submission->getPublicationLanguages($context->getSupportedSubmissionMetadataLocales());
                foreach ($supported as $loc) {
                    if (is_string($loc) && trim($loc) !== '') {
                        $locales[] = trim($loc);
                    }
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }

        $pubLocale = trim((string) ($publication->getData('locale') ?: ''));
        if ($pubLocale !== '') {
            $locales[] = $pubLocale;
        }
        if (method_exists($context, 'getPrimaryLocale')) {
            $prim = trim((string) $context->getPrimaryLocale());
            if ($prim !== '') {
                $locales[] = $prim;
            }
        }
        foreach (array_keys((array) $publication->getData('title')) as $tk) {
            if (is_string($tk) && trim($tk) !== '') {
                $locales[] = trim($tk);
            }
        }

        $locales = array_values(array_unique($locales));
        return !empty($locales) ? $locales : ['en'];
    }

    private static function discoverTtfFonts(): array
    {
        $pairs = [
            ['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'],
            ['/usr/share/fonts/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf'],
            ['/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf'],
            ['/usr/share/fonts/liberation-sans/LiberationSans-Regular.ttf', '/usr/share/fonts/liberation-sans/LiberationSans-Bold.ttf'],
            ['/usr/share/fonts/truetype/freefont/FreeSans.ttf', '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf'],
            ['C:\\Windows\\Fonts\\segoeui.ttf', 'C:\\Windows\\Fonts\\segoeuib.ttf'],
            ['C:\\Windows\\Fonts\\arial.ttf', 'C:\\Windows\\Fonts\\arialbd.ttf'],
        ];

        foreach ($pairs as [$reg, $bold]) {
            if (is_file($reg)) {
                return [
                    'regular' => $reg,
                    'bold' => is_file($bold) ? $bold : $reg,
                ];
            }
        }

        return ['regular' => '', 'bold' => ''];
    }

    private static function measureTextWidth(string $text, string $fontFile, float $sizePt, bool $useTtf): int
    {
        if ($text === '') {
            return 0;
        }
        if ($useTtf && $fontFile !== '' && function_exists('imagettfbbox')) {
            $box = @imagettfbbox($sizePt, 0, $fontFile, $text);
            if (is_array($box)) {
                return abs($box[2] - $box[0]);
            }
        }
        return mb_strlen($text, 'UTF-8') * 9;
    }

    private static function wrapTextToWidth(string $text, int $maxWidthPx, string $fontFile, float $sizePt, bool $useTtf): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return [''];
        }
        $words = explode(' ', $text);
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            $trial = ($current === '') ? $word : ($current . ' ' . $word);
            if ($current !== '' && self::measureTextWidth($trial, $fontFile, $sizePt, $useTtf) > $maxWidthPx) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $trial;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        return array_slice($lines, 0, 4);
    }
}

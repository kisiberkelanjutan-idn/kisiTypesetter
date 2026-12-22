<?php
/**
 * @file plugins/generic/kisiTypesetter/classes/PdfGenerator.php
 *
 * Hybrid PDF Generator for Kisi Berkelanjutan Typesetter Studio (OJS 3.5):
 *   1. Priority 1 (when available): Headless LibreOffice conversion directly from the generated
 *      2026 Master Template .docx for pixel-identical Word output.
 *   2. Priority 2 (always available on shared cPanel/CloudLinux hosting): Built-in Pure-PHP
 *      Vector PDF 1.4 Engine styled after the Kisi Berkelanjutan 2026 journal layout
 *      (selectable & indexable vector text, master template logos, 2-column Front-Matter,
 *      Vol 2+/Vol 3+ rules, 3-rule Health Tables, Figures, bold/italic/sup/sub & Symbol math,
 *      Vancouver References, Publisher's Note, and running page footers).
 */

namespace APP\plugins\generic\kisiTypesetter\classes;

require_once __DIR__ . '/DocxParser.php';
require_once __DIR__ . '/HealthTableFormatter.php';
require_once __DIR__ . '/LatinAutoItalicizer.php';
require_once __DIR__ . '/LatinTermFormatter.php';
require_once __DIR__ . '/LanguageAuditor.php';
require_once __DIR__ . '/VancouverFormatter.php';

use ZipArchive;

class PdfGenerator
{
    /** Page geometry matching master_template.docx (12240 x 15840 twips = US Letter 612 x 792 pt) */
    private const PAGE_W = 612.0;
    private const PAGE_H = 792.0;
    private const MARGIN_L = 42.55;
    private const MARGIN_R = 42.55;
    private const MARGIN_T = 54.0;
    private const MARGIN_B = 58.0;

    /** @var array<int, string> Completed page content streams */
    private array $pages = [];

    /** @var array<int, array<int, array{x1:float, y1:float, x2:float, y2:float, uri:string}>> Per-page PDF URI link annotations */
    private array $pageAnnotations = [];

    /** @var int Active 0-based page index */
    private int $currentPage = -1;

    /** @var float Current top-down Y cursor on the active page */
    private float $y = 0.0;

    /** @var array<string, array{name:string, w:int, h:int, colorSpace:string, bpc:int, filter:string, data:string, smask:?string}> */
    private array $images = [];

    /** @var int Image resource counter */
    private int $imgCounter = 0;

    /** @var array<string, string> Extracted master template media blobs */
    private array $templateMedia = [];

    /** @var array<string, mixed> Normalized article metadata */
    private array $articleData = [];

    /** Official SDGs collections link attached to the front-matter SDGs logo */
    private const SDGS_CATALOG_URL = 'https://kisiberkelanjutan.com/index.php/smk/catalog/category/sdgs';

    /**
     * Generate a publication-ready PDF file using the Hybrid engine.
     *
     * @param array  $data               Normalized KisiTypesetter article array
     * @param string $masterTemplatePath Path to resources/master_template.docx
     * @param string $outputPath         Target .pdf file path
     * @param array  $options            Optional: ['docx_path' => string, 'engine' => 'auto'|'libreoffice'|'builtin']
     * @return array{ok:bool, engine:string, pages:int, bytes:int, error:string}
     */
    public static function generate(
        array $data,
        string $masterTemplatePath,
        string $outputPath,
        array $options = []
    ): array {
        $requestedEngine = strtolower(trim((string) ($options['engine'] ?? 'auto')));
        $docxPath = trim((string) ($options['docx_path'] ?? ''));

        // Engine 1: LibreOffice headless (pixel-identical DOCX -> PDF when binary & proc_open are available)
        if ($requestedEngine !== 'builtin' && $docxPath !== '' && is_file($docxPath)) {
            $loRes = self::tryConvertDocxWithLibreOffice($docxPath, $outputPath);
            if (!empty($loRes['ok'])) {
                return $loRes;
            }
            if ($requestedEngine === 'libreoffice') {
                return $loRes;
            }
        }

        // Engine 2: Built-in Pure-PHP Vector PDF 1.4 Generator (zero external binary dependencies)
        try {
            $builder = new self();
            return $builder->buildVectorPdf($data, $masterTemplatePath, $outputPath);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'engine' => 'builtin_pdf',
                'pages' => 0,
                'bytes' => 0,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Check whether LibreOffice (`soffice` / `libreoffice`) and `proc_open` are usable on this host.
     */
    public static function findLibreOfficeBinary(): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
        if (in_array('proc_open', $disabled, true)) {
            return null;
        }

        $candidates = [
            '/usr/bin/soffice',
            '/usr/bin/libreoffice',
            '/usr/local/bin/soffice',
            '/usr/local/bin/libreoffice',
            '/snap/bin/libreoffice',
            '/opt/libreoffice/program/soffice',
        ];
        foreach ($candidates as $path) {
            if (@is_file($path) && @is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Attempt DOCX -> PDF conversion via headless LibreOffice with isolated profile & strict timeout.
     */
    private static function tryConvertDocxWithLibreOffice(string $docxPath, string $outputPath): array
    {
        $binary = self::findLibreOfficeBinary();
        if ($binary === null) {
            return ['ok' => false, 'engine' => 'libreoffice', 'pages' => 0, 'bytes' => 0, 'error' => 'LibreOffice tidak tersedia di server.'];
        }

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kisi_lo_' . uniqid('', true);
        $profileDir = $tmpDir . DIRECTORY_SEPARATOR . 'profile';
        if (!@mkdir($profileDir, 0700, true)) {
            return ['ok' => false, 'engine' => 'libreoffice', 'pages' => 0, 'bytes' => 0, 'error' => 'Gagal membuat direktori kerja sementara LibreOffice.'];
        }

        try {
            $cmd = [
                $binary,
                '--headless',
                '--nologo',
                '--nodefault',
                '--nofirststartwizard',
                '--norestore',
                '-env:UserInstallation=file://' . $profileDir,
                '--convert-to',
                'pdf:writer_pdf_Export',
                '--outdir',
                $tmpDir,
                $docxPath,
            ];

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $env = ['HOME' => $profileDir, 'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'];
            $proc = @proc_open($cmd, $descriptors, $pipes, $tmpDir, $env);
            if (!is_resource($proc)) {
                return ['ok' => false, 'engine' => 'libreoffice', 'pages' => 0, 'bytes' => 0, 'error' => 'Gagal menjalankan proses LibreOffice.'];
            }

            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $deadline = microtime(true) + 45.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($proc);
                if (empty($status['running'])) {
                    break;
                }
                usleep(120000);
            }
            $status = proc_get_status($proc);
            if (!empty($status['running'])) {
                @proc_terminate($proc);
                fclose($pipes[1]);
                fclose($pipes[2]);
                @proc_close($proc);
                return ['ok' => false, 'engine' => 'libreoffice', 'pages' => 0, 'bytes' => 0, 'error' => 'Timeout konversi LibreOffice.'];
            }

            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            $baseName = pathinfo($docxPath, PATHINFO_FILENAME) . '.pdf';
            $producedPdf = $tmpDir . DIRECTORY_SEPARATOR . $baseName;
            if ($exitCode !== 0 || !is_file($producedPdf)) {
                return ['ok' => false, 'engine' => 'libreoffice', 'pages' => 0, 'bytes' => 0, 'error' => 'LibreOffice tidak menghasilkan file PDF (exit ' . $exitCode . ').'];
            }

            $raw = (string) @file_get_contents($producedPdf);
            if (strlen($raw) < 512 || strncmp($raw, '%PDF-', 5) !== 0) {
                return ['ok' => false, 'engine' => 'libreoffice', 'pages' => 0, 'bytes' => 0, 'error' => 'Output LibreOffice bukan PDF valid.'];
            }

            if (@file_put_contents($outputPath, $raw) === false) {
                return ['ok' => false, 'engine' => 'libreoffice', 'pages' => 0, 'bytes' => 0, 'error' => 'Gagal menulis file PDF tujuan.'];
            }

            $pageCount = max(1, (int) preg_match_all('/\/Type\s*\/Page\b(?!s)/', $raw));
            return [
                'ok' => true,
                'engine' => 'libreoffice',
                'pages' => $pageCount,
                'bytes' => strlen($raw),
                'error' => '',
            ];
        } finally {
            self::removeDirRecursive($tmpDir);
        }
    }

    private static function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $p = $dir . DIRECTORY_SEPARATOR . $item;
                if (is_dir($p)) {
                    self::removeDirRecursive($p);
                } else {
                    @unlink($p);
                }
            }
        }
        @rmdir($dir);
    }

    // =========================================================================
    // Built-In Pure-PHP Vector PDF 1.4 Engine (Kisi Berkelanjutan 2026 Layout)
    // =========================================================================

    private function buildVectorPdf(array $data, string $masterTemplatePath, string $outputPath): array
    {
        $data = LanguageAuditor::normalizeArticleParagraphSpaces($data);
        $data = LatinAutoItalicizer::formatArticle($data);
        LatinTermFormatter::setEnglishItalics(!LanguageAuditor::isEnglishOnlyArticle($data));

        $this->articleData = $data;
        $this->pages = [];
        $this->pageAnnotations = [];
        $this->currentPage = -1;
        $this->images = [];
        $this->imgCounter = 0;
        $this->templateMedia = self::extractMasterTemplateMedia($masterTemplatePath);

        $this->addPage();
        $this->renderFirstPageHeader();
        $this->renderFrontMatterSection();
        $this->renderMainBodySections();
        $this->renderReferencesSection();
        $this->renderPublishersNoteAndRetypesetBox();
        $this->stampFootersOnAllPages();

        $pdfBinary = $this->assemblePdfBinary();
        if (@file_put_contents($outputPath, $pdfBinary) === false) {
            throw new \RuntimeException('Gagal menyimpan file PDF hasil render ke disk.');
        }

        return [
            'ok' => true,
            'engine' => 'builtin_pdf',
            'pages' => count($this->pages),
            'bytes' => strlen($pdfBinary),
            'error' => '',
        ];
    }

    private static function extractMasterTemplateMedia(string $masterTemplatePath): array
    {
        $out = [];
        if ($masterTemplatePath === '' || !is_file($masterTemplatePath) || !class_exists('ZipArchive')) {
            return $out;
        }
        $zip = new ZipArchive();
        if ($zip->open($masterTemplatePath) !== true) {
            return $out;
        }
        foreach (['image1.png', 'image2.png', 'image3.png', 'image4.png'] as $name) {
            $entry = DocxParser::resolveZipEntryName($zip, 'word/media/' . $name);
            $bin = $zip->getFromName($entry);
            if (is_string($bin) && $bin !== '') {
                $out[$name] = $bin;
            }
        }
        $zip->close();
        return $out;
    }

    // -------------------------------------------------------------------------
    // Page & Low-Level Vector Drawing Primitives
    // -------------------------------------------------------------------------

    private function addPage(): void
    {
        $this->pages[] = '';
        $this->currentPage = count($this->pages) - 1;
        $this->pageAnnotations[$this->currentPage] = [];
        $this->y = self::MARGIN_T;
    }

    private function addLinkAnnotation(
        float $x1,
        float $pdfYBottom,
        float $x2,
        float $pdfYTop,
        string $uri,
        ?int $pageIndex = null
    ): void {
        $cleanUri = trim($uri);
        if ($cleanUri === '' || !preg_match('#^(?:https?://|mailto:)#i', $cleanUri)) {
            return;
        }
        if ($x2 <= $x1 || $pdfYTop <= $pdfYBottom) {
            return;
        }
        $idx = $pageIndex ?? $this->currentPage;
        if ($idx < 0) {
            return;
        }
        if (!isset($this->pageAnnotations[$idx])) {
            $this->pageAnnotations[$idx] = [];
        }
        // Merge contiguous fragments on the same visual line targeting the identical URI
        $count = count($this->pageAnnotations[$idx]);
        if ($count > 0) {
            $prev = &$this->pageAnnotations[$idx][$count - 1];
            if (
                $prev['uri'] === $cleanUri
                && abs($prev['y1'] - $pdfYBottom) < 1.5
                && abs($prev['y2'] - $pdfYTop) < 1.5
                && $x1 >= ($prev['x2'] - 1.0)
                && $x1 <= ($prev['x2'] + 4.0)
            ) {
                $prev['x2'] = max($prev['x2'], $x2);
                return;
            }
        }
        $this->pageAnnotations[$idx][] = [
            'x1' => $x1,
            'y1' => $pdfYBottom,
            'x2' => $x2,
            'y2' => $pdfYTop,
            'uri' => $cleanUri,
        ];
    }

    private function contentWidth(): float
    {
        return self::PAGE_W - self::MARGIN_L - self::MARGIN_R;
    }

    private function maxY(): float
    {
        return self::PAGE_H - self::MARGIN_B;
    }

    private function ensureSpace(float $neededHeight): void
    {
        if (($this->y + $neededHeight) > $this->maxY()) {
            $this->addPage();
        }
    }

    private function appendStream(string $cmd, ?int $pageIndex = null): void
    {
        $idx = $pageIndex ?? $this->currentPage;
        if ($idx < 0) {
            $this->addPage();
            $idx = $this->currentPage;
        }
        $this->pages[$idx] .= $cmd . "\n";
    }

    private function pdfY(float $topY): float
    {
        return self::PAGE_H - $topY;
    }

    private function drawRect(float $x, float $y, float $w, float $h, ?array $fillRgb = null, ?array $strokeRgb = null, float $lineWidth = 0.6, ?int $pageIndex = null): void
    {
        $cmds = ['q'];
        $op = '';
        if ($fillRgb !== null) {
            $cmds[] = sprintf('%.3f %.3f %.3f rg', $fillRgb[0], $fillRgb[1], $fillRgb[2]);
            $op = 'f';
        }
        if ($strokeRgb !== null) {
            $cmds[] = sprintf('%.3f %.3f %.3f RG %.2f w', $strokeRgb[0], $strokeRgb[1], $strokeRgb[2], $lineWidth);
            $op = ($op === 'f') ? 'B' : 'S';
        }
        if ($op === '') {
            return;
        }
        $py = $this->pdfY($y + $h);
        $cmds[] = sprintf('%.2f %.2f %.2f %.2f re %s', $x, $py, $w, $h, $op);
        $cmds[] = 'Q';
        $this->appendStream(implode("\n", $cmds), $pageIndex);
    }

    private function drawLine(float $x1, float $y1, float $x2, float $y2, array $rgb = [0.043, 0.122, 0.200], float $lineWidth = 0.75, ?int $pageIndex = null): void
    {
        $cmd = sprintf(
            "q %.3f %.3f %.3f RG %.2f w %.2f %.2f m %.2f %.2f l S Q",
            $rgb[0],
            $rgb[1],
            $rgb[2],
            $lineWidth,
            $x1,
            $this->pdfY($y1),
            $x2,
            $this->pdfY($y2)
        );
        $this->appendStream($cmd, $pageIndex);
    }

    private function drawImage(string $imgKey, float $x, float $y, float $w, float $h, ?int $pageIndex = null): void
    {
        if (!isset($this->images[$imgKey])) {
            return;
        }
        $name = $this->images[$imgKey]['name'];
        $py = $this->pdfY($y + $h);
        $cmd = sprintf("q %.2f 0 0 %.2f %.2f %.2f cm /%s Do Q", $w, $h, $x, $py, $name);
        $this->appendStream($cmd, $pageIndex);
    }

    private function registerImageBinary(string $cacheKey, string $binary, string $mime = ''): ?string
    {
        if (isset($this->images[$cacheKey])) {
            return $cacheKey;
        }
        if ($binary === '') {
            return null;
        }

        // Fast native JPEG embed
        if (substr($binary, 0, 2) === "\xFF\xD8" && function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($binary);
            if (is_array($info) && !empty($info[0]) && !empty($info[1])) {
                $channels = (int) ($info['channels'] ?? 3);
                $cs = $channels === 1 ? '/DeviceGray' : ($channels === 4 ? '/DeviceCMYK' : '/DeviceRGB');
                $name = 'Im' . (++$this->imgCounter);
                $this->images[$cacheKey] = [
                    'name' => $name,
                    'w' => (int) $info[0],
                    'h' => (int) $info[1],
                    'colorSpace' => $cs,
                    'bpc' => (int) ($info['bits'] ?? 8),
                    'filter' => '/DCTDecode',
                    'data' => $binary,
                    'smask' => null,
                ];
                return $cacheKey;
            }
        }

        // PNG / GIF / BMP via GD -> FlateDecode RGB (+ optional 8-bit SMask for alpha transparency)
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $im = @imagecreatefromstring($binary);
        if (!$im) {
            return null;
        }

        $w = imagesx($im);
        $h = imagesy($im);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($im);
            return null;
        }

        // Cap raster resolution for embedded figures so PDF stays compact & fast
        $maxDim = 1400;
        if ($w > $maxDim || $h > $maxDim) {
            $scale = min($maxDim / $w, $maxDim / $h);
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $resized = imagecreatetruecolor($nw, $nh);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $transparent = imagecolorallocatealpha($resized, 255, 255, 255, 127);
            imagefilledrectangle($resized, 0, 0, $nw, $nh, $transparent);
            imagecopyresampled($resized, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($im);
            $im = $resized;
            $w = $nw;
            $h = $nh;
        }

        // Composite onto white background (cleanly avoids dark fringe on PDF viewers & keeps file small)
        $canvas = imagecreatetruecolor($w, $h);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $w, $h, $white);
        imagealphablending($canvas, true);
        imagecopy($canvas, $im, 0, 0, 0, 0, $w, $h);
        imagedestroy($im);

        // Encode as high-quality JPEG (compact, crisp, fast) for photos/diagrams or FlateDecode RGB for small icons
        if ($w * $h > 90000 && function_exists('imagejpeg')) {
            ob_start();
            imagejpeg($canvas, null, 90);
            $jpegData = (string) ob_get_clean();
            imagedestroy($canvas);
            if ($jpegData !== '') {
                $name = 'Im' . (++$this->imgCounter);
                $this->images[$cacheKey] = [
                    'name' => $name,
                    'w' => $w,
                    'h' => $h,
                    'colorSpace' => '/DeviceRGB',
                    'bpc' => 8,
                    'filter' => '/DCTDecode',
                    'data' => $jpegData,
                    'smask' => null,
                ];
                return $cacheKey;
            }
            return null;
        }

        $rgb = '';
        for ($py = 0; $py < $h; $py++) {
            for ($px = 0; $px < $w; $px++) {
                $c = imagecolorat($canvas, $px, $py);
                $rgb .= chr(($c >> 16) & 0xFF) . chr(($c >> 8) & 0xFF) . chr($c & 0xFF);
            }
        }
        imagedestroy($canvas);

        $compressed = function_exists('gzcompress') ? (string) gzcompress($rgb, 6) : $rgb;
        $name = 'Im' . (++$this->imgCounter);
        $this->images[$cacheKey] = [
            'name' => $name,
            'w' => $w,
            'h' => $h,
            'colorSpace' => '/DeviceRGB',
            'bpc' => 8,
            'filter' => function_exists('gzcompress') ? '/FlateDecode' : '',
            'data' => $compressed,
            'smask' => null,
        ];
        return $cacheKey;
    }

    // -------------------------------------------------------------------------
    // Document Sections (2026 Kisi Berkelanjutan Layout)
    // -------------------------------------------------------------------------

    private function renderFirstPageHeader(): void
    {
        $x = self::MARGIN_L;
        $w = $this->contentWidth();
        $topY = 26.0;

        $logoKey = null;
        if (!empty($this->templateMedia['image3.png'])) {
            $logoKey = $this->registerImageBinary('tpl_logo', $this->templateMedia['image3.png'], 'image/png');
        } elseif (!empty($this->templateMedia['image4.png'])) {
            $logoKey = $this->registerImageBinary('tpl_logo', $this->templateMedia['image4.png'], 'image/png');
        }

        $textX = $x;
        if ($logoKey !== null) {
            $this->drawImage($logoKey, $x, $topY, 26.0, 26.0);
            $textX = $x + 33.0;
        }

        $journalTitle = trim((string) ($this->articleData['journal_title'] ?? 'Kisi Berkelanjutan: Sains Medis dan Kesehatan'));
        if ($journalTitle === '') {
            $journalTitle = 'Kisi Berkelanjutan: Sains Medis dan Kesehatan';
        }
        $eissn = trim((string) ($this->articleData['eissn'] ?? '3062-9063'));

        $this->drawSingleLineRuns(
            [['text' => $journalTitle, 'b' => true, 'i' => false, 'sup' => false, 'sub' => false]],
            $textX,
            $topY + 11.0,
            11.0,
            [0.043, 0.122, 0.200]
        );
        $subHeader = ($eissn !== '' ? ('E-ISSN: ' . $eissn . '  |  ') : '') . 'Open Access  |  Peer-Reviewed Journal';
        $this->drawSingleLineRuns(
            [['text' => $subHeader, 'b' => false, 'i' => false, 'sup' => false, 'sub' => false]],
            $textX,
            $topY + 22.5,
            8.0,
            [0.35, 0.42, 0.50]
        );

        // Two-tone accent rule (Kisi Navy + Coral/Teal)
        $lineY = $topY + 31.0;
        $this->drawLine($x, $lineY, $x + 158.0, $lineY, [0.914, 0.416, 0.275], 1.6);
        $this->drawLine($x + 160.0, $lineY, $x + $w, $lineY, [0.043, 0.122, 0.200], 1.1);

        $this->y = $lineY + 12.0;
    }

    private function renderFrontMatterSection(): void
    {
        $data = $this->articleData;
        $startPage = $this->currentPage;
        $startY = $this->y;

        $sidebarX = self::MARGIN_L;
        $sidebarW = 158.0;
        $gutter = 14.0;
        $mainX = $sidebarX + $sidebarW + $gutter;
        $mainW = $this->contentWidth() - $sidebarW - $gutter;

        // --- A. Left Sidebar Metadata (rendered on page 1) ---
        $sideY = $startY;
        $sdgLogo = !empty($this->templateMedia['image1.png'])
            ? $this->registerImageBinary('tpl_sdg', $this->templateMedia['image1.png'], 'image/png')
            : null;
        $oaIcon = !empty($this->templateMedia['image2.png'])
            ? $this->registerImageBinary('tpl_oa', $this->templateMedia['image2.png'], 'image/png')
            : null;

        if ($sdgLogo !== null || $oaIcon !== null) {
            $rowTop = $sideY;
            if ($sdgLogo !== null) {
                $this->drawImage($sdgLogo, $sidebarX, $rowTop, 42.0, 42.0, $startPage);
                $sdgsUrl = trim((string) ($data['sdgs_catalog_url'] ?? self::SDGS_CATALOG_URL));
                if ($sdgsUrl === '' || !preg_match('#^https?://#i', $sdgsUrl)) {
                    $sdgsUrl = self::SDGS_CATALOG_URL;
                }
                $this->addLinkAnnotation(
                    $sidebarX,
                    $this->pdfY($rowTop + 42.0),
                    $sidebarX + 42.0,
                    $this->pdfY($rowTop),
                    $sdgsUrl,
                    $startPage
                );
            }
            if ($oaIcon !== null) {
                $oaX = $sdgLogo !== null ? ($sidebarX + 48.0) : $sidebarX;
                $this->drawImage($oaIcon, $oaX, $rowTop + 8.0, 22.0, 22.0, $startPage);
                $this->drawSingleLineRuns(
                    [['text' => 'OPEN ACCESS', 'b' => true, 'i' => false, 'sup' => false, 'sub' => false]],
                    $oaX + 26.0,
                    $rowTop + 22.0,
                    7.5,
                    [0.914, 0.416, 0.275],
                    $startPage
                );
            }
            $sideY = $rowTop + 48.0;
        }

        $isVol3Plus = LanguageAuditor::isVolume3Plus($data['volume'] ?? '1');
        $isVol2Plus = LanguageAuditor::isVolume2Plus($data['volume'] ?? '1');
        $citation = trim((string) ($data['citation'] ?? ''));
        $doi = trim((string) ($data['doi'] ?? ''));
        $reviewEditor = trim((string) ($data['review_editor'] ?? ''));
        $receivedDate = trim((string) ($data['received_date'] ?? ''));
        $acceptedDate = trim((string) ($data['accepted_date'] ?? ''));
        $publishedDate = trim((string) ($data['published_date'] ?? ''));
        $copyrightYear = trim((string) ($data['copyright_year'] ?? date('Y')));
        $firstAuthorLast = self::extractFirstAuthorLastName((array) ($data['authors'] ?? []));
        $funding = trim((string) ($data['funding'] ?? ($isVol3Plus ? 'None' : 'none')));
        if ($isVol3Plus && strcasecmp($funding, 'none') === 0) {
            $funding = 'None';
        }
        $competing = trim((string) ($data['competing_interests'] ?? 'The authors have declared that no competing interests exist.'));
        $contributorRoles = trim((string) ($data['contributor_roles'] ?? ''));
        if ($isVol3Plus && $contributorRoles === '') {
            $contributorRoles = LanguageAuditor::buildDefaultContributorRoles((array) ($data['authors'] ?? []));
        }

        $sidebarItems = [];
        if ($citation !== '') {
            $sidebarItems[] = ['label' => 'Citation:', 'html' => self::escInline($citation)];
        }
        if ($doi !== '') {
            $doiHref = preg_match('#^https?://#i', $doi) ? $doi : ('https://doi.org/' . ltrim($doi, '/'));
            $sidebarItems[] = [
                'label' => 'Digital Object Identifier:',
                'html' => '<a href="' . self::escInline($doiHref) . '">' . self::escInline($doi) . '</a>',
            ];
        }
        if ($reviewEditor !== '') {
            $sidebarItems[] = ['label' => 'Review Editor:', 'html' => self::escInline($reviewEditor)];
        }
        if ($isVol3Plus && $receivedDate !== '') {
            $sidebarItems[] = ['label' => 'Received:', 'html' => self::escInline($receivedDate)];
        }
        if ($isVol3Plus && $acceptedDate !== '') {
            $sidebarItems[] = ['label' => 'Accepted:', 'html' => self::escInline($acceptedDate)];
        }
        if ($publishedDate !== '') {
            $sidebarItems[] = ['label' => 'Published:', 'html' => self::escInline($publishedDate)];
        }
        $copyrightHtml = '<b>Copyright:</b> ' . self::escInline('© ' . $copyrightYear . ' ' . $firstAuthorLast
            . ' et al. This is an open access article distributed under the terms of the ')
            . '<a href="https://creativecommons.org/licenses/by-sa/4.0/">Creative Commons Attribution-ShareAlike 4.0 International License (CC BY-SA 4.0)</a>.';
        $sidebarItems[] = ['label' => '', 'html' => $copyrightHtml];
        $sidebarItems[] = ['label' => 'Funding:', 'html' => self::escInline($funding)];
        $sidebarItems[] = ['label' => 'Competing interests:', 'html' => self::escInline($competing)];
        if ($isVol3Plus && $contributorRoles !== '') {
            $sidebarItems[] = ['label' => "Contributor\u{2019}s Roles:", 'html' => self::escInline($contributorRoles)];
        }

        foreach ($sidebarItems as $item) {
            $html = ($item['label'] !== '' ? ('<b>' . self::escInline($item['label']) . '</b> ') : '')
                . (string) $item['html'];
            $sideY = $this->renderRichParagraphInBox(
                $html,
                $sidebarX,
                $sideY,
                $sidebarW,
                7.6,
                10.2,
                'left',
                [0.20, 0.25, 0.32],
                $startPage
            );
            $sideY += 4.2;
        }

        // --- B. Right Main Front Column (Article Type, Titles, Authors, Affiliations, Abstract ID / No-Abstract SDGs) ---
        $this->currentPage = $startPage;
        $this->y = $startY;

        $articleType = LanguageAuditor::resolveDisplayArticleTypeLabel((string) ($data['article_type'] ?? 'ORIGINAL ARTICLE'));
        $this->y = $this->renderFlowParagraph(
            '<b>' . self::escInline($articleType) . '</b>',
            $mainX,
            $mainW,
            9.2,
            12.5,
            'left',
            [0.059, 0.463, 0.431]
        );
        $this->y += 3.0;

        $isEnglishOnly = LanguageAuditor::isEnglishOnlyArticle($data);
        $titleId = trim((string) ($data['title_id'] ?? ''));
        $titleEn = trim((string) ($data['title_en'] ?? ''));
        if ($titleId === '' && $titleEn !== '') {
            $this->y = $this->renderFlowParagraph('<b>' . $titleEn . '</b>', $mainX, $mainW, 13.5, 17.5, 'left', [0.043, 0.122, 0.200]);
            $this->y += 5.0;
        } else {
            if ($titleId !== '') {
                $this->y = $this->renderFlowParagraph('<b>' . $titleId . '</b>', $mainX, $mainW, 13.5, 17.5, 'left', [0.043, 0.122, 0.200]);
                $this->y += 4.0;
            }
            if ($titleEn !== '') {
                $this->y = $this->renderFlowParagraph('<i>' . $titleEn . '</i>', $mainX, $mainW, 12.0, 16.0, 'left', [0.18, 0.24, 0.32]);
                $this->y += 5.0;
            }
        }

        // Authors with superscript affiliation indices
        $authors = (array) ($data['authors'] ?? []);
        if (empty($authors)) {
            $authors = [['name' => 'Penulis', 'affiliation' => 'Indonesia', 'email' => '', 'is_corresponding' => true]];
        }
        $uniqueAffs = [];
        $authorParts = [];
        foreach ($authors as $idx => $a) {
            $aName = trim((string) ($a['name'] ?? ''));
            $aff = trim((string) ($a['affiliation'] ?? ''));
            if ($aff === '') {
                $aff = 'Indonesia';
            }
            $affIdx = array_search($aff, $uniqueAffs, true);
            if ($affIdx === false) {
                $uniqueAffs[] = $aff;
                $affIdx = count($uniqueAffs) - 1;
            }
            $corrMark = !empty($a['is_corresponding']) ? '*' : '';
            $authorParts[] = self::escInline($aName) . '<sup>' . ($affIdx + 1) . '</sup>' . $corrMark;
        }
        $this->y = $this->renderFlowParagraph(implode(', ', $authorParts), $mainX, $mainW, 10.0, 13.5, 'left', [0.08, 0.11, 0.16]);
        $this->y += 3.0;

        foreach ($uniqueAffs as $aIdx => $affText) {
            $this->y = $this->renderFlowParagraph(
                '<sup>' . ($aIdx + 1) . '</sup> ' . self::escInline($affText),
                $mainX,
                $mainW,
                8.8,
                12.0,
                'left',
                [0.25, 0.30, 0.38]
            );
        }

        $corrName = trim((string) ($data['corresponding_name'] ?? ''));
        $corrEmail = trim((string) ($data['corresponding_email'] ?? ''));
        if ($corrName === '' && !empty($authors)) {
            foreach ($authors as $a) {
                if (!empty($a['is_corresponding'])) {
                    $corrName = trim((string) ($a['name'] ?? ''));
                    $corrEmail = trim((string) ($a['email'] ?? ''));
                    break;
                }
            }
            if ($corrName === '') {
                $corrName = trim((string) ($authors[0]['name'] ?? ''));
                $corrEmail = trim((string) ($authors[0]['email'] ?? ''));
            }
        }
        if ($corrName !== '') {
            $corrPrefix = $isEnglishOnly ? '* Corresponding author: ' : '* Penulis koresponden: ';
            $corrLine = $corrPrefix . $corrName . ($corrEmail !== '' ? (' (' . $corrEmail . ')') : '');
            $this->y += 2.5;
            $this->y = $this->renderFlowParagraph('<i>' . self::escInline($corrLine) . '</i>', $mainX, $mainW, 8.8, 12.0, 'left', [0.22, 0.27, 0.34]);
        }
        $this->y += 8.0;

        $kwId = rtrim(trim((string) ($data['keywords_id'] ?? '')), '.');
        $sdgsId = trim((string) ($data['sdgs_id'] ?? ''));
        $kwEn = rtrim(trim((string) ($data['keywords_en'] ?? '')), '.');
        $sdgsEn = trim((string) ($data['sdgs_en'] ?? ''));
        $isNoAbstract = LanguageAuditor::isNoAbstractArticleType((string) ($data['article_type'] ?? ''));

        if ($isNoAbstract) {
            if ($sdgsId !== '') {
                $this->y = $this->renderFlowParagraph('<b>Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)</b>', $mainX, $mainW, 9.2, 12.5, 'left', [0.043, 0.122, 0.200]);
                $this->y = $this->renderFlowParagraph($sdgsId, $mainX, $mainW, 9.2, 12.8, 'justify', [0.12, 0.16, 0.22]);
                $this->y += 4.0;
            }
            if ($kwId !== '') {
                $this->y = $this->renderFlowParagraph('<b>Kata Kunci:</b> ' . $kwId . '.', $mainX, $mainW, 9.2, 12.8, 'justify', [0.12, 0.16, 0.22]);
                $this->y += 5.0;
            }
            if ($sdgsEn !== '') {
                $this->y = $this->renderFlowParagraph('<b><i>Contribution to Sustainable Development Goals (SDGs)</i></b>', $mainX, $mainW, 9.2, 12.5, 'left', [0.043, 0.122, 0.200]);
                $this->y = $this->renderFlowParagraph('<i>' . $sdgsEn . '</i>', $mainX, $mainW, 9.2, 12.8, 'justify', [0.15, 0.20, 0.27]);
                $this->y += 4.0;
            }
            if ($kwEn !== '') {
                $this->y = $this->renderFlowParagraph('<b><i>Keywords:</i></b> <i>' . $kwEn . '.</i>', $mainX, $mainW, 9.2, 12.8, 'justify', [0.15, 0.20, 0.27]);
            }
        } else {
            // Indonesian Structured Abstract inside right column (matching master_template.docx Row 7 Cell 1)
            $abLabels = LanguageAuditor::getAbstractSectionLabels((string) ($data['article_type'] ?? 'ORIGINAL ARTICLE'));
            $pmId = trim((string) ($data['abstract_id']['pendahuluan_metode'] ?? ''));
            $hasilId = trim((string) ($data['abstract_id']['hasil'] ?? ''));
            $kesId = trim((string) ($data['abstract_id']['kesimpulan_saran'] ?? ''));
            $hasIdAbs = ($pmId !== '' || $hasilId !== '' || $kesId !== '' || $kwId !== '');

            if ($hasIdAbs) {
                $this->drawLine($mainX, $this->y, $mainX + $mainW, $this->y, [0.80, 0.84, 0.89], 0.6);
                $this->y += 6.0;
                $this->y = $this->renderFlowParagraph('<b>ABSTRAK</b>', $mainX, $mainW, 9.8, 13.0, 'left', [0.043, 0.122, 0.200]);
                $this->y += 2.0;

                if ($pmId !== '') {
                    $this->y = $this->renderFlowParagraph('<b>' . self::escInline($abLabels['id']['pendahuluan_metode']) . '</b>', $mainX, $mainW, 9.0, 12.2, 'left', [0.08, 0.11, 0.16]);
                    $this->y = $this->renderFlowParagraph($pmId, $mainX, $mainW, 9.0, 12.5, 'justify', [0.12, 0.16, 0.22]);
                    $this->y += 3.5;
                }
                if ($hasilId !== '') {
                    $this->y = $this->renderFlowParagraph('<b>' . self::escInline($abLabels['id']['hasil']) . '</b>', $mainX, $mainW, 9.0, 12.2, 'left', [0.08, 0.11, 0.16]);
                    $this->y = $this->renderFlowParagraph($hasilId, $mainX, $mainW, 9.0, 12.5, 'justify', [0.12, 0.16, 0.22]);
                    $this->y += 3.5;
                }
                if ($kesId !== '') {
                    $this->y = $this->renderFlowParagraph('<b>' . self::escInline($abLabels['id']['kesimpulan_saran']) . '</b>', $mainX, $mainW, 9.0, 12.2, 'left', [0.08, 0.11, 0.16]);
                    $this->y = $this->renderFlowParagraph($kesId, $mainX, $mainW, 9.0, 12.5, 'justify', [0.12, 0.16, 0.22]);
                    $this->y += 3.5;
                }
                if ($kwId !== '') {
                    $this->y = $this->renderFlowParagraph('<b>Kata Kunci:</b> ' . $kwId . '.', $mainX, $mainW, 9.0, 12.5, 'justify', [0.12, 0.16, 0.22]);
                    $this->y += 4.0;
                }
            }
        }

        // Draw subtle vertical divider between sidebar and right column on page 1
        $dividerBottom = ($this->currentPage === $startPage) ? max($sideY, $this->y) : min($this->maxY(), max($sideY, $startY + 200.0));
        $this->drawLine($sidebarX + $sidebarW + ($gutter / 2.0), $startY, $sidebarX + $sidebarW + ($gutter / 2.0), $dividerBottom, [0.85, 0.88, 0.91], 0.5, $startPage);

        // Synchronize full-width cursor below whichever column ended lower
        if ($this->currentPage === $startPage) {
            $this->y = max($sideY, $this->y) + 8.0;
        } else {
            $this->y += 8.0;
        }

        if ($isNoAbstract) {
            $this->drawLine(self::MARGIN_L, $this->y, self::MARGIN_L + $this->contentWidth(), $this->y, [0.043, 0.122, 0.200], 0.8);
            $this->y += 12.0;
            return;
        }

        // --- C. Full-Width Vol 2+ Shaded Indonesian SDGs Block (#E8E8E8) ---
        $fullX = self::MARGIN_L;
        $fullW = $this->contentWidth();
        if ($isVol2Plus && $sdgsId !== '') {
            $this->renderShadedFullWidthBox([
                ['html' => '<b>Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)</b>', 'size' => 9.2, 'lh' => 12.5, 'align' => 'left', 'gap' => 2.0],
                ['html' => $sdgsId, 'size' => 9.2, 'lh' => 12.8, 'align' => 'justify', 'gap' => 0.0],
            ], $fullX, $fullW, [0.91, 0.91, 0.91]);
            $this->y += 6.0;
        }

        // --- D. Full-Width English Structured Abstract Block (#F3F5F8) ---
        $abLabels = LanguageAuditor::getAbstractSectionLabels((string) ($data['article_type'] ?? 'ORIGINAL ARTICLE'));
        $imEn = trim((string) ($data['abstract_en']['intro_methods'] ?? ''));
        $resEn = trim((string) ($data['abstract_en']['results'] ?? ''));
        $concEn = trim((string) ($data['abstract_en']['conclusions_recommendations'] ?? ''));
        if ($imEn !== '' || $resEn !== '' || $concEn !== '' || $kwEn !== '' || ($isVol2Plus && $sdgsEn !== '')) {
            $enItems = [
                ['html' => '<b><i>ABSTRACT</i></b>', 'size' => 9.8, 'lh' => 13.0, 'align' => 'left', 'gap' => 3.5],
            ];
            if ($imEn !== '') {
                $enItems[] = ['html' => '<b><i>' . self::escInline($abLabels['en']['intro_methods']) . '</i></b>', 'size' => 9.0, 'lh' => 12.2, 'align' => 'left', 'gap' => 1.0];
                $enItems[] = ['html' => '<i>' . $imEn . '</i>', 'size' => 9.0, 'lh' => 12.6, 'align' => 'justify', 'gap' => 3.5];
            }
            if ($resEn !== '') {
                $enItems[] = ['html' => '<b><i>' . self::escInline($abLabels['en']['results']) . '</i></b>', 'size' => 9.0, 'lh' => 12.2, 'align' => 'left', 'gap' => 1.0];
                $enItems[] = ['html' => '<i>' . $resEn . '</i>', 'size' => 9.0, 'lh' => 12.6, 'align' => 'justify', 'gap' => 3.5];
            }
            if ($concEn !== '') {
                $enItems[] = ['html' => '<b><i>' . self::escInline($abLabels['en']['conclusions_recommendations']) . '</i></b>', 'size' => 9.0, 'lh' => 12.2, 'align' => 'left', 'gap' => 1.0];
                $enItems[] = ['html' => '<i>' . $concEn . '</i>', 'size' => 9.0, 'lh' => 12.6, 'align' => 'justify', 'gap' => 3.5];
            }
            if ($kwEn !== '') {
                $enItems[] = ['html' => '<b><i>Keywords:</i></b> <i>' . $kwEn . '.</i>', 'size' => 9.0, 'lh' => 12.6, 'align' => 'justify', 'gap' => ($isVol2Plus && $sdgsEn !== '') ? 3.5 : 0.0];
            }
            if ($isVol2Plus && $sdgsEn !== '') {
                $enItems[] = ['html' => '<b><i>Contribution to Sustainable Development Goals (SDGs)</i></b>', 'size' => 9.0, 'lh' => 12.2, 'align' => 'left', 'gap' => 1.0];
                $enItems[] = ['html' => '<i>' . $sdgsEn . '</i>', 'size' => 9.0, 'lh' => 12.6, 'align' => 'justify', 'gap' => 0.0];
            }
            $this->renderShadedFullWidthBox($enItems, $fullX, $fullW, [0.953, 0.961, 0.973]);
            $this->y += 10.0;
        }
    }

    private function renderShadedFullWidthBox(array $items, float $x, float $w, array $bgRgb): void
    {
        $padX = 9.0;
        $padY = 7.0;
        $innerW = $w - ($padX * 2.0);

        // Pre-measure total height so we can paint one crisp shaded box (or split across pages gracefully)
        $totalH = $padY * 2.0;
        $wrappedItems = [];
        foreach ($items as $it) {
            $runs = self::parseInlineRuns((string) $it['html']);
            $lines = $this->wrapRuns($runs, $innerW, (float) $it['size']);
            $itemH = count($lines) * (float) $it['lh'] + (float) ($it['gap'] ?? 0.0);
            $totalH += $itemH;
            $wrappedItems[] = ['lines' => $lines, 'item' => $it];
        }

        if ($totalH <= ($this->maxY() - self::MARGIN_T)) {
            $this->ensureSpace($totalH);
            $boxTop = $this->y;
            $this->drawRect($x, $boxTop, $w, $totalH, $bgRgb, [0.85, 0.87, 0.90], 0.45);
            $curY = $boxTop + $padY;
            foreach ($wrappedItems as $wi) {
                $it = $wi['item'];
                $lines = $wi['lines'];
                $lastIdx = count($lines) - 1;
                foreach ($lines as $li => $lineRuns) {
                    $align = ($it['align'] === 'justify' && $li === $lastIdx) ? 'left' : $it['align'];
                    $this->drawWrappedLine($lineRuns, $x + $padX, $curY + (float) $it['size'] * 0.82, $innerW, (float) $it['size'], $align, [0.10, 0.14, 0.20]);
                    $curY += (float) $it['lh'];
                }
                $curY += (float) ($it['gap'] ?? 0.0);
            }
            $this->y = $boxTop + $totalH;
            return;
        }

        // Tall shaded block spanning >1 page: flow line-by-line with shaded strip behind each line
        $this->ensureSpace(32.0);
        $this->y += 4.0;
        foreach ($wrappedItems as $wi) {
            $it = $wi['item'];
            $lines = $wi['lines'];
            $lastIdx = count($lines) - 1;
            foreach ($lines as $li => $lineRuns) {
                $lh = (float) $it['lh'];
                $this->ensureSpace($lh + 2.0);
                $this->drawRect($x, $this->y - 1.5, $w, $lh + 2.5, $bgRgb, null);
                $align = ($it['align'] === 'justify' && $li === $lastIdx) ? 'left' : $it['align'];
                $this->drawWrappedLine($lineRuns, $x + $padX, $this->y + (float) $it['size'] * 0.82, $innerW, (float) $it['size'], $align, [0.10, 0.14, 0.20]);
                $this->y += $lh;
            }
            $this->y += (float) ($it['gap'] ?? 0.0);
        }
        $this->y += 4.0;
    }

    private function renderMainBodySections(): void
    {
        $data = $this->articleData;
        $x = self::MARGIN_L;
        $w = $this->contentWidth();
        $tableCounter = 1;
        $figureCounter = 0;

        $emitBlocks = function (array $blocks) use ($x, $w, &$tableCounter, &$figureCounter): void {
            foreach ($blocks as $block) {
                if (is_string($block)) {
                    $block = ['type' => 'paragraph', 'text' => $block];
                }
                if (!is_array($block)) {
                    continue;
                }
                $bType = (string) ($block['type'] ?? 'paragraph');

                if ($bType === 'subheading' || $bType === 'subheading_l3') {
                    $subText = trim((string) ($block['text'] ?? ''));
                    if ($subText !== '') {
                        $this->ensureSpace(26.0);
                        $this->y += 4.0;
                        $html = ($bType === 'subheading_l3') ? ('<b><i>' . $subText . '</i></b>') : ('<b>' . $subText . '</b>');
                        $this->y = $this->renderFlowParagraph($html, $x, $w, 10.0, 13.8, 'left', [0.06, 0.14, 0.22]);
                        $this->y += 2.5;
                    }
                } elseif ($bType === 'table') {
                    $formatted = HealthTableFormatter::formatTableBlock($block, [
                        'table_num' => $tableCounter++,
                        'suggest_footnote' => false,
                    ]);
                    $this->renderHealthTableBlock($formatted, $x, $w);
                } elseif ($bType === 'image') {
                    $figureCounter++;
                    $this->renderFigureBlock($block, $figureCounter, $x, $w);
                } else {
                    $pText = trim((string) ($block['text'] ?? ''));
                    if ($pText !== '') {
                        $this->y = $this->renderFlowParagraph($pText, $x, $w, 10.0, 14.0, 'justify', [0.10, 0.12, 0.16]);
                        $this->y += 5.0;
                    }
                }
            }
        };

        $badanBlocks = (array) ($data['sections']['badan_artikel'] ?? []);
        if (!empty($badanBlocks)) {
            $emitBlocks($badanBlocks);
        }

        $articleTypeStr = (string) ($data['article_type'] ?? 'ORIGINAL ARTICLE');
        $noAbstract = LanguageAuditor::isNoAbstractArticleType($articleTypeStr);
        $mergeResultsDiscussion = LanguageAuditor::hasCombinedResultsDiscussion($articleTypeStr);
        $sectionsData = (array) ($data['sections'] ?? []);
        if ($mergeResultsDiscussion && !empty($sectionsData['pembahasan'])) {
            $sectionsData['hasil'] = array_merge((array) ($sectionsData['hasil'] ?? []), (array) $sectionsData['pembahasan']);
            $sectionsData['pembahasan'] = [];
        }

        $sectionMap = [];
        foreach (LanguageAuditor::getBodySectionSpecs($articleTypeStr) as $sKey => $sSpec) {
            if ($mergeResultsDiscussion && $sKey === 'pembahasan') {
                continue;
            }
            $sectionMap[$sKey] = $sSpec['title'];
        }

        $onlyIntroPopulated = empty($badanBlocks)
            && !empty($sectionsData['pendahuluan'])
            && empty($sectionsData['metode'])
            && empty($sectionsData['hasil'])
            && empty($sectionsData['pembahasan'])
            && empty($sectionsData['kesimpulan_saran']);

        foreach ($sectionMap as $secKey => $secTitle) {
            $blocks = (array) ($sectionsData[$secKey] ?? []);
            if (empty($blocks)) {
                continue;
            }
            if (!($noAbstract && $onlyIntroPopulated && $secKey === 'pendahuluan')) {
                $this->renderHeading1($secTitle, $x, $w);
            }
            $emitBlocks($blocks);
        }
    }

    private function renderHeading1(string $title, float $x, float $w): void
    {
        $this->ensureSpace(34.0);
        $this->y += 7.0;
        $this->y = $this->renderFlowParagraph(
            '<b>' . self::escInline($title) . '</b>',
            $x,
            $w,
            10.8,
            14.2,
            'left',
            [0.043, 0.122, 0.200]
        );
        $this->drawLine($x, $this->y + 1.0, $x + 42.0, $this->y + 1.0, [0.059, 0.463, 0.431], 1.1);
        $this->y += 6.0;
    }

    private function renderHealthTableBlock(array $formatted, float $x, float $w): void
    {
        $rows = (array) ($formatted['rows'] ?? []);
        if (empty($rows)) {
            return;
        }
        $caption = trim((string) ($formatted['caption'] ?? ''));
        $footnote = trim((string) ($formatted['footnote'] ?? ''));
        $colAligns = (array) ($formatted['col_alignments'] ?? []);

        // Determine logical column count
        $numCols = 0;
        foreach ($rows as $row) {
            $cSum = 0;
            foreach ((array) $row as $cell) {
                $cSum += max(1, (int) ($cell['colspan'] ?? 1));
            }
            $numCols = max($numCols, $cSum);
        }
        if ($numCols <= 0) {
            return;
        }

        // Estimate natural widths per column for balanced proportions
        $colWeights = array_fill(0, $numCols, 6.0);
        foreach ($rows as $row) {
            $ci = 0;
            foreach ((array) $row as $cell) {
                $cs = max(1, (int) ($cell['colspan'] ?? 1));
                if ($cs === 1 && $ci < $numCols) {
                    $plainLen = mb_strlen(LanguageAuditor::stripHtmlTagsSafely((string) ($cell['text'] ?? '')), 'UTF-8');
                    $colWeights[$ci] = max($colWeights[$ci], min(42.0, max(6.0, (float) $plainLen)));
                }
                $ci += $cs;
            }
        }
        // Give stub column (col 0) generous weight so labels wrap cleanly
        if ($numCols >= 2) {
            $colWeights[0] = max($colWeights[0], 18.0);
        }
        $totalWeight = max(1.0, array_sum($colWeights));
        $colWidths = [];
        foreach ($colWeights as $cw) {
            $colWidths[] = $w * ($cw / $totalWeight);
        }

        $cellFontSize = ($numCols >= 7) ? 7.6 : (($numCols >= 5) ? 8.2 : 8.8);
        $cellLh = $cellFontSize * 1.32;
        $cellPadX = 4.0;
        $cellPadY = 3.5;

        // Pre-wrap all rows & compute exact heights
        $preparedRows = [];
        foreach ($rows as $rIdx => $row) {
            $isHeader = ($rIdx === 0);
            $cellsOut = [];
            $maxH = $cellLh + ($cellPadY * 2.0);
            $ci = 0;
            foreach ((array) $row as $cell) {
                $cs = max(1, (int) ($cell['colspan'] ?? 1));
                $spanW = 0.0;
                for ($k = 0; $k < $cs && ($ci + $k) < $numCols; $k++) {
                    $spanW += $colWidths[$ci + $k];
                }
                if ($spanW <= 0.0) {
                    $spanW = $w / $numCols;
                }
                $cHeader = $isHeader || !empty($cell['header']);
                $rawText = trim((string) ($cell['text'] ?? ''));
                $html = $cHeader ? ('<b>' . $rawText . '</b>') : $rawText;
                $runs = self::parseInlineRuns($html);
                $lines = $this->wrapRuns($runs, max(12.0, $spanW - ($cellPadX * 2.0)), $cellFontSize);
                $h = (count($lines) * $cellLh) + ($cellPadY * 2.0);
                $maxH = max($maxH, $h);
                $align = $colAligns[$ci] ?? ($ci === 0 ? 'left' : 'center');
                $cellsOut[] = [
                    'colStart' => $ci,
                    'width' => $spanW,
                    'lines' => $lines,
                    'align' => $cHeader ? ($ci === 0 ? 'left' : 'center') : $align,
                    'header' => $cHeader,
                ];
                $ci += $cs;
            }
            $preparedRows[] = ['cells' => $cellsOut, 'height' => $maxH, 'header' => $isHeader];
        }

        // Keep caption + header + first data row together when starting the table
        $firstBlockH = ($caption !== '' ? 18.0 : 0.0)
            + ($preparedRows[0]['height'] ?? 18.0)
            + ($preparedRows[1]['height'] ?? 0.0)
            + 8.0;
        $this->ensureSpace(min($firstBlockH, 110.0));
        $this->y += 6.0;

        if ($caption !== '') {
            $capHtml = self::formatTableOrFigureCaptionHtml($caption);
            $this->y = $this->renderFlowParagraph($capHtml, $x, $w, 9.0, 12.4, 'left', [0.043, 0.122, 0.200]);
            $this->y += 3.0;
        }

        $drawRow = function (array $pRow, bool $isFirstOnPage, bool $isHeaderRow) use ($x, $w, $colWidths, $cellFontSize, $cellLh, $cellPadX, $cellPadY): void {
            $rowTop = $this->y;
            $rowH = (float) $pRow['height'];
            if ($isHeaderRow) {
                $this->drawRect($x, $rowTop, $w, $rowH, [0.945, 0.961, 0.976], null);
            }
            if ($isFirstOnPage) {
                $this->drawLine($x, $rowTop, $x + $w, $rowTop, [0.043, 0.122, 0.200], 1.25);
            }

            foreach ($pRow['cells'] as $c) {
                $cx = $x;
                for ($k = 0; $k < $c['colStart']; $k++) {
                    $cx += $colWidths[$k] ?? 0.0;
                }
                $cy = $rowTop + $cellPadY;
                foreach ($c['lines'] as $lineRuns) {
                    $this->drawWrappedLine(
                        $lineRuns,
                        $cx + $cellPadX,
                        $cy + ($cellFontSize * 0.82),
                        max(10.0, (float) $c['width'] - ($cellPadX * 2.0)),
                        $cellFontSize,
                        (string) $c['align'],
                        $c['header'] ? [0.043, 0.122, 0.200] : [0.12, 0.16, 0.22]
                    );
                    $cy += $cellLh;
                }
            }

            $this->y = $rowTop + $rowH;
            if ($isHeaderRow) {
                $this->drawLine($x, $this->y, $x + $w, $this->y, [0.043, 0.122, 0.200], 0.75);
            }
        };

        $headerRow = $preparedRows[0];
        $rowCount = count($preparedRows);
        foreach ($preparedRows as $idx => $pRow) {
            if ($idx > 0 && ($this->y + (float) $pRow['height']) > $this->maxY()) {
                // Close table bottom lightly, move to next page, repeat header row
                $this->drawLine($x, $this->y, $x + $w, $this->y, [0.60, 0.65, 0.72], 0.5);
                $this->addPage();
                $drawRow($headerRow, true, true);
            }
            $drawRow($pRow, $idx === 0, $idx === 0);
        }

        // Thick bottom 3rd rule of Health Table
        $this->drawLine($x, $this->y, $x + $w, $this->y, [0.043, 0.122, 0.200], 1.25);
        $this->y += 3.5;

        if ($footnote !== '') {
            $this->y = $this->renderFlowParagraph('<i>' . $footnote . '</i>', $x, $w, 8.2, 11.2, 'left', [0.30, 0.35, 0.42]);
        }
        $this->y += 7.0;
    }

    private function renderFigureBlock(array $block, int $figureNum, float $x, float $w): void
    {
        $imgs = [];
        foreach (['', '2'] as $suffix) {
            $src = trim((string) ($block['data' . $suffix] ?? ($block['src' . $suffix] ?? '')));
            if ($src === '' || !preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.+)$#is', $src, $m)) {
                continue;
            }
            $bin = base64_decode((string) preg_replace('/\s+/', '', $m[2]), true);
            if ($bin === false || $bin === '') {
                continue;
            }
            $key = $this->registerImageBinary('fig_' . $figureNum . '_' . ($suffix ?: '1') . '_' . md5($bin), $bin, strtolower($m[1]));
            if ($key !== null) {
                $imgs[] = $key;
            }
        }
        if (empty($imgs)) {
            return;
        }

        $maxW = min($w * 0.88, 440.0);
        $maxH = 260.0;
        $caption = trim((string) ($block['caption'] ?? ''));

        foreach ($imgs as $idx => $imgKey) {
            $meta = $this->images[$imgKey];
            $iw = (float) $meta['w'];
            $ih = (float) $meta['h'];
            $scale = min($maxW / max(1.0, $iw), $maxH / max(1.0, $ih), 0.75);
            $drawW = max(40.0, $iw * $scale);
            $drawH = max(30.0, $ih * $scale);

            $needed = $drawH + (($idx === count($imgs) - 1 && $caption !== '') ? 26.0 : 10.0);
            $this->ensureSpace($needed);
            $this->y += 5.0;

            $drawX = $x + (($w - $drawW) / 2.0);
            $this->drawImage($imgKey, $drawX, $this->y, $drawW, $drawH);
            $this->y += $drawH + 4.0;
        }

        if ($caption !== '') {
            if (!preg_match('/^(?:Gambar|Figure|Fig\.?)\s*\d+/iu', $caption)) {
                $caption = 'Gambar ' . $figureNum . '. ' . $caption;
            }
            $capHtml = self::formatTableOrFigureCaptionHtml($caption);
            $this->y = $this->renderFlowParagraph($capHtml, $x + 14.0, $w - 28.0, 8.8, 12.0, 'center', [0.15, 0.20, 0.28]);
        }
        $this->y += 7.0;
    }

    private function renderReferencesSection(): void
    {
        $refs = (array) ($this->articleData['referensi'] ?? []);
        $cleanRefs = [];
        foreach ($refs as $rItem) {
            $rTrim = trim((string) $rItem);
            if ($rTrim !== '') {
                $cleanRefs[] = $rTrim;
            }
        }
        if (empty($cleanRefs)) {
            return;
        }

        $x = self::MARGIN_L;
        $w = $this->contentWidth();
        $this->renderHeading1('SUMBER PUSTAKA', $x, $w);

        $refStyle = VancouverFormatter::resolveReferenceStyle((string) ($this->articleData['reference_style'] ?? 'vancouver'));
        foreach ($cleanRefs as $idx => $refText) {
            $vanLine = VancouverFormatter::formatReferenceForStyle($refText, $refStyle, $idx + 1);
            if ($vanLine === '') {
                continue;
            }
            $this->y = $this->renderFlowParagraph($vanLine, $x, $w, 9.0, 12.4, 'justify', [0.12, 0.16, 0.22]);
            $this->y += 2.6;
        }
    }

    private function renderPublishersNoteAndRetypesetBox(): void
    {
        $data = $this->articleData;
        $x = self::MARGIN_L;
        $w = $this->contentWidth();

        $publisherName = trim((string) ($data['publisher_name'] ?? 'PT Karya Inovasi Berkelanjutan'));
        if ($publisherName === '') {
            $publisherName = 'PT Karya Inovasi Berkelanjutan';
        }

        $this->ensureSpace(44.0);
        $this->y += 8.0;
        $this->drawLine($x, $this->y, $x + $w, $this->y, [0.84, 0.87, 0.91], 0.5);
        $this->y += 6.0;
        $this->y = $this->renderFlowParagraph("<i><b>Publisher\u{2019}s Note</b></i>", $x, $w, 8.6, 11.8, 'left', [0.25, 0.30, 0.38]);
        $this->y = $this->renderFlowParagraph(
            '<i>The publisher of ' . self::escInline($publisherName) . ' states that it remains neutral with respect to the published ideas and from any institutional affiliation.</i>',
            $x,
            $w,
            8.4,
            11.6,
            'justify',
            [0.30, 0.35, 0.42]
        );

        // Vol 1-2 archive Re-typeset 2026 framed box (omitted for Vol 3+ or explicitly blank note)
        $isVol3Plus = LanguageAuditor::isVolume3Plus($data['volume'] ?? '1');
        $explicitBlank = array_key_exists('retypeset_note', $data) && trim((string) $data['retypeset_note']) === '';
        $retypesetNote = trim((string) ($data['retypeset_note'] ?? ''));
        if (!$isVol3Plus && !$explicitBlank && $retypesetNote !== '') {
            $this->y += 7.0;
            $this->renderShadedFullWidthBox([
                ['html' => self::escInline(rtrim($retypesetNote, '.') . '.'), 'size' => 8.2, 'lh' => 11.4, 'align' => 'justify', 'gap' => 0.0],
            ], $x, $w, [0.97, 0.975, 0.985]);
        }
    }

    private function stampFootersOnAllPages(): void
    {
        $total = count($this->pages);
        if ($total <= 0) {
            return;
        }
        $data = $this->articleData;
        $shortTitle = trim((string) ($data['journal_short_footer'] ?? 'Kisi Berkelanjutan: SMK'));
        $articleUrl = trim((string) ($data['article_url'] ?? ''));
        $issueLine = trim((string) ($data['footer_issue_line'] ?? ''));

        $footerLeftRuns = [['text' => $shortTitle, 'b' => false, 'i' => false, 'sup' => false, 'sub' => false, 'href' => '']];
        if ($articleUrl !== '') {
            $footerLeftRuns[] = ['text' => ' | ', 'b' => false, 'i' => false, 'sup' => false, 'sub' => false, 'href' => ''];
            $footerLeftRuns[] = [
                'text' => $articleUrl,
                'b' => false,
                'i' => false,
                'sup' => false,
                'sub' => false,
                'href' => preg_match('#^https?://#i', $articleUrl) ? $articleUrl : '',
            ];
        }

        $x = self::MARGIN_L;
        $w = $this->contentWidth();
        $ruleY = self::PAGE_H - 42.0;

        for ($i = 0; $i < $total; $i++) {
            $pageNum = $i + 1;
            $this->drawLine($x, $ruleY, $x + $w, $ruleY, [0.78, 0.82, 0.87], 0.55, $i);
            $this->drawSingleLineRuns(
                $footerLeftRuns,
                $x,
                $ruleY + 11.0,
                7.6,
                [0.32, 0.38, 0.46],
                $i
            );
            if ($issueLine !== '') {
                $this->drawSingleLineRuns(
                    [['text' => $issueLine, 'b' => false, 'i' => true, 'sup' => false, 'sub' => false]],
                    $x,
                    $ruleY + 20.5,
                    7.4,
                    [0.42, 0.48, 0.55],
                    $i
                );
            }
            $pgLabel = $pageNum . ' | ' . $total;
            $pgRuns = [['text' => $pgLabel, 'b' => true, 'i' => false, 'sup' => false, 'sub' => false]];
            $pgW = $this->measureRunsWidth($pgRuns, 8.2);
            $this->drawSingleLineRuns($pgRuns, $x + $w - $pgW, $ruleY + 14.0, 8.2, [0.043, 0.122, 0.200], $i);
        }
    }

    // -------------------------------------------------------------------------
    // Rich Inline Text Parsing, Wrapping & Rendering
    // -------------------------------------------------------------------------

    private function renderFlowParagraph(
        string $html,
        float $x,
        float $maxWidth,
        float $fontSize,
        float $lineHeight,
        string $align = 'left',
        array $rgb = [0.10, 0.12, 0.16]
    ): float {
        $runs = self::parseInlineRuns($html);
        $lines = $this->wrapRuns($runs, $maxWidth, $fontSize);
        $lastIdx = count($lines) - 1;

        foreach ($lines as $li => $lineRuns) {
            $this->ensureSpace($lineHeight);
            $lineAlign = ($align === 'justify' && $li === $lastIdx) ? 'left' : $align;
            $this->drawWrappedLine($lineRuns, $x, $this->y + ($fontSize * 0.82), $maxWidth, $fontSize, $lineAlign, $rgb);
            $this->y += $lineHeight;
        }
        return $this->y;
    }

    private function renderRichParagraphInBox(
        string $html,
        float $x,
        float $startY,
        float $maxWidth,
        float $fontSize,
        float $lineHeight,
        string $align,
        array $rgb,
        int $pageIndex
    ): float {
        $runs = self::parseInlineRuns($html);
        $lines = $this->wrapRuns($runs, $maxWidth, $fontSize);
        $y = $startY;
        $lastIdx = count($lines) - 1;
        foreach ($lines as $li => $lineRuns) {
            if (($y + $lineHeight) > $this->maxY()) {
                break;
            }
            $lineAlign = ($align === 'justify' && $li === $lastIdx) ? 'left' : $align;
            $this->drawWrappedLine($lineRuns, $x, $y + ($fontSize * 0.82), $maxWidth, $fontSize, $lineAlign, $rgb, $pageIndex);
            $y += $lineHeight;
        }
        return $y;
    }

    /**
     * Parse safe inline HTML (`<b>`, `<strong>`, `<i>`, `<em>`, `<sup>`, `<sub>`, `<a href="...">`)
     * into styled runs, automatically attaching full-URI `href` links to plain-text URLs and DOIs
     * so wrapped multi-line links remain 100% clickable in PDF viewers.
     *
     * @return array<int, array{text:string, b:bool, i:bool, sup:bool, sub:bool, href:string}>
     */
    public static function parseInlineRuns(string $html): array
    {
        $clean = LanguageAuditor::sanitizeXmlUtf8Text($html);
        $clean = str_replace(["\r\n", "\r"], "\n", $clean);
        $brReplaced = preg_replace('#<br\s*/?>#i', ' ', $clean);
        if (is_string($brReplaced)) {
            $clean = $brReplaced;
        }
        $tagTokenRx = '#(<\s*/?\s*(?:b|strong|i|em|sup|sub)\s*>|<\s*a\s+(?:[^<>]*?\s)?href\s*=\s*(?:"[^"]*"|\'[^\']*\')[^<>]*>|<\s*/\s*a\s*>)#i';
        $parts = preg_split($tagTokenRx, $clean, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return self::expandPlainTextWithAutoLinks(self::decodeEntities(LanguageAuditor::stripHtmlTagsSafely($clean)), false, false, false, false, '');
        }

        $bDepth = 0;
        $iDepth = 0;
        $supDepth = 0;
        $subDepth = 0;
        $hrefStack = [];
        $runs = [];

        foreach ($parts as $part) {
            if (preg_match('#^<\s*(/?)\s*(a|b|strong|i|em|sup|sub)(?:\s+([^<>]*))?\s*>$#i', $part, $m)) {
                $closing = ($m[1] === '/');
                $tag = strtolower($m[2]);
                $attrs = (string) ($m[3] ?? '');
                $isValidKnownTag = ($tag === 'a')
                    ? ($closing ? (trim($attrs) === '') : (bool) preg_match('#\bhref\s*=\s*(?:"[^"]*"|\'[^\']*\')#i', $attrs))
                    : (trim($attrs) === '');
                if ($isValidKnownTag) {
                    $delta = $closing ? -1 : 1;
                    if ($tag === 'a') {
                        if ($closing) {
                            array_pop($hrefStack);
                        } else {
                            $hrefVal = '';
                            if (preg_match('#\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $attrs, $hm)) {
                                $cand = trim(self::decodeEntities((string) ($hm[1] !== '' ? $hm[1] : ($hm[2] ?? ''))));
                                if (preg_match('#^(?:https?://|mailto:)#i', $cand)) {
                                    $hrefVal = $cand;
                                }
                            }
                            $hrefStack[] = $hrefVal;
                        }
                    } elseif ($tag === 'b' || $tag === 'strong') {
                        $bDepth = max(0, $bDepth + $delta);
                    } elseif ($tag === 'i' || $tag === 'em') {
                        $iDepth = max(0, $iDepth + $delta);
                    } elseif ($tag === 'sup') {
                        $supDepth = max(0, $supDepth + $delta);
                    } elseif ($tag === 'sub') {
                        $subDepth = max(0, $subDepth + $delta);
                    }
                    continue;
                }
            }

            $txt = self::decodeEntities(LanguageAuditor::stripHtmlTagsSafely($part));
            $wsNorm = preg_replace('/[ \t\n]+/u', ' ', $txt);
            if (is_string($wsNorm)) {
                $txt = $wsNorm;
            }
            if ($txt === '') {
                continue;
            }

            $activeHref = !empty($hrefStack) ? (string) end($hrefStack) : '';
            $expanded = self::expandPlainTextWithAutoLinks(
                $txt,
                $bDepth > 0,
                $iDepth > 0,
                $supDepth > 0,
                $subDepth > 0,
                $activeHref
            );
            foreach ($expanded as $er) {
                $runs[] = $er;
            }
        }

        return $runs;
    }

    /**
     * Auto-detect full HTTP(S) URLs and `doi:10.xxxx/...` inside plain text segments (when not already
     * inside an explicit `<a href>`) and strip trailing sentence punctuation cleanly.
     *
     * @return array<int, array{text:string, b:bool, i:bool, sup:bool, sub:bool, href:string}>
     */
    private static function expandPlainTextWithAutoLinks(
        string $txt,
        bool $b,
        bool $i,
        bool $sup,
        bool $sub,
        string $existingHref
    ): array {
        if ($existingHref !== '' || (stripos($txt, 'http://') === false && stripos($txt, 'https://') === false && stripos($txt, 'doi:') === false)) {
            return [[
                'text' => $txt,
                'b' => $b,
                'i' => $i,
                'sup' => $sup,
                'sub' => $sub,
                'href' => $existingHref,
            ]];
        }

        $pattern = '/(https?:\/\/[^\s<>"]+|\bdoi:\s*10\.\d{4,9}\/[^\s<>"]+)/i';
        $chunks = preg_split($pattern, $txt, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if (!is_array($chunks)) {
            return [['text' => $txt, 'b' => $b, 'i' => $i, 'sup' => $sup, 'sub' => $sub, 'href' => '']];
        }

        $out = [];
        foreach ($chunks as $chunk) {
            if (preg_match('/^(https?:\/\/\S+)$/i', $chunk)) {
                [$cleanUrl, $trail] = self::splitTrailingUrlPunctuation($chunk);
                if ($cleanUrl !== '') {
                    $out[] = ['text' => $cleanUrl, 'b' => $b, 'i' => $i, 'sup' => $sup, 'sub' => $sub, 'href' => $cleanUrl];
                }
                if ($trail !== '') {
                    $out[] = ['text' => $trail, 'b' => $b, 'i' => $i, 'sup' => $sup, 'sub' => $sub, 'href' => ''];
                }
            } elseif (preg_match('/^(doi:\s*)(10\.\d{4,9}\/\S+)$/i', $chunk, $dm)) {
                [$cleanDoi, $trail] = self::splitTrailingUrlPunctuation($dm[2]);
                if ($cleanDoi !== '') {
                    $out[] = [
                        'text' => $dm[1] . $cleanDoi,
                        'b' => $b,
                        'i' => $i,
                        'sup' => $sup,
                        'sub' => $sub,
                        'href' => 'https://doi.org/' . $cleanDoi,
                    ];
                }
                if ($trail !== '') {
                    $out[] = ['text' => $trail, 'b' => $b, 'i' => $i, 'sup' => $sup, 'sub' => $sub, 'href' => ''];
                }
            } else {
                $out[] = ['text' => $chunk, 'b' => $b, 'i' => $i, 'sup' => $sup, 'sub' => $sub, 'href' => ''];
            }
        }

        return $out;
    }

    /**
     * Separate trailing sentence punctuation (e.g., `.`, `,`, `;`, `)`, `]`) from a matched URL/DOI.
     *
     * @return array{0:string, 1:string}
     */
    private static function splitTrailingUrlPunctuation(string $raw): array
    {
        $url = $raw;
        $trail = '';
        while ($url !== '') {
            $last = substr($url, -1);
            if (in_array($last, ['.', ',', ';', ':', '!', '?', ']', '}', "'", '"'], true)) {
                $trail = $last . $trail;
                $url = substr($url, 0, -1);
                continue;
            }
            if ($last === ')' && substr_count($url, ')') > substr_count($url, '(')) {
                $trail = ')' . $trail;
                $url = substr($url, 0, -1);
                continue;
            }
            break;
        }
        return [$url, $trail];
    }

    /**
     * Wrap styled runs into visual lines fitting $maxWidth, breaking long URLs cleanly at slash/delimiter
     * boundaries while preserving the complete `href` URI on every wrapped line segment.
     *
     * @return array<int, array<int, array{text:string, space:bool, b:bool, i:bool, sup:bool, sub:bool, href:string}>>
     */
    private function wrapRuns(array $runs, float $maxWidth, float $fontSize): array
    {
        // Tokenize into words & whitespace while preserving inline style flags + full href URI
        $tokens = [];
        foreach ($runs as $run) {
            $pieces = preg_split('/(\s+)/u', $run['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            if (!is_array($pieces)) {
                continue;
            }
            foreach ($pieces as $piece) {
                $tokens[] = [
                    'text' => $piece,
                    'space' => (trim($piece) === ''),
                    'b' => !empty($run['b']),
                    'i' => !empty($run['i']),
                    'sup' => !empty($run['sup']),
                    'sub' => !empty($run['sub']),
                    'href' => (string) ($run['href'] ?? ''),
                ];
            }
        }

        if (empty($tokens)) {
            return [[]];
        }

        $lines = [];
        $current = [];
        $curW = 0.0;

        foreach ($tokens as $tok) {
            if ($tok['space'] && empty($current)) {
                continue;
            }
            $tw = $this->measureSingleRunWidth($tok, $fontSize);

            if (!$tok['space'] && !empty($current) && ($curW + $tw) > $maxWidth) {
                // Trim trailing space from current line
                while (!empty($current) && end($current)['space']) {
                    array_pop($current);
                }
                $lines[] = $current;
                $current = [];
                $curW = 0.0;
            }

            // Smart-break an extra-long single token (such as a URL/DOI): prefer slash/delimiter boundaries
            // before falling back to character-level breaks; preserve full `href` on every segment.
            if (!$tok['space'] && $tw > $maxWidth) {
                $segments = preg_split('/(?<=[\/?&=#_-])/u', $tok['text'], -1, PREG_SPLIT_NO_EMPTY);
                if (!is_array($segments) || empty($segments)) {
                    $segments = [$tok['text']];
                }
                $buf = '';
                $bufW = 0.0;
                foreach ($segments as $segStr) {
                    $segTok = $tok;
                    $segTok['text'] = $segStr;
                    $segW = $this->measureSingleRunWidth($segTok, $fontSize);

                    if ($buf !== '' && ($curW + $bufW + $segW) > $maxWidth) {
                        $chunk = $tok;
                        $chunk['text'] = $buf;
                        $current[] = $chunk;
                        $lines[] = $current;
                        $current = [];
                        $curW = 0.0;
                        $buf = '';
                        $bufW = 0.0;
                    }

                    if ($segW > $maxWidth) {
                        // Individual segment alone exceeds column width: fall back to character-level split
                        $chars = preg_split('//u', $segStr, -1, PREG_SPLIT_NO_EMPTY);
                        if (is_array($chars)) {
                            foreach ($chars as $ch) {
                                $chTok = $tok;
                                $chTok['text'] = $ch;
                                $cw = $this->measureSingleRunWidth($chTok, $fontSize);
                                if ($buf !== '' && ($curW + $bufW + $cw) > $maxWidth) {
                                    $chunk = $tok;
                                    $chunk['text'] = $buf;
                                    $current[] = $chunk;
                                    $lines[] = $current;
                                    $current = [];
                                    $curW = 0.0;
                                    $buf = $ch;
                                    $bufW = $cw;
                                } else {
                                    $buf .= $ch;
                                    $bufW += $cw;
                                }
                            }
                        }
                    } else {
                        $buf .= $segStr;
                        $bufW += $segW;
                    }
                }
                if ($buf !== '') {
                    $chunk = $tok;
                    $chunk['text'] = $buf;
                    $current[] = $chunk;
                    $curW += $bufW;
                }
                continue;
            }

            $current[] = $tok;
            $curW += $tw;
        }

        while (!empty($current) && end($current)['space']) {
            array_pop($current);
        }
        if (!empty($current) || empty($lines)) {
            $lines[] = $current;
        }

        return $lines;
    }

    private function drawWrappedLine(
        array $lineRuns,
        float $x,
        float $baselineY,
        float $maxWidth,
        float $fontSize,
        string $align = 'left',
        array $rgb = [0.10, 0.12, 0.16],
        ?int $pageIndex = null
    ): void {
        if (empty($lineRuns)) {
            return;
        }

        $lineW = $this->measureRunsWidth($lineRuns, $fontSize);
        $startX = $x;
        $extraSpace = 0.0;

        if ($align === 'center') {
            $startX = $x + max(0.0, ($maxWidth - $lineW) / 2.0);
        } elseif ($align === 'right') {
            $startX = $x + max(0.0, $maxWidth - $lineW);
        } elseif ($align === 'justify') {
            $spaceCount = 0;
            foreach ($lineRuns as $r) {
                if (!empty($r['space'])) {
                    $spaceCount++;
                }
            }
            if ($spaceCount > 0 && $lineW < $maxWidth && ($maxWidth - $lineW) < ($maxWidth * 0.35)) {
                $extraSpace = ($maxWidth - $lineW) / $spaceCount;
            }
        }

        $curX = $startX;
        $pdfBaseY = $this->pdfY($baselineY);
        $linkRgb = [0.043, 0.345, 0.565];
        $activeRgb = $rgb;
        $cmds = [sprintf('q %.3f %.3f %.3f rg', $activeRgb[0], $activeRgb[1], $activeRgb[2])];

        foreach ($lineRuns as $run) {
            $href = trim((string) ($run['href'] ?? ''));
            $desiredRgb = ($href !== '') ? $linkRgb : $rgb;
            if ($desiredRgb !== $activeRgb) {
                $activeRgb = $desiredRgb;
                $cmds[] = sprintf('%.3f %.3f %.3f rg', $activeRgb[0], $activeRgb[1], $activeRgb[2]);
            }

            $runStartX = $curX;
            $segs = self::segmentUtf8ForPdfFonts((string) $run['text'], !empty($run['b']), !empty($run['i']), !empty($run['sup']), !empty($run['sub']));
            foreach ($segs as $seg) {
                $effSize = ($seg['sup'] || $seg['sub']) ? ($fontSize * 0.68) : $fontSize;
                $yShift = $seg['sup'] ? ($fontSize * 0.34) : ($seg['sub'] ? (-$fontSize * 0.22) : 0.0);
                $escaped = self::escapePdfBytes($seg['bytes']);
                $cmds[] = sprintf(
                    'BT /%s %.2f Tf 1 0 0 1 %.2f %.2f Tm (%s) Tj ET',
                    $seg['font'],
                    $effSize,
                    $curX,
                    $pdfBaseY + $yShift,
                    $escaped
                );
                $curX += $this->measurePdfSegmentWidth($seg['bytes'], $seg['font'], $effSize);
            }

            if ($href !== '' && $curX > $runStartX) {
                $this->addLinkAnnotation(
                    $runStartX,
                    $pdfBaseY - ($fontSize * 0.25),
                    $curX,
                    $pdfBaseY + ($fontSize * 0.90),
                    $href,
                    $pageIndex
                );
            }

            if (!empty($run['space']) && $extraSpace > 0.0) {
                $curX += $extraSpace;
            }
        }

        $cmds[] = 'Q';
        $this->appendStream(implode("\n", $cmds), $pageIndex);
    }

    private function drawSingleLineRuns(
        array $runs,
        float $x,
        float $baselineY,
        float $fontSize,
        array $rgb = [0.10, 0.12, 0.16],
        ?int $pageIndex = null
    ): void {
        $this->drawWrappedLine($runs, $x, $baselineY, 1000.0, $fontSize, 'left', $rgb, $pageIndex);
    }

    private function measureRunsWidth(array $runs, float $fontSize): float
    {
        $sum = 0.0;
        foreach ($runs as $r) {
            $sum += $this->measureSingleRunWidth($r, $fontSize);
        }
        return $sum;
    }

    private function measureSingleRunWidth(array $run, float $fontSize): float
    {
        $segs = self::segmentUtf8ForPdfFonts(
            (string) ($run['text'] ?? ''),
            !empty($run['b']),
            !empty($run['i']),
            !empty($run['sup']),
            !empty($run['sub'])
        );
        $w = 0.0;
        foreach ($segs as $seg) {
            $effSize = ($seg['sup'] || $seg['sub']) ? ($fontSize * 0.68) : $fontSize;
            $w += $this->measurePdfSegmentWidth($seg['bytes'], $seg['font'], $effSize);
        }
        return $w;
    }

    /**
     * Split a UTF-8 string into PDF Core Font segments (Helvetica/Bold/Oblique/BoldOblique WinAnsi + Symbol).
     *
     * @return array<int, array{font:string, bytes:string, sup:bool, sub:bool}>
     */
    private static function segmentUtf8ForPdfFonts(string $utf8, bool $bold, bool $italic, bool $sup, bool $sub): array
    {
        $utf8 = LanguageAuditor::sanitizeXmlUtf8Text($utf8);

        $baseFont = $bold
            ? ($italic ? 'F4' : 'F2')
            : ($italic ? 'F3' : 'F1');

        // Unicode superscript/subscript characters -> clean native sup/sub ASCII rendering
        static $supMap = [
            '⁰' => '0', '¹' => '1', '²' => '2', '³' => '3', '⁴' => '4',
            '⁵' => '5', '⁶' => '6', '⁷' => '7', '⁸' => '8', '⁹' => '9',
            '⁺' => '+', '⁻' => '-', '⁼' => '=', '⁽' => '(', '⁾' => ')', 'ⁿ' => 'n',
        ];
        static $subMap = [
            '₀' => '0', '₁' => '1', '₂' => '2', '₃' => '3', '₄' => '4',
            '₅' => '5', '₆' => '6', '₇' => '7', '₈' => '8', '₉' => '9',
            '₊' => '+', '₋' => '-', '₌' => '=', '₍' => '(', '₎' => ')',
        ];
        // Greek & Math characters mapped to standard PDF Core Font `Symbol` (/F5)
        static $symbolMap = [
            'α' => "\x61", 'β' => "\x62", 'χ' => "\x63", 'δ' => "\x64", 'ε' => "\x65",
            'ϵ' => "\x65", 'φ' => "\x66", 'ϕ' => "\x6A", 'γ' => "\x67", 'η' => "\x68",
            'ι' => "\x69", 'κ' => "\x6B", 'λ' => "\x6C", 'μ' => "\x6D", 'ν' => "\x6E",
            'ο' => "\x6F", 'π' => "\x70", 'ϖ' => "\x76", 'θ' => "\x71", 'ϑ' => "\x4A",
            'ρ' => "\x72", 'σ' => "\x73", 'ς' => "\x56", 'τ' => "\x74", 'υ' => "\x75",
            'ω' => "\x77", 'ξ' => "\x78", 'ψ' => "\x79", 'ζ' => "\x7A",
            'Α' => "\x41", 'Β' => "\x42", 'Χ' => "\x43", 'Δ' => "\x44", 'Ε' => "\x45",
            'Φ' => "\x46", 'Γ' => "\x47", 'Η' => "\x48", 'Ι' => "\x49", 'Κ' => "\x4B",
            'Λ' => "\x4C", 'Μ' => "\x4D", 'Ν' => "\x4E", 'Ο' => "\x4F", 'Π' => "\x50",
            'Θ' => "\x51", 'Ρ' => "\x52", 'Σ' => "\x53", 'Τ' => "\x54", 'Υ' => "\x55",
            'Ω' => "\x57", 'Ξ' => "\x58", 'Ψ' => "\x59", 'Ζ' => "\x5A",
            '∀' => "\x22", '∃' => "\x24", '∋' => "\x27", '∗' => "\x2A", '≅' => "\x40",
            '∴' => "\x5C", '⊥' => "\x5E", '∼' => "\x7E", '′' => "\xA2", '≤' => "\xA3",
            '⁄' => "\xA4", '∞' => "\xA5", '↔' => "\xAB", '←' => "\xAC", '↑' => "\xAD",
            '→' => "\xAE", '↓' => "\xAF", '″' => "\xB2", '≥' => "\xB3", '∝' => "\xB5",
            '∂' => "\xB6", '≠' => "\xB9", '≡' => "\xBA", '≈' => "\xBB", '⊗' => "\xC4",
            '⊕' => "\xC5", '∅' => "\xC6", '∩' => "\xC7", '∪' => "\xC8", '⊃' => "\xC9",
            '⊇' => "\xCA", '⊄' => "\xCB", '⊂' => "\xCC", '⊆' => "\xCD", '∈' => "\xCE",
            '∉' => "\xCF", '∠' => "\xD0", '∇' => "\xD1", '∏' => "\xD5", '√' => "\xD6",
            '⋅' => "\xD7", '∙' => "\xD7", '¬' => "\xD8", '∧' => "\xD9", '∨' => "\xDA",
            '⇔' => "\xDB", '⇐' => "\xDC", '⇑' => "\xDD", '⇒' => "\xDE", '⇓' => "\xDF",
            '∑' => "\xE5", '∫' => "\xF2",
        ];
        // Common UTF-8 -> WinAnsi (CP1252) characters
        static $winAnsiMap = [
            "\u{20AC}" => "\x80", "\u{201A}" => "\x82", "\u{201E}" => "\x84", "\u{2026}" => "\x85",
            "\u{2020}" => "\x86", "\u{2021}" => "\x87", "\u{2030}" => "\x89", "\u{2039}" => "\x8B",
            "\u{2018}" => "\x91", "\u{2019}" => "\x92", "\u{201C}" => "\x93", "\u{201D}" => "\x94",
            "\u{2022}" => "\x95", "\u{2013}" => "\x96", "\u{2014}" => "\x97", "\u{2122}" => "\x99",
            "\u{203A}" => "\x9B", "\u{00A0}" => "\x20", "\u{00A9}" => "\xA9", "\u{00AE}" => "\xAE",
            "\u{00B0}" => "\xB0", "\u{00B1}" => "\xB1", "\u{00B5}" => "\xB5", "\u{00B7}" => "\xB7",
            "\u{00D7}" => "\xD7", "\u{00F7}" => "\xF7", "\u{00A7}" => "\xA7",
            "\u{2212}" => "\x2D", "\u{2010}" => "\x2D", "\u{2011}" => "\x2D", "\u{2218}" => "\xB0",
        ];
        // Scientific & unit Unicode symbols without direct single-byte WinAnsi/Symbol slots
        static $multiByteWinAnsiMap = [
            "\u{2103}" => "\xB0C", // ℃ -> °C
            "\u{2109}" => "\xB0F", // ℉ -> °F
            "\u{226A}" => '<<',    // ≪
            "\u{226B}" => '>>',    // ≫
            "\u{2213}" => '-/+',   // ∓
            "\u{2225}" => '||',    // ∥
            "\u{2016}" => '||',    // ‖
            "\u{2153}" => '1/3',   // ⅓
            "\u{2154}" => '2/3',   // ⅔
            "\u{2713}" => 'v',     // ✓
            "\u{2714}" => 'v',     // ✔
            "\u{2715}" => "\xD7",  // ✕ -> ×
            "\u{2716}" => "\xD7",  // ✖ -> ×
        ];

        $chars = preg_split('//u', $utf8, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars) || empty($chars)) {
            return [];
        }

        $segments = [];
        $push = static function (string $font, string $byte, bool $isSup, bool $isSub) use (&$segments): void {
            $n = count($segments);
            if ($n > 0 && $segments[$n - 1]['font'] === $font && $segments[$n - 1]['sup'] === $isSup && $segments[$n - 1]['sub'] === $isSub) {
                $segments[$n - 1]['bytes'] .= $byte;
            } else {
                $segments[] = ['font' => $font, 'bytes' => $byte, 'sup' => $isSup, 'sub' => $isSub];
            }
        };

        foreach ($chars as $ch) {
            if (strlen($ch) === 1 && ord($ch) >= 32 && ord($ch) <= 126) {
                $push($baseFont, $ch, $sup, $sub);
                continue;
            }
            if (isset($supMap[$ch])) {
                $push($baseFont, $supMap[$ch], true, false);
                continue;
            }
            if (isset($subMap[$ch])) {
                $push($baseFont, $subMap[$ch], false, true);
                continue;
            }
            if (isset($winAnsiMap[$ch])) {
                $push($baseFont, $winAnsiMap[$ch], $sup, $sub);
                continue;
            }
            if (isset($multiByteWinAnsiMap[$ch])) {
                $push($baseFont, $multiByteWinAnsiMap[$ch], $sup, $sub);
                continue;
            }
            if (isset($symbolMap[$ch])) {
                $push('F5', $symbolMap[$ch], $sup, $sub);
                continue;
            }
            // Latin-1 supplement (U+00A0..U+00FF) maps 1:1 in WinAnsiEncoding
            $ord = mb_ord($ch, 'UTF-8');
            if ($ord >= 0xA0 && $ord <= 0xFF) {
                $push($baseFont, chr($ord), $sup, $sub);
                continue;
            }
            if (function_exists('iconv')) {
                $conv = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', $ch);
                if (is_string($conv) && $conv !== '') {
                    $push($baseFont, $conv, $sup, $sub);
                    continue;
                }
            }
            $push($baseFont, ' ', $sup, $sub);
        }

        return $segments;
    }

    private function measurePdfSegmentWidth(string $bytes, string $font, float $fontSize): float
    {
        $isBold = ($font === 'F2' || $font === 'F4');
        $widths = $isBold ? self::helveticaBoldWidths() : self::helveticaRegularWidths();
        $defaultW = ($font === 'F5') ? 549 : ($isBold ? 611 : 556);

        $sum = 0;
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $code = ord($bytes[$i]);
            $sum += $widths[$code] ?? $defaultW;
        }
        return ($sum / 1000.0) * $fontSize;
    }

    private static function helveticaRegularWidths(): array
    {
        static $w = [
            32=>278,33=>278,34=>355,35=>556,36=>556,37=>889,38=>667,39=>191,40=>333,41=>333,
            42=>389,43=>584,44=>278,45=>333,46=>278,47=>278,48=>556,49=>556,50=>556,51=>556,
            52=>556,53=>556,54=>556,55=>556,56=>556,57=>556,58=>278,59=>278,60=>584,61=>584,
            62=>584,63=>556,64=>1015,65=>667,66=>667,67=>722,68=>722,69=>667,70=>611,71=>778,
            72=>722,73=>278,74=>500,75=>667,76=>556,77=>833,78=>722,79=>778,80=>667,81=>778,
            82=>722,83=>667,84=>611,85=>722,86=>667,87=>944,88=>667,89=>667,90=>611,91=>278,
            92=>278,93=>278,94=>469,95=>556,96=>333,97=>556,98=>556,99=>500,100=>556,101=>556,
            102=>278,103=>556,104=>556,105=>222,106=>222,107=>500,108=>222,109=>833,110=>556,111=>556,
            112=>556,113=>556,114=>333,115=>500,116=>278,117=>556,118=>500,119=>722,120=>500,121=>500,
            122=>500,123=>334,124=>260,125=>334,126=>584,
            133=>1000,145=>222,146=>222,147=>333,148=>333,149=>350,150=>556,151=>1000,
            169=>737,174=>737,176=>400,177=>549,181=>556,215=>584,247=>584,
        ];
        return $w;
    }

    private static function helveticaBoldWidths(): array
    {
        static $w = [
            32=>278,33=>333,34=>474,35=>556,36=>556,37=>889,38=>722,39=>238,40=>333,41=>333,
            42=>389,43=>584,44=>278,45=>333,46=>278,47=>278,48=>556,49=>556,50=>556,51=>556,
            52=>556,53=>556,54=>556,55=>556,56=>556,57=>556,58=>333,59=>333,60=>584,61=>584,
            62=>584,63=>611,64=>975,65=>722,66=>722,67=>722,68=>722,69=>667,70=>611,71=>778,
            72=>722,73=>278,74=>556,75=>722,76=>611,77=>833,78=>722,79=>778,80=>667,81=>778,
            82=>722,83=>667,84=>611,85=>722,86=>667,87=>944,88=>667,89=>667,90=>611,91=>333,
            92=>278,93=>333,94=>584,95=>556,96=>333,97=>556,98=>611,99=>556,100=>611,101=>556,
            102=>333,103=>611,104=>611,105=>278,106=>278,107=>556,108=>278,109=>889,110=>611,111=>611,
            112=>611,113=>611,114=>389,115=>556,116=>333,117=>611,118=>556,119=>778,120=>556,121=>556,
            122=>500,123=>389,124=>280,125=>389,126=>584,
            133=>1000,145=>278,146=>278,147=>500,148=>500,149=>350,150=>556,151=>1000,
            169=>737,174=>737,176=>400,177=>549,181=>611,215=>584,247=>584,
        ];
        return $w;
    }

    private static function escapePdfBytes(string $bytes): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $bytes);
        if (!is_string($clean)) {
            $clean = $bytes;
        }
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '\\r', '\\n'], $clean);
    }

    private static function escInline(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function decodeEntities(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function formatTableOrFigureCaptionHtml(string $caption): string
    {
        if (preg_match('/^((?:Tabel|Table|Gambar|Figure|Fig\.?)\s*\d+\.?)\s*(.*)$/iu', $caption, $m)) {
            $prefix = rtrim($m[1], '.') . '.';
            $rest = trim($m[2]);
            return '<b>' . self::escInline($prefix) . '</b>' . ($rest !== '' ? (' ' . $rest) : '');
        }
        return '<b>' . $caption . '</b>';
    }

    private static function extractFirstAuthorLastName(array $authors): string
    {
        if (empty($authors)) {
            return 'Author';
        }
        $first = trim((string) ($authors[0]['name'] ?? 'Author'));
        $first = trim(explode(',', $first)[0]);
        $parts = preg_split('/\s+/', $first);
        $last = is_array($parts) && !empty($parts) ? end($parts) : 'Author';
        return $last !== '' ? (string) $last : 'Author';
    }

    // -------------------------------------------------------------------------
    // PDF 1.4 Binary Assembly (Objects, Resources, Info & Exact XRef Table)
    // -------------------------------------------------------------------------

    private function assemblePdfBinary(): string
    {
        $objects = [];
        $nextId = 1;
        $alloc = static function () use (&$nextId): int {
            return $nextId++;
        };

        $catalogId = $alloc(); // 1
        $pagesId = $alloc();   // 2
        $f1Id = $alloc();      // 3 Helvetica
        $f2Id = $alloc();      // 4 Helvetica-Bold
        $f3Id = $alloc();      // 5 Helvetica-Oblique
        $f4Id = $alloc();      // 6 Helvetica-BoldOblique
        $f5Id = $alloc();      // 7 Symbol

        $objects[$f1Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[$f2Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[$f3Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';
        $objects[$f4Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-BoldOblique /Encoding /WinAnsiEncoding >>';
        $objects[$f5Id] = '<< /Type /Font /Subtype /Type1 /BaseFont /Symbol >>';

        // Image XObjects
        $xObjEntries = [];
        foreach ($this->images as $img) {
            $imgId = $alloc();
            $filterPart = $img['filter'] !== '' ? (' /Filter ' . $img['filter']) : '';
            $dict = sprintf(
                '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent %d%s /Length %d >>',
                $img['w'],
                $img['h'],
                $img['colorSpace'],
                $img['bpc'],
                $filterPart,
                strlen($img['data'])
            );
            $objects[$imgId] = $dict . "\nstream\n" . $img['data'] . "\nendstream";
            $xObjEntries[] = '/' . $img['name'] . ' ' . $imgId . ' 0 R';
        }

        $resDict = '<< /Font << /F1 ' . $f1Id . ' 0 R /F2 ' . $f2Id . ' 0 R /F3 ' . $f3Id . ' 0 R /F4 ' . $f4Id . ' 0 R /F5 ' . $f5Id . ' 0 R >>';
        if (!empty($xObjEntries)) {
            $resDict .= ' /XObject << ' . implode(' ', $xObjEntries) . ' >>';
        }
        $resDict .= ' >>';

        $pageIds = [];
        foreach ($this->pages as $pIdx => $stream) {
            $contentId = $alloc();
            $pageId = $alloc();
            $pageIds[] = $pageId;

            if (function_exists('gzcompress')) {
                $compressed = (string) gzcompress($stream, 6);
                $objects[$contentId] = '<< /Filter /FlateDecode /Length ' . strlen($compressed) . " >>\nstream\n" . $compressed . "\nendstream";
            } else {
                $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
            }

            $annotRefs = [];
            foreach ((array) ($this->pageAnnotations[$pIdx] ?? []) as $ann) {
                $annotId = $alloc();
                $escapedUri = self::escapePdfBytes((string) $ann['uri']);
                $objects[$annotId] = sprintf(
                    '<< /Type /Annot /Subtype /Link /Rect [%.2f %.2f %.2f %.2f] /Border [0 0 0] /A << /Type /Action /S /URI /URI (%s) >> >>',
                    (float) $ann['x1'],
                    (float) $ann['y1'],
                    (float) $ann['x2'],
                    (float) $ann['y2'],
                    $escapedUri
                );
                $annotRefs[] = $annotId . ' 0 R';
            }
            $annotsPart = !empty($annotRefs) ? (' /Annots [ ' . implode(' ', $annotRefs) . ' ]') : '';

            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2f %.2f] /Resources %s /Contents %d 0 R%s >>',
                $pagesId,
                self::PAGE_W,
                self::PAGE_H,
                $resDict,
                $contentId,
                $annotsPart
            );
        }

        $kidsRef = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageIds));
        $objects[$pagesId] = '<< /Type /Pages /Kids [ ' . $kidsRef . ' ] /Count ' . count($pageIds) . ' >>';
        $objects[$catalogId] = '<< /Type /Catalog /Pages ' . $pagesId . ' 0 R >>';

        // Metadata /Info dictionary
        $infoId = $alloc();
        $titleMeta = trim(LanguageAuditor::stripHtmlTagsSafely((string) ($this->articleData['title_en'] ?: ($this->articleData['title_id'] ?? 'Kisi Berkelanjutan Article'))));
        $authorNames = [];
        foreach ((array) ($this->articleData['authors'] ?? []) as $a) {
            $n = trim((string) ($a['name'] ?? ''));
            if ($n !== '') {
                $authorNames[] = $n;
            }
        }
        $doiMeta = trim((string) ($this->articleData['doi'] ?? ''));
        $kwMeta = trim((string) ($this->articleData['keywords_en'] ?: ($this->articleData['keywords_id'] ?? '')));
        $infoFields = [
            '/Title (' . self::escapePdfBytes(self::utf8ToWinAnsi($titleMeta)) . ')',
            '/Author (' . self::escapePdfBytes(self::utf8ToWinAnsi(implode(', ', $authorNames))) . ')',
            '/Subject (' . self::escapePdfBytes(self::utf8ToWinAnsi($doiMeta !== '' ? ('DOI: ' . $doiMeta) : 'Kisi Berkelanjutan')) . ')',
            '/Keywords (' . self::escapePdfBytes(self::utf8ToWinAnsi($kwMeta)) . ')',
            '/Creator (Kisi Berkelanjutan Typesetter Studio)',
            '/Producer (KisiTypesetter Built-in Vector PDF Engine)',
            '/CreationDate (D:' . gmdate('YmdHis') . 'Z)',
        ];
        $objects[$infoId] = '<< ' . implode(' ', $infoFields) . ' >>';

        ksort($objects);

        $buf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($buf);
            $buf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefOffset = strlen($buf);
        $totalObjs = count($objects) + 1;
        $buf .= "xref\n0 " . $totalObjs . "\n";
        $buf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $totalObjs; $i++) {
            $buf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $buf .= 'trailer << /Size ' . $totalObjs . ' /Root ' . $catalogId . ' 0 R /Info ' . $infoId . " 0 R >>\n";
        $buf .= "startxref\n" . $xrefOffset . "\n%%EOF\n";

        return $buf;
    }

    private static function utf8ToWinAnsi(string $utf8): string
    {
        static $asciiFallback = [
            '≤' => '<=', '≥' => '>=', '≠' => '!=', '≈' => '~=', '≡' => '===',
            'α' => 'alpha', 'β' => 'beta', 'γ' => 'gamma', 'δ' => 'delta', 'χ' => 'chi',
            'μ' => 'u', 'σ' => 'sigma', 'ω' => 'omega', 'π' => 'pi', 'Δ' => 'Delta',
            'Σ' => 'Sigma', 'Ω' => 'Omega', '→' => '->', '←' => '<-', '↔' => '<->', '⇒' => '=>',
            '∞' => 'inf', '√' => 'sqrt', '∑' => 'sum',
        ];
        $pre = strtr(LanguageAuditor::sanitizeXmlUtf8Text($utf8), $asciiFallback);
        $segs = self::segmentUtf8ForPdfFonts($pre, false, false, false, false);
        $out = '';
        foreach ($segs as $seg) {
            $out .= ($seg['font'] === 'F5') ? '?' : $seg['bytes'];
        }
        return $out;
    }
}

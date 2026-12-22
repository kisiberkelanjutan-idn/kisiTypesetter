<?php
/**
 * @file plugins/generic/kisiTypesetter/tests/run-tests.php
 *
 * Standalone PHPUnit-free automated test suite for CI (GitHub Actions PHP 8.2/8.3)
 * and local verification when PHP CLI is available.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/classes/HealthTableFormatter.php';
require_once $root . '/classes/LatinAutoItalicizer.php';
require_once $root . '/classes/LatinTermFormatter.php';
require_once $root . '/classes/LanguageAuditor.php';
require_once $root . '/classes/VancouverFormatter.php';
require_once $root . '/classes/ArticleStateStore.php';
require_once $root . '/classes/CoverImageManager.php';
require_once $root . '/classes/GeminiRestructurer.php';
require_once $root . '/classes/DocxParser.php';
require_once $root . '/classes/DocxGenerator.php';
require_once $root . '/classes/JatsXmlGenerator.php';
require_once $root . '/classes/JatsHtmlRenderer.php';
require_once $root . '/classes/PdfGenerator.php';
require_once $root . '/classes/StudioAccessGuard.php';

use APP\plugins\generic\kisiTypesetter\classes\ArticleStateStore;
use APP\plugins\generic\kisiTypesetter\classes\CoverImageManager;
use APP\plugins\generic\kisiTypesetter\classes\DocxGenerator;
use APP\plugins\generic\kisiTypesetter\classes\DocxParser;
use APP\plugins\generic\kisiTypesetter\classes\GeminiRestructurer;
use APP\plugins\generic\kisiTypesetter\classes\HealthTableFormatter;
use APP\plugins\generic\kisiTypesetter\classes\JatsHtmlRenderer;
use APP\plugins\generic\kisiTypesetter\classes\JatsXmlGenerator;
use APP\plugins\generic\kisiTypesetter\classes\LatinAutoItalicizer;
use APP\plugins\generic\kisiTypesetter\classes\LatinTermFormatter;
use APP\plugins\generic\kisiTypesetter\classes\LanguageAuditor;
use APP\plugins\generic\kisiTypesetter\classes\PdfGenerator;
use APP\plugins\generic\kisiTypesetter\classes\StudioAccessGuard;
use APP\plugins\generic\kisiTypesetter\classes\VancouverFormatter;

$failures = 0;
function assertTrue(bool $cond, string $msg): void
{
    global $failures;
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$msg}\n");
        $failures++;
    } else {
        echo "[PASS] {$msg}\n";
    }
}

// 1. Test HealthTableFormatter
$sampleTable = [
    'type' => 'table',
    'caption' => 'Tabel 1 Karakteristik Responden.',
    'footnote' => '',
    'rows' => [
        [
            ['text' => 'Karakteristik', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => true],
            ['text' => 'Frekuensi (n)', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => true],
            ['text' => 'Persentase (%)', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => true],
            ['text' => 'p-value', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => true],
            ['text' => 'X2', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => true],
        ],
        [
            ['text' => 'Umur (tahun)', 'colspan' => 5, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
        ],
        [
            ['text' => '< 20', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
            ['text' => '9', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
            ['text' => '30.0', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
            ['text' => '0,03', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
            ['text' => '8.571', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
        ],
        [
            ['text' => 'Jumlah', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
            ['text' => '30', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
            ['text' => '100.0', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
            ['text' => '', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
            ['text' => '', 'colspan' => 1, 'rowspan' => 1, 'vmerge' => '', 'header' => false],
        ],
    ],
];

$formattedTbl = HealthTableFormatter::formatTableBlock($sampleTable, [
    'table_num' => 1,
    'suggest_footnote' => true,
    'lang' => 'id',
]);

assertTrue($formattedTbl['caption'] === 'Tabel 1. Karakteristik Responden', 'HealthTable caption normalized without trailing period');
assertTrue(($formattedTbl['col_alignments'][0] ?? '') === 'left', 'Stub column aligned left');
assertTrue(($formattedTbl['col_alignments'][1] ?? '') === 'center', 'Numeric column aligned center');
assertTrue(($formattedTbl['rows'][1][0]['row_type'] ?? '') === 'group', 'Variable group row classified');
assertTrue(($formattedTbl['rows'][2][0]['row_type'] ?? '') === 'subitem', 'Subcategory row classified for indent');
assertTrue(($formattedTbl['rows'][3][0]['row_type'] ?? '') === 'total', 'Total/Jumlah row classified');
assertTrue(($formattedTbl['rows'][0][4]['text'] ?? '') === 'χ²', 'Statistical X2 normalized to χ²');
assertTrue(strpos($formattedTbl['footnote'] ?? '', 'Chi-square') !== false, 'HealthTable suggested footnote generated');

// 2. Test LanguageAuditor (Indonesian & English)
$articleAuditInput = [
    'title_id' => 'Analisa Resiko Pemberian ASI pada Ibu Pascasalin',
    'title_en' => 'Behaviour Analysis of Brestfeeding among Postpartum Mothers',
    'authors' => [
        ['name' => 'Fatmah Zakaria', 'affiliation' => 'Universitas Muhammadiyah Gorontalo', 'email' => 'a@b.id', 'is_corresponding' => true],
    ],
    'abstract_id' => [
        'pendahuluan_metode' => 'Penelitian ini di lakukan diwilayah Puskesmas Asparaga menggunakan kuisioner dan mengkonsumsi cairan pranukleal.',
        'hasil' => "Terdapat peneltian   dengan\u{00A0}\u{00A0}skor p-value = 0,03.",
        'kesimpulan_saran' => 'Agar supaya praktik membaik.',
    ],
    'abstract_en' => [
        'intro_methods' => 'This study analysed datas from 30 mothers.',
        'results' => 'There was  a   signficant difference.',
        'conclusions_recommendations' => 'Further studies are needed.',
    ],
    'keywords_id' => 'Pemberian ASI; Sosial budaya',
    'keywords_en' => 'Breastfeeding; Socio-cultural',
    'sections' => [
        'pendahuluan' => [
            ['type' => 'paragraph', 'text' => 'Penelitian di Puskesmas Asparaga Kabupaten Gorontalo dilakukan   oleh Zakaria menggunakan kontak kulit ke kulit (skin-to-skin contact).'],
        ],
        'metode' => [],
        'hasil' => [$formattedTbl],
        'pembahasan' => [],
        'kesimpulan_saran' => [],
    ],
    'referensi' => ['Notoatmodjo, 2012. Metodologi Penelitian Kesehatan. Jakarta:   Rineka Cipta.'],
];

$audit = LanguageAuditor::audit($articleAuditInput, ['body_lang' => 'id']);
$foundTokens = array_map(fn ($i) => strtolower((string) $i['found']), $audit['issues']);
$categories = array_map(fn ($i) => (string) ($i['category'] ?? ''), $audit['issues']);
$multiSpaceIssues = array_values(array_filter($audit['issues'], fn ($i) => ($i['category'] ?? '') === 'spasi_ganda'));

assertTrue(in_array('analisa', $foundTokens, true), 'Detects Indonesian tidak baku: analisa -> analisis');
assertTrue(in_array('resiko', $foundTokens, true), 'Detects Indonesian tidak baku: resiko -> risiko');
assertTrue(in_array('kuisioner', $foundTokens, true), 'Detects Indonesian tidak baku: kuisioner -> kuesioner');
assertTrue(in_array('mengkonsumsi', $foundTokens, true), 'Detects Indonesian EYD V peluluhan: mengkonsumsi -> mengonsumsi');
assertTrue(in_array('di lakukan', $foundTokens, true), 'Detects separated passive prefix: di lakukan -> dilakukan');
assertTrue(in_array('diwilayah', $foundTokens, true), 'Detects merged preposition: diwilayah -> di wilayah');
assertTrue(in_array('agar supaya', $foundTokens, true), 'Detects academic pleonasm: agar supaya');
assertTrue(in_array('peneltian', $foundTokens, true), 'Detects Indonesian typo: peneltian');
assertTrue(in_array('behaviour', $foundTokens, true), 'Detects UK vs US AMA English: behaviour -> behavior');
assertTrue(in_array('brestfeeding', $foundTokens, true), 'Detects English typo: brestfeeding -> breastfeeding');
assertTrue(in_array('datas', $foundTokens, true), 'Detects English non-standard plural: datas -> data');
assertTrue(in_array('signficant', $foundTokens, true), 'Detects English typo: signficant -> significant');
assertTrue(in_array('spasi_ganda', $categories, true) && count($multiSpaceIssues) >= 4, 'Rejects >= 2 consecutive spaces / NBSP across paragraphs, EN abstract, and references');
assertTrue(($multiSpaceIssues[0]['severity'] ?? '') === 'error', 'Marks >= 2 consecutive spaces rule as strict error severity');
assertTrue(LanguageAuditor::normalizeParagraphSpacing("Kata   satu\t\u{00A0}dua    tiga.") === 'Kata satu dua tiga.', 'normalizeParagraphSpacing collapses tabs, NBSP, and multiple spaces into 1 space');
assertTrue(!in_array('gorontalo', $foundTokens, true), 'Does NOT false-positive author affiliation city Gorontalo');
assertTrue(!in_array('zakaria', $foundTokens, true), 'Does NOT false-positive author surname Zakaria');
assertTrue(!in_array('puskesmas', $foundTokens, true), 'Does NOT false-positive medical/health term puskesmas');
assertTrue(!in_array('dilakukan', $foundTokens, true), 'Does NOT false-positive valid affixed Indonesian word dilakukan');

// 3. Test JatsXmlGenerator + JatsHtmlRenderer
$articleFull = array_merge($articleAuditInput, [
    'submission_id' => 76,
    'elocation_id' => 'e76',
    'article_type' => 'ORIGINAL ARTICLE',
    'corresponding_name' => 'Fatmah Zakaria',
    'corresponding_email' => 'fatmahzakaria@umgo.ac.id',
    'doi' => '10.5281/zenodo.21865626',
    'review_editor' => 'Hikmawati (Poltekkes Kendari)',
    'published_date' => 'March 30, 2024',
    'copyright_year' => '2024',
    'volume' => '1',
    'issue_number' => '1',
    'article_url' => 'https://kisiberkelanjutan.com/index.php/smk/article/view/76',
    'sections' => [
        'pendahuluan' => [['type' => 'paragraph', 'text' => "Paragraf   pendahuluan\u{00A0}\u{00A0}dengan   spasi berlebih."]],
        'metode' => [['type' => 'paragraph', 'text' => 'Paragraf metode.']],
        'hasil' => [$formattedTbl],
        'pembahasan' => [
            ['type' => 'subheading', 'text' => 'Sub Judul Level 2'],
            ['type' => 'subheading_l3', 'text' => 'Sub Sub Judul Level 3'],
            ['type' => 'paragraph', 'text' => 'Paragraf pembahasan.'],
        ],
        'kesimpulan_saran' => [['type' => 'paragraph', 'text' => 'Paragraf simpulan.']],
    ],
]);

$xml = JatsXmlGenerator::generate($articleFull);
$dom = new DOMDocument();
assertTrue($dom->loadXML($xml) !== false, 'JatsXmlGenerator produces well-formed XML');
assertTrue(strpos($xml, '<table-wrap-foot>') !== false, 'JATS XML contains <table-wrap-foot>');
assertTrue(strpos($xml, 'frame="hsides" rules="groups"') !== false, 'JATS XML table uses three-line frame/rules');
assertTrue(strpos($xml, 'Paragraf pendahuluan dengan spasi berlebih.') !== false, 'JatsXmlGenerator auto-normalizes multiple consecutive spaces in paragraphs to 1 space');

$html = JatsHtmlRenderer::renderFullTextHtml($xml, ['include_abstract' => true]);
assertTrue(strpos($html, 'kisi-jats-table-foot') !== false, 'JatsHtmlRenderer renders table footnotes');
assertTrue(strpos($html, 'kisi-row-group') !== false, 'JatsHtmlRenderer renders variable group rows');
assertTrue(strpos($html, 'kisi-cell-subitem') !== false, 'JatsHtmlRenderer renders indented subitems');
assertTrue(strpos($html, 'kisi-row-total') !== false, 'JatsHtmlRenderer renders total rows');

// 4. Test DocxGenerator + DocxParser round-trip
$masterDocx = $root . '/resources/master_template.docx';
$tmpDocx = tempnam(sys_get_temp_dir(), 'kisi_test_') . '.docx';
$genOk = DocxGenerator::generate($articleFull, $masterDocx, $tmpDocx);
assertTrue($genOk && file_exists($tmpDocx), 'DocxGenerator generates DOCX from master template');

$parsed = DocxParser::parse($tmpDocx);
assertTrue(!empty($parsed['sections']['hasil']), 'DocxParser parses HASIL section back');
$parsedHasTable = false;
$parsedHasFootnote = false;
foreach ($parsed['sections']['hasil'] as $blk) {
    if (($blk['type'] ?? '') === 'table') {
        $parsedHasTable = true;
        if (strpos((string) ($blk['footnote'] ?? ''), 'Chi-square') !== false) {
            $parsedHasFootnote = true;
        }
    }
}
assertTrue($parsedHasTable, 'DocxParser extracts table from generated DOCX');
assertTrue($parsedHasFootnote, 'DocxParser re-attaches table footnote below table');
$introParaText = (string) ($parsed['sections']['pendahuluan'][0]['text'] ?? '');
assertTrue($introParaText === 'Paragraf pendahuluan dengan spasi berlebih.', 'DOCX round-trip enforces strictly 1 space inside paragraphs');
@unlink($tmpDocx);

// 5. Test Abstract-Exempt Categories (DATA REPORT & LETTER)
assertTrue(LanguageAuditor::isNoAbstractArticleType('LETTER') === true, 'Recognizes LETTER as abstract-exempt category');
assertTrue(LanguageAuditor::isNoAbstractArticleType('DATA REPORT') === true, 'Recognizes DATA REPORT as abstract-exempt category');
assertTrue(LanguageAuditor::isNoAbstractArticleType('ORIGINAL ARTICLE') === false, 'Keeps ORIGINAL ARTICLE with structured abstract');

$letterData = [
    'submission_id' => 32,
    'elocation_id' => 'e32',
    'article_type' => 'LETTER',
    'title_id' => 'Sosialisasi Dampak dan Pencegahan TB dan HIV pada Remaja',
    'title_en' => 'Health Education on the Impacts and Prevention of Tuberculosis and HIV Infections',
    'authors' => [
        ['name' => 'Lena Atoy', 'affiliation' => 'Poltekkes Kemenkes Kendari', 'email' => '', 'is_corresponding' => false],
        ['name' => 'Hikmawati', 'affiliation' => 'Poltekkes Kemenkes Kendari', 'email' => 'hikma2714@gmail.com', 'is_corresponding' => true],
    ],
    'corresponding_name' => 'Hikmawati',
    'corresponding_email' => 'hikma2714@gmail.com',
    'citation' => 'Atoy et al., (2024). Health Education...',
    'doi' => '10.5281/zenodo.23914666',
    'review_editor' => 'Ainul Rafiq',
    'published_date' => 'December 18, 2024',
    'copyright_year' => '2024',
    'volume' => '1',
    'issue_number' => '4',
    'funding' => 'Poltekkes Kemenkes Kendari',
    'competing_interests' => 'The authors have declared that no competing interests exist.',
    'abstract_id' => ['pendahuluan_metode' => 'Seharusnya diabaikan untuk Letter.', 'hasil' => '', 'kesimpulan_saran' => ''],
    'keywords_id' => 'Tuberkulosis; HIV',
    'abstract_en' => ['intro_methods' => 'Should be omitted.', 'results' => '', 'conclusions_recommendations' => ''],
    'keywords_en' => 'Tuberculosis; HIV',
    'sections' => [
        'badan_artikel' => [
            ['type' => 'paragraph', 'text' => 'Gambar 1. Dokumentasi Pelaksanaan Sosialisasi'],
            ['type' => 'paragraph', 'text' => 'Penyakit infeksi seperti tuberkulosis dan HIV masih menjadi analisa masalah kesehatan.'],
        ],
        'pendahuluan' => [],
        'metode' => [],
        'hasil' => [],
        'pembahasan' => [],
        'kesimpulan_saran' => [],
    ],
    'referensi' => ['Tim Riskesdas 2018. Laporan Nasional Riskesdas 2018. Jakarta: LPB; 2019.'],
];

$letterAudit = LanguageAuditor::audit($letterData, ['body_lang' => 'id']);
$letterTokens = array_map(fn ($i) => strtolower((string) $i['found']), $letterAudit['issues']);
assertTrue(in_array('analisa', $letterTokens, true), 'LanguageAuditor audits direct body (badan_artikel) of LETTER articles');

$letterXml = JatsXmlGenerator::generate($letterData);
$letterDom = new DOMDocument();
assertTrue($letterDom->loadXML($letterXml) !== false, 'JatsXmlGenerator generates well-formed XML for LETTER');
assertTrue(strpos($letterXml, 'article-type="letter"') !== false, 'JATS root sets article-type="letter"');
assertTrue(strpos($letterXml, '<abstract') === false && strpos($letterXml, '<trans-abstract') === false, 'JATS XML omits narrative abstract for LETTER');
assertTrue(strpos($letterXml, '<kwd-group xml:lang="id">') !== false && strpos($letterXml, '<kwd>Tuberkulosis</kwd>') !== false, 'JATS XML keeps mandatory Indonesian keywords for LETTER');
assertTrue(strpos($letterXml, '<kwd-group xml:lang="en">') !== false && strpos($letterXml, '<kwd>Tuberculosis</kwd>') !== false, 'JATS XML keeps mandatory English keywords for LETTER');
assertTrue(strpos($letterXml, 'PENDAHULUAN') === false, 'JATS XML emits direct body without forced PENDAHULUAN heading for LETTER');

$letterHtml = JatsHtmlRenderer::renderFullTextHtml($letterXml, ['include_abstract' => true]);
assertTrue(strpos($letterHtml, 'Seharusnya diabaikan untuk Letter.') === false && strpos($letterHtml, 'Should be omitted.') === false, 'JatsHtmlRenderer omits narrative abstract text for LETTER');
assertTrue(strpos($letterHtml, 'Kata Kunci:') !== false && strpos($letterHtml, 'Tuberkulosis') !== false, 'JatsHtmlRenderer renders mandatory keywords for LETTER');
assertTrue(strpos($letterHtml, 'kisi-sec-body') !== false && strpos($letterHtml, 'Dokumentasi Pelaksanaan Sosialisasi') !== false, 'JatsHtmlRenderer renders direct body paragraphs of LETTER');

$letterV3Data = array_merge($letterData, [
    'volume' => '3',
    'sdgs_id' => 'Kegiatan ini berkontribusi pada TPB Tujuan 3: kehidupan sehat dan sejahtera.',
    'sdgs_en' => 'This activity contributes to SDG 3: good health and well-being.',
]);
$letterV3Xml = JatsXmlGenerator::generate($letterV3Data);
$letterV3Dom = new DOMDocument();
assertTrue($letterV3Dom->loadXML($letterV3Xml) !== false, 'JatsXmlGenerator generates well-formed XML for Vol 3+ LETTER');
assertTrue(strpos($letterV3Xml, 'SDGs Contribution (ID)') !== false && strpos($letterV3Xml, 'SDGs Contribution (EN)') !== false, 'JATS XML keeps mandatory TPB/SDGs contribution for LETTER (Vol 3+)');
assertTrue(strpos($letterV3Xml, '</funding-group>') < strpos($letterV3Xml, '<custom-meta-group>'), 'JATS XML emits <custom-meta-group> after <funding-group> per JATS 1.2 DTD');
$letterV3Html = JatsHtmlRenderer::renderFullTextHtml($letterV3Xml, ['include_abstract' => true]);
assertTrue(
    strpos($letterV3Html, 'Kontribusi terhadap Target Pembangunan Berkelanjutan') !== false
        && strpos($letterV3Html, 'Kontribusi terhadap Target Pembangunan Berkelanjutan') < strpos($letterV3Html, 'Kata Kunci:'),
    'JatsHtmlRenderer renders TPB/SDGs contribution before Keywords for LETTER (Vol 3+)'
);

$tmpLetterV3Docx = tempnam(sys_get_temp_dir(), 'kisi_lv3_') . '.docx';
assertTrue(DocxGenerator::generate($letterV3Data, $masterDocx, $tmpLetterV3Docx), 'DocxGenerator builds LETTER Vol 3+ DOCX with SDGs + Keywords rows');
$lv3Zip = new ZipArchive();
$lv3DocXml = ($lv3Zip->open($tmpLetterV3Docx) === true) ? (string) $lv3Zip->getFromName('word/document.xml') : '';
if ($lv3Zip->numFiles > 0) {
    $lv3Zip->close();
}
assertTrue(
    $lv3DocXml !== ''
        && strpos($lv3DocXml, 'ABSTRAK') === false
        && strpos($lv3DocXml, 'ABSTRACT') === false
        && strpos($lv3DocXml, 'Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)') !== false
        && strpos($lv3DocXml, 'Contribution to Sustainable Development Goals (SDGs)') !== false
        && strpos($lv3DocXml, 'Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)') < strpos($lv3DocXml, 'Kata Kunci')
        && strpos($lv3DocXml, 'Contribution to Sustainable Development Goals (SDGs)') < strpos($lv3DocXml, 'Keywords'),
    'LETTER Vol 3+ DOCX places TPB/SDGs before Kata Kunci (Row 5) and SDGs before Keywords (Row 6) without narrative ABSTRAK/ABSTRACT'
);
$lv3Parsed = DocxParser::parse($tmpLetterV3Docx);
assertTrue(
    strpos($lv3Parsed['title_id'] ?? '', 'Sosialisasi Dampak') !== false
        && strpos($lv3Parsed['title_en'] ?? '', 'Health Education on the Impacts') !== false
        && strpos($lv3Parsed['sdgs_id'] ?? '', 'Tujuan 3') !== false
        && strpos($lv3Parsed['sdgs_en'] ?? '', 'SDG 3') !== false
        && strpos($lv3Parsed['keywords_id'] ?? '', 'Tuberkulosis') !== false
        && strpos($lv3Parsed['keywords_en'] ?? '', 'Tuberculosis') !== false
        && !empty($lv3Parsed['sections']['badan_artikel']),
    'DocxParser round-trips bilingual titles, TPB/SDGs, Keywords, and direct body from LETTER DOCX'
);
@unlink($tmpLetterV3Docx);

$dataReportData = array_merge($letterData, [
    'article_type' => 'DATA REPORT',
    'sections' => [
        'badan_artikel' => [
            ['type' => 'paragraph', 'text' => 'Laporan data penelitian surveilans kesehatan masyarakat di wilayah pesisir.'],
            $formattedTbl,
        ],
        'pendahuluan' => [],
        'metode' => [],
        'hasil' => [],
        'pembahasan' => [],
        'kesimpulan_saran' => [],
    ],
]);
$drXml = JatsXmlGenerator::generate($dataReportData);
assertTrue(strpos($drXml, 'article-type="data-report"') !== false, 'JATS root sets article-type="data-report" for DATA REPORT');
assertTrue(strpos($drXml, '<abstract') === false, 'JATS XML omits abstract for DATA REPORT');

$tmpDrDocx = tempnam(sys_get_temp_dir(), 'kisi_dr_') . '.docx';
$drOk = DocxGenerator::generate($dataReportData, $masterDocx, $tmpDrDocx);
assertTrue($drOk && file_exists($tmpDrDocx), 'DocxGenerator generates DATA REPORT DOCX without abstract rows');

$drZip = new ZipArchive();
$drDocXml = ($drZip->open($tmpDrDocx) === true) ? (string) $drZip->getFromName('word/document.xml') : '';
if ($drZip->numFiles > 0) {
    $drZip->close();
}
assertTrue($drDocXml !== '' && strpos($drDocXml, 'ABSTRAK') === false && strpos($drDocXml, 'ABSTRACT') === false, 'DATA REPORT DOCX removes ABSTRAK/ABSTRACT rows from front-matter table');
assertTrue(strpos($drDocXml, 'Kata Kunci') !== false && strpos($drDocXml, 'Tuberkulosis; HIV') !== false && strpos($drDocXml, 'Keywords') !== false, 'DATA REPORT DOCX keeps mandatory Keywords rows');
assertTrue(strpos($drDocXml, 'DATA REPORT') !== false && strpos($drDocXml, 'PENDAHULUAN') === false, 'DATA REPORT DOCX labels category DATA REPORT and goes straight into body prose');

$drParsed = DocxParser::parse($tmpDrDocx);
assertTrue(mb_strtoupper((string) ($drParsed['article_type'] ?? ''), 'UTF-8') === 'DATA REPORT', 'DocxParser detects DATA REPORT article_type');
assertTrue(!empty($drParsed['sections']['badan_artikel']), 'DocxParser restores direct body content into sections[badan_artikel] without PENDAHULUAN');
@unlink($tmpDrDocx);

// 6. Verify bundled Kisi Berkelanjutan favicon resource exists and is valid PNG
$favFile = $root . '/resources/kisi-favicon.png';
assertTrue(file_exists($favFile) && filesize($favFile) > 1000, 'Bundled Kisi Berkelanjutan favicon PNG exists');

// 7. Verify Indonesian month enforcement across ALL volumes (Vol 1, 2, 3+)
assertTrue(!LanguageAuditor::isVolume3Plus('1') && !LanguageAuditor::isVolume3Plus('2'), 'Volumes 1 and 2 use archive template mode');
assertTrue(LanguageAuditor::isVolume3Plus('3') && LanguageAuditor::isVolume3Plus('Vol. 4'), 'Volumes 3+ activate the new template mode');
assertTrue(
    LanguageAuditor::formatIndonesianFooterIssueLine('1', '1', 'January-March 2024', '2024') === 'Volume 1 Nomor 1, Januari-Maret 2024',
    'Vol 1 footer deduplicates year and uses Indonesian months'
);
assertTrue(
    LanguageAuditor::formatIndonesianFooterIssueLine('2', '4', 'October - December', '2025') === 'Volume 2 Nomor 4, Oktober-Desember 2025',
    'Vol 2 footer translates October-December to Oktober-Desember'
);
assertTrue(
    LanguageAuditor::formatIndonesianFooterIssueLine('3', '3', 'July - September 2026', '2026') === 'Volume 3 Nomor 3, Juli-September 2026',
    'Vol 3 footer translates July - September to Juli-September'
);
assertTrue(
    LanguageAuditor::translateMonthsToIndonesian('May-August 2026 & Dec 2025') === 'Mei-Agustus 2026 & Desember 2025',
    'Translates May, August, and Dec to Mei, Agustus, and Desember'
);

// Check Vol 1-2 DOCX preserves re-typeset box AND translates English footer month if accidentally provided
$vol1DocxTest = array_merge($articleFull, [
    'volume' => '1',
    'issue_number' => '1',
    'footer_issue_line' => 'Volume 1 Nomor 1, January-March 2024',
]);
$tmpV1Docx = tempnam(sys_get_temp_dir(), 'kisi_v1_') . '.docx';
assertTrue(DocxGenerator::generate($vol1DocxTest, $masterDocx, $tmpV1Docx), 'DocxGenerator builds Vol 1-2 archive DOCX');
$v1Zip = new ZipArchive();
$v1DocXml = '';
$v1FooterXml = '';
if ($v1Zip->open($tmpV1Docx) === true) {
    $v1DocXml = (string) $v1Zip->getFromName('word/document.xml');
    $v1FooterXml = (string) $v1Zip->getFromName('word/footer1.xml');
    $v1Zip->close();
}
assertTrue(strpos($v1DocXml, 're-typeset in 2026') !== false && strpos($v1DocXml, 'remains neutral') !== false, 'Vol 1-2 DOCX preserves 2026 re-typeset Publisher Note box');
assertTrue(strpos($v1DocXml, 'Received:') === false && strpos($v1DocXml, 'Accepted:') === false, 'Vol 1-2 DOCX omits Received/Accepted sidebar fields');
assertTrue(strpos($v1FooterXml, 'Januari-Maret 2024') !== false && strpos($v1FooterXml, 'January') === false, 'Vol 1-2 DOCX footer converts English month to Indonesian');
@unlink($tmpV1Docx);

// 8. Verify Volume 3+ Template (Received, Accepted, Contributor's Roles, TPB/SDGs, No re-typeset 2026 box, Indonesian Footer)
$vol3Data = [
    'submission_id' => 84,
    'elocation_id' => 'e84',
    'article_type' => 'CASE REPORT',
    'title_id' => 'Laporan Kasus: Asuhan Kebidanan pada Bayi Usia 7 Bulan',
    'title_en' => 'Case Report: Midwifery Care for a 7-Month-Old Infant',
    'authors' => [
        ['name' => 'Ain Rositahur Amalia Putri', 'affiliation' => 'Poltekkes Kemenkes Surabaya, Indonesia', 'email' => 'ain@example.com', 'is_corresponding' => true],
        ['name' => 'Suryaningsih', 'affiliation' => 'Poltekkes Kemenkes Surabaya, Indonesia', 'email' => '', 'is_corresponding' => false],
    ],
    'corresponding_name' => 'Ain Rositahur Amalia Putri',
    'corresponding_email' => 'ain@example.com',
    'citation' => 'Putri et al., (2026). Case Report: Midwifery Care... 3(3), e84.',
    'doi' => '10.5281/zenodo.23490319',
    'review_editor' => 'Inda Corniawati, SST., M.Keb (Poltekkes Kemenkes Kaltim, Indonesia)',
    'received_date' => 'August 11, 2026',
    'accepted_date' => 'September 25, 2026',
    'published_date' => 'September 30, 2026',
    'copyright_year' => '2026',
    'volume' => '3',
    'issue_number' => '3',
    'footer_issue_line' => 'Volume 3 Nomor 3, July-September 2026',
    'article_url' => 'https://kisiberkelanjutan.com/index.php/smk/article/view/84',
    'funding' => 'None',
    'competing_interests' => 'The authors have declared that no competing interests exist.',
    'contributor_roles' => 'ARAP (Conceptualization, Data Curation, Writing – Original Draft Preparation), S (Supervision, Validation).',
    'retypeset_note' => "This article was re-typeset in 2026 to standardize the journal's visual layout.",
    'abstract_id' => [
        'pendahuluan_metode' => 'Periode usia bayi memerlukan pemantauan gizi.',
        'hasil' => 'Berat badan bayi meningkat menjadi 6,1 kg.',
        'kesimpulan_saran' => 'Stimulasi pijat bayi membantu kenaikan berat badan.',
    ],
    'keywords_id' => 'Asuhan kebidanan; Bayi; Pijat bayi',
    'sdgs_id' => 'Laporan kasus ini berkontribusi pada pencapaian Tujuan Pembangunan Berkelanjutan (TPB/SDGs) Tujuan 2 dan Tujuan 3.',
    'abstract_en' => [
        'intro_methods' => 'Infancy requires close nutritional monitoring.',
        'results' => 'Infant body weight increased to 6.1 kg.',
        'conclusions_recommendations' => 'Infant massage therapy helps improve weight gain.',
    ],
    'keywords_en' => 'Infant; Infant massage; Midwifery care',
    'sdgs_en' => 'This case report contributes to achieving the Sustainable Development Goals (SDGs) Goal 2 and Goal 3.',
    'sections' => [
        'pendahuluan' => [['type' => 'paragraph', 'text' => 'Berat badan kurang pada bayi masih menjadi tantangan kesehatan masyarakat.']],
        'metode' => [['type' => 'paragraph', 'text' => 'Studi kasus dilaksanakan melalui tiga kali kunjungan rumah.']],
        'hasil' => [$formattedTbl],
        'pembahasan' => [['type' => 'paragraph', 'text' => 'Intervensi edukasi gizi dan pijat bayi menunjukkan hasil positif.']],
        'kesimpulan_saran' => [['type' => 'paragraph', 'text' => 'Pemantauan rutin perlu dilakukan setiap bulan.']],
    ],
    'referensi' => ['Kulkarni A, et al. Massage and touch therapy in neonates. Indian Pediatr. 2010;47(9):771-6.'],
];

$tmpV3Docx = tempnam(sys_get_temp_dir(), 'kisi_v3_') . '.docx';
assertTrue(DocxGenerator::generate($vol3Data, $masterDocx, $tmpV3Docx), 'DocxGenerator builds Volume 3+ DOCX');
$v3Zip = new ZipArchive();
$v3DocXml = '';
$v3Footer1 = '';
$v3Footer2 = '';
if ($v3Zip->open($tmpV3Docx) === true) {
    $v3DocXml = (string) $v3Zip->getFromName('word/document.xml');
    $v3Footer1 = (string) $v3Zip->getFromName('word/footer1.xml');
    $v3Footer2 = (string) $v3Zip->getFromName('word/footer2.xml');
    $v3Zip->close();
}
assertTrue(strpos($v3DocXml, 'Received:') !== false && strpos($v3DocXml, 'August 11, 2026') !== false, 'Vol 3+ DOCX includes Received date in sidebar');
assertTrue(strpos($v3DocXml, 'Accepted:') !== false && strpos($v3DocXml, 'September 25, 2026') !== false, 'Vol 3+ DOCX includes Accepted date in sidebar');
assertTrue(strpos($v3DocXml, 'Roles:') !== false && strpos($v3DocXml, 'ARAP (Conceptualization') !== false, 'Vol 3+ DOCX includes Contributor Roles in sidebar');
assertTrue(strpos($v3DocXml, 'TPB/SDGs') !== false && strpos($v3DocXml, 'w:fill="E8E8E8"') !== false, 'Vol 3+ DOCX renders shaded TPB/SDGs Indonesian box');
assertTrue(strpos($v3DocXml, 'Contribution to Sustainable Development Goals (SDGs)') !== false, 'Vol 3+ DOCX renders Contribution to SDGs in English abstract');
assertTrue(strpos($v3DocXml, 're-typeset in 2026') === false && strpos($v3DocXml, '<w:txbxContent') === false, 'Vol 3+ DOCX omits 2026 re-typeset textbox cleanly');
assertTrue(strpos($v3DocXml, 'remains neutral') !== false && strpos($v3DocXml, 'PT Karya Inovasi Berkelanjutan') !== false, 'Vol 3+ DOCX retains clean Publisher Note neutrality declaration');
assertTrue(strpos($v3Footer1, 'Juli-September 2026') !== false && strpos($v3Footer2, 'Juli-September 2026') !== false && strpos($v3Footer1, 'July') === false, 'Vol 3+ DOCX footers render Indonesian months (Juli-September 2026)');

$v3Parsed = DocxParser::parse($tmpV3Docx);
assertTrue($v3Parsed['received_date'] === 'August 11, 2026', 'DocxParser extracts Vol 3+ Received date');
assertTrue($v3Parsed['accepted_date'] === 'September 25, 2026', 'DocxParser extracts Vol 3+ Accepted date');
assertTrue(strpos($v3Parsed['contributor_roles'], 'ARAP (Conceptualization') !== false, 'DocxParser extracts Vol 3+ Contributor Roles');
assertTrue(strpos($v3Parsed['sdgs_id'], 'Tujuan Pembangunan Berkelanjutan') !== false, 'DocxParser extracts Vol 3+ Indonesian SDGs text');
assertTrue(strpos($v3Parsed['sdgs_en'], 'Sustainable Development Goals') !== false, 'DocxParser extracts Vol 3+ English SDGs text');
assertTrue($v3Parsed['volume'] === '3' && strpos($v3Parsed['footer_issue_line'], 'Juli-September 2026') !== false, 'DocxParser extracts Vol 3 footer issue line');
@unlink($tmpV3Docx);

$v3Xml = JatsXmlGenerator::generate($vol3Data);
$v3Dom = new DOMDocument();
assertTrue($v3Dom->loadXML($v3Xml) !== false, 'JatsXmlGenerator generates well-formed XML for Vol 3+');
assertTrue(strpos($v3Xml, '<history>') !== false && strpos($v3Xml, 'date-type="received"') !== false && strpos($v3Xml, 'date-type="accepted"') !== false, 'Vol 3+ JATS XML emits <history> with received and accepted dates');
assertTrue(strpos($v3Xml, 'fn-type="con"') !== false && strpos($v3Xml, 'ARAP (Conceptualization') !== false, 'Vol 3+ JATS XML emits Contributor Roles in <author-notes>');
assertTrue(strpos($v3Xml, 'content-type="sdgs"') !== false, 'Vol 3+ JATS XML emits SDGs sections inside abstracts');
assertTrue(strpos($v3Xml, 're-typeset in 2026') === false, 'Vol 3+ JATS XML omits 2026 re-typeset note in <back>');

$v3Html = JatsHtmlRenderer::renderFullTextHtml($v3Xml, ['include_abstract' => true]);
assertTrue(strpos($v3Html, 'Received:') !== false && strpos($v3Html, 'Accepted:') !== false && strpos($v3Html, 'ARAP (Conceptualization') !== false, 'JatsHtmlRenderer displays Vol 3+ history dates and contributor roles');
assertTrue(strpos($v3Html, 'class="kisi-jats-retypeset-box"') === false && strpos($v3Html, 'TPB/SDGs') !== false, 'JatsHtmlRenderer omits retypeset box and renders TPB/SDGs for Vol 3+');

// 9. Verify Vancouver Citation <-> Bibliography (SUMBER PUSTAKA) Synchronization
assertTrue(
    VancouverFormatter::stripLeadingNumber('1. 1. Ahmed SOM. Exclusive breastfeeding. Clin Nutr. 2023;51:44.') === 'Ahmed SOM. Exclusive breastfeeding. Clin Nutr. 2023;51:44.',
    'VancouverFormatter strips duplicate leading numbers cleanly'
);

$apaJournal = 'Smith, J. A., & Doe, B. C. (2023). Impact of exclusive breastfeeding on growth. J Nutr Health, 12(3), 44-51. https://doi.org/10.1016/j.jnh.2023.01';
$vanJournal = VancouverFormatter::formatReferenceBody($apaJournal);
assertTrue(
    $vanJournal === 'Smith JA, Doe BC. Impact of exclusive breastfeeding on growth. J Nutr Health. 2023;12(3):44-51. doi:10.1016/j.jnh.2023.01',
    'VancouverFormatter converts APA journal article with DOI URL into ICMJE Vancouver format'
);

$apaBook = 'Depkes RI. (2013). Profil Kesehatan Indonesia. Jakarta, Departemen Kesehatan Republik Indonesia.';
$vanBook = VancouverFormatter::formatReferenceBody($apaBook);
assertTrue(
    $vanBook === 'Depkes RI. Profil Kesehatan Indonesia. Jakarta: Departemen Kesehatan Republik Indonesia; 2013.',
    'VancouverFormatter converts APA institutional book entry into Vancouver format'
);

$existingVan = '1.Ahmed SOM, Ashgar RI, Abdelgader AAM. Exclusive breastfeeding. Clin Nutr Open Sci. 2023 Oct 1;51:44-51. doi:10.1016/j.nutos.2023.08.003';
assertTrue(
    VancouverFormatter::formatReferenceBody($existingVan) === 'Ahmed SOM, Ashgar RI, Abdelgader AAM. Exclusive breastfeeding. Clin Nutr Open Sci. 2023 Oct 1;51:44-51. doi:10.1016/j.nutos.2023.08.003',
    'VancouverFormatter preserves existing valid Vancouver references intact'
);

$syncAuditInput = [
    'article_type' => 'ORIGINAL ARTICLE',
    'title_id' => 'Studi Nutrisi Bayi',
    'title_en' => 'Infant Nutrition Study',
    'sections' => [
        'badan_artikel' => [],
        'pendahuluan' => [
            ['type' => 'paragraph', 'text' => 'Berat badan bayi dipengaruhi oleh asupan ASI(1). Namun laporan terdahulu (Notoatmodjo, 2012) juga mencatat kendala pada balita(9).'],
        ],
        'metode' => [],
        'hasil' => [],
        'pembahasan' => [],
        'kesimpulan_saran' => [],
    ],
    'referensi' => [
        '1. Ahmed SOM, Ashgar RI. Exclusive breastfeeding. Clin Nutr Open Sci. 2023;51:44-51.',
        'Depkes RI. (2013). Profil Kesehatan Indonesia. Jakarta: Departemen Kesehatan Republik Indonesia.',
    ],
];
$syncAudit = LanguageAuditor::audit($syncAuditInput, ['body_lang' => 'id']);
$syncCats = array_map(fn ($i) => (string) ($i['category'] ?? ''), $syncAudit['issues']);
assertTrue(in_array('vancouver_reference_style', $syncCats, true), 'LanguageAuditor flags APA-style reference entry in SUMBER PUSTAKA');
assertTrue(in_array('vancouver_citation_sync', $syncCats, true), 'LanguageAuditor flags stray APA in-text citation and out-of-range Vancouver citation (9)');

$vanDocData = array_merge($vol3Data, [
    'sections' => [
        'badan_artikel' => [],
        'pendahuluan' => [
            ['type' => 'paragraph', 'text' => 'Kekurangan zat gizi berdampak pada pertumbuhan(1) serta imunitas bayi(2). Penelitian lanjutan [1,2] menguatkan temuan tersebut.'],
        ],
        'metode' => [],
        'hasil' => [],
        'pembahasan' => [],
        'kesimpulan_saran' => [],
    ],
    'referensi' => [
        '1. Ahmed SOM, Ashgar RI. Exclusive breastfeeding. Clin Nutr Open Sci. 2023;51:44-51. doi:10.1016/j.nutos.2023.08.003',
        $apaBook,
    ],
]);

$tmpVanDocx = tempnam(sys_get_temp_dir(), 'kisi_van_') . '.docx';
assertTrue(DocxGenerator::generate($vanDocData, $masterDocx, $tmpVanDocx), 'DocxGenerator generates Vancouver-synchronized DOCX');
$vanZip = new ZipArchive();
$vanDocXml = ($vanZip->open($tmpVanDocx) === true) ? (string) $vanZip->getFromName('word/document.xml') : '';
if ($vanZip->numFiles > 0) {
    $vanZip->close();
}
assertTrue(strpos($vanDocXml, '1. Ahmed SOM') !== false && strpos($vanDocXml, '1. 1.') === false, 'DOCX SUMBER PUSTAKA renders numbered Vancouver ref #1 without double prefix');
assertTrue(strpos($vanDocXml, '2. Depkes RI. Profil Kesehatan Indonesia. Jakarta: Departemen Kesehatan Republik Indonesia; 2013.') !== false, 'DOCX SUMBER PUSTAKA auto-converts APA ref #2 to numbered Vancouver');

$vanParsed = DocxParser::parse($tmpVanDocx);
assertTrue(count($vanParsed['referensi']) === 2 && strpos($vanParsed['referensi'][1], '2013.') !== false && strpos($vanParsed['referensi'][0], '1.') !== 0, 'DocxParser round-trip preserves 2 references cleanly without duplicated number prefix');
@unlink($tmpVanDocx);

$vanXml = JatsXmlGenerator::generate($vanDocData);
$vanDom = new DOMDocument();
assertTrue($vanDom->loadXML($vanXml) !== false, 'JatsXmlGenerator generates well-formed XML with Vancouver xrefs');
assertTrue(strpos($vanXml, '<xref ref-type="bibr" rid="B1">1</xref>') !== false && strpos($vanXml, '<xref ref-type="bibr" rid="B2">2</xref>') !== false, 'JATS XML links in-text Vancouver citations (1)/(2) via <xref ref-type="bibr">');
assertTrue(strpos($vanXml, '<label>1.</label>') !== false && strpos($vanXml, '<label>2.</label>') !== false, 'JATS XML emits <label>1.</label> and <label>2.</label> in <ref-list>');
assertTrue(strpos($vanXml, 'Jakarta: Departemen Kesehatan Republik Indonesia; 2013.') !== false, 'JATS XML converts <mixed-citation> to Vancouver style');

$vanHtml = JatsHtmlRenderer::renderFullTextHtml($vanXml, ['include_abstract' => true]);
assertTrue(strpos($vanHtml, 'href="#kisi-ref-B1"') !== false && strpos($vanHtml, 'href="#kisi-ref-B2"') !== false, 'JatsHtmlRenderer links in-text Vancouver citations directly to #kisi-ref-B1/#kisi-ref-B2');
assertTrue(strpos($vanHtml, 'id="kisi-ref-B2"') !== false && strpos($vanHtml, '>1. Ahmed SOM') === false, 'JatsHtmlRenderer renders clean <ol> numbered bibliography without double 1. 1.');

// 10. Verify Style-Aware OJS References Menu Formatting (Vancouver / IEEE / APA)
assertTrue(VancouverFormatter::resolveReferenceStyle('auto') === 'vancouver', 'Default journal reference style resolves to vancouver');
assertTrue(VancouverFormatter::resolveReferenceStyle('vancouver-brackets') === 'vancouver', 'Resolves CSL vancouver variants to vancouver');
assertTrue(VancouverFormatter::resolveReferenceStyle('apa-7th-edition') === 'apa', 'Resolves CSL APA variants to apa');
assertTrue(VancouverFormatter::resolveReferenceStyle('ieee') === 'ieee', 'Resolves CSL IEEE to ieee');

$rawRefsMixed = [
    'Smith, J. A., & Doe, B. C. (2023). Impact of exclusive breastfeeding on growth. J Nutr Health, 12(3), 44-51. https://doi.org/10.1016/j.jnh.2023.01',
    'Depkes RI. (2013). Profil Kesehatan Indonesia. Jakarta, Departemen Kesehatan Republik Indonesia.',
];

$ojsBlockVan = VancouverFormatter::formatCitationsRawBlock($rawRefsMixed, 'vancouver');
$vanLines = explode("\n", $ojsBlockVan);
assertTrue(
    count($vanLines) === 2
        && strpos($vanLines[0], '1. Smith JA, Doe BC.') === 0
        && strpos($vanLines[1], '2. Depkes RI. Profil Kesehatan Indonesia. Jakarta: Departemen Kesehatan Republik Indonesia; 2013.') === 0,
    'formatCitationsRawBlock builds numbered OJS References block in Vancouver style'
);

$ojsBlockIeee = VancouverFormatter::formatCitationsRawBlock($rawRefsMixed, 'ieee');
$ieeeLines = explode("\n", $ojsBlockIeee);
assertTrue(
    count($ieeeLines) === 2 && strpos($ieeeLines[0], '[1] Smith JA, Doe BC.') === 0 && strpos($ieeeLines[1], '[2] Depkes RI.') === 0,
    'formatCitationsRawBlock supports IEEE style formatting for OJS References menu'
);

$vanSample = 'Smith JA, Doe BC. Impact of exclusive breastfeeding. J Nutr Health. 2023;12(3):44-51. doi:10.1016/j.jnh.2023.01';
$ojsBlockApa = VancouverFormatter::formatCitationsRawBlock([$vanSample], 'apa');
assertTrue(
    strpos($ojsBlockApa, 'Smith, J. A., & Doe, B. C. (2023).') === 0
        && strpos($ojsBlockApa, 'https://doi.org/10.1016/j.jnh.2023.01') !== false,
    'formatCitationsRawBlock converts Vancouver reference cleanly to APA when journal style is APA'
);

// 11. Verify JatsHtmlRenderer full-text abstract resilience across external JATS variants
$namespacedXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<article xmlns="https://jats.nlm.nih.gov/publishing/1.2/" xmlns:xlink="http://www.w3.org/1999/xlink" article-type="research-article">
  <front>
    <article-meta>
      <title-group><article-title>Studi Lapangan</article-title></title-group>
      <abstract xml:lang="id">
        <sec><title>Pendahuluan</title><p>Paragraf satu.</p><p>Paragraf dua.</p></sec>
      </abstract>
      <abstract xml:lang="en">
        <p>English standalone paragraph abstract.</p>
      </abstract>
    </article-meta>
  </front>
  <body><sec id="s1"><title>PENDAHULUAN</title><p>Isi naskah.</p></sec></body>
</article>
XML;
$nsHtml = JatsHtmlRenderer::renderFullTextHtml($namespacedXml, ['include_abstract' => true]);
assertTrue(
    strpos($nsHtml, 'Paragraf satu.') !== false
        && strpos($nsHtml, 'Paragraf dua.') !== false
        && strpos($nsHtml, 'English standalone paragraph abstract.') !== false,
    'JatsHtmlRenderer renders namespaced JATS XML abstracts, multi-paragraph <sec>, and second <abstract xml:lang="en">'
);

$englishOnlyXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<article article-type="research-article">
  <front>
    <article-meta>
      <abstract xml:lang="id"></abstract>
      <trans-abstract xml:lang="en"><p>Visible English only abstract.</p></trans-abstract>
    </article-meta>
  </front>
  <body><sec id="s1"><title>INTRODUCTION</title><p>Body text.</p></sec></body>
</article>
XML;
$enOnlyHtml = JatsHtmlRenderer::renderFullTextHtml($englishOnlyXml, ['include_abstract' => true]);
assertTrue(
    strpos($enOnlyHtml, 'id="kisi-abs-pane-en"') !== false
        && strpos($enOnlyHtml, 'style="display:block;">') !== false
        && strpos($enOnlyHtml, 'Visible English only abstract.') !== false,
    'JatsHtmlRenderer ensures English-only or empty-primary JATS abstract stays visibly displayed (never hidden)'
);

// 12. Verify English-Only Form Mode (form_mode = 'en') end-to-end across Auditor, Restructurer, DOCX & JATS XML
$enFormArticle = [
    'submission_id' => 105,
    'elocation_id' => 'e105',
    'article_type' => 'ORIGINAL ARTICLE',
    'form_mode' => 'en',
    'title_id' => '',
    'title_en' => 'Effectiveness of Community Midwifery Telemonitoring in Rural Maternal Care',
    'authors' => [
        ['name' => 'Rina Sari', 'affiliation' => 'Faculty of Health Sciences, Jakarta', 'is_corresponding' => true],
        ['name' => 'John Tan', 'affiliation' => 'Public Health Institute, Bandung', 'is_corresponding' => false],
    ],
    'corresponding_name' => 'Rina Sari',
    'corresponding_email' => 'rina@example.ac.id',
    'citation' => 'Sari, R., & Tan, J. (2026). Effectiveness of Community Midwifery Telemonitoring. Kisi Berkelanjutan, 3(3), e105.',
    'doi' => '10.5281/zenodo.999999',
    'review_editor' => 'Dr. Andi Wijaya (Universitas Indonesia)',
    'received_date' => 'August 11, 2026',
    'accepted_date' => 'September 25, 2026',
    'published_date' => 'September 30, 2026',
    'copyright_year' => '2026',
    'volume' => '3',
    'issue_number' => '3',
    'footer_issue_line' => 'Volume 3 Nomor 3, Juli-September 2026',
    'article_url' => 'https://kisiberkelanjutan.com/index.php/smk/article/view/105',
    'funding' => 'None',
    'competing_interests' => 'The authors have declared that no competing interests exist.',
    'contributor_roles' => 'RS (Conceptualization, Writing), JT (Formal Analysis).',
    'retypeset_note' => '',
    'abstract_id' => ['pendahuluan_metode' => '', 'hasil' => '', 'kesimpulan_saran' => ''],
    'keywords_id' => '',
    'sdgs_id' => '',
    'abstract_en' => [
        'intro_methods' => '',
        'results' => '',
        'conclusions_recommendations' => '',
        'raw' => 'Telemonitoring improves antenatal follow-up adherence in remote areas. We conducted a quasi-experimental study involving 120 pregnant women. Results showed that antenatal visits increased significantly (p < 0.01) by 34%. In conclusion, community telemonitoring supports safer rural maternal outcomes.',
    ],
    'keywords_en' => 'Maternal health; Midwifery; Telemonitoring',
    'sdgs_en' => 'This study contributes to achieving the Sustainable Development Goals (SDGs) Goal 3.',
    'sections' => [
        'pendahuluan' => [['type' => 'paragraph', 'text' => 'Maternal mortality remains elevated in  rural districts due to delayed follow-up [1].']],
        'metode' => [['type' => 'paragraph', 'text' => 'A prospective cohort was observed across six primary health centers.']],
        'hasil' => [['type' => 'paragraph', 'text' => 'Adherence improved from 58% to 92% among enrolled mothers.']],
        'pembahasan' => [['type' => 'paragraph', 'text' => 'Digital midwifery reminders strengthen continuity of care [1].']],
        'kesimpulan_saran' => [['type' => 'paragraph', 'text' => 'Routine deployment of telemonitoring is recommended.']],
    ],
    'referensi' => ['World Health Organization. Recommendations on antenatal care for a positive pregnancy experience. Geneva: WHO; 2022.'],
];

assertTrue(LanguageAuditor::isEnglishOnlyArticle($enFormArticle) === true, 'LanguageAuditor detects explicit English-only form_mode');
assertTrue(LanguageAuditor::isEnglishOnlyArticle(['form_mode' => 'bilingual', 'title_en' => 'Test']) === false, 'LanguageAuditor respects explicit bilingual form_mode');
assertTrue(LanguageAuditor::isEnglishOnlyArticle(['title_en' => 'English Only', 'abstract_en' => ['intro_methods' => 'Text']]) === true, 'LanguageAuditor auto-detects English-only content');

$restructuredEnOnly = GeminiRestructurer::restructureLocally($enFormArticle);
assertTrue(
    trim($restructuredEnOnly['abstract_id']['pendahuluan_metode'] ?? '') === ''
        && trim($restructuredEnOnly['abstract_en']['intro_methods'] ?? '') !== ''
        && trim($restructuredEnOnly['abstract_en']['results'] ?? '') !== ''
        && trim($restructuredEnOnly['abstract_en']['conclusions_recommendations'] ?? '') !== '',
    'GeminiRestructurer splits single-paragraph abstract_en and keeps abstract_id empty in English-only mode'
);

$auditEnOnly = LanguageAuditor::audit($restructuredEnOnly);
$auditFieldLabels = array_map(static fn($it) => (string) ($it['field'] ?? ''), $auditEnOnly['issues'] ?? []);
assertTrue(
    !in_array('Judul (ID)', $auditFieldLabels, true) && count($auditEnOnly['issues'] ?? []) >= 1,
    'LanguageAuditor audits English body spacing issues without checking unused Indonesian title/abstract fields'
);

$tmpEnDocx = tempnam(sys_get_temp_dir(), 'kisi_en_') . '.docx';
assertTrue(DocxGenerator::generate($restructuredEnOnly, $masterDocx, $tmpEnDocx), 'DocxGenerator builds English-only Vol 3+ DOCX');
$enZip = new ZipArchive();
$enDocXml = '';
if ($enZip->open($tmpEnDocx) === true) {
    $enDocXml = (string) $enZip->getFromName('word/document.xml');
    $enZip->close();
}
assertTrue(substr_count($enDocXml, 'Effectiveness of Community Midwifery Telemonitoring in Rural Maternal Care') === 1, 'English-only DOCX renders English title once (not duplicated)');
assertTrue(strpos($enDocXml, '* Corresponding author: Rina Sari') !== false && strpos($enDocXml, 'Penulis koresponden') === false, 'English-only DOCX uses Corresponding author English label');
assertTrue(strpos($enDocXml, '>ABSTRAK<') === false && strpos($enDocXml, '>ABSTRACT<') !== false, 'English-only DOCX removes empty ABSTRAK section while keeping ABSTRACT');
assertTrue(strpos($enDocXml, 'Contribution to Sustainable Development Goals (SDGs)') !== false, 'English-only Vol 3+ DOCX retains Contribution to SDGs section');

$enParsedDocx = DocxParser::parse($tmpEnDocx);
assertTrue(
    strpos($enParsedDocx['title_en'] ?? '', 'Effectiveness of Community Midwifery Telemonitoring') !== false
        && trim((string) ($enParsedDocx['title_id'] ?? '')) === ''
        && ($enParsedDocx['corresponding_name'] ?? '') === 'Rina Sari'
        && ($enParsedDocx['corresponding_email'] ?? '') === 'rina@example.ac.id'
        && trim((string) ($enParsedDocx['abstract_en']['intro_methods'] ?? '')) !== ''
        && strpos($enParsedDocx['sdgs_en'] ?? '', 'Sustainable Development Goals') !== false,
    'DocxParser cleanly round-trips English-only DOCX title, corresponding author, structured English abstract, and SDGs EN'
);
@unlink($tmpEnDocx);

$enJatsXml = JatsXmlGenerator::generate($restructuredEnOnly);
$enJatsDom = new DOMDocument();
assertTrue($enJatsDom->loadXML($enJatsXml) !== false, 'JatsXmlGenerator generates well-formed XML for English-only mode');
assertTrue(preg_match('/<article\b[^>]*\barticle-type="research-article"[^>]*\bxml:lang="en"/i', $enJatsXml) === 1, 'English-only JATS root sets xml:lang="en"');
assertTrue(strpos($enJatsXml, '<trans-title-group') === false && strpos($enJatsXml, '<abstract xml:lang="en">') !== false && strpos($enJatsXml, '<trans-abstract') === false, 'English-only JATS emits primary <abstract xml:lang="en"> without duplicate <trans-title-group> or <trans-abstract>');
assertTrue(strpos($enJatsXml, '* Corresponding author: Rina Sari') !== false, 'English-only JATS uses Corresponding author label');

$enRenderedHtml = JatsHtmlRenderer::renderFullTextHtml($enJatsXml, ['include_abstract' => true]);
assertTrue(
    strpos($enRenderedHtml, 'id="kisi-abs-pane-en"') !== false
        && strpos($enRenderedHtml, 'Telemonitoring improves antenatal follow-up adherence') !== false,
    'JatsHtmlRenderer displays English-only primary JATS abstract prominently on full-text page'
);

// 13. Verify JatsHtmlRenderer handles complex external JATS XML (BOM, entities, prefixed tags, nested sec/list, untagged English, graphical abstract & standalone galley reader)
$complexExternalXml = "\xEF\xBB\xBF" . <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<jats:article xmlns:jats="http://jats.nlm.nih.gov/ns/archiving/1.2/" xmlns:xlink="http://www.w3.org/1999/xlink" article-type="research-article" xml:lang="en">
  <jats:front>
    <jats:article-meta>
      <jats:title-group><jats:article-title>Telemedicine &amp; Maternal Care&nbsp;&ndash; Observational Cohort</jats:article-title></jats:title-group>
      <jats:contrib-group>
        <jats:contrib contrib-type="author"><jats:name><jats:surname>Sari</jats:surname><jats:given-names>Rina</jats:given-names></jats:name></jats:contrib>
      </jats:contrib-group>
      <jats:abstract abstract-type="graphical"><jats:p>Visual diagram summary.</jats:p></jats:abstract>
      <jats:abstract>
        <jats:sec>
          <jats:title>Background</jats:title>
          <jats:sec><jats:title>Clinical Context</jats:title><jats:p>Maternal follow-up in&nbsp;rural settings remains challenging.</jats:p></jats:sec>
          <jats:list list-type="bullet"><jats:list-item><jats:p>Key finding: adherence rose&nbsp;by 34%.</jats:p></jats:list-item></jats:list>
        </jats:sec>
      </jats:abstract>
      <jats:kwd-group><jats:kwd>Telemedicine</jats:kwd><jats:kwd>Maternal Health</jats:kwd></jats:kwd-group>
    </jats:article-meta>
  </jats:front>
  <jats:body>
    <jats:sec id="intro"><jats:title>INTRODUCTION</jats:title><jats:p>Body content &amp; data analysis&rsquo;s summary.</jats:p></jats:sec>
  </jats:body>
  <jats:back>
    <jats:ref-list><jats:title>REFERENCES</jats:title><jats:ref id="B1"><jats:mixed-citation>WHO. Antenatal care. Geneva: WHO; 2022.</jats:mixed-citation></jats:ref></jats:ref-list>
  </jats:back>
</jats:article>
XML;

$complexHtml = JatsHtmlRenderer::renderFullTextHtml($complexExternalXml, [
    'include_abstract' => true,
    'form_language_mode' => 'en',
]);
assertTrue(
    strpos($complexHtml, 'id="kisi-sec-abstract"') !== false
        && strpos($complexHtml, 'class="kisi-jats-digest-wrapper article-fulltext"') !== false
        && strpos($complexHtml, 'article-section-title') !== false
        && strpos($complexHtml, 'id="kisi-abs-pane-en"') !== false
        && strpos($complexHtml, 'id="kisi-abs-pane-id"') === false
        && strpos($complexHtml, 'Maternal follow-up in') !== false
        && strpos($complexHtml, 'adherence rose') !== false
        && strpos($complexHtml, 'Telemedicine; Maternal Health') !== false,
    'JatsHtmlRenderer renders BOM/prefixed/entity-rich/nested-sec JATS XML, smkTheme hooks, and classifies untagged English abstract cleanly without ID tab'
);

$extractedMap = JatsHtmlRenderer::extractAbstractTextsByLocale($complexExternalXml);
assertTrue(
    strpos($extractedMap['en']['html'] ?? '', 'Maternal follow-up') !== false
        && trim((string) ($extractedMap['id']['html'] ?? '')) === '',
    'JatsHtmlRenderer::extractAbstractTextsByLocale extracts English HTML cleanly for empty OJS publication abstract sync'
);

$enFilteredHtml = JatsHtmlRenderer::renderFullTextHtml($namespacedXml, [
    'include_abstract' => true,
    'form_language_mode' => 'en',
]);
assertTrue(
    strpos($enFilteredHtml, 'id="kisi-abs-pane-en"') !== false
        && strpos($enFilteredHtml, 'id="kisi-abs-pane-id"') === false
        && strpos($enFilteredHtml, 'English standalone paragraph abstract.') !== false,
    'JatsHtmlRenderer honors form_language_mode=en by showing English abstract directly without bilingual tabs'
);

$readerPage = JatsHtmlRenderer::renderStandaloneReaderPage($complexExternalXml, [
    'form_language_mode' => 'en',
    'article_url' => 'https://kisiberkelanjutan.com/index.php/smk/article/view/105',
]);
assertTrue(
    strpos($readerPage, '<!DOCTYPE html>') !== false
        && strpos($readerPage, 'Rina Sari') !== false
        && strpos($readerPage, 'id="kisi-sec-abstract"') !== false
        && strpos($readerPage, 'WHO. Antenatal care.') !== false,
    'JatsHtmlRenderer::renderStandaloneReaderPage produces complete XML Galley reader page including Abstract and References'
);

// 14. Verify Hybrid Mode: Studio & DOCX/PDF include ID & EN titles, abstracts, & SDGs, while JATS XML stays English-Only
$hybridArticle = $enFormArticle;
$hybridArticle['title_id'] = 'Efektivitas Telemonitoring Kebidanan Komunitas pada Pelayanan Ibu di Pedesaan';
$hybridArticle['abstract_id'] = [
    'pendahuluan_metode' => '',
    'hasil' => '',
    'kesimpulan_saran' => '',
    'raw' => 'Telemonitoring meningkatkan kepatuhan kunjungan antenatal di daerah terpencil. Kami melakukan analisa terhadap 120 ibu hamil secara kuasi-eksperimental. Hasil penelitian menunjukkan kunjungan antenatal meningkat signifikan sebesar 34%. Kesimpulan menunjukkan pemantauan digital mendukung keselamatan ibu.',
];
$hybridArticle['keywords_id'] = 'Kesehatan ibu; Kebidanan; Telemonitoring';
$hybridArticle['sdgs_id'] = 'Penelitian ini berkontribusi pada pencapaian Tujuan Pembangunan Berkelanjutan (TPB/SDGs) Tujuan 3.';
$hybridArticle['sections']['pendahuluan'][0]['text'] = 'Maternal care-seeking behaviour remains delayed in rural districts [1].';

$hybridRestructured = GeminiRestructurer::restructureLocally($hybridArticle);
assertTrue(
    trim($hybridRestructured['abstract_id']['pendahuluan_metode'] ?? '') !== ''
        && trim($hybridRestructured['abstract_id']['hasil'] ?? '') !== ''
        && trim($hybridRestructured['abstract_id']['kesimpulan_saran'] ?? '') !== ''
        && trim($hybridRestructured['abstract_en']['intro_methods'] ?? '') !== '',
    'GeminiRestructurer splits both abstract_id (for PDF) and abstract_en (for PDF & JATS XML) when form_mode=en'
);

$hybridAudit = LanguageAuditor::audit($hybridRestructured);
$hybridAuditFields = array_map(static fn ($it) => (string) ($it['field_path'] ?? ''), $hybridAudit['issues'] ?? []);
assertTrue(
    in_array('abstract_id.pendahuluan_metode', $hybridAuditFields, true)
        && in_array('sections.pendahuluan.0.text', $hybridAuditFields, true),
    'LanguageAuditor audits English body and Indonesian abstract fields cleanly in hybrid mode'
);

$tmpHybridDocx = tempnam(sys_get_temp_dir(), 'kisi_hybrid_') . '.docx';
assertTrue(DocxGenerator::generate($hybridRestructured, $masterDocx, $tmpHybridDocx), 'DocxGenerator builds hybrid Vol 3+ DOCX (ID & EN titles + ID & EN abstracts for PDF)');
$hyZip = new ZipArchive();
$hyDocXml = '';
if ($hyZip->open($tmpHybridDocx) === true) {
    $hyDocXml = (string) $hyZip->getFromName('word/document.xml');
    $hyZip->close();
}
assertTrue(
    strpos($hyDocXml, 'Efektivitas Telemonitoring Kebidanan Komunitas') !== false
        && substr_count($hyDocXml, 'Effectiveness of Community Midwifery Telemonitoring in Rural Maternal Care') === 1
        && strpos($hyDocXml, '>ABSTRAK<') !== false
        && strpos($hyDocXml, 'Telemonitoring meningkatkan kepatuhan') !== false
        && strpos($hyDocXml, 'Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)') !== false
        && strpos($hyDocXml, '>ABSTRACT<') !== false
        && strpos($hyDocXml, 'Contribution to Sustainable Development Goals (SDGs)') !== false,
    'Hybrid Vol 3+ DOCX/PDF includes both ID & EN titles plus both Indonesian ABSTRAK/TPB-SDGs and English ABSTRACT/SDGs'
);

$hyParsed = DocxParser::parse($tmpHybridDocx);
assertTrue(
    strpos($hyParsed['title_id'] ?? '', 'Efektivitas Telemonitoring Kebidanan Komunitas') !== false
        && strpos($hyParsed['title_en'] ?? '', 'Effectiveness of Community Midwifery Telemonitoring') !== false
        && strpos($hyParsed['abstract_id']['pendahuluan_metode'] ?? '', 'Telemonitoring meningkatkan kepatuhan') !== false
        && strpos($hyParsed['abstract_en']['intro_methods'] ?? '', 'Telemonitoring improves antenatal follow-up') !== false
        && strpos($hyParsed['sdgs_id'] ?? '', 'Tujuan Pembangunan Berkelanjutan') !== false
        && strpos($hyParsed['sdgs_en'] ?? '', 'Sustainable Development Goals') !== false,
    'DocxParser round-trips BOTH ID & EN titles and both ID & EN abstracts/SDGs from hybrid Vol 3+ DOCX'
);
@unlink($tmpHybridDocx);

$hybridJatsXml = JatsXmlGenerator::generate($hybridRestructured);
$hybridDom = new DOMDocument();
assertTrue($hybridDom->loadXML($hybridJatsXml) !== false, 'JatsXmlGenerator generates well-formed XML in hybrid mode');
assertTrue(
    preg_match('/<article\b[^>]*\bxml:lang="en"/i', $hybridJatsXml) === 1
        && strpos($hybridJatsXml, 'Efektivitas Telemonitoring') === false
        && strpos($hybridJatsXml, '<trans-title-group') === false
        && strpos($hybridJatsXml, '<abstract xml:lang="id">') === false
        && strpos($hybridJatsXml, '<trans-abstract') === false
        && strpos($hybridJatsXml, '<abstract xml:lang="en">') !== false
        && strpos($hybridJatsXml, '<kwd-group xml:lang="id">') === false
        && strpos($hybridJatsXml, '<kwd-group xml:lang="en">') !== false
        && strpos($hybridJatsXml, 'Telemonitoring meningkatkan kepatuhan') === false
        && strpos($hybridJatsXml, 'Tujuan Pembangunan Berkelanjutan') === false
        && strpos($hybridJatsXml, 'Contribution to Sustainable Development Goals (SDGs)') !== false,
    'Hybrid JATS XML outputs strictly 1 English abstract, English title, English keywords, and English SDGs (no ID metadata)'
);

// Hybrid LETTER check: JATS XML emits strictly EN SDGs + EN Keywords with NO <abstract> and NO ID metadata
$hybridLetter = array_merge($letterV3Data, [
    'form_mode' => 'en',
]);
$hybridLetterXml = JatsXmlGenerator::generate($hybridLetter);
assertTrue(
    strpos($hybridLetterXml, '<abstract') === false
        && strpos($hybridLetterXml, 'Sosialisasi Dampak') === false
        && strpos($hybridLetterXml, '<kwd-group xml:lang="id">') === false
        && strpos($hybridLetterXml, '<kwd-group xml:lang="en">') !== false
        && strpos($hybridLetterXml, 'SDGs Contribution (ID)') === false
        && strpos($hybridLetterXml, 'SDGs Contribution (EN)') !== false
        && strpos($hybridLetterXml, '</funding-group>') < strpos($hybridLetterXml, '<custom-meta-group>'),
    'Hybrid LETTER JATS XML emits English title, English SDGs custom-meta (after funding-group), and English keywords without ID metadata or <abstract>'
);

// 15. Verify Large Article Payload Gzip Compression & Decoding (Prevents 413 Request Entity Too Large on cPanel/ModSecurity)
$largePayloadArticle = $hybridRestructured;
$repeatedBlocks = [];
for ($bi = 0; $bi < 180; $bi++) {
    $repeatedBlocks[] = [
        'type' => 'paragraph',
        'text' => "Paragraph {$bi}: Maternal telemonitoring and community health workers substantially improved antenatal follow-up adherence across rural primary health centers with sustained longitudinal outcomes [1].",
    ];
}
$largePayloadArticle['sections']['hasil'] = $repeatedBlocks;
$largePayloadArticle['referensi'] = array_fill(0, 120, 'Ahmed SOM, Ashgar RI, Abdelgader AAM. Exclusive breastfeeding and neonatal growth outcomes across coastal clinics. Clin Nutr Open Sci. 2023;51:44-51. doi:10.1016/j.nutos.2023.08.003');

$rawLargeJson = json_encode($largePayloadArticle, JSON_UNESCAPED_UNICODE);
$gzLargePayload = gzencode((string) $rawLargeJson, 6);
assertTrue(
    is_string($rawLargeJson) && strlen($rawLargeJson) > 65000 && is_string($gzLargePayload) && strlen($gzLargePayload) < (strlen($rawLargeJson) * 0.25),
    'Large article JSON payload compresses below 25% via gzip to stay safely under cPanel ModSecurity limits'
);

$decodedPlain = LanguageAuditor::decodeArticlePayload((string) $rawLargeJson);
$decodedGz = LanguageAuditor::decodeArticlePayload((string) $gzLargePayload);
assertTrue(
    is_array($decodedPlain)
        && is_array($decodedGz)
        && (int) ($decodedGz['submission_id'] ?? 0) === 105
        && ($decodedGz['title_en'] ?? '') === ($largePayloadArticle['title_en'] ?? '')
        && count($decodedGz['sections']['hasil'] ?? []) === 180,
    'LanguageAuditor::decodeArticlePayload losslessly decodes both plain JSON and gzip-compressed binary payloads'
);

assertTrue(
    LanguageAuditor::decodeArticlePayload('not-valid-json') === null
        && LanguageAuditor::decodeArticlePayload("\x1f\x8bcorrupt") === null
        && LanguageAuditor::decodeArticlePayload('') === null,
    'LanguageAuditor::decodeArticlePayload safely returns null for empty, malformed JSON, or corrupt gzip streams'
);

$studioSource = (string) file_get_contents($root . '/templates/studioView.php')
    . "\n" . (string) file_get_contents($root . '/resources/js/studio-editor.js');
assertTrue(
    strpos($studioSource, 'buildArticleFormData') !== false
        && strpos($studioSource, 'articlePayloadFile') !== false
        && strpos($studioSource, 'CompressionStream') !== false
        && strpos($studioSource, 'id="downloadForm"') === false,
    'Studio UI uses multipart gzipped payload uploads and fetch Blob download instead of URL-encoded hidden form POST'
);

// 16. Verify Indonesian Title extraction & ordering before English Title across raw LETTER DOCX, <w:br/> title cells, and ID-only front-matter tables
$buildMinimalDocx = static function (string $bodyInnerXml): string {
    $path = tempnam(sys_get_temp_dir(), 'kisi_raw_') . '.docx';
    $z = new ZipArchive();
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $z->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $bodyInnerXml . '</w:body></w:document>');
    $z->close();
    return $path;
};

// Case A: Raw non-table LETTER DOCX with bilingual titles, authors, TPB/SDGs, Kata Kunci, SDGs, Keywords, and prose
$rawLetterXml = ''
    . '<w:p><w:r><w:t>LETTER</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Edukasi Kesehatan Pemanfaatan Rebusan Daun Binahong sebagai Terapi Non-Farmakologis Anemia Ibu Hamil</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Health Education on the Utilization of Binahong Leaf Decoction for Anemia in Pregnant Women</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Endah Saraswati1*, Malahayati Nurdjaya1, Halijah1</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Program Studi Diploma Tiga Kebidanan, Poltekkes Kemenkes Kendari</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Kegiatan ini mendukung SDGs Tujuan 3 dalam menurunkan angka kematian ibu.</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Kata Kunci: Edukasi; Daun binahong; Anemia</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Contribution to Sustainable Development Goals (SDGs)</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>This activity supports SDG 3 to reduce maternal mortality ratio.</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Keywords: Anemia; Binahong leaf; Health education</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Anemia pada kehamilan masih menjadi masalah kesehatan masyarakat global.</w:t></w:r></w:p>';

$tmpRawLetter = $buildMinimalDocx($rawLetterXml);
$parsedRawLetter = DocxParser::parse($tmpRawLetter);
@unlink($tmpRawLetter);

assertTrue(
    ($parsedRawLetter['article_type'] ?? '') === 'LETTER'
        && strpos($parsedRawLetter['title_id'] ?? '', 'Edukasi Kesehatan Pemanfaatan Rebusan Daun Binahong') !== false
        && strpos($parsedRawLetter['title_en'] ?? '', 'Health Education on the Utilization of Binahong Leaf Decoction') !== false
        && strpos($parsedRawLetter['sdgs_id'] ?? '', 'SDGs Tujuan 3') !== false
        && strpos($parsedRawLetter['sdgs_en'] ?? '', 'SDG 3') !== false
        && strpos($parsedRawLetter['keywords_id'] ?? '', 'Daun binahong') !== false
        && strpos($parsedRawLetter['keywords_en'] ?? '', 'Binahong leaf') !== false
        && count($parsedRawLetter['sections']['badan_artikel'] ?? []) === 1
        && strpos($parsedRawLetter['sections']['badan_artikel'][0]['text'] ?? '', 'Anemia pada kehamilan') !== false,
    'DocxParser extracts BOTH ID & EN titles, SDGs, Keywords, and direct body from raw non-table LETTER DOCX'
);

// Verify generated LETTER DOCX renders Indonesian title BEFORE English title
$tmpRawOut = tempnam(sys_get_temp_dir(), 'kisi_rawout_') . '.docx';
assertTrue(DocxGenerator::generate($parsedRawLetter, $masterDocx, $tmpRawOut), 'DocxGenerator builds DOCX from parsed raw LETTER with bilingual titles');
$rawOutZip = new ZipArchive();
$rawOutXml = ($rawOutZip->open($tmpRawOut) === true) ? (string) $rawOutZip->getFromName('word/document.xml') : '';
if ($rawOutZip->numFiles > 0) {
    $rawOutZip->close();
}
@unlink($tmpRawOut);
assertTrue(
    strpos($rawOutXml, 'Edukasi Kesehatan Pemanfaatan Rebusan Daun Binahong') !== false
        && strpos($rawOutXml, 'Health Education on the Utilization of Binahong Leaf Decoction') !== false
        && strpos($rawOutXml, 'Edukasi Kesehatan Pemanfaatan Rebusan Daun Binahong') < strpos($rawOutXml, 'Health Education on the Utilization of Binahong Leaf Decoction'),
    'DocxGenerator renders Indonesian Title before English Title in LETTER DOCX/PDF output'
);

// Case B: Front-matter table Row 1 using a single paragraph with <w:br/> soft break between ID and EN titles
$brTableXml = '<w:tbl>'
    . '<w:tr><w:tc><w:p><w:r><w:t>OPEN ACCESS</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>LETTER</w:t></w:r></w:p></w:tc></w:tr>'
    . '<w:tr><w:tc><w:p/></w:tc><w:tc><w:p><w:r><w:t>Judul Bahasa Indonesia Artikel Uji</w:t><w:br/><w:t>English Title of Test Article</w:t></w:r></w:p></w:tc></w:tr>'
    . '<w:tr><w:tc><w:p/></w:tc><w:tc><w:p/></w:tc></w:tr>'
    . '<w:tr><w:tc><w:p/></w:tc><w:tc><w:p><w:r><w:t>Endah Saraswati1*</w:t></w:r></w:p><w:p><w:r><w:t>Poltekkes Kendari</w:t></w:r></w:p></w:tc></w:tr>'
    . '<w:tr><w:tc><w:p/></w:tc><w:tc><w:p><w:r><w:t>* Corresponding author: Endah Saraswati (endah@example.ac.id)</w:t></w:r></w:p></w:tc></w:tr>'
    . '</w:tbl><w:p><w:r><w:t>Isi surat ilmiah langsung pada badan artikel.</w:t></w:r></w:p>';
$tmpBrDocx = $buildMinimalDocx($brTableXml);
$parsedBr = DocxParser::parse($tmpBrDocx);
@unlink($tmpBrDocx);
assertTrue(
    ($parsedBr['title_id'] ?? '') === 'Judul Bahasa Indonesia Artikel Uji'
        && ($parsedBr['title_en'] ?? '') === 'English Title of Test Article',
    'DocxParser splits Row 1 single-paragraph <w:br/> soft breaks into title_id and title_en'
);

// Case C: Front-matter table with genuinely Indonesian single title and * Corresponding author: preserves title_id
$idOnlyTableXml = '<w:tbl>'
    . '<w:tr><w:tc><w:p><w:r><w:t>OPEN ACCESS</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>LETTER</w:t></w:r></w:p></w:tc></w:tr>'
    . '<w:tr><w:tc><w:p/></w:tc><w:tc><w:p><w:r><w:t>Edukasi Kesehatan Ibu Hamil di Wilayah Pesisir</w:t></w:r></w:p></w:tc></w:tr>'
    . '<w:tr><w:tc><w:p/></w:tc><w:tc><w:p/></w:tc></w:tr>'
    . '<w:tr><w:tc><w:p/></w:tc><w:tc><w:p><w:r><w:t>Endah Saraswati1*</w:t></w:r></w:p></w:tc></w:tr>'
    . '<w:tr><w:tc><w:p/></w:tc><w:tc><w:p><w:r><w:t>* Corresponding author: Endah Saraswati (endah@example.ac.id)</w:t></w:r></w:p></w:tc></w:tr>'
    . '</w:tbl><w:p><w:r><w:t>Isi surat ilmiah langsung pada badan artikel.</w:t></w:r></w:p>';
$tmpIdOnlyDocx = $buildMinimalDocx($idOnlyTableXml);
$parsedIdOnly = DocxParser::parse($tmpIdOnlyDocx);
@unlink($tmpIdOnlyDocx);
assertTrue(
    ($parsedIdOnly['title_id'] ?? '') === 'Edukasi Kesehatan Ibu Hamil di Wilayah Pesisir'
        && ($parsedIdOnly['title_en'] ?? '') === '',
    'DocxParser preserves genuinely Indonesian single title even when Corresponding author label is English'
);

// 17. Verify Last Edit History Persistence (ArticleStateStore) & Citation Journal Name Capitalization
$stateTestDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kisi_state_test_' . str_replace('.', '', uniqid('', true));
$statePayload = array_merge($hybridRestructured, [
    'submission_id' => 314,
    'citation' => 'Sari et al., (2026). Effectiveness of Community Midwifery Telemonitoring. Kisi Berkelanjutan: Sains Medis Dan Kesehatan, 3(3), e105. https://kisiberkelanjutan.com/index.php/smk/article/view/314',
    '_has_saved_state' => true,
    '_loaded_docx_name' => 'draft_should_be_stripped.docx',
    'raw_text_for_ai' => 'ephemeral transport field',
    'sections' => [
        'badan_artikel' => [],
        'pendahuluan' => [
            ['type' => 'paragraph', 'text' => 'Custom edited paragraph saved in Studio history.'],
            [
                'type' => 'image',
                'media_key' => 'abc123def4567890abcd1234.png',
                'data' => 'data:image/png;base64,iVBORw0KGgo=',
                'caption' => 'Gambar 1. Grafik edit terakhir.',
            ],
        ],
        'metode' => [],
        'hasil' => [],
        'pembahasan' => [],
        'kesimpulan_saran' => [],
    ],
]);
$statePayload['citation'] = LanguageAuditor::normalizeJournalTitle($statePayload['citation']);
assertTrue(
    strpos($statePayload['citation'], 'Kisi Berkelanjutan: Sains Medis dan Kesehatan') !== false
        && strpos($statePayload['citation'], 'Sains Medis Dan Kesehatan') === false,
    'LanguageAuditor::normalizeJournalTitle lowercases "Dan" in Kisi Berkelanjutan: Sains Medis dan Kesehatan'
);

$savedMeta = ArticleStateStore::save(1, 314, $statePayload, [
    'saved_by' => 'editor_kisi',
    'saved_reason' => 'save_to_galley',
], $stateTestDir);
assertTrue(
    is_array($savedMeta)
        && ArticleStateStore::exists(1, 314, $stateTestDir)
        && ($savedMeta['saved_reason'] ?? '') === 'save_to_galley',
    'ArticleStateStore::save persists submission edit history JSON on disk'
);

$loadedHistory = ArticleStateStore::load(1, 314, $stateTestDir);
assertTrue(
    is_array($loadedHistory)
        && ($loadedHistory['saved_by'] ?? '') === 'editor_kisi'
        && ($loadedHistory['article']['title_id'] ?? '') === ($hybridRestructured['title_id'] ?? '')
        && ($loadedHistory['article']['sections']['pendahuluan'][0]['text'] ?? '') === 'Custom edited paragraph saved in Studio history.'
        && ($loadedHistory['article']['sections']['pendahuluan'][1]['media_key'] ?? '') === 'abc123def4567890abcd1234.png'
        && ($loadedHistory['article']['sections']['pendahuluan'][1]['data'] ?? null) === ''
        && !isset($loadedHistory['article']['_has_saved_state'])
        && !isset($loadedHistory['article']['_loaded_docx_name'])
        && !isset($loadedHistory['article']['raw_text_for_ai']),
    'ArticleStateStore::load restores exact Studio edits while stripping ephemeral transport keys and redundant base64 bloat'
);

assertTrue(
    ArticleStateStore::delete(1, 314, $stateTestDir) && !ArticleStateStore::exists(1, 314, $stateTestDir),
    'ArticleStateStore::delete clears saved history cleanly for explicit OJS/DOCX reload'
);
@rmdir($stateTestDir);

$handlerSource = (string) file_get_contents($root . '/classes/KisiTypesetterHandler.php');
$studioUpdatedSource = (string) file_get_contents($root . '/templates/studioView.php')
    . "\n" . (string) file_get_contents($root . '/resources/js/studio-editor.js');
$jatsRendererSource = (string) file_get_contents($root . '/classes/JatsHtmlRenderer.php');
assertTrue(
    strpos($handlerSource, 'Sains Medis Dan Kesehatan') === false
        && strpos($studioUpdatedSource, 'Kisi Berkelanjutan: Sains Medis Dan Kesehatan') === false
        && strpos($jatsRendererSource, 'Kisi Berkelanjutan: Sains Medis Dan Kesehatan') === false
        && strpos($handlerSource, 'ArticleStateStore::load') !== false
        && strpos($handlerSource, 'function saveState(') !== false
        && strpos($handlerSource, 'function resetSavedState(') !== false
        && strpos($studioUpdatedSource, '/saveState') !== false
        && strpos($studioUpdatedSource, '/resetSavedState') !== false
        && strpos($studioUpdatedSource, 'Metadata &amp; Kepengaruhan') !== false
        && strpos($studioUpdatedSource, 'Abstrak, Keywords &amp; SDGs') !== false
        && strpos($studioUpdatedSource, 'Isi Artikel &amp; Tabel') !== false
        && strpos($studioUpdatedSource, 'Sumber Pustaka') !== false
        && strpos($studioUpdatedSource, 'Audit Bahasa') !== false
        && strpos($studioUpdatedSource, 'Live Preview JATS') !== false,
    'Handler, Studio UI, and JatsHtmlRenderer wire state persistence endpoints, lowercase journal conjunction "dan", and modular 3-panel Studio navigation'
);

// 18. Verify Bilingual SDGs Support Starting Volume 2 Nomor 1 across Studio, DOCX/PDF, JATS XML, HTML Digest, & LanguageAuditor
assertTrue(
    !LanguageAuditor::isVolume2Plus('1')
        && LanguageAuditor::isVolume2Plus('2')
        && LanguageAuditor::isVolume2Plus('Vol. 2')
        && LanguageAuditor::isVolume2Plus('3')
        && !LanguageAuditor::isVolume3Plus('2'),
    'LanguageAuditor::isVolume2Plus activates starting Volume 2 while keeping Volume 3+ layout gate separate'
);

$vol2No1Data = array_merge($articleFull, [
    'volume' => '2',
    'issue_number' => '1',
    'copyright_year' => '2025',
    'published_date' => 'March 30, 2025',
    'footer_issue_line' => 'Volume 2 Nomor 1, January-March 2025',
    'sdgs_id' => 'Penelitian ini berkontribusi pada pencapaian Tujuan Pembangunan Berkelanjutan (TPB/SDGs) Tujuan 3 tentang kehidupan sehat dan sejahtera.',
    'sdgs_en' => 'This study contributes to achieving the Sustainable Development Goals (SDGs) Goal 3 on good health and well-being.',
]);

$tmpV2Docx = tempnam(sys_get_temp_dir(), 'kisi_v2n1_') . '.docx';
assertTrue(DocxGenerator::generate($vol2No1Data, $masterDocx, $tmpV2Docx), 'DocxGenerator builds Volume 2 Nomor 1 DOCX with bilingual SDGs');
$v2Zip = new ZipArchive();
$v2DocXml = '';
$v2FooterXml = '';
if ($v2Zip->open($tmpV2Docx) === true) {
    $v2DocXml = (string) $v2Zip->getFromName('word/document.xml');
    $v2FooterXml = (string) $v2Zip->getFromName('word/footer1.xml');
    $v2Zip->close();
}
assertTrue(
    strpos($v2DocXml, 'Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)') !== false
        && strpos($v2DocXml, 'w:fill="E8E8E8"') !== false
        && strpos($v2DocXml, 'Contribution to Sustainable Development Goals (SDGs)') !== false
        && strpos($v2DocXml, 're-typeset in 2026') !== false
        && strpos($v2FooterXml, 'Januari-Maret 2025') !== false,
    'Volume 2 Nomor 1 DOCX renders both Indonesian shaded TPB/SDGs box and English SDGs while keeping Vol 2 re-typeset box and Indonesian footer'
);

$v2Parsed = DocxParser::parse($tmpV2Docx);
@unlink($tmpV2Docx);
assertTrue(
    strpos($v2Parsed['sdgs_id'] ?? '', 'Tujuan Pembangunan Berkelanjutan') !== false
        && strpos($v2Parsed['sdgs_en'] ?? '', 'Sustainable Development Goals') !== false,
    'DocxParser round-trips both Indonesian and English SDGs from Volume 2 Nomor 1 DOCX'
);

$vol2BilingualData = array_merge($vol2No1Data, ['form_mode' => 'bilingual']);
$v2JatsBilingual = JatsXmlGenerator::generate($vol2BilingualData);
$v2Dom = new DOMDocument();
assertTrue($v2Dom->loadXML($v2JatsBilingual) !== false, 'JatsXmlGenerator builds valid XML for Volume 2 Nomor 1');
assertTrue(
    strpos($v2JatsBilingual, 'Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)') !== false
        && strpos($v2JatsBilingual, 'Contribution to Sustainable Development Goals (SDGs)') !== false
        && substr_count($v2JatsBilingual, 'content-type="sdgs"') === 2,
    'Volume 2 Nomor 1 bilingual JATS XML emits both ID & EN <sec content-type="sdgs"> elements'
);

$v2Html = JatsHtmlRenderer::renderFullTextHtml($v2JatsBilingual, ['form_language_mode' => 'bilingual']);
assertTrue(
    strpos($v2Html, 'Kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs)') !== false
        && strpos($v2Html, 'Contribution to Sustainable Development Goals (SDGs)') !== false,
    'JatsHtmlRenderer renders both Indonesian and English SDGs sections for Volume 2 Nomor 1'
);

$vol2HybridData = array_merge($vol2No1Data, ['form_mode' => 'en']);
$v2JatsEn = JatsXmlGenerator::generate($vol2HybridData);
assertTrue(
    strpos($v2JatsEn, 'Contribution to Sustainable Development Goals (SDGs)') !== false
        && strpos($v2JatsEn, 'Kontribusi terhadap Target Pembangunan Berkelanjutan') === false,
    'Volume 2 Nomor 1 English-only JATS XML emits English SDGs section cleanly'
);

$vol2AuditData = $vol2No1Data;
$vol2AuditData['sdgs_id'] = 'Penelitian ini melakukan analisa terhadap capaian TPB Tujuan 3.';
$vol2AuditData['sdgs_en'] = 'This study showed a signficant improvement in maternal health for SDG 3.';
$vol2AuditRes = LanguageAuditor::audit($vol2AuditData, ['body_lang' => 'id']);
$vol2AuditPaths = array_column($vol2AuditRes['issues'] ?? [], 'field_path');
assertTrue(
    in_array('sdgs_id', $vol2AuditPaths, true) && in_array('sdgs_en', $vol2AuditPaths, true),
    'LanguageAuditor audits both sdgs_id and sdgs_en starting from Volume 2 Nomor 1'
);

assertTrue(
    strpos($studioUpdatedSource, 'function isVolume2Plus(') !== false
        && strpos($studioUpdatedSource, '(Vol 2+ / Letter)') !== false
        && strpos($studioUpdatedSource, '(Vol 2+ / Letter — Italic)') !== false,
    'Studio UI exposes Indonesian and English SDGs inputs starting from Volume 2'
);

// 19. Verify International-Standard OJS Issue Cover Image Selection & Rendering (PLOS / Frontiers)
// A. Manual selection strictly required: unselected figures/tables return null
$noCoverSelectedData = $vol3Data;
assertTrue(
    CoverImageManager::extractSelectedCoverSpec($noCoverSelectedData) === null,
    'CoverImageManager does not auto-pick Cover Image when editor has not manually selected a Figure or Table block'
);

// B. Manual Figure Panel 2 selection: builds clean single-panel RGB PNG and accessible altText without "Gambar 1." prefix
$onePxPngB64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAYAAACp8Z5+AAAAEklEQVR42mP8z/C/HwMDAwMjAAk2AgH+xZ8UAAAAAElFTkSuQmCC';
$figCoverArticle = $vol3Data;
$figCoverArticle['sections']['hasil'] = [
    [
        'type' => 'image',
        'data' => $onePxPngB64,
        'data2' => $onePxPngB64,
        'caption' => 'Gambar 1. Tren penurunan anemia ibu hamil pasca edukasi gizi.',
        'alt' => '',
        'alt2' => 'Grafik garis penurunan prevalensi anemia trimester III',
        'is_cover' => true,
        'cover_slot' => 2,
    ],
];
$figSpec = CoverImageManager::extractSelectedCoverSpec($figCoverArticle);
assertTrue(
    is_array($figSpec)
        && $figSpec['type'] === 'image'
        && $figSpec['slot'] === 2
        && $figSpec['alt_text'] === 'Grafik garis penurunan prevalensi anemia trimester III',
    'CoverImageManager extracts manually selected Figure Panel 2 and uses panel alt text for OJS accessibility'
);
$figAsset = CoverImageManager::buildCoverPngBinary($figSpec);
assertTrue(
    is_array($figAsset)
        && substr($figAsset['binary'] ?? '', 0, 8) === "\x89PNG\r\n\x1a\n"
        && ($figAsset['mime'] ?? '') === 'image/png',
    'CoverImageManager normalizes selected Figure panel onto clean RGB PNG'
);

// C. Manual Table selection: renders clean 3-line scientific table PNG (no caption, no footnote) + cleaned altText
$tblCoverArticle = $vol3Data;
$tblBlockForCover = $formattedTbl;
$tblBlockForCover['is_cover'] = true;
$tblCoverArticle['sections']['hasil'] = [$tblBlockForCover];
$tblSpec = CoverImageManager::extractSelectedCoverSpec($tblCoverArticle);
assertTrue(
    is_array($tblSpec)
        && $tblSpec['type'] === 'table'
        && $tblSpec['alt_text'] === 'Karakteristik Responden',
    'CoverImageManager strips "Tabel 1." numbering prefix when building accessible altText for Table Cover Image'
);
if (function_exists('imagecreatetruecolor') && function_exists('imagepng')) {
    $tblAsset = CoverImageManager::buildCoverPngBinary($tblSpec);
    $tblImgInfo = is_array($tblAsset) ? @getimagesizefromstring($tblAsset['binary']) : false;
    assertTrue(
        is_array($tblAsset)
            && is_array($tblImgInfo)
            && $tblImgInfo[0] === 1600
            && $tblImgInfo[1] >= 220
            && ($tblImgInfo['mime'] ?? '') === 'image/png',
        'CoverImageManager renders clean 1600px 3-line scientific Table Cover PNG without caption or footnote clutter'
    );
}

// D. Verify ArticleStateStore preserves is_cover & cover_slot across Studio reloads
$coverStateDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kisi_cov_state_' . str_replace('.', '', uniqid('', true));
ArticleStateStore::save(1, 512, $figCoverArticle, ['saved_reason' => 'save_to_galley'], $coverStateDir);
$reloadedCoverState = ArticleStateStore::load(1, 512, $coverStateDir);
ArticleStateStore::delete(1, 512, $coverStateDir);
@rmdir($coverStateDir);
assertTrue(
    is_array($reloadedCoverState)
        && !empty($reloadedCoverState['article']['sections']['hasil'][0]['is_cover'])
        && (int) ($reloadedCoverState['article']['sections']['hasil'][0]['cover_slot'] ?? 0) === 2,
    'ArticleStateStore preserves selected Cover Image block & slot across Studio edit history reloads'
);

$handlerLatestSrc = (string) file_get_contents($root . '/classes/KisiTypesetterHandler.php');
$studioLatestSrc = (string) file_get_contents($root . '/templates/studioView.php')
    . "\n" . (string) file_get_contents($root . '/resources/js/studio-editor.js');
assertTrue(
    strpos($handlerLatestSrc, 'CoverImageManager::extractSelectedCoverSpec') !== false
        && strpos($handlerLatestSrc, 'CoverImageManager::applyToOjsPublication') !== false
        && strpos($studioLatestSrc, 'toggleBlockCoverSelection') !== false
        && strpos($studioLatestSrc, 'renderCleanTableToCanvas') !== false,
    'Handler and Studio UI wire manual Cover Image selection, Canvas 3-line table rendering, and OJS Publication overwrite'
);

// 13. Automatic Latin term italicization (DOCX, JATS, HTML)
// Earlier English-only generation tests may have disabled English italics.
LatinTermFormatter::setEnglishItalics(true);
$latinRuns = LatinTermFormatter::split('Uji in vitro dan in vivo pada Staphylococcus aureus serta E. coli.');
$latinJoined = '';
$latinItalic = [];
foreach ($latinRuns as $latinSeg) {
    $latinJoined .= $latinSeg['text'];
    if ($latinSeg['italic']) {
        $latinItalic[] = $latinSeg['text'];
    }
}
assertTrue($latinJoined === 'Uji in vitro dan in vivo pada Staphylococcus aureus serta E. coli.', 'LatinTermFormatter preserves the original text unchanged');
assertTrue($latinItalic === ['in vitro', 'in vivo', 'Staphylococcus aureus', 'E. coli'], 'LatinTermFormatter italicizes only Latin phrases and binomial names');

$latinNegative = LatinTermFormatter::split('Data invitro tetap tegak dan statusnya jelas.');
$latinNegativeItalic = array_values(array_filter(array_map(
    static fn ($r) => $r['italic'] ? $r['text'] : '',
    $latinNegative
)));
assertTrue($latinNegativeItalic === [], 'LatinTermFormatter ignores look-alike words (invitro, data)');

$latinAutoRuns = LatinTermFormatter::split('Diadema setosum dan D. setosum, lalu Diadema sp. ditemukan.');
$latinAutoJoined = '';
$latinAutoItalic = [];
foreach ($latinAutoRuns as $latinAutoSeg) {
    $latinAutoJoined .= $latinAutoSeg['text'];
    if ($latinAutoSeg['italic']) {
        $latinAutoItalic[] = $latinAutoSeg['text'];
    }
}
assertTrue($latinAutoJoined === 'Diadema setosum dan D. setosum, lalu Diadema sp. ditemukan.', 'LatinTermFormatter auto-detection preserves the original text');
assertTrue($latinAutoItalic === ['Diadema setosum', 'D. setosum', 'Diadema sp.'], 'LatinTermFormatter italicizes unlisted binomials, later abbreviations and genus-only names');

$latinTriRuns = LatinTermFormatter::split('Subspesies Diadema setosum setosum diuji.');
$latinTriItalic = array_values(array_filter(array_map(
    static fn ($r) => $r['italic'] ? $r['text'] : '',
    $latinTriRuns
)));
assertTrue($latinTriItalic === ['Diadema setosum setosum'], 'LatinTermFormatter italicizes unlisted trinomial (subspecies) names');

$latinStopRuns = LatinTermFormatter::split('Data analysis dan The study serta Indonesia pada tahun 2024.', false);
$latinStopItalic = array_values(array_filter(array_map(
    static fn ($r) => $r['italic'] ? $r['text'] : '',
    $latinStopRuns
)));
assertTrue($latinStopItalic === [], 'LatinTermFormatter keeps ordinary capitalized words roman (stopwords)');

$latinPlantRuns = LatinTermFormatter::split('Ekstrak Curcuma longa dan Zea mays, lalu C. longa diuji.');
$latinPlantItalic = array_values(array_filter(array_map(
    static fn ($r) => $r['italic'] ? $r['text'] : '',
    $latinPlantRuns
)));
assertTrue($latinPlantItalic === ['Curcuma longa', 'Zea mays', 'C. longa'], 'LatinTermFormatter italicizes curated medicinal plant binomials, including short genera and -ys epithets');

$latinPlantGenusRuns = LatinTermFormatter::split('Simplisia Curcuma sp. dan Orthosiphon spp. dipakai.');
$latinPlantGenusItalic = array_values(array_filter(array_map(
    static fn ($r) => $r['italic'] ? $r['text'] : '',
    $latinPlantGenusRuns
)));
assertTrue($latinPlantGenusItalic === ['Curcuma sp.', 'Orthosiphon spp.'], 'LatinTermFormatter italicizes medicinal plant genera with sp./spp.');

$latinIndoRuns = LatinTermFormatter::split('Kriteria inklusi, variabel bebas, fungsi hati, dan masa inkubasi dijelaskan.');
$latinIndoItalic = array_values(array_filter(array_map(
    static fn ($r) => $r['italic'] ? $r['text'] : '',
    $latinIndoRuns
)));
assertTrue($latinIndoItalic === [], 'LatinTermFormatter keeps two-word Indonesian phrases roman (Kriteria inklusi, fungsi hati, masa inkubasi)');

$latinEnglishRuns = LatinTermFormatter::split('Kualitas hidup dinilai dengan quality of life dan self-efficacy.');
$latinEnglishItalic = array_values(array_filter(array_map(
    static fn ($r) => $r['italic'] ? $r['text'] : '',
    $latinEnglishRuns
)));
assertTrue($latinEnglishItalic === ['quality of life', 'self-efficacy'], 'LatinTermFormatter italicizes English terms inside Indonesian prose');

LatinTermFormatter::setEnglishItalics(false);
$latinEnglishOffRuns = LatinTermFormatter::split('Kualitas hidup dinilai dengan quality of life.');
$latinEnglishOffItalic = array_values(array_filter(array_map(
    static fn ($r) => $r['italic'] ? $r['text'] : '',
    $latinEnglishOffRuns
)));
LatinTermFormatter::setEnglishItalics(true);
assertTrue($latinEnglishOffItalic === [], 'LatinTermFormatter leaves English terms roman when English italics are disabled');

$latinPlantArticle = $articleFull;
$latinPlantArticle['sections']['pendahuluan'] = [[
    'type' => 'paragraph',
    'text' => 'Ekstrak Zea mays dan Piper betle diuji.',
]];
$latinPlantJats = JatsXmlGenerator::generate($latinPlantArticle);
assertTrue(strpos($latinPlantJats, '<italic>Zea mays</italic>') !== false, 'JATS XML italicizes curated medicinal plants that the morphology rule alone would miss');
assertTrue(strpos($latinPlantJats, '<italic>Piper betle</italic>') !== false, 'JATS XML italicizes curated medicinal plant binomials');

$latinAutoArticle = $articleFull;
$latinAutoArticle['sections']['pendahuluan'] = [[
    'type' => 'paragraph',
    'text' => 'Diadema setosum diukur.',
]];
$latinAutoJats = JatsXmlGenerator::generate($latinAutoArticle);
assertTrue(strpos($latinAutoJats, '<italic>Diadema setosum</italic>') !== false, 'JATS XML italicizes automatically detected binomials');

$latinArticle = $articleFull;
$latinArticle['sections']['pendahuluan'] = [[
    'type' => 'paragraph',
    'text' => 'Kadar TNF-α diukur in vitro pada Escherichia coli dengan quality of life.',
]];
$latinJats = JatsXmlGenerator::generate($latinArticle);
assertTrue(strpos($latinJats, '<italic>in vitro</italic>') !== false, 'JATS XML italicizes Latin phrases automatically');
assertTrue(strpos($latinJats, '<italic>Escherichia coli</italic>') !== false, 'JATS XML italicizes binomial names automatically');
assertTrue(strpos($latinJats, '<italic>quality of life</italic>') !== false, 'JATS XML italicizes English terms inside Indonesian prose');
assertTrue(strpos(JatsHtmlRenderer::renderFullTextHtml($latinJats), '<em>in vitro</em>') !== false, 'Full-text HTML digest keeps Latin terms italic (<em>)');

$tmpLatinDocx = tempnam(sys_get_temp_dir(), 'kisi_latin_') . '.docx';
$latinDocxOk = DocxGenerator::generate($latinArticle, $masterDocx, $tmpLatinDocx);
$latinDocxXml = '';
if ($latinDocxOk && class_exists('ZipArchive')) {
    $latinZip = new ZipArchive();
    if ($latinZip->open($tmpLatinDocx) === true) {
        $latinDocxXml = (string) $latinZip->getFromName('word/document.xml');
        $latinZip->close();
    }
}
assertTrue(
    $latinDocxOk && preg_match('#<w:r><w:rPr>(?:(?!</w:rPr>).)*<w:i/>(?:(?!</w:rPr>).)*</w:rPr><w:t[^>]*>in vitro</w:t></w:r>#s', $latinDocxXml) === 1,
    'DOCX italicizes Latin phrases automatically'
);
assertTrue(
    $latinDocxOk && preg_match('#<w:r><w:rPr>(?:(?!</w:rPr>).)*<w:i/>(?:(?!</w:rPr>).)*</w:rPr><w:t[^>]*>quality of life</w:t></w:r>#s', $latinDocxXml) === 1,
    'DOCX italicizes English terms inside Indonesian prose'
);
@unlink($tmpLatinDocx);

$latinEnAbsArticle = $articleFull;
$latinEnAbsArticle['abstract_en']['intro_methods'] = 'Quality of life was assessed.';
$latinEnAbsJats = JatsXmlGenerator::generate($latinEnAbsArticle);
assertTrue(
    strpos($latinEnAbsJats, 'Quality of life was assessed.') !== false
        && strpos($latinEnAbsJats, '<italic>Quality of life</italic>') === false,
    'JATS XML keeps the English abstract free of English-term italics'
);

$latinScopeArticle = $articleFull;
$latinScopeArticle['abstract_id'] = [
    'pendahuluan_metode' => 'Kualitas hidup dinilai dengan quality of life dan in vitro.',
    'hasil' => '',
    'kesimpulan_saran' => '',
];
$latinScopeArticle['sections']['pendahuluan'] = [[
    'type' => 'paragraph',
    'text' => 'Kadar diukur in vitro pada Escherichia coli.',
]];
$latinScopeArticle['referensi'] = ['Smith J. Quality of life after therapy in vitro. J Med. 2024;1(1):1-5.'];
$latinScopeJats = JatsXmlGenerator::generate($latinScopeArticle);

$latinAbsStart = strpos($latinScopeJats, '<abstract xml:lang="id">');
$latinAbsEnd = $latinAbsStart !== false ? strpos($latinScopeJats, '</abstract>', $latinAbsStart) : false;
$latinAbsXml = ($latinAbsStart !== false && $latinAbsEnd !== false)
    ? substr($latinScopeJats, $latinAbsStart, $latinAbsEnd - $latinAbsStart)
    : '';
assertTrue(
    $latinAbsXml !== ''
        && strpos($latinAbsXml, 'quality of life') !== false
        && strpos($latinAbsXml, '<italic>quality of life</italic>') === false
        && strpos($latinAbsXml, '<italic>in vitro</italic>') !== false,
    'JATS XML keeps Latin italics but skips English-term italics in the Indonesian abstract'
);
assertTrue(
    strpos($latinScopeJats, '<italic>quality of life</italic>') === false,
    'JATS XML does not italicize English terms outside the article body'
);

$latinRefStart = strpos($latinScopeJats, '<ref-list>');
$latinRefEnd = $latinRefStart !== false ? strpos($latinScopeJats, '</ref-list>', $latinRefStart) : false;
$latinRefXml = ($latinRefStart !== false && $latinRefEnd !== false)
    ? substr($latinScopeJats, $latinRefStart, $latinRefEnd - $latinRefStart)
    : '';
assertTrue(
    $latinRefXml !== ''
        && strpos($latinRefXml, 'Quality of life') !== false
        && strpos($latinRefXml, '<italic>') === false,
    'JATS XML leaves SUMBER PUSTAKA free of term italics'
);
assertTrue(
    strpos($latinScopeJats, '<italic>Escherichia coli</italic>') !== false,
    'JATS XML still italicizes Latin terms inside the article body'
);

$tmpLatinScopeDocx = tempnam(sys_get_temp_dir(), 'kisi_latin_scope_') . '.docx';
$latinScopeDocxOk = DocxGenerator::generate($latinScopeArticle, $masterDocx, $tmpLatinScopeDocx);
$latinScopeDocxXml = '';
if ($latinScopeDocxOk && class_exists('ZipArchive')) {
    $latinScopeZip = new ZipArchive();
    if ($latinScopeZip->open($tmpLatinScopeDocx) === true) {
        $latinScopeDocxXml = (string) $latinScopeZip->getFromName('word/document.xml');
        $latinScopeZip->close();
    }
}
$latinScopeRomanEnglish = false;
$latinScopeItalicEnglish = false;
$latinScopeItalicLatin = false;
if ($latinScopeDocxXml !== '' && preg_match_all('#<w:r>(.*?)</w:r>#s', $latinScopeDocxXml, $latinScopeRunMatches)) {
    foreach ($latinScopeRunMatches[1] as $latinScopeRunXml) {
        $runIsItalic = strpos($latinScopeRunXml, '<w:i/>') !== false;
        if (strpos($latinScopeRunXml, 'quality of life') !== false) {
            if ($runIsItalic) {
                $latinScopeItalicEnglish = true;
            } else {
                $latinScopeRomanEnglish = true;
            }
        }
        if ($runIsItalic && strpos($latinScopeRunXml, 'in vitro') !== false) {
            $latinScopeItalicLatin = true;
        }
    }
}
@unlink($tmpLatinScopeDocx);
assertTrue(
    $latinScopeDocxOk && $latinScopeRomanEnglish && !$latinScopeItalicEnglish,
    'DOCX leaves English terms in the Indonesian abstract roman'
);
assertTrue(
    $latinScopeDocxOk && $latinScopeItalicLatin,
    'DOCX keeps Latin term italics in the Indonesian abstract'
);

$latinEnOnlyArticle = $articleFull;
$latinEnOnlyArticle['form_mode'] = 'en';
$latinEnOnlyArticle['sections']['pendahuluan'] = [[
    'type' => 'paragraph',
    'text' => 'Quality of life was assessed in this study.',
]];
$latinEnOnlyJats = JatsXmlGenerator::generate($latinEnOnlyArticle);
assertTrue(
    strpos($latinEnOnlyJats, '<italic>Quality of life</italic>') === false,
    'JATS XML leaves English-only article bodies roman'
);

// 20. Verify Studio Auto-Italicizer (Animals, Plants, Minerals, Latin Phrases & English in Indonesian Body) + Round-Trip
$italicSampleArticle = $articleFull;
$italicSampleArticle['form_mode'] = 'bilingual';
$italicSampleArticle['authors'] = [
    ['name' => 'Ahmad Zakaria', 'affiliation' => 'Universitas Hasanuddin', 'is_corresponding' => true],
    ['name' => 'Soekidjo Notoatmodjo', 'affiliation' => 'Universitas Indonesia', 'is_corresponding' => false],
];
$italicSampleArticle['keywords_id'] = 'Moringa oleifera; ferrum; anemia';
$italicSampleArticle['keywords_en'] = 'Moringa oleifera; anemia';
$italicSampleArticle['sections'] = [
    'badan_artikel' => [],
    'pendahuluan' => [
        [
            'type' => 'paragraph',
            'text' => 'Ekstrak Anredera cordifolia dan daun Moringa oleifera serta A. cordifolia telah diteliti in vitro terhadap Salmonella sp. maupun bakteri gram positif (Zakaria et al.). Selain itu studi pada Panthera tigris, Channa striata, Rattus norvegicus, dan Enhalus acoroides menunjukkan kandungan mineral kalsium serta senyawa ferrum, cuprum, natrii chloridum, calcarea carbonica, quartz, dan hydroxyapatite.',
        ],
    ],
    'metode' => [
        [
            'type' => 'subheading',
            'text' => 'Desain cross-sectional study dan purposive sampling',
        ],
        [
            'type' => 'paragraph',
            'text' => 'Desain penelitian ini menggunakan pendekatan cross-sectional study dengan teknik purposive sampling, informed consent tertulis, serta follow-up pasien selama 3 bulan (e.g., pemantauan lochia rubra). Analisis data menggunakan perangkat lunak software SPSS uji Mann-Whitney dan Kolmogorov-Smirnov.',
        ],
    ],
    'hasil' => [
        [
            'type' => 'paragraph',
            'text' => 'Intervensi skin-to-skin contact dan early initiation of breastfeeding menurunkan kejadian stunting serta memperbaiki status gizi bayi ASI eksklusif menurut WHO (i.e., berat lahir normal, tidak ada bias kuarsa atau gipsum dalam air minum). Checklist pemantauan diisi bersama ibu.',
        ],
        [
            'type' => 'image',
            'data' => $onePxPngB64,
            'caption' => 'Gambar 1. Efektivitas Moringa oleifera dan skin-to-skin contact pada kelompok intervensi.',
            'alt' => 'Grafik efektivitas Moringa oleifera pada bayi',
        ],
    ],
    'pembahasan' => [
        [
            'type' => 'paragraph',
            'text' => 'Menurut penelitian Zakaria dan Notoatmodjo secara in vivo, faktor mineral tetap normal tanpa perubahan signifikan dalam serum oral.',
        ],
    ],
    'kesimpulan_saran' => [
        [
            'type' => 'paragraph',
            'text' => 'Penerapan early initiation of breastfeeding dan suplementasi ferrum secara konsisten direkomendasikan di puskesmas.',
        ],
    ],
];

$italicChanges = 0;
$italicFormatted = LatinAutoItalicizer::formatArticle($italicSampleArticle, $italicChanges);
$introIt = (string) ($italicFormatted['sections']['pendahuluan'][0]['text'] ?? '');
$metSubIt = (string) ($italicFormatted['sections']['metode'][0]['text'] ?? '');
$metBodyIt = (string) ($italicFormatted['sections']['metode'][1]['text'] ?? '');
$hasIt = (string) ($italicFormatted['sections']['hasil'][0]['text'] ?? '');
$figCapIt = (string) ($italicFormatted['sections']['hasil'][1]['caption'] ?? '');
$pembIt = (string) ($italicFormatted['sections']['pembahasan'][0]['text'] ?? '');
$kesIt = (string) ($italicFormatted['sections']['kesimpulan_saran'][0]['text'] ?? '');

assertTrue(
    $italicChanges >= 5
        && strpos($introIt, '<i>Anredera cordifolia</i>') !== false
        && strpos($introIt, '<i>Moringa oleifera</i>') !== false
        && strpos($introIt, '<i>A. cordifolia</i>') !== false
        && strpos($introIt, '<i>in vitro</i>') !== false
        && strpos($introIt, '<i>Salmonella</i> sp.') !== false
        && strpos($introIt, '<i>et al.</i>') !== false
        && strpos($introIt, '<i>Panthera tigris</i>') !== false
        && strpos($introIt, '<i>Channa striata</i>') !== false
        && strpos($introIt, '<i>Rattus norvegicus</i>') !== false
        && strpos($introIt, '<i>Enhalus acoroides</i>') !== false
        && strpos($introIt, '<i>ferrum</i>') !== false
        && strpos($introIt, '<i>cuprum</i>') !== false
        && strpos($introIt, '<i>natrii chloridum</i>') !== false
        && strpos($introIt, '<i>calcarea carbonica</i>') !== false
        && strpos($introIt, '<i>quartz</i>') !== false
        && strpos($introIt, '<i>hydroxyapatite</i>') !== false
        && strpos($introIt, '<i>kalsium</i>') === false
        && strpos($introIt, '<i>mineral</i>') === false,
    'LatinAutoItalicizer italicizes animal, plant, unlisted morphological binomials, mineral Latin/mineralogical compounds, and Indonesian et al. while keeping sp. and Indonesian mineral terms roman'
);

assertTrue(
    strpos($metSubIt, '<i>cross-sectional study</i>') !== false
        && strpos($metSubIt, '<i>purposive sampling</i>') !== false
        && strpos($metBodyIt, '<i>cross-sectional study</i>') !== false
        && strpos($metBodyIt, '<i>purposive sampling</i>') !== false
        && strpos($metBodyIt, '<i>informed consent</i>') !== false
        && strpos($metBodyIt, '<i>follow-up</i>') !== false
        && strpos($metBodyIt, '<i>lochia rubra</i>') !== false
        && strpos($metBodyIt, '<i>software</i>') !== false
        && strpos($metBodyIt, '<i>e.g.</i>') === false
        && strpos($metBodyIt, '<i>SPSS</i>') === false
        && strpos($metBodyIt, '<i>Mann-Whitney</i>') === false
        && strpos($metBodyIt, '<i>Kolmogorov-Smirnov</i>') === false,
    'LatinAutoItalicizer merges English multi-word phrases and single English terms in Indonesian body prose/subheadings while keeping e.g., acronyms, and statistical eponyms roman'
);

assertTrue(
    strpos($hasIt, '<i>skin-to-skin contact</i>') !== false
        && strpos($hasIt, '<i>early initiation of breastfeeding</i>') !== false
        && strpos($hasIt, '<i>stunting</i>') !== false
        && strpos($hasIt, '<i>Checklist</i>') !== false
        && strpos($hasIt, '<i>ASI</i>') === false
        && strpos($hasIt, '<i>WHO</i>') === false
        && strpos($hasIt, '<i>i.e.</i>') === false
        && strpos($hasIt, '<i>kuarsa</i>') === false
        && strpos($hasIt, '<i>gipsum</i>') === false
        && strpos($figCapIt, '<i>Moringa oleifera</i>') !== false
        && strpos($figCapIt, '<i>skin-to-skin contact</i>') !== false
        && strpos($pembIt, '<i>Zakaria</i>') === false
        && strpos($pembIt, '<i>Notoatmodjo</i>') === false
        && strpos($pembIt, '<i>in vivo</i>') !== false
        && strpos($pembIt, '<i>oral</i>') === false
        && strpos($kesIt, '<i>early initiation of breastfeeding</i>') !== false
        && strpos($kesIt, '<i>ferrum</i>') !== false,
    'LatinAutoItalicizer formats hasil, captions, pembahasan, and kesimpulan while keeping author surnames, ASI/WHO, i.e., kuarsa/gipsum, and oral roman'
);

// Verify English article stays roman for normal English words while still italicizing scientific binomials
$englishOnlyArticle = $italicSampleArticle;
$englishOnlyArticle['form_mode'] = 'en';
$englishOnlyArticle['sections'] = [
    'badan_artikel' => [],
    'pendahuluan' => [
        ['type' => 'paragraph', 'text' => 'This study evaluated Moringa oleifera and purposive sampling using cross-sectional design among pregnant women.'],
    ],
];
$englishFormatted = LatinAutoItalicizer::formatArticle($englishOnlyArticle);
$enIntroIt = (string) ($englishFormatted['sections']['pendahuluan'][0]['text'] ?? '');
assertTrue(
    strpos($enIntroIt, '<i>Moringa oleifera</i>') !== false
        && strpos($enIntroIt, '<i>purposive sampling</i>') === false
        && strpos($enIntroIt, '<i>cross-sectional</i>') === false,
    'LatinAutoItalicizer does not wrap ordinary English words inside predominantly English body prose while still italicizing Latin binomials'
);

// Verify idempotency (second pass produces 0 changes and zero nested <i> tags)
$reChanges = 0;
$reFormatted = LatinAutoItalicizer::formatArticle($italicFormatted, $reChanges);
assertTrue(
    $reChanges === 0 && !preg_match('#<(i|em)\b[^>]*>(?:(?!<\/\1>).)*<(i|em)\b#is', (string) ($reFormatted['sections']['pendahuluan'][0]['text'] ?? '')),
    'LatinAutoItalicizer is strictly idempotent and prevents nested <i> tags'
);

// Verify LanguageAuditor does not false-flag italicized Latin/mineral/English terms as KBBI typos
$auditIt = LanguageAuditor::audit($italicFormatted, ['body_lang' => 'id']);
$auditItTokens = array_map(static fn ($iss) => strtolower((string) ($iss['token'] ?? '')), $auditIt['issues'] ?? []);
assertTrue(
    !in_array('anredera', $auditItTokens, true)
        && !in_array('moringa', $auditItTokens, true)
        && !in_array('ferrum', $auditItTokens, true)
        && !in_array('hydroxyapatite', $auditItTokens, true)
        && !in_array('purposive', $auditItTokens, true)
        && !in_array('cross-sectional', $auditItTokens, true)
        && !in_array('breastfeeding', $auditItTokens, true),
    'LanguageAuditor ignores italicized <i>...</i> Latin/mineral/English tokens when auditing Indonesian KBBI spelling'
);

// Verify DOCX generation & DocxParser round-trip of partial italic runs (<w:i/>)
$tmpItalicDocx = tempnam(sys_get_temp_dir(), 'kisi_it_') . '.docx';
assertTrue(DocxGenerator::generate($italicFormatted, $masterDocx, $tmpItalicDocx), 'DocxGenerator succeeds on auto-italicized Indonesian article');
$itZip = new ZipArchive();
$itDocXml = '';
if ($itZip->open($tmpItalicDocx) === true) {
    $itDocXml = (string) $itZip->getFromName('word/document.xml');
    $itZip->close();
}
assertTrue(
    strpos($itDocXml, '<w:i/>') !== false
        && strpos($itDocXml, 'Anredera cordifolia') !== false
        && strpos($itDocXml, 'purposive sampling') !== false
        && strpos($itDocXml, 'ferrum') !== false
        && strpos($itDocXml, '<i>') === false,
    'DocxGenerator renders OOXML <w:i/> runs for italicized Latin/mineral/English terms and never leaks literal <i> markers'
);
$parsedItalicDocx = DocxParser::parse($tmpItalicDocx);
@unlink($tmpItalicDocx);
$parsedIntro = (string) ($parsedItalicDocx['sections']['pendahuluan'][0]['text'] ?? '');
$parsedMetode = (string) ($parsedItalicDocx['sections']['metode'][1]['text'] ?? ($parsedItalicDocx['sections']['metode'][0]['text'] ?? ''));
assertTrue(
    strpos($parsedIntro, '<i>Anredera cordifolia</i>') !== false
        && strpos($parsedIntro, '<i>ferrum</i>') !== false
        && strpos($parsedMetode, '<i>purposive sampling</i>') !== false,
    'DocxParser::getParagraphRichItalicText preserves partial OOXML <w:i/> runs across DOCX round-trip'
);

// Verify JATS XML (<italic>) & JATS HTML (<em>) rendering with zero raw <i> leaks and valid PCDATA <alt-text>
$itJatsXml = JatsXmlGenerator::generate($italicSampleArticle);
$itDom = new DOMDocument();
assertTrue($itDom->loadXML($itJatsXml) !== false, 'JatsXmlGenerator outputs well-formed XML with <italic> elements');
assertTrue(
    strpos($itJatsXml, '<i>') === false
        && strpos($itJatsXml, '</i>') === false
        && strpos($itJatsXml, '<italic>Anredera cordifolia</italic>') !== false
        && strpos($itJatsXml, '<italic>Panthera tigris</italic>') !== false
        && strpos($itJatsXml, '<italic>ferrum</italic>') !== false
        && strpos($itJatsXml, '<italic>purposive sampling</italic>') !== false
        && strpos($itJatsXml, '<italic>cross-sectional study</italic>') !== false
        && strpos($itJatsXml, '<alt-text>Grafik efektivitas Moringa oleifera pada bayi</alt-text>') !== false,
    'JatsXmlGenerator converts <i> into <italic> in prose/subheadings/captions/keywords while keeping <alt-text> clean PCDATA'
);

$itHtml = JatsHtmlRenderer::renderFullTextHtml($itJatsXml, ['form_language_mode' => 'bilingual']);
assertTrue(
    strpos($itHtml, '<em>Anredera cordifolia</em>') !== false
        && strpos($itHtml, '<em>Panthera tigris</em>') !== false
        && strpos($itHtml, '<em>ferrum</em>') !== false
        && strpos($itHtml, '<em>purposive sampling</em>') !== false
        && strpos($itHtml, '<em>Moringa oleifera</em>') !== false
        && strpos($itHtml, '<em>skin-to-skin contact</em>') !== false,
    'JatsHtmlRenderer renders <em> across full-text body, subheadings, figure captions, and keywords'
);

// Verify GeminiRestructurer local fallback + KisiTypesetterHandler endpoint + Studio UI live italic preview wiring
$localRestructured = GeminiRestructurer::restructureLocally($italicSampleArticle);
assertTrue(
    strpos((string) ($localRestructured['sections']['pendahuluan'][0]['text'] ?? ''), '<i>Panthera tigris</i>') !== false,
    'GeminiRestructurer::restructureLocally automatically applies Latin & English italics'
);
$handlerLatestSrc2 = (string) file_get_contents($root . '/classes/KisiTypesetterHandler.php');
$studioViewOnlySrc = (string) file_get_contents($root . '/templates/studioView.php');
$studioJsOnlySrc = (string) file_get_contents($root . '/resources/js/studio-editor.js');
$studioCssOnlySrc = (string) file_get_contents($root . '/resources/css/studio.css');
$studioLatestSrc2 = $studioViewOnlySrc . "\n" . $studioJsOnlySrc . "\n" . $studioCssOnlySrc;
assertTrue(
    strpos($handlerLatestSrc2, 'public function autoItalicize(') !== false
        && strpos($handlerLatestSrc2, 'LatinAutoItalicizer::formatArticle(') !== false
        && strpos($studioLatestSrc2, 'runAutoItalicizeArticle()') !== false
        && strpos($studioLatestSrc2, 'stateTextToEditorHtml(') !== false
        && strpos($studioLatestSrc2, 'editorHtmlToStateText(') !== false,
    'KisiTypesetterHandler and Studio UI wire autoItalicize endpoint and inline rich-text bidirectional conversion'
);

// 21. Verify COMMUNITY SERVICE ARTICLES structure (Abstract, Body Sections, DOCX round-trip, JATS XML/HTML, Studio UI)
assertTrue(
    LanguageAuditor::isCommunityServiceArticleType('COMMUNITY SERVICE ARTICLES') === true
        && LanguageAuditor::isCommunityServiceArticleType('COMMUNITY SERVICE ARTICLE') === true
        && LanguageAuditor::isCommunityServiceArticleType('ORIGINAL ARTICLE') === false
        && LanguageAuditor::isNoAbstractArticleType('COMMUNITY SERVICE ARTICLES') === false,
    'LanguageAuditor detects COMMUNITY SERVICE ARTICLE(S) and retains structured abstract'
);

$csAbsLabels = LanguageAuditor::getAbstractSectionLabels('COMMUNITY SERVICE ARTICLES');
$csBodySpecs = LanguageAuditor::getBodySectionSpecs('COMMUNITY SERVICE ARTICLES');
assertTrue(
    ($csAbsLabels['id']['pendahuluan_metode'] ?? '') === 'Pendahuluan dan Metode'
        && ($csAbsLabels['id']['hasil'] ?? '') === 'Hasil'
        && ($csAbsLabels['id']['kesimpulan_saran'] ?? '') === 'Kesimpulan dan Implikasi Praktis'
        && ($csAbsLabels['en']['intro_methods'] ?? '') === 'Introduction and Methods'
        && ($csAbsLabels['en']['results'] ?? '') === 'Results'
        && ($csAbsLabels['en']['conclusions_recommendations'] ?? '') === 'Conclusions and Practical Implications'
        && ($csBodySpecs['pendahuluan']['title'] ?? '') === 'PENDAHULUAN'
        && ($csBodySpecs['metode']['title'] ?? '') === 'METODE'
        && ($csBodySpecs['hasil']['title'] ?? '') === 'HASIL DAN PEMBAHASAN'
        && ($csBodySpecs['kesimpulan_saran']['title'] ?? '') === 'IMPLIKASI PRAKTIS',
    'LanguageAuditor returns Community Service abstract and body section labels'
);

$csArticle = [
    'submission_id' => 87,
    'elocation_id' => 'e87',
    'article_type' => 'COMMUNITY SERVICE ARTICLES',
    'form_mode' => 'bilingual',
    'volume' => '3',
    'issue_number' => '3',
    'copyright_year' => '2026',
    'received_date' => 'August 13, 2026',
    'accepted_date' => 'September 28, 2026',
    'published_date' => 'September 30, 2026',
    'footer_issue_line' => 'Volume 3 Nomor 3, Juli-September 2026',
    'article_url' => 'https://kisiberkelanjutan.com/index.php/smk/article/view/87',
    'doi' => '10.5281/zenodo.23355032',
    'review_editor' => 'Aan Yulianingsih Anwar, S.ST., M.Kes',
    'funding' => 'Poltekkes Kemenkes Kendari',
    'competing_interests' => 'The authors have declared that no competing interests exist.',
    'contributor_roles' => 'SAT (Conceptualization), KG (Methodology).',
    'title_id' => 'Pemberdayaan Keluarga Nelayan dalam Penanganan Balita Stunting',
    'title_en' => 'Empowering Fisher Families in the Management of Stunted Toddlers',
    'authors' => [
        ['name' => 'Sultan Akbar Toruntju', 'affiliation' => 'Poltekkes Kemenkes Kendari, Indonesia', 'email' => 'akbar@example.ac.id', 'is_corresponding' => true],
    ],
    'corresponding_name' => 'Sultan Akbar Toruntju',
    'corresponding_email' => 'akbar@example.ac.id',
    'citation' => 'Toruntju & Gani (2026). Empowering Fisher Families. Kisi Berkelanjutan: Sains Medis dan Kesehatan, 3(3), e87.',
    'abstract_id' => [
        'pendahuluan_metode' => 'Kegiatan pengabdian kepada masyarakat ini melibatkan 33 pasangan ibu dan balita.',
        'hasil' => 'Proporsi pengetahuan ibu meningkat dari 30,3% menjadi 75,7%.',
        'kesimpulan_saran' => 'Pemberdayaan dengan keterampilan praktis mampu mempercepat pemulihan gizi balita.',
        'raw' => '',
    ],
    'keywords_id' => 'Keluarga nelayan; Oralit; Penanganan stunting',
    'sdgs_id' => 'Artikel pengabdian ini berkontribusi pada SDGs Tujuan 2 dan Tujuan 3.',
    'abstract_en' => [
        'intro_methods' => 'This community service program involved 33 mother-child pairs.',
        'results' => 'Maternal knowledge increased from 30.3% to 75.7%.',
        'conclusions_recommendations' => 'Practical skill-building accelerates nutritional recovery of toddlers.',
        'raw' => '',
    ],
    'keywords_en' => 'Community empowerment; Fishing families; Stunting management',
    'sdgs_en' => 'This community service article contributes to SDG 2 and SDG 3.',
    'sections' => [
        'badan_artikel' => [],
        'pendahuluan' => [
            ['type' => 'paragraph', 'text' => 'Penanganan masalah gizi balita merupakan prioritas nasional (1).'],
        ],
        'metode' => [
            ['type' => 'subheading', 'text' => 'Waktu, Lokasi, dan Sasaran Kegiatan'],
            ['type' => 'paragraph', 'text' => 'Kegiatan dilaksanakan pada bulan Oktober 2025 di Desa Bajo Indah.'],
        ],
        'hasil' => [
            ['type' => 'paragraph', 'text' => 'Sebanyak 21 balita mengalami stunting dan 17 balita mengalami wasting.'],
        ],
        'pembahasan' => [
            ['type' => 'paragraph', 'text' => 'Pendekatan partisipatif memperkuat keterampilan praktis keluarga nelayan.'],
        ],
        'kesimpulan_saran' => [
            ['type' => 'paragraph', 'text' => 'Diperlukan adopsi metode edukasi kombinasi oleh kader Posyandu secara berkesinambungan.'],
        ],
    ],
    'referensi' => [
        'Kementerian PPN/Bappenas. Pilar Pembangunan Sosial. Jakarta: Bappenas; 2023.',
    ],
];

$tmpCsDocx = tempnam(sys_get_temp_dir(), 'kisi_cs_') . '.docx';
assertTrue(DocxGenerator::generate($csArticle, $masterDocx, $tmpCsDocx), 'DocxGenerator builds COMMUNITY SERVICE ARTICLES DOCX');
$csZip = new ZipArchive();
$csDocXml = ($csZip->open($tmpCsDocx) === true) ? (string) $csZip->getFromName('word/document.xml') : '';
if ($csZip->numFiles > 0) {
    $csZip->close();
}
assertTrue(
    strpos($csDocXml, 'COMMUNITY SERVICE ARTICLES') !== false
        && strpos($csDocXml, 'Kesimpulan dan Implikasi Praktis') !== false
        && strpos($csDocXml, 'Conclusions and Practical Implications') !== false
        && strpos($csDocXml, 'PENDAHULUAN') !== false
        && strpos($csDocXml, 'METODE') !== false
        && strpos($csDocXml, 'HASIL DAN PEMBAHASAN') !== false
        && strpos($csDocXml, 'IMPLIKASI PRAKTIS') !== false
        && strpos($csDocXml, 'SUMBER PUSTAKA') !== false
        && strpos($csDocXml, 'Pendekatan partisipatif memperkuat keterampilan praktis') !== false
        && strpos($csDocXml, 'Kesimpulan dan Saran') === false
        && strpos($csDocXml, 'Conclusions and Recommendations') === false
        && strpos($csDocXml, 'KESIMPULAN DAN SARAN') === false,
    'DocxGenerator renders Community Service abstract/body headings and merges non-empty pembahasan under HASIL DAN PEMBAHASAN'
);

$parsedCs = DocxParser::parse($tmpCsDocx);
@unlink($tmpCsDocx);
assertTrue(
    ($parsedCs['article_type'] ?? '') === 'COMMUNITY SERVICE ARTICLES'
        && strpos((string) ($parsedCs['abstract_id']['kesimpulan_saran'] ?? ''), 'pemulihan gizi balita') !== false
        && strpos((string) ($parsedCs['abstract_en']['conclusions_recommendations'] ?? ''), 'nutritional recovery') !== false
        && count($parsedCs['sections']['hasil'] ?? []) === 2
        && empty($parsedCs['sections']['pembahasan'])
        && count($parsedCs['sections']['kesimpulan_saran'] ?? []) === 1
        && strpos((string) ($parsedCs['sections']['kesimpulan_saran'][0]['text'] ?? ''), 'kader Posyandu') !== false,
    'DocxParser round-trips COMMUNITY SERVICE ARTICLES DOCX with Kesimpulan dan Implikasi Praktis, HASIL DAN PEMBAHASAN, and IMPLIKASI PRAKTIS'
);

$csJatsXml = JatsXmlGenerator::generate($csArticle);
$csDom = new DOMDocument();
assertTrue($csDom->loadXML($csJatsXml) !== false, 'JatsXmlGenerator outputs well-formed JATS XML for COMMUNITY SERVICE ARTICLES');
assertTrue(
    strpos($csJatsXml, '<subject>COMMUNITY SERVICE ARTICLES</subject>') !== false
        && strpos($csJatsXml, '<title>Kesimpulan dan Implikasi Praktis</title>') !== false
        && strpos($csJatsXml, '<title>Conclusions and Practical Implications</title>') !== false
        && strpos($csJatsXml, '<title>HASIL DAN PEMBAHASAN</title>') !== false
        && strpos($csJatsXml, '<title>IMPLIKASI PRAKTIS</title>') !== false
        && strpos($csJatsXml, '<title>SUMBER PUSTAKA</title>') !== false
        && strpos($csJatsXml, '<title>PEMBAHASAN</title>') === false
        && strpos($csJatsXml, '<title>KESIMPULAN DAN SARAN</title>') === false,
    'JatsXmlGenerator outputs Community Service abstract/body titles cleanly'
);

$csHtml = JatsHtmlRenderer::renderFullTextHtml($csJatsXml, ['form_language_mode' => 'bilingual']);
assertTrue(
    strpos($csHtml, 'Kesimpulan dan Implikasi Praktis') !== false
        && strpos($csHtml, 'Conclusions and Practical Implications') !== false
        && strpos($csHtml, 'HASIL DAN PEMBAHASAN') !== false
        && strpos($csHtml, 'IMPLIKASI PRAKTIS') !== false,
    'JatsHtmlRenderer renders Community Service headings on OJS article page'
);

assertTrue(
    strpos($studioLatestSrc2, 'COMMUNITY SERVICE ARTICLES') !== false
        && strpos($studioLatestSrc2, 'isCommunityServiceType(') !== false
        && strpos($studioLatestSrc2, 'Kesimpulan dan Implikasi Praktis') !== false
        && strpos($studioLatestSrc2, 'Conclusions and Practical Implications') !== false
        && strpos($studioLatestSrc2, 'HASIL DAN PEMBAHASAN') !== false
        && strpos($studioLatestSrc2, 'IMPLIKASI PRAKTIS') !== false,
    'Studio UI wires COMMUNITY SERVICE ARTICLES preset and dynamic abstract/body labels'
);

// 22. Verify ORIGINAL RESEARCH (QUALITATIVE STUDY): merges Hasil + Pembahasan into HASIL DAN PEMBAHASAN while top badge renders ORIGINAL RESEARCH
assertTrue(
    LanguageAuditor::isQualitativeOriginalResearchType('ORIGINAL RESEARCH (QUALITATIVE STUDY)') === true
        && LanguageAuditor::isQualitativeOriginalResearchType('Original Research - Qualitative Study') === true
        && LanguageAuditor::isQualitativeOriginalResearchType('ORIGINAL ARTICLE') === false
        && LanguageAuditor::hasCombinedResultsDiscussion('ORIGINAL RESEARCH (QUALITATIVE STUDY)') === true
        && LanguageAuditor::resolveDisplayArticleTypeLabel('ORIGINAL RESEARCH (QUALITATIVE STUDY)') === 'ORIGINAL RESEARCH'
        && LanguageAuditor::resolveDisplayArticleTypeLabel('ORIGINAL ARTICLE') === 'ORIGINAL ARTICLE',
    'LanguageAuditor recognizes Qualitative Original Research and strips sub-label for top display header'
);

$qualBodySpecs = LanguageAuditor::getBodySectionSpecs('ORIGINAL RESEARCH (QUALITATIVE STUDY)');
$qualAbsLabels = LanguageAuditor::getAbstractSectionLabels('ORIGINAL RESEARCH (QUALITATIVE STUDY)');
assertTrue(
    ($qualBodySpecs['hasil']['title'] ?? '') === 'HASIL DAN PEMBAHASAN'
        && ($qualBodySpecs['kesimpulan_saran']['title'] ?? '') === 'KESIMPULAN DAN SARAN'
        && ($qualAbsLabels['id']['kesimpulan_saran'] ?? '') === 'Kesimpulan dan Saran'
        && ($qualAbsLabels['en']['conclusions_recommendations'] ?? '') === 'Conclusions and Recommendations',
    'Qualitative Original Research combines Hasil & Pembahasan while retaining Kesimpulan dan Saran'
);

$qualArticle = $csArticle;
$qualArticle['submission_id'] = 902;
$qualArticle['elocation_id'] = 'e902';
$qualArticle['article_type'] = 'ORIGINAL RESEARCH (QUALITATIVE STUDY)';
$qualArticle['abstract_id']['kesimpulan_saran'] = 'Dukungan keluarga memperkuat kepatuhan ibu.';
$qualArticle['abstract_en']['conclusions_recommendations'] = 'Family support strengthens maternal adherence.';
$qualArticle['sections'] = [
    'pendahuluan' => [
        ['type' => 'paragraph', 'text' => 'Studi kualitatif ini mengeksplorasi pengalaman ibu menyusui.'],
    ],
    'metode' => [
        ['type' => 'paragraph', 'text' => 'Desain fenomenologi deskriptif dengan wawancara mendalam pada 12 informan.'],
    ],
    'hasil' => [
        ['type' => 'paragraph', 'text' => 'Tema pertama menyoroti peran dukungan suami selama minggu pertama pascapersalinan.'],
    ],
    'pembahasan' => [
        ['type' => 'paragraph', 'text' => 'Temuan ini selaras dengan kerangka dukungan sosial kesehatan maternal.'],
    ],
    'kesimpulan_saran' => [
        ['type' => 'paragraph', 'text' => 'Konseling keluarga perlu diintegrasikan sejak kunjungan antenatal.'],
    ],
];

$tmpQualDocx = sys_get_temp_dir() . '/kisi_test_qual_' . uniqid() . '.docx';
assertTrue(DocxGenerator::generate($qualArticle, $masterDocx, $tmpQualDocx), 'DocxGenerator builds Qualitative Original Research DOCX');

$qualDocZip = new ZipArchive();
$qualDocZip->open($tmpQualDocx);
$qualDocXml = (string) $qualDocZip->getFromName('word/document.xml');
$qualDocZip->close();

assertTrue(
    strpos($qualDocXml, 'ORIGINAL RESEARCH') !== false
        && strpos($qualDocXml, 'QUALITATIVE STUDY') === false
        && strpos($qualDocXml, 'HASIL DAN PEMBAHASAN') !== false
        && strpos($qualDocXml, 'KESIMPULAN DAN SARAN') !== false
        && !preg_match('/>PEMBAHASAN<\/w:t>/', $qualDocXml),
    'DocxGenerator writes only ORIGINAL RESEARCH above title and combines Results & Discussion cleanly'
);

$parsedQual = DocxParser::parse($tmpQualDocx);
@unlink($tmpQualDocx);
assertTrue(
    ($parsedQual['article_type'] ?? '') === 'ORIGINAL RESEARCH (QUALITATIVE STUDY)'
        && count($parsedQual['sections']['hasil'] ?? []) === 2
        && empty($parsedQual['sections']['pembahasan'] ?? []),
    'DocxParser round-trips Qualitative Original Research DOCX with HASIL DAN PEMBAHASAN'
);

$qualJatsXml = JatsXmlGenerator::generate($qualArticle);
$qualDom = new DOMDocument();
assertTrue($qualDom->loadXML($qualJatsXml) !== false, 'JatsXmlGenerator outputs well-formed JATS XML for Qualitative Original Research');
assertTrue(
    strpos($qualJatsXml, '<subject>ORIGINAL RESEARCH</subject>') !== false
        && strpos($qualJatsXml, 'QUALITATIVE STUDY') === false
        && strpos($qualJatsXml, '<title>HASIL DAN PEMBAHASAN</title>') !== false
        && strpos($qualJatsXml, '<title>KESIMPULAN DAN SARAN</title>') !== false
        && strpos($qualJatsXml, '<title>PEMBAHASAN</title>') === false,
    'JatsXmlGenerator emits <subject>ORIGINAL RESEARCH</subject> and <title>HASIL DAN PEMBAHASAN</title>'
);

$qualHtml = JatsHtmlRenderer::renderFullTextHtml($qualJatsXml, ['form_language_mode' => 'bilingual']);
assertTrue(
    strpos($qualHtml, 'ORIGINAL RESEARCH') !== false
        && strpos($qualHtml, 'HASIL DAN PEMBAHASAN') !== false
        && strpos($qualHtml, 'KESIMPULAN DAN SARAN') !== false,
    'JatsHtmlRenderer renders ORIGINAL RESEARCH header and HASIL DAN PEMBAHASAN heading'
);

assertTrue(
    strpos($studioLatestSrc2, 'ORIGINAL RESEARCH (QUALITATIVE STUDY)') !== false
        && strpos($studioLatestSrc2, 'isQualitativeOriginalResearchType(') !== false
        && strpos($studioLatestSrc2, 'hasCombinedResultsDiscussionType(') !== false
        && strpos($studioLatestSrc2, 'kisiTextFormatPopover') !== false
        && strpos($studioLatestSrc2, 'applySelectionTypography(') !== false,
    'Studio UI wires ORIGINAL RESEARCH (QUALITATIVE STUDY) preset and pointer bold/italic typography popover'
);

// 23. Verify inline Bold + Italic typography across LatinAutoItalicizer, DocxGenerator, DocxParser round-trip, JatsXmlGenerator, and JatsHtmlRenderer
$styleSegs = LatinAutoItalicizer::splitInlineStyleSegments('<b>Informan 1:</b> <i>"Saya merasa terbantu, <b>terutama</b> saat menyusui."</i>');
assertTrue(
    count($styleSegs) === 5
        && ($styleSegs[0]['bold'] === true && $styleSegs[0]['italic'] === false && $styleSegs[0]['text'] === 'Informan 1:')
        && ($styleSegs[2]['bold'] === false && $styleSegs[2]['italic'] === true)
        && ($styleSegs[3]['bold'] === true && $styleSegs[3]['italic'] === true && $styleSegs[3]['text'] === 'terutama')
        && ($styleSegs[4]['bold'] === false && $styleSegs[4]['italic'] === true && $styleSegs[4]['text'] === ' saat menyusui."'),
    'LatinAutoItalicizer::splitInlineStyleSegments parses bold, italic, and nested bold+italic runs cleanly'
);

$formattedDialogue = LatinAutoItalicizer::formatText('<b>Informan 1 (Ibu):</b> <i>"Saya bingung tentang ASI eksklusif."</i>', 'id');
assertTrue(
    strpos($formattedDialogue, '<b>Informan 1 (Ibu):</b>') !== false
        && strpos($formattedDialogue, '<i>"Saya bingung tentang ASI eksklusif."</i>') !== false,
    'LatinAutoItalicizer::formatText preserves inline bold and italic spans on qualitative dialogue transcripts'
);

$qualRichArticle = $qualArticle;
$qualRichArticle['sections']['hasil'] = [
    [
        'type' => 'paragraph',
        'text' => '<b>Informan 1:</b> <i>"Awalnya saya ragu memberikan kolostrum kepada bayi."</i> Pernyataan tersebut menunjukkan hambatan awal.',
    ],
];
$tmpRichDocx = sys_get_temp_dir() . '/kisi_test_rich_typo_' . uniqid() . '.docx';
assertTrue(DocxGenerator::generate($qualRichArticle, $masterDocx, $tmpRichDocx), 'DocxGenerator builds DOCX with inline bold & italic qualitative transcript');

$richParsed = DocxParser::parse($tmpRichDocx);
@unlink($tmpRichDocx);
$richParsedText = (string) ($richParsed['sections']['hasil'][0]['text'] ?? '');
assertTrue(
    strpos($richParsedText, '<b>Informan 1:</b>') !== false
        && strpos($richParsedText, '<i>') !== false
        && strpos($richParsedText, 'kolostrum') !== false,
    'DocxParser round-trips partial inline bold and italic markers in qualitative dialogue transcripts'
);

$richJatsXml = JatsXmlGenerator::generate($qualRichArticle);
$richHtml = JatsHtmlRenderer::renderFullTextHtml($richJatsXml, ['form_language_mode' => 'bilingual']);
assertTrue(
    strpos($richJatsXml, '<bold>Informan 1:</bold>') !== false
        && strpos($richJatsXml, '<italic>"Awalnya saya ragu memberikan kolostrum kepada bayi."</italic>') !== false
        && strpos($richHtml, '<strong>Informan 1:</strong>') !== false
        && strpos($richHtml, '<em>&quot;Awalnya saya ragu memberikan kolostrum kepada bayi.&quot;</em>') !== false,
    'JatsXmlGenerator and JatsHtmlRenderer emit and render inline bold + italic tags faithfully'
);

// 24. Verify Modular 3-Panel Studio Architecture (< 450 lines template, external CSS/JS, Rich ContentEditable Blocks, Inspector & Table Grid)
$studioViewLineCount = count(file($root . '/templates/studioView.php') ?: []);
assertTrue(
    file_exists($root . '/resources/css/studio.css')
        && file_exists($root . '/resources/js/studio-editor.js')
        && $studioViewLineCount > 100
        && $studioViewLineCount < 450
        && strpos($handlerLatestSrc2, '$pluginAssetsUrl') !== false
        && strpos($handlerLatestSrc2, '$studioCssVersion') !== false
        && strpos($handlerLatestSrc2, '$studioJsVersion') !== false
        && strpos($studioViewOnlySrc, 'window.KISI_STUDIO_BOOT') !== false
        && strpos($studioViewOnlySrc, '/css/studio.css?v=') !== false
        && strpos($studioViewOnlySrc, '/js/studio-editor.js?v=') !== false
        && strpos($studioViewOnlySrc, 'studio-topbar') !== false
        && strpos($studioViewOnlySrc, 'studio-left-rail') !== false
        && strpos($studioViewOnlySrc, 'studio-center-canvas') !== false
        && strpos($studioViewOnlySrc, 'studio-right-inspector') !== false
        && strpos($studioViewOnlySrc, 'sourceSwitcherModal') !== false
        && strpos($studioViewOnlySrc, 'settingsDrawer') !== false
        && strpos($studioViewOnlySrc, 'kisiToastStack') !== false
        && strpos($studioCssOnlySrc, '[data-theme="dark"]') !== false
        && strpos($studioJsOnlySrc, 'handleRichEditorPaste') !== false
        && strpos($studioJsOnlySrc, 'splitParagraphAtCaret') !== false
        && strpos($studioJsOnlySrc, 'mergeParagraphUp') !== false
        && strpos($studioJsOnlySrc, 'insertSectionBlockAfter') !== false
        && strpos($studioJsOnlySrc, 'toggleBlockCollapsed') !== false
        && strpos($studioJsOnlySrc, 'handleTableGridKeydown') !== false
        && strpos($studioJsOnlySrc, 'jumpToAuditField') !== false
        && strpos($studioJsOnlySrc, 'renderLeftDocumentOutline') !== false,
    "Modular 3-panel Studio architecture passes structural checks (studioView.php={$studioViewLineCount} lines < 450)"
);

// 25. Verify End-to-End Superscript (<sup>) & Subscript (<sub>), Find & Replace Bar, and 30-Snapshot Undo/Redo
$supSegs = LatinAutoItalicizer::splitInlineStyleSegments('BMI (kg/m<sup>2</sup>), CO<sub>2</sub>, H<sub>2</sub>O, 10<sup>6</sup>');
$hasSupSeg = false;
$hasSubSeg = false;
foreach ($supSegs as $sItem) {
    if (!empty($sItem['sup']) && empty($sItem['sub']) && ($sItem['text'] === '2' || $sItem['text'] === '6')) {
        $hasSupSeg = true;
    }
    if (!empty($sItem['sub']) && empty($sItem['sup']) && $sItem['text'] === '2') {
        $hasSubSeg = true;
    }
}
assertTrue($hasSupSeg && $hasSubSeg, 'LatinAutoItalicizer::splitInlineStyleSegments parses <sup> and <sub> tokens cleanly');

$supFormattedText = LatinAutoItalicizer::formatText(
    'Pemeriksaan H<sub>2</sub>O, kg/m<sup>2</sup>, CO<sub>2</sub>, dan VO<sub>2max</sub> pada <i>Escherichia coli</i> 10<sup>6</sup> CFU/mL.',
    'id'
);
assertTrue(
    strpos($supFormattedText, 'H<sub>2</sub>O') !== false
        && strpos($supFormattedText, 'kg/m<sup>2</sup>') !== false
        && strpos($supFormattedText, 'CO<sub>2</sub>') !== false
        && strpos($supFormattedText, 'VO<sub>2max</sub>') !== false
        && strpos($supFormattedText, '<i>Escherichia coli</i>') !== false
        && strpos($supFormattedText, '10<sup>6</sup>') !== false,
    'LatinAutoItalicizer::formatText preserves <sup> and <sub> notations alongside taxonomic italics'
);

$statSupRuns = HealthTableFormatter::splitStatisticalInlineRuns('BMI (kg/m<sup>2</sup>), CO<sub>2</sub>, p < 0,05');
assertTrue(
    count(array_filter($statSupRuns, static fn ($r) => !empty($r['sup']) && $r['text'] === '2')) >= 1
        && count(array_filter($statSupRuns, static fn ($r) => !empty($r['sub']) && $r['text'] === '2')) >= 1
        && count(array_filter($statSupRuns, static fn ($r) => !empty($r['italic']) && $r['text'] === 'p')) >= 1,
    'HealthTableFormatter::splitStatisticalInlineRuns preserves explicit <sup> and <sub> while formatting statistical markers'
);

$supSubArticle = $qualRichArticle;
$supSubArticle['sections']['hasil'] = [
    [
        'type' => 'paragraph',
        'text' => 'Kadar CO<sub>2</sub>, H<sub>2</sub>O, BMI kg/m<sup>2</sup>, VO<sub>2max</sub>, dan jumlah koloni 10<sup>6</sup> CFU/mL diukur dengan cermat.',
    ],
    [
        'type' => 'table',
        'caption' => 'Tabel 1. Pengukuran kg/m<sup>2</sup> dan CO<sub>2</sub>',
        'footnote' => 'Keterangan: a<sup>1</sup>, CO<sub>2</sub> arteri normal; p < 0,05.',
        'col_alignments' => ['left', 'center'],
        'rows' => [
            [
                ['text' => 'Parameter kg/m<sup>2</sup>', 'header' => true, 'align' => 'left', 'row_type' => 'header'],
                ['text' => 'Nilai CO<sub>2</sub>', 'header' => true, 'align' => 'center', 'row_type' => 'header'],
            ],
            [
                ['text' => 'Rerata H<sub>2</sub>O (10<sup>6</sup>)', 'header' => false, 'align' => 'left', 'row_type' => 'data'],
                ['text' => '24,5 ± 1,2', 'header' => false, 'align' => 'center', 'row_type' => 'data'],
            ],
        ],
    ],
];

$tmpSupDocx = sys_get_temp_dir() . '/kisi_test_sup_sub_' . uniqid() . '.docx';
assertTrue(DocxGenerator::generate($supSubArticle, $masterDocx, $tmpSupDocx), 'DocxGenerator builds DOCX with <sup> and <sub> across prose, caption, cells, and footnote');
$supDocXml = '';
$supZip = new ZipArchive();
if ($supZip->open($tmpSupDocx) === true) {
    $supDocXml = (string) $supZip->getFromName('word/document.xml');
    $supZip->close();
}
assertTrue(
    strpos($supDocXml, '<w:vertAlign w:val="superscript"') !== false
        && strpos($supDocXml, '<w:vertAlign w:val="subscript"') !== false,
    'DocxGenerator emits WordprocessingML <w:vertAlign> superscript and subscript runs'
);

$supParsed = DocxParser::parse($tmpSupDocx);
@unlink($tmpSupDocx);
$supParsedPara = (string) ($supParsed['sections']['hasil'][0]['text'] ?? '');
$supParsedTable = $supParsed['sections']['hasil'][1] ?? [];
$supParsedCell0 = (string) ($supParsedTable['rows'][0][0]['text'] ?? '');
$supParsedCell1 = (string) ($supParsedTable['rows'][0][1]['text'] ?? '');
$supParsedFoot = (string) ($supParsedTable['footnote'] ?? '');
assertTrue(
    strpos($supParsedPara, 'CO<sub>2</sub>') !== false
        && strpos($supParsedPara, 'H<sub>2</sub>O') !== false
        && strpos($supParsedPara, 'kg/m<sup>2</sup>') !== false
        && strpos($supParsedPara, '10<sup>6</sup>') !== false
        && strpos($supParsedCell0, 'kg/m<sup>2</sup>') !== false
        && strpos($supParsedCell1, 'CO<sub>2</sub>') !== false
        && strpos($supParsedFoot, '<sup>1</sup>') !== false
        && strpos($supParsedFoot, 'CO<sub>2</sub>') !== false,
    'DocxParser round-trips <sup> and <sub> tags in body prose, table cells, and table footnotes'
);

$supJatsXml = JatsXmlGenerator::generate($supSubArticle);
$supJatsDom = new DOMDocument();
assertTrue($supJatsDom->loadXML($supJatsXml) !== false, 'JatsXmlGenerator outputs well-formed XML containing <sup> and <sub> elements');
$supHtml = JatsHtmlRenderer::renderFullTextHtml($supJatsXml, ['form_language_mode' => 'bilingual']);
assertTrue(
    strpos($supJatsXml, 'CO<sub>2</sub>') !== false
        && strpos($supJatsXml, 'kg/m<sup>2</sup>') !== false
        && strpos($supJatsXml, '10<sup>6</sup>') !== false
        && strpos($supHtml, 'CO<sub>2</sub>') !== false
        && strpos($supHtml, 'H<sub>2</sub>O') !== false
        && strpos($supHtml, 'kg/m<sup>2</sup>') !== false
        && strpos($supHtml, '10<sup>6</sup>') !== false,
    'JatsXmlGenerator and JatsHtmlRenderer emit and render <sup> and <sub> faithfully'
);

$supAuditRes = LanguageAuditor::audit([
    'article_type' => 'ORIGINAL ARTICLE',
    'title_id' => 'Uji kadar CO<sub>2</sub> dan BMI kg/m<sup>2</sup> pada pasien dewasa.',
    'title_en' => 'Analysis of CO<sub>2</sub> and BMI kg/m<sup>2</sup> with VO<sub>2max</sub> levels.',
    'abstract_id' => ['pendahuluan_metode' => 'Kadar H<sub>2</sub>O dan CO<sub>2</sub> diukur secara prospektif.', 'hasil' => '', 'kesimpulan_saran' => ''],
    'abstract_en' => ['intro_methods' => 'Serum CO<sub>2</sub> and VO<sub>2max</sub> were evaluated cleanly.', 'results' => '', 'conclusions_recommendations' => ''],
    'sections' => ['pendahuluan' => [['type' => 'paragraph', 'text' => 'Nilai CO<sub>2</sub>, H<sub>2</sub>O, VO<sub>2max</sub>, dan BMI 24 kg/m<sup>2</sup> terukur normal.']]],
], ['body_lang' => 'id']);
$supFalseIssues = array_filter($supAuditRes['issues'] ?? [], static fn ($iss) => in_array(strtolower((string) ($iss['found'] ?? '')), ['sup', 'sub', '2max'], true));
assertTrue(empty($supFalseIssues), 'LanguageAuditor ignores <sup>/<sub> markup tags and contents during ID & EN spell audits');

assertTrue(
    strpos($studioViewOnlySrc, 'fmtBtnSup') !== false
        && strpos($studioViewOnlySrc, 'fmtBtnSub') !== false
        && strpos($studioViewOnlySrc, "applySelectionTypography('superscript')") !== false
        && strpos($studioViewOnlySrc, "applySelectionTypography('subscript')") !== false
        && strpos($studioViewOnlySrc, 'studioFindReplaceBar') !== false
        && strpos($studioViewOnlySrc, 'findQueryInput') !== false
        && strpos($studioViewOnlySrc, 'findCaseSensitive') !== false
        && strpos($studioViewOnlySrc, 'findWholeWord') !== false
        && strpos($studioViewOnlySrc, 'btnStudioUndo') !== false
        && strpos($studioViewOnlySrc, 'btnStudioRedo') !== false
        && strpos($studioJsOnlySrc, 'UNDO_MAX_SNAPSHOTS = 30') !== false
        && strpos($studioJsOnlySrc, 'UNDO_TYPING_DEBOUNCE_MS = 600') !== false
        && strpos($studioJsOnlySrc, 'function performUndo(') !== false
        && strpos($studioJsOnlySrc, 'function performRedo(') !== false
        && strpos($studioJsOnlySrc, 'function toggleFindReplaceBar(') !== false
        && strpos($studioJsOnlySrc, 'function replaceAllFindMatches(') !== false
        && strpos($studioJsOnlySrc, 'kisi-rich-cell') !== false
        && strpos($studioJsOnlySrc, 'kisi-rich-caption') !== false
        && strpos($studioJsOnlySrc, 'kisi-rich-footnote') !== false
        && strpos($studioJsOnlySrc, 'stripInlineTagsPlainForCanvas(') !== false,
    'Studio UI wires superscript/subscript shortcuts & toolbar, rich table/caption/footnote editors, Find & Replace bar, and 30-snapshot Undo/Redo engine'
);

// 26. Verify one-click Zenodo DOI reservation shortcut inside Studio (kisiTypesetter -> kisiZenodo preReserveJson)
$zenodoHandlerPath = dirname($root) . '/KisiTheme/kisiZenodo/pages/KisiZenodoHandler.php';
$zenodoHandlerSrc = is_file($zenodoHandlerPath) ? (string) file_get_contents($zenodoHandlerPath) : '';
assertTrue(
    strpos($handlerLatestSrc2, 'function buildZenodoDoiBoot(') !== false
        && strpos($handlerLatestSrc2, "'kisiZenodo', 'preReserveJson'") !== false
        && strpos($handlerLatestSrc2, 'function resolveCsrfToken(') !== false
        && strpos($studioViewOnlySrc, 'btnReserveZenodoDoi') !== false
        && strpos($studioViewOnlySrc, "'zenodoDoi' =>") !== false
        && strpos($studioJsOnlySrc, 'async function reserveZenodoDoi(') !== false
        && strpos($studioJsOnlySrc, 'cfg.csrfToken') !== false
        && ($zenodoHandlerSrc === '' || (
            strpos($zenodoHandlerSrc, 'public function preReserveJson(') !== false
            && strpos($zenodoHandlerSrc, "'preReserveJson'") !== false
        )),
    'Studio wires one-click Reserve DOI Zenodo shortcut (optional kisiZenodo detection, CSRF-protected JSON endpoint, DOI field auto-fill)'
);

// 27. Verify Layout Editor & Production Editor Studio access + direct login redirect (bypassing Dashboard)
assertTrue(
    StudioAccessGuard::isLayoutOrProductionGroupLabel('Layout Editor')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('Production Editor')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('Editor Tata Letak')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('Editor Produksi')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('Penata Letak')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('Typesetter')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('', 'LE')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('', 'PE')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('', 'ETL')
        && StudioAccessGuard::isLayoutOrProductionGroupLabel('', 'EP')
        && !StudioAccessGuard::isLayoutOrProductionGroupLabel('Copyeditor', 'CE')
        && !StudioAccessGuard::isLayoutOrProductionGroupLabel('Proofreader', 'PR')
        && !StudioAccessGuard::isLayoutOrProductionGroupLabel('Author', 'AU')
        && !StudioAccessGuard::isLayoutOrProductionGroupLabel('Reviewer', 'R')
        && !StudioAccessGuard::isLayoutOrProductionGroupLabel('Reader', ''),
    'StudioAccessGuard recognizes Layout Editor & Production Editor (EN/ID names & OJS abbrevs) and rejects Copyeditor/Proofreader/Author/Reviewer'
);

$makeMockUser = static function (int $id, array $rolesByCtx) {
    return new class($id, $rolesByCtx) {
        private int $id;
        private array $rolesByCtx;
        public function __construct(int $id, array $rolesByCtx)
        {
            $this->id = $id;
            $this->rolesByCtx = $rolesByCtx;
        }
        public function getId(): int
        {
            return $this->id;
        }
        public function hasRole(array $roles, int $ctxId): bool
        {
            $assigned = $this->rolesByCtx[$ctxId] ?? [];
            return !empty(array_intersect($roles, $assigned));
        }
    };
};

$mockManager = $makeMockUser(10, [1 => [StudioAccessGuard::FALLBACK_ROLE_MANAGER]]);
$mockSubEditor = $makeMockUser(11, [1 => [StudioAccessGuard::FALLBACK_ROLE_SUB_EDITOR]]);
$mockAssistant = $makeMockUser(12, [1 => [StudioAccessGuard::FALLBACK_ROLE_ASSISTANT]]);
$mockAuthor = $makeMockUser(13, [1 => [65536]]);

$layoutFetcher = static fn (): array => [['names' => ['Layout Editor'], 'abbrevs' => ['LE']]];
$prodAssistantFetcher = static fn (): array => [['names' => ['Editor Produksi'], 'abbrevs' => ['EP']]];
$copyeditorFetcher = static fn (): array => [['names' => ['Copyeditor'], 'abbrevs' => ['CE']]];
$emptyFetcher = static fn (): array => [];

assertTrue(
    StudioAccessGuard::userCanAccessStudio($mockManager, 1, $emptyFetcher)
        && StudioAccessGuard::userCanAccessStudio($mockSubEditor, 1, $emptyFetcher)
        && StudioAccessGuard::userCanAccessStudio($mockAssistant, 1, $layoutFetcher)
        && StudioAccessGuard::userCanAccessStudio($mockAssistant, 1, $prodAssistantFetcher)
        && !StudioAccessGuard::userCanAccessStudio($mockAssistant, 1, $copyeditorFetcher)
        && !StudioAccessGuard::userCanAccessStudio($mockAuthor, 1, $layoutFetcher)
        && !StudioAccessGuard::userCanAccessStudio(null, 1, $layoutFetcher),
    'StudioAccessGuard grants Studio access to Manager, Editor, Production Editor, and Layout Editor while denying Copyeditor, Author, and guests'
);

assertTrue(
    StudioAccessGuard::buildLoginSourcePath('/index.php/smk/kisiTypesetter/studio?submissionId=76', 'https://kisiberkelanjutan.com/index.php/smk/kisiTypesetter/studio') === '/index.php/smk/kisiTypesetter/studio?submissionId=76'
        && StudioAccessGuard::buildLoginSourcePath('//evil.example/kisiTypesetter/studio', 'https://kisiberkelanjutan.com/index.php/smk/kisiTypesetter/studio') === '/index.php/smk/kisiTypesetter/studio'
        && StudioAccessGuard::buildLoginSourcePath('', 'https://kisiberkelanjutan.com/index.php/smk/kisiTypesetter/studio') === '/index.php/smk/kisiTypesetter/studio',
    'StudioAccessGuard builds safe OJS LoginHandler relative source path pointing directly to Studio (rejecting protocol-relative open redirects)'
);

$pluginMainSrc27 = (string) file_get_contents($root . '/KisiTypesetterPlugin.php');
$smkThemePath27 = dirname($root) . '/KisiTheme/smkTheme/SmkThemePlugin.php';
$smkThemeSrc27 = is_file($smkThemePath27) ? (string) file_get_contents($smkThemePath27) : '';
assertTrue(
    strpos($handlerLatestSrc2, 'StudioAccessGuard::userCanAccessStudio(') !== false
        && strpos($handlerLatestSrc2, 'function redirectToStudioLogin(') !== false
        && strpos($handlerLatestSrc2, "'source' => \$source") !== false
        && strpos($pluginMainSrc27, 'StudioAccessGuard::userCanAccessStudio(') !== false
        && ($smkThemeSrc27 === '' || (
            strpos($smkThemeSrc27, "'title' => 'Kisi Typesetter Studio'") !== false
            && strpos($smkThemeSrc27, 'Recent published issues') === false
            && strpos($smkThemeSrc27, "'source' => \$studioSource") !== false
        )),
    'KisiTypesetter & smkTheme wire Editors-and-Reviewers Kisi Typesetter Studio card with direct login source redirect and Layout/Production Editor RBAC'
);

// 28. Verify Hybrid PDF Generator (Built-in Vector PDF 2026), PDF Galley overwrite & Permanent Zenodo DOI wiring
$parsedInlineRuns28 = PdfGenerator::parseInlineRuns('Indeks massa tubuh <b>24,5 kg/m<sup>2</sup></b> dengan <i>H<sub>2</sub>O</i> dan <b><i>χ<sup>2</sup> ≤ 0,05</i></b>.');
$hasBoldSup28 = false;
$hasItalicSub28 = false;
foreach ($parsedInlineRuns28 as $r28) {
    if ($r28['b'] && $r28['sup'] && strpos($r28['text'], '2') !== false) {
        $hasBoldSup28 = true;
    }
    if ($r28['i'] && $r28['sub'] && strpos($r28['text'], '2') !== false) {
        $hasItalicSub28 = true;
    }
}
assertTrue(
    $hasBoldSup28 && $hasItalicSub28,
    'PdfGenerator::parseInlineRuns preserves nested bold/italic/sup/sub formatting runs'
);

$tinyPngBase64_28 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAEklEQVR42mP8z8BQz0AEYBxVSF+FABJADveWkH6oAAAAAElFTkSuQmCC';
$pdfSampleArticle28 = [
    'submission_id' => 99,
    'elocation_id' => 'e99',
    'article_type' => 'ORIGINAL ARTICLE',
    'volume' => '3',
    'issue_number' => '3',
    'copyright_year' => '2026',
    'received_date' => 'August 11, 2026',
    'accepted_date' => 'September 25, 2026',
    'published_date' => 'September 30, 2026',
    'footer_issue_line' => 'Volume 3 Nomor 3, Juli-September 2026',
    'article_url' => 'https://kisiberkelanjutan.com/index.php/smk/article/view/99',
    'doi' => '10.5281/zenodo.9999999',
    'citation' => 'Rafiq, A., et al. (2026). Kisi Berkelanjutan: Sains Medis dan Kesehatan, 3(3), e99. https://kisiberkelanjutan.com/index.php/smk/article/view/19',
    'review_editor' => 'Dr. Hikmawati (Poltekkes Kemenkes Kendari)',
    'funding' => 'None',
    'competing_interests' => 'The authors have declared that no competing interests exist.',
    'contributor_roles' => 'AR: Conceptualization, Methodology, Writing – original draft.',
    'journal_title' => 'Kisi Berkelanjutan: Sains Medis dan Kesehatan',
    'journal_short_footer' => 'Kisi Berkelanjutan: SMK',
    'publisher_name' => 'PT Karya Inovasi Berkelanjutan',
    'eissn' => '3062-9063',
    'title_id' => 'Hubungan Indeks Massa Tubuh (kg/m<sup>2</sup>) dan Kadar CO<sub>2</sub> pada Pasien Hipertensi',
    'title_en' => 'Association of Body Mass Index (kg/m<sup>2</sup>) and CO<sub>2</sub> Levels in Hypertensive Patients',
    'authors' => [
        ['name' => 'Ainul Rafiq', 'affiliation' => 'PT Karya Inovasi Berkelanjutan, Kendari, Indonesia', 'email' => 'editor@kisiberkelanjutan.com', 'is_corresponding' => true],
        ['name' => 'Budi Santoso', 'affiliation' => 'Universitas Indonesia, Depok, Indonesia', 'email' => 'budi@ui.ac.id', 'is_corresponding' => false],
    ],
    'corresponding_name' => 'Ainul Rafiq',
    'corresponding_email' => 'editor@kisiberkelanjutan.com',
    'abstract_id' => [
        'pendahuluan_metode' => 'Hipertensi merupakan faktor risiko utama penyakit kardiovaskular dengan prevalensi tinggi (p ≤ 0,05). Penelitian potong lintang ini melibatkan 120 responden dewasa.',
        'hasil' => 'Analisis uji χ<sup>2</sup> menunjukkan hubungan signifikan antara IMT ≥ 25 kg/m<sup>2</sup> dan tekanan darah sistolik (α = 0,05).',
        'kesimpulan_saran' => 'Pengendalian berat badan dan edukasi gizi direkomendasikan di layanan primer.',
    ],
    'keywords_id' => 'Hipertensi; Indeks Massa Tubuh; Layanan Primer',
    'sdgs_id' => 'Artikel ini mendukung TPB/SDGs Tujuan 3 (Kehidupan Sehat dan Sejahtera) target 3.4.',
    'abstract_en' => [
        'intro_methods' => 'Hypertension remains a major cardiovascular risk factor (p ≤ 0.05). This cross-sectional study enrolled 120 adult respondents.',
        'results' => 'Chi-square (χ<sup>2</sup>) testing confirmed a significant association between BMI ≥ 25 kg/m<sup>2</sup> and systolic blood pressure.',
        'conclusions_recommendations' => 'Weight management and nutritional counseling are recommended in primary care.',
    ],
    'keywords_en' => 'Hypertension; Body Mass Index; Primary Care',
    'sdgs_en' => 'This study supports UN SDG 3 (Good Health and Well-Being), target 3.4.',
    'sections' => [
        'pendahuluan' => [
            ['type' => 'paragraph', 'text' => str_repeat('Hipertensi merupakan kondisi kronis yang berkaitan erat dengan indeks massa tubuh (kg/m<sup>2</sup>), kadar CO<sub>2</sub>, dan risiko komplikasi kardiovaskular di layanan primer. ', 12)],
        ],
        'metode' => [
            ['type' => 'subheading', 'text' => 'Desain dan Populasi Penelitian'],
            ['type' => 'paragraph', 'text' => str_repeat('Penelitian menggunakan desain potong lintang dengan instrumen tervalidasi serta analisis statistik uji χ<sup>2</sup> pada taraf signifikansi α = 0,05. ', 10)],
        ],
        'hasil' => [
            $sampleTable,
            ['type' => 'image', 'data' => $tinyPngBase64_28, 'caption' => 'Gambar 1. Distribusi tekanan darah responden berdasarkan kategori IMT.'],
            ['type' => 'paragraph', 'text' => str_repeat('Temuan utama memperlihatkan peningkatan tekanan darah yang bermakna pada kelompok dengan indeks massa tubuh berlebih dibandingkan kelompok normal. ', 10)],
        ],
        'pembahasan' => [
            ['type' => 'paragraph', 'text' => str_repeat('Hasil ini sejalan dengan penelitian sebelumnya mengenai <i>in vivo</i> regulasi vaskular dan pencegahan penyakit tidak menular di tingkat komunitas. ', 10)],
        ],
        'kesimpulan_saran' => [
            ['type' => 'paragraph', 'text' => 'Intervensi gaya hidup terstruktur perlu diperkuat di fasilitas kesehatan tingkat pertama.'],
        ],
    ],
    'referensi' => [
        'World Health Organization. Global report on hypertension. Geneva: WHO; 2023.',
        'Kementerian Kesehatan RI. Survei Kesehatan Indonesia 2023. Jakarta: Kemenkes RI; 2024.',
    ],
];

$tmpPdf28 = sys_get_temp_dir() . '/kisi_test_vector_' . uniqid('', true) . '.pdf';
$pdfOut28 = PdfGenerator::generate($pdfSampleArticle28, $root . '/resources/master_template.docx', $tmpPdf28, ['engine' => 'builtin']);
$pdfBytes28 = is_file($tmpPdf28) ? (string) file_get_contents($tmpPdf28) : '';
@unlink($tmpPdf28);

assertTrue(
    !empty($pdfOut28['ok'])
        && ($pdfOut28['engine'] ?? '') === 'builtin_pdf'
        && (int) ($pdfOut28['pages'] ?? 0) >= 2
        && strncmp($pdfBytes28, '%PDF-1.4', 8) === 0
        && strpos($pdfBytes28, '/Type /Catalog') !== false
        && strpos($pdfBytes28, '/Type /Pages') !== false
        && strpos($pdfBytes28, '/BaseFont /Helvetica') !== false
        && strpos($pdfBytes28, '/BaseFont /Symbol') !== false
        && strpos($pdfBytes28, '/Subtype /Image') !== false
        && strpos($pdfBytes28, "\nxref\n") !== false
        && strpos($pdfBytes28, '%%EOF') !== false,
    'PdfGenerator builtin engine renders multi-page vector PDF 1.4 with master logos, tables, figures, Symbol math, and valid xref table'
);

$citationLinkHits28 = substr_count($pdfBytes28, '/URI (https://kisiberkelanjutan.com/index.php/smk/article/view/19)');
$doiLinkHits28 = substr_count($pdfBytes28, '/URI (https://doi.org/10.5281/zenodo.9999999)');
$ccLinkHits28 = substr_count($pdfBytes28, '/URI (https://creativecommons.org/licenses/by-sa/4.0/)');
$sdgsLinkHits28 = substr_count($pdfBytes28, '/URI (https://kisiberkelanjutan.com/index.php/smk/catalog/category/sdgs)');
$footerLinkHits28 = substr_count($pdfBytes28, '/URI (https://kisiberkelanjutan.com/index.php/smk/article/view/99)');
assertTrue(
    strpos($pdfBytes28, '/Subtype /Link') !== false
        && strpos($pdfBytes28, '/Annots [') !== false
        && $citationLinkHits28 >= 2
        && strpos($pdfBytes28, '/URI (https://kisiberkelanjutan.com/index.php/smk/art)') === false
        && $doiLinkHits28 >= 1
        && $ccLinkHits28 >= 1
        && $sdgsLinkHits28 >= 1
        && $footerLinkHits28 >= 2,
    'PdfGenerator emits unbroken full-URI PDF /Link annotations across SDGs logo, every wrapped Citation URL line, DOI, CC BY-SA 4.0 license, and page footers'
);

assertTrue(
    strpos($handlerLatestSrc2, 'public function generatePdf(') !== false
        && strpos($handlerLatestSrc2, 'PdfGenerator::generate(') !== false
        && strpos($handlerLatestSrc2, 'Repo::submissionFile()->edit($existingSf,') !== false
        && strpos($handlerLatestSrc2, 'Repo::submissionFile()->delete(') === false
        && strpos($handlerLatestSrc2, "'kisiZenodo', 'publishDoiJson'") !== false
        && strpos($handlerLatestSrc2, 'function resolveSubmissionZenodoStatus(') !== false
        && strpos($studioViewOnlySrc, "downloadGeneratedFile('generatePdf')") !== false
        && strpos($studioViewOnlySrc, 'id="btnSaveToGalleyOjs"') !== false
        && strpos($studioJsOnlySrc, 'function openZenodoPublishConfirmModal(') !== false
        && strpos($studioJsOnlySrc, 'async function executeZenodoPermanentDoiPublish(') !== false
        && ($zenodoHandlerSrc === '' || (
            strpos($zenodoHandlerSrc, 'public function publishDoiJson(') !== false
            && strpos($zenodoHandlerSrc, "'publishDoiJson'") !== false
            && strpos($zenodoHandlerSrc, 'syncPublishedMetadata(') !== false
        )),
    'Studio wires PDF export, metrics-safe in-place PDF Galley revision overwrite, and post-Galley 1-click Permanent Zenodo DOI confirmation via kisiZenodo/publishDoiJson'
);

// 29. Production Workflow "KisiTypesetter Studio" action button directly above "Schedule For Publication"
$prodShortcutJsPath = $root . '/resources/js/workflow-production-shortcut.js';
$prodShortcutJs = is_file($prodShortcutJsPath) ? (string) file_get_contents($prodShortcutJsPath) : '';
assertTrue(
    $prodShortcutJs !== ''
        && strpos($pluginMainSrc27, 'workflow-production-shortcut.js') !== false
        && strpos($pluginMainSrc27, 'KisiTypesetterWorkflowConfig') !== false
        && strpos($pluginMainSrc27, "'buttonLabel' => 'KisiTypesetter Studio'") !== false
        && strpos($prodShortcutJs, 'kisi-typesetter-production-btn') !== false
        && strpos($prodShortcutJs, 'schedule for publication') !== false
        && strpos($prodShortcutJs, 'workflow_5') !== false
        && strpos($prodShortcutJs, 'removeExistingShortcut') !== false
        && strpos($prodShortcutJs, 'insertBefore') !== false
        && strpos($prodShortcutJs, 'hasOwnBoxPaddingOrBorder') !== false
        && strpos($prodShortcutJs, 'applyAnchorGeometry') !== false
        && strpos($prodShortcutJs, 'createElementNS') === false
        && strpos($prodShortcutJs, 'innerHTML') === false,
    'KisiTypesetterPlugin injects icon-free Production-only KisiTypesetter Studio button cleanly aligned above Schedule For Publication without innerHTML'
);

// 30. End-to-end Symbol Preservation Regression Suite (<, >, &, <=, >=, Greek, Word PUA/Symbol/<w:sym>/<m:oMath>, XML control bytes)
$safeStripped30 = LanguageAuditor::stripHtmlTagsSafely('<p>Hasil uji menunjukkan nilai p<0,05, sehingga terdapat hubungan signifikan pada usia <60 tahun, kadar Hb <11 g/dL, dan kondisi x <a serta y > z.</p>');
assertTrue(
    strpos($safeStripped30, 'p<0,05, sehingga terdapat hubungan signifikan') !== false
        && strpos($safeStripped30, 'usia <60 tahun') !== false
        && strpos($safeStripped30, 'kadar Hb <11 g/dL') !== false
        && strpos($safeStripped30, 'x <a serta y > z.') !== false
        && strpos($safeStripped30, '<p>') === false
        && strpos($safeStripped30, '</p>') === false,
    'LanguageAuditor::stripHtmlTagsSafely removes HTML tags while preserving all text after literal < symbols'
);

$puaAndCtrl30 = LanguageAuditor::sanitizeXmlUtf8Text("Nilai \u{F061} = 0,05; p\x00 \u{F0A3} 0,05; IMT \u{F0B3} 25; 12,4 \u{F0B1} 2,1\x0Bdan \x1Fkalimat lanjutan tetap utuh.");
assertTrue(
    strpos($puaAndCtrl30, 'α = 0,05') !== false
        && strpos($puaAndCtrl30, 'p ≤ 0,05') !== false
        && strpos($puaAndCtrl30, 'IMT ≥ 25') !== false
        && strpos($puaAndCtrl30, '12,4 ± 2,1 dan kalimat lanjutan tetap utuh.') !== false
        && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $puaAndCtrl30) === 0,
    'LanguageAuditor::sanitizeXmlUtf8Text decodes Word PUA Symbol chars and removes XML-illegal control bytes without losing text'
);

$symRuns30 = PdfGenerator::parseInlineRuns('Hasil <i>p</i><0,05, sehingga terdapat hubungan signifikan pada usia <60 tahun, Hb <11 g/dL, IMT <18,5 kg/m<sup>2</sup>, serta x <b dan y > 5.');
$symJoined30 = implode('', array_map(static fn (array $r): string => (string) ($r['text'] ?? ''), $symRuns30));
assertTrue(
    strpos($symJoined30, 'p<0,05, sehingga terdapat hubungan signifikan') !== false
        && strpos($symJoined30, 'usia <60 tahun') !== false
        && strpos($symJoined30, 'Hb <11 g/dL') !== false
        && strpos($symJoined30, 'IMT <18,5 kg/m2') !== false
        && strpos($symJoined30, 'x <b dan y > 5.') !== false,
    'PdfGenerator::parseInlineRuns never truncates trailing sentences after <0,05, <60, <11, or <b symbols'
);

// Synthetic Word XML test for <w:sym>, Symbol-font run, and <m:oMath> equation extraction
$symWordXml30 = '<?xml version="1.0" encoding="UTF-8"?>'
    . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math">'
    . '<w:body><w:p>'
    . '<w:r><w:t xml:space="preserve">Taraf </w:t></w:r>'
    . '<w:r><w:rPr><w:rFonts w:ascii="Symbol" w:hAnsi="Symbol"/></w:rPr><w:t>a</w:t></w:r>'
    . '<w:r><w:t xml:space="preserve"> = 0,05 dan p </w:t></w:r>'
    . '<w:r><w:sym w:font="Symbol" w:char="F0A3"/></w:r>'
    . '<w:r><w:t xml:space="preserve"> 0,05 serta </w:t></w:r>'
    . '<m:oMath><m:r><m:t>Hb&lt;11 g/dL</m:t></m:r></m:oMath>'
    . '<w:r><w:t xml:space="preserve"> kalimat penutup utuh.</w:t></w:r>'
    . '</w:p></w:body></w:document>';
$symWordDom30 = new \DOMDocument();
$symWordDom30->loadXML($symWordXml30);
$symWordXp30 = new \DOMXPath($symWordDom30);
$symWordXp30->registerNamespace('w', DocxParser::NS_W);
$symWordXp30->registerNamespace('m', DocxParser::NS_M);
$symWordP30 = $symWordXp30->query('//w:p')->item(0);
$extractedSymWord30 = ($symWordP30 instanceof \DOMElement) ? DocxParser::getElementText($symWordP30, $symWordXp30) : '';
assertTrue(
    strpos($extractedSymWord30, 'Taraf α = 0,05 dan p ≤ 0,05 serta Hb<11 g/dL kalimat penutup utuh.') !== false,
    'DocxParser extracts Word Symbol-font runs, <w:sym>, and <m:oMath> equations intact with trailing text'
);

// End-to-end JATS XML, HTML Preview, DOCX, and Vector PDF output test with every hazardous symbol
$symbolArticle30 = $pdfSampleArticle28;
$symbolArticle30['submission_id'] = 130;
$symbolArticle30['elocation_id'] = 'e130';
$symbolArticle30['article_url'] = 'https://kisiberkelanjutan.com/index.php/smk/article/view/130?a=1&b=$1';
$symbolArticle30['publisher_name'] = 'PT Karya & Inovasi Berkelanjutan';
$symbolArticle30['funding'] = 'Hibah Riset & Inovasi Kesehatan (p<0,05)';
$symbolArticle30['contributor_roles'] = 'AR (Conceptualization, Writing – Review & Editing), BS (Validation & Supervision).';
$symbolArticle30['authors'][0]['affiliation'] = 'Department of Obstetrics & Gynecology, R&D Center, Kendari';
$symbolArticle30['title_id'] = 'Analisis Kadar Hb <11 g/dL & IMT <18,5 kg/m<sup>2</sup> pada Ibu Hamil Usia <35 Tahun';
$symbolArticle30['title_en'] = 'Analysis of Hb <11 g/dL & BMI <18.5 kg/m<sup>2</sup> in Pregnant Women Aged <35 Years';
$symbolArticle30['abstract_id']['hasil'] = "Hasil uji statistik menunjukkan nilai p<0,05, sehingga terdapat hubungan signifikan pada usia <60 tahun dengan nilai \u{F063}² = 8,42 (\u{F061} = 0,05; p \u{F0A3} 0,05; 12,4 ± 2,1; 37℃; Δ = 1,5; Ω = 10).\x0BKesimpulan awal tetap terbaca.";
$symbolArticle30['abstract_en']['results'] = 'Statistical testing showed p<0.05, confirming a significant association in adults <60 years with Hb <11 g/dL & BMI <18.5 kg/m<sup>2</sup> (α = 0.05; p ≤ 0.05).';
$symbolArticle30['sections']['hasil'] = [
    [
        'type' => 'paragraph',
        'text' => "Temuan menunjukkan nilai p<0,05, sehingga terdapat hubungan bermakna antara usia <60 tahun, kadar Hb <11 g/dL, serta suhu 37℃ & kelembapan >70%.\x1FKalimat setelah simbol kontrol dan perbandingan harus tetap terbaca sempurna.",
    ],
    [
        'type' => 'table',
        'caption' => 'Tabel 1. Distribusi Hb <11 g/dL & Analisis p<0,05 pada Kelompok Usia <60 Tahun',
        'footnote' => 'Keterangan: p<0,05 & p ≤ 0,05 menunjukkan signifikansi pada α = 0,05 (R&D Unit).',
        'rows' => [
            [
                ['text' => 'Variabel (Hb & IMT)', 'header' => true, 'colspan' => 1, 'rowspan' => 1, 'vmerge' => ''],
                ['text' => 'n (%)', 'header' => true, 'colspan' => 1, 'rowspan' => 1, 'vmerge' => ''],
                ['text' => 'p-value', 'header' => true, 'colspan' => 1, 'rowspan' => 1, 'vmerge' => ''],
            ],
            [
                ['text' => 'Usia <60 tahun & Hb <11 g/dL', 'header' => false, 'colspan' => 1, 'rowspan' => 1, 'vmerge' => ''],
                ['text' => '42 (35,0%)', 'header' => false, 'colspan' => 1, 'rowspan' => 1, 'vmerge' => ''],
                ['text' => '<0,05 (signifikan)', 'header' => false, 'colspan' => 1, 'rowspan' => 1, 'vmerge' => ''],
            ],
        ],
    ],
];
$symbolArticle30['referensi'] = [
    'WHO & UNICEF. Guidelines for Hb <11 g/dL screening. Geneva: WHO; 2024. https://example.org/ref?x=1&y=2',
];

// 30a. JATS XML strict well-formedness & HTML digest check
$jatsXml30 = JatsXmlGenerator::generate($symbolArticle30);
$prevLibxml30 = libxml_use_internal_errors(true);
libxml_clear_errors();
$jatsCheckDom30 = new \DOMDocument('1.0', 'UTF-8');
$jatsParsedOk30 = $jatsCheckDom30->loadXML($jatsXml30, LIBXML_NONET);
$jatsLibxmlErrs30 = libxml_get_errors();
libxml_clear_errors();
libxml_use_internal_errors($prevLibxml30);
$jatsHtml30 = JatsHtmlRenderer::renderFullTextHtml($jatsXml30, ['include_abstract' => true, 'form_language_mode' => 'bilingual']);
assertTrue(
    $jatsParsedOk30 === true
        && empty($jatsLibxmlErrs30)
        && strpos($jatsXml30, 'Review &amp; Editing') !== false
        && strpos($jatsXml30, 'Obstetrics &amp; Gynecology, R&amp;D Center') !== false
        && strpos($jatsXml30, 'Hibah Riset &amp; Inovasi Kesehatan') !== false
        && strpos($jatsXml30, 'sehingga terdapat hubungan bermakna antara usia &lt;60 tahun') !== false
        && strpos($jatsXml30, 'Kalimat setelah simbol kontrol dan perbandingan harus tetap terbaca sempurna.') !== false
        && strpos($jatsHtml30, 'sehingga terdapat hubungan bermakna antara usia &lt;60 tahun') !== false
        && strpos($jatsHtml30, 'Kalimat setelah simbol kontrol dan perbandingan harus tetap terbaca sempurna.') !== false
        && strpos($jatsHtml30, '&lt;0,05 (signifikan)') !== false,
    'JatsXmlGenerator and JatsHtmlRenderer emit strictly valid XML/HTML preserving all text after &, <, PUA symbols, and control bytes'
);

// 30b. DOCX strict XML validity & full trailing-text preservation
$tmpDocx30 = sys_get_temp_dir() . '/kisi_test_sym_' . uniqid('', true) . '.docx';
$docxOk30 = DocxGenerator::generate($symbolArticle30, $root . '/resources/master_template.docx', $tmpDocx30);
$docxDocXml30 = '';
$docxFooterXml30 = '';
$docxFooterRels30 = '';
if ($docxOk30 && is_file($tmpDocx30)) {
    $z30 = new \ZipArchive();
    if ($z30->open($tmpDocx30) === true) {
        $docxDocXml30 = (string) $z30->getFromName(DocxParser::resolveZipEntryName($z30, 'word/document.xml'));
        $docxFooterXml30 = (string) $z30->getFromName(DocxParser::resolveZipEntryName($z30, 'word/footer1.xml'));
        $docxFooterRels30 = (string) $z30->getFromName(DocxParser::resolveZipEntryName($z30, 'word/_rels/footer1.xml.rels'));
        $z30->close();
    }
}
@unlink($tmpDocx30);
$prevLibxml30b = libxml_use_internal_errors(true);
libxml_clear_errors();
$docxCheckDom30 = new \DOMDocument('1.0', 'UTF-8');
$docxXmlOk30 = ($docxDocXml30 !== '') && $docxCheckDom30->loadXML($docxDocXml30, LIBXML_NONET);
$docxFooterDom30 = new \DOMDocument('1.0', 'UTF-8');
$docxFooterOk30 = ($docxFooterXml30 !== '') && $docxFooterDom30->loadXML($docxFooterXml30, LIBXML_NONET);
$docxLibxmlErrs30 = libxml_get_errors();
libxml_clear_errors();
libxml_use_internal_errors($prevLibxml30b);
assertTrue(
    $docxOk30 && $docxXmlOk30 && $docxFooterOk30 && empty($docxLibxmlErrs30)
        && strpos($docxDocXml30, 'sehingga terdapat hubungan bermakna antara usia &lt;60 tahun') !== false
        && strpos($docxDocXml30, 'Kalimat setelah simbol kontrol dan perbandingan harus tetap terbaca sempurna.') !== false
        && strpos($docxDocXml30, '&lt;0,05 (signifikan)') !== false
        && strpos($docxDocXml30, 'Review &amp; Editing') !== false
        && strpos($docxFooterXml30, 'a=1&amp;b=$1') !== false
        && strpos($docxFooterRels30, 'a=1&amp;b=$1') !== false
        && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $docxDocXml30) === 0,
    'DocxGenerator emits strictly valid word/document.xml and footer XML preserving all symbols, &, <, $1 URLs, and trailing text'
);

// 30c. Vector PDF content-stream verification (decompress FlateDecode streams and confirm full trailing sentences)
$tmpPdf30 = sys_get_temp_dir() . '/kisi_test_sym_' . uniqid('', true) . '.pdf';
$pdfOut30 = PdfGenerator::generate($symbolArticle30, $root . '/resources/master_template.docx', $tmpPdf30, ['engine' => 'builtin']);
$pdfBytes30 = is_file($tmpPdf30) ? (string) file_get_contents($tmpPdf30) : '';
@unlink($tmpPdf30);
$decompressedPdfText30 = '';
if (preg_match_all('/\/FlateDecode\s+\/Length\s+\d+\s*>>\nstream\n(.*?)\nendstream/s', $pdfBytes30, $sm30)) {
    foreach ($sm30[1] as $rawStream30) {
        $inf30 = @gzuncompress($rawStream30);
        if (is_string($inf30)) {
            $decompressedPdfText30 .= "\n" . $inf30;
        }
    }
}
assertTrue(
    !empty($pdfOut30['ok'])
        && strpos($decompressedPdfText30, 'sehingga') !== false
        && strpos($decompressedPdfText30, 'terdapat') !== false
        && strpos($decompressedPdfText30, '<60') !== false
        && strpos($decompressedPdfText30, '<11') !== false
        && strpos($decompressedPdfText30, 'sempurna.') !== false
        && strpos($decompressedPdfText30, '<0,05') !== false
        && strpos($decompressedPdfText30, 'signifikan') !== false
        && strpos($decompressedPdfText30, "37\xB0C") !== false
        && strpos($decompressedPdfText30, '/F5') !== false,
    'PdfGenerator preserves full trailing sentences after <0,05, <60, <11, 37℃, Greek, and math symbols in PDF content streams'
);

// 30d. Studio JS & template hardening checks
assertTrue(
    strpos($studioJsOnlySrc, 'function sanitizeStudioSymbolTextJs(') !== false
        && strpos($studioJsOnlySrc, 'function decodeSymbolFontTextJs(') !== false
        && strpos($studioJsOnlySrc, 'msEquation|m:oMath') !== false
        && strpos($studioJsOnlySrc, 'text.replace(found, () => replacement)') !== false
        && strpos($studioViewOnlySrc, 'JSON_INVALID_UTF8_SUBSTITUTE') !== false
        && strpos($handlerLatestSrc2, 'LanguageAuditor::stripHtmlTagsSafely(') !== false,
    'Studio JS editor, studioView.php, and KisiTypesetterHandler harden symbol sanitization, Word paste, and safe tag stripping'
);

if ($failures > 0) {
    fwrite(STDERR, "\nTotal test failures: {$failures}\n");
    exit(1);
}
echo "\nAll KisiTypesetter automated checks passed!\n";

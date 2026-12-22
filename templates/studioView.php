<?php
/**
 * @file plugins/generic/kisiTypesetter/templates/studioView.php
 *
 * Kisi Berkelanjutan Typesetter — Modular 3-Panel Publishing Studio for OJS 3.5
 */
$defaultArticle = $activeArticleData ?: [
    'submission_id' => 76, 'elocation_id' => 'e76', 'article_type' => 'ORIGINAL ARTICLE',
    'form_mode' => (($settings['formLanguageMode'] ?? 'en') === 'bilingual') ? 'bilingual' : 'en',
    'title_id' => '', 'title_en' => '', 'authors' => [['name' => '', 'affiliation' => '', 'email' => '', 'is_corresponding' => true]],
    'corresponding_name' => '', 'corresponding_email' => '', 'citation' => '', 'doi' => '', 'review_editor' => '',
    'received_date' => '', 'accepted_date' => '', 'published_date' => 'March 30, 2024', 'copyright_year' => '2024',
    'volume' => '1', 'issue_number' => '1', 'footer_issue_line' => 'Volume 1 Nomor 1, Januari-Maret 2024',
    'article_url' => 'https://kisiberkelanjutan.com/index.php/smk/article/view/76',
    'journal_path' => $context ? $context->getPath() : 'smk',
    'journal_title' => str_replace('Sains Medis Dan Kesehatan', 'Sains Medis dan Kesehatan', (string) ($settings['journalTitle'] ?? 'Kisi Berkelanjutan: Sains Medis dan Kesehatan')),
    'journal_short_footer' => $settings['journalShortFooter'] ?? 'Kisi Berkelanjutan: SMK',
    'publisher_name' => $settings['publisherName'] ?? 'PT Karya Inovasi Berkelanjutan',
    'eissn' => $settings['eissn'] ?? '3062-9063',
    'reference_style' => ($settings['referenceStyle'] ?? 'auto') !== 'auto' ? $settings['referenceStyle'] : 'vancouver',
    'funding' => $settings['defaultFunding'] ?? 'none',
    'competing_interests' => $settings['defaultCompetingInterests'] ?? 'The authors have declared that no competing interests exist.',
    'contributor_roles' => '',
    'retypeset_note' => $settings['retypesetNote'] ?? "This article was re-typeset in 2026 to standardize the journal's visual layout. No changes were made to the scientific substance, data, or metadata of the original Version of Record.",
    'abstract_id' => ['pendahuluan_metode' => '', 'hasil' => '', 'kesimpulan_saran' => '', 'raw' => ''],
    'keywords_id' => '', 'sdgs_id' => '',
    'abstract_en' => ['intro_methods' => '', 'results' => '', 'conclusions_recommendations' => '', 'raw' => ''],
    'keywords_en' => '', 'sdgs_en' => '',
    'sections' => ['badan_artikel' => [], 'pendahuluan' => [], 'metode' => [], 'hasil' => [], 'pembahasan' => [], 'kesimpulan_saran' => []],
    'referensi' => [],
];
$initialEnOnly = (($defaultArticle['form_mode'] ?? ($settings['formLanguageMode'] ?? 'en')) === 'en');
$studioFaviconUrl = !empty($journalFaviconUrl) ? (string) $journalFaviconUrl : (!empty($pluginFaviconUrl) ? (string) $pluginFaviconUrl : '');
$ddTitle = trim((string) ($defaultArticle['title_id'] ?: ($defaultArticle['title_en'] ?? '')));
$ddDocxCount = !empty($attachedDocxFiles) ? count($attachedDocxFiles) : 0;
$esc = static fn ($val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
$studioBootPayload = [
    'baseUrl' => (string) $baseUrl,
    'assetsUrl' => (string) ($pluginAssetsUrl ?? ''),
    'initialArticle' => $defaultArticle,
    'settings' => $settings,
    'selectedIssueId' => (int) $selectedIssueId,
    'selectedSubmissionId' => (int) $selectedSubmissionId,
    'attachedDocxCount' => $ddDocxCount,
    'zenodoDoi' => $zenodoDoiBoot ?? ['available' => false],
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kisi Berkelanjutan Typesetter — OJS 3.5</title>
    <?php if ($studioFaviconUrl !== ''): ?>
        <link rel="icon" type="image/png" href="<?php echo $esc($studioFaviconUrl); ?>">
        <link rel="shortcut icon" href="<?php echo $esc($studioFaviconUrl); ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?php echo $esc(($pluginAssetsUrl ?? '') . '/css/studio.css?v=' . ($studioCssVersion ?? '1')); ?>">
</head>
<body class="studio-shell" data-lang-view="id" data-theme="light">

<!-- 1. Unified Top Command Bar -->
<header class="studio-topbar">
    <div class="topbar-left">
        <div class="topbar-brand">
            <?php if ($studioFaviconUrl !== ''): ?><img src="<?php echo $esc($studioFaviconUrl); ?>" alt="Kisi Berkelanjutan" class="topbar-logo"><?php endif; ?>
            <h1 class="topbar-brand-title">KisiTypesetter</h1>
        </div>
        <button type="button" class="source-switcher-pill" id="btnSourceSwitcher" onclick="openSourceSwitcherModal()" title="Pilih Artikel OJS &amp; Sumber .docx">
            <span class="source-switcher-pill-text"><?php echo $selectedSubmissionId > 0 ? $esc('#' . $selectedSubmissionId . ($ddTitle !== '' ? ' · ' . mb_strimwidth($ddTitle, 0, 44, '...') : '') . ' (' . $ddDocxCount . ' docx)') : '📂 Pilih Artikel OJS &amp; .docx...'; ?></span><span>▾</span>
        </button>
    </div>
    <div class="topbar-center">
        <span id="topbarSaveStatus" class="topbar-save-pill" title="Status penyimpanan riwayat artikel">● Siap</span>
        <div class="lang-toggle-bar" aria-label="Pilih mode bahasa tampilan editor">
            <button type="button" class="lang-toggle-btn active" data-lang-choice="id" onclick="setStudioLangView('id')">🇮🇩 ID</button>
            <button type="button" class="lang-toggle-btn" data-lang-choice="en" onclick="setStudioLangView('en')">🇬🇧 EN</button>
            <button type="button" class="lang-toggle-btn" data-lang-choice="both" onclick="setStudioLangView('both')">🌐 Split ID+EN</button>
        </div>
    </div>
    <div class="topbar-right">
        <button type="button" class="btn-topbar btn-topbar-ai" onclick="runAiRestructure()">✨ AI Restructure</button>
        <div class="topbar-dropdown" id="exportDropdownWrap">
            <button type="button" class="btn-topbar" onclick="toggleExportDropdown(event)">📥 Ekspor ▾</button>
            <div class="topbar-dropdown-menu" role="menu">
                <button type="button" class="topbar-dropdown-item" onclick="closeExportDropdown(); downloadGeneratedFile('generateDocx');">📄 Unduh DOCX 2026</button>
                <button type="button" class="topbar-dropdown-item" onclick="closeExportDropdown(); downloadGeneratedFile('generatePdf');">📑 Unduh PDF 2026</button>
                <button type="button" class="topbar-dropdown-item" onclick="closeExportDropdown(); downloadGeneratedFile('generateJats');">🧬 Unduh JATS XML</button>
            </div>
        </div>
        <button type="button" class="btn-topbar btn-topbar-primary" id="btnSaveToGalleyOjs" onclick="saveDirectlyToOjsGalley()">🚀 Simpan ke Galley OJS</button>
        <button type="button" class="btn-topbar" id="btnToggleInspector" onclick="toggleRightInspector()">👁️ Panel Kanan</button>
        <button type="button" class="btn-topbar" id="btnToggleTheme" onclick="toggleStudioTheme()" title="Ganti Tema Terang / Gelap">🌙</button>
        <button type="button" class="btn-topbar" id="btnToggleSettings" onclick="toggleSettingsDrawer()" title="Pengaturan AI &amp; Jurnal">⚙️</button>
        <a href="<?php echo $esc($dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'manageIssues')); ?>" class="btn-topbar" title="Kelola Terbitan (Issues)">📚</a>
        <a href="<?php echo $esc($dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'dashboard', 'editorial')); ?>" class="btn-topbar" title="Kembali ke Dashboard OJS">← OJS</a>
    </div>
</header>

<!-- 2. Main 3-Panel Studio Workspace -->
<div class="studio-workspace" id="studioWorkspace">
    <!-- Panel A: Left Navigation & Document Outline Rail -->
    <aside class="studio-left-rail" id="studioLeftRail" aria-label="Navigasi Studio">
        <div class="left-rail-header">
            <span class="left-rail-title">Menu Studio</span>
            <button type="button" class="btn btn-outline btn-xs" id="btnCollapseLeftRail" onclick="toggleLeftRailCollapse()" title="Lipat / Buka Menu Kiri">◀</button>
        </div>
        <div class="left-rail-scroll">
            <nav class="nav-menu" role="tablist">
                <button type="button" class="nav-btn active" data-view="view-metadata" onclick="switchStudioView('view-metadata', this)"><span class="nav-btn-left"><span>📌</span><span class="nav-btn-label">Metadata &amp; Kepengaruhan</span></span><span class="nav-status-dot" id="navDotMetadata" title="Status kelengkapan metadata"></span></button>
                <button type="button" class="nav-btn" data-view="view-abstracts" onclick="switchStudioView('view-abstracts', this)"><span class="nav-btn-left"><span>📝</span><span class="nav-btn-label">Abstrak, Keywords &amp; SDGs</span></span><span class="nav-btn-badge" id="navBadgeAbstractWords">0</span></button>
                <button type="button" class="nav-btn" data-view="view-body" onclick="switchStudioView('view-body', this)"><span class="nav-btn-left"><span>📄</span><span class="nav-btn-label">Isi Artikel &amp; Tabel</span></span><span class="nav-btn-badge" id="navBadgeBodyBlocks">0</span></button>
                <button type="button" class="nav-btn" data-view="view-references" onclick="switchStudioView('view-references', this)"><span class="nav-btn-left"><span>📚</span><span class="nav-btn-label">Sumber Pustaka</span></span><span style="display:inline-flex;align-items:center;gap:4px;"><span class="nav-status-dot" id="navSyncDotRef"></span><span class="nav-btn-badge" id="refCountBadge">0</span></span></button>
            </nav>
            <div class="outline-section">
                <div class="outline-heading">Struktur Dokumen</div>
                <div class="outline-tree" id="leftDocumentOutline"></div>
            </div>
        </div>
        <div class="left-rail-footer left-rail-footer-card">
            <div class="cover-mini-card" id="coverSelectionCard">
                <div style="font-weight:700;" id="coverSelectionStatusBadge"></div>
                <div style="display:flex;gap:5px;"><button type="button" class="btn btn-outline btn-xs" onclick="jumpToActiveCoverBlock()">👁️ Lihat</button><button type="button" class="btn btn-outline btn-xs" onclick="clearActiveCoverSelection()">✕ Batal</button></div>
            </div>
            <div class="left-rail-actions-row">
                <button type="button" class="btn btn-outline btn-xs" style="justify-content:center;" onclick="saveArticleHistoryNow(true)">💾 Simpan Manual</button>
                <button type="button" class="btn btn-outline btn-xs" style="justify-content:center;" onclick="resetArticleToFreshOjsDocx()">🔄 Reset ke OJS &amp; DOCX</button>
            </div>
        </div>
    </aside>

    <!-- Panel B: Center Document Canvas -->
    <main class="studio-center-canvas" id="studioCenterCanvas">
        <div class="canvas-subtoolbar" id="canvasContextualBar">
            <div class="ctx-tools ctx-view-metadata" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;"><strong style="font-size:12px;">📌 Identitas, Penulis &amp; Metadata Edisi</strong><span class="word-badge" id="metaCompletionSummaryBadge">Lengkapi Judul, Penulis &amp; DOI</span></div>
            <div class="ctx-tools ctx-view-metadata" style="display:flex;gap:6px;"><button type="button" class="btn btn-outline btn-xs" onclick="rebuildApaCitation()">🔄 Rakit Sitasi APA</button></div>
            <div class="ctx-tools ctx-view-abstracts" style="display:none;gap:8px;align-items:center;flex-wrap:wrap;"><strong style="font-size:12px;">📝 Abstrak 3 Bagian, Kata Kunci &amp; TPB/SDGs</strong><span class="word-badge" id="absTabStatusBadge"></span></div>
            <div class="ctx-tools ctx-view-abstracts" style="display:none;gap:6px;"><button type="button" class="btn btn-outline btn-xs" onclick="normalizeAllArticleSpacing(true)">✂️ Rapikan Spasi</button><button type="button" class="btn btn-teal btn-xs" onclick="runAiRestructure()">✨ Rapikan AI</button></div>
            <div class="ctx-tools ctx-view-body" style="display:none;gap:5px;align-items:center;flex-wrap:wrap;">
                <button type="button" class="btn btn-outline btn-xs" onmousedown="event.preventDefault()" onclick="applySelectionTypography('bold')" title="Bold (Ctrl+B)"><strong>B</strong></button>
                <button type="button" class="btn btn-outline btn-xs" onmousedown="event.preventDefault()" onclick="applySelectionTypography('italic')" title="Italic (Ctrl+I)"><em>I</em></button>
                <button type="button" class="btn btn-outline btn-xs" onmousedown="event.preventDefault()" onclick="applySelectionTypography('bolditalic')" title="Bold Italic"><strong><em>BI</em></strong></button>
                <button type="button" class="btn btn-outline btn-xs" onmousedown="event.preventDefault()" onclick="applySelectionTypography('superscript')" title="Superscript (Ctrl+.)">X<sup>2</sup></button>
                <button type="button" class="btn btn-outline btn-xs" onmousedown="event.preventDefault()" onclick="applySelectionTypography('subscript')" title="Subscript (Ctrl+,)">X<sub>2</sub></button>
                <button type="button" class="btn btn-outline btn-xs" onmousedown="event.preventDefault()" onclick="applySelectionTypography('clear')" title="Hapus Format (Ctrl+\)">Clear</button>
                <button type="button" class="btn btn-outline btn-xs" onclick="normalizeAllArticleSpacing(true)">✂️ Rapikan Spasi</button>
                <button type="button" class="btn btn-outline btn-xs" onclick="runAutoItalicizeArticle()">✨ Auto-Italic Latin &amp; EN</button>
                <button type="button" class="btn btn-teal btn-xs" onclick="formatAllTablesHealthStandard(true)">🏥 Format Tabel Kesehatan</button>
            </div>
            <div class="ctx-tools ctx-view-body" style="display:none;gap:5px;flex-wrap:wrap;">
                <button type="button" id="btnMergePembahasanToHasil" class="btn btn-outline btn-xs" style="display:none;" onclick="mergePembahasanIntoHasilPembahasan()">📥 Gabungkan Pembahasan</button>
                <button type="button" id="btnMergeImradToBody" class="btn btn-outline btn-xs" style="display:none;" onclick="mergeImradSectionsIntoDirectBody()">📥 Gabungkan IMRaD</button>
                <button type="button" id="btnToggleOptionalImrad" class="btn btn-outline btn-xs" style="display:none;" onclick="toggleOptionalImradSections()">➕ Bab IMRaD Opsional</button>
            </div>
            <div class="ctx-tools ctx-view-references" style="display:none;gap:8px;align-items:center;flex-wrap:wrap;flex:1 1 auto;"><strong style="font-size:12px;">📚 Daftar Sumber Pustaka (<span id="journalRefStyleLabel">Gaya Vancouver</span>)</strong></div>
            <div class="ctx-tools ctx-view-references" style="display:none;gap:6px;"><button type="button" class="btn btn-teal btn-xs" onclick="formatVancouverReferencesAjax()">📚 Format Gaya Jurnal</button><button type="button" class="btn btn-primary btn-xs" onclick="syncReferencesToOjsMenu()">📤 Parser ke References OJS</button></div>
            <div class="canvas-global-tools">
                <button type="button" class="btn btn-outline btn-xs" id="btnStudioUndo" onclick="performUndo()" disabled title="Batalkan perubahan (Ctrl+Z)">↶ Undo</button>
                <button type="button" class="btn btn-outline btn-xs" id="btnStudioRedo" onclick="performRedo()" disabled title="Ulangi perubahan (Ctrl+Shift+Z)">↷ Redo</button>
                <button type="button" class="btn btn-outline btn-xs" id="btnOpenFindReplace" onclick="toggleFindReplaceBar()" title="Cari &amp; Ganti di Seluruh Naskah (Ctrl+F)">🔎 Cari</button>
            </div>
        </div>

        <div class="studio-find-bar" id="studioFindReplaceBar" role="search" aria-label="Cari &amp; Ganti Naskah">
            <div class="fr-group"><input type="search" id="findQueryInput" placeholder="Cari di seluruh naskah (Ctrl+F)..." oninput="refreshFindMatches(true)"><span class="fr-counter" id="findMatchCounter">0 ditemukan</span><button type="button" class="btn btn-outline btn-xs" id="btnFindPrev" onclick="findNavigateMatch(-1)" title="Sebelumnya">◀ Prev</button><button type="button" class="btn btn-outline btn-xs" id="btnFindNext" onclick="findNavigateMatch(1)" title="Berikutnya">Next ▶</button><label class="fr-opt"><input type="checkbox" id="findCaseSensitive" onchange="refreshFindMatches(true)"> Aa</label><label class="fr-opt"><input type="checkbox" id="findWholeWord" onchange="refreshFindMatches(true)"> Kata Utuh</label></div>
            <div class="fr-group"><input type="text" id="findReplaceInput" placeholder="Ganti dengan..."><button type="button" class="btn btn-outline btn-xs" onclick="replaceCurrentFindMatch()">Ganti</button><button type="button" class="btn btn-teal btn-xs" onclick="replaceAllFindMatches()">Ganti Semua</button><button type="button" class="btn btn-outline btn-xs" onclick="toggleFindReplaceBar(false)" title="Tutup (Esc)">✕</button></div>
        </div>

        <div class="canvas-scroll-area" id="canvasScrollArea">
            <div class="canvas-inner">

                <!-- View 1: Metadata & Authorship -->
                <section id="view-metadata" class="canvas-view active">
                    <div class="card">
                        <div class="card-title-row">
                            <h2>📌 Judul Artikel</h2>
                            <span style="font-size:11.5px;color:var(--kisi-muted);">Gunakan pemilih Bahasa ID / EN / Split di bar atas</span>
                        </div>
                        <div id="titleFieldsRow" class="row-2 lang-single-grid">
                            <div class="field-group lang-panel-id" id="titleIdGroup">
                                <label id="titleIdLabel"><?php echo $initialEnOnly ? 'Judul Artikel (Indonesia — Bold 14pt · Khusus DOCX/PDF)' : 'Judul Artikel (Indonesia — Bold 14pt)'; ?></label>
                                <textarea id="f_title_id" rows="2" placeholder="Judul Bahasa Indonesia..." oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea>
                            </div>
                            <div class="field-group lang-panel-en" id="titleEnGroup">
                                <label id="titleEnLabel"><?php echo $initialEnOnly ? 'Judul Artikel (Inggris — Italic 14pt · PDF &amp; JATS XML)' : 'Judul Artikel (Inggris — Italic 14pt)'; ?></label>
                                <textarea id="f_title_en" rows="2" placeholder="English manuscript title..." oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea>
                            </div>
                        </div>
                    </div>

                    <div class="meta-two-col">
                        <div class="card card-subtle">
                            <div class="card-title-row"><h3>👥 Penulis &amp; Afiliasi</h3><button type="button" class="btn btn-outline btn-xs" onclick="addAuthorRow()">+ Penulis</button></div>
                            <div id="authorsContainer"></div>
                            <div id="affDeduplicationPreview" class="aff-preview-box"></div>
                            <div class="row-2" style="margin-top:10px;">
                                <div class="field-group" style="margin-bottom:0;"><label>Penulis Koresponden (*)</label><input type="text" id="f_corresponding_name" placeholder="Nama lengkap..." oninput="syncStateFromInputs()"></div>
                                <div class="field-group" style="margin-bottom:0;"><label>Email Koresponden</label><input type="text" id="f_corresponding_email" placeholder="email@institusi.ac.id" oninput="syncStateFromInputs()"></div>
                            </div>
                        </div>
                        <div>
                            <details class="meta-group" open>
                                <summary>1. Kategori, Edisi &amp; Tautan</summary>
                                <div class="meta-group-body">
                                    <div class="row-65-35">
                                        <div class="field-group"><label>Kategori Artikel</label>
                                            <select id="f_article_type_preset" onchange="onArticleTypePresetChange()">
                                                <option value="ORIGINAL ARTICLE">ORIGINAL ARTICLE</option>
                                                <option value="ORIGINAL RESEARCH (QUALITATIVE STUDY)">ORIGINAL RESEARCH (QUALITATIVE STUDY)</option>
                                                <option value="COMMUNITY SERVICE ARTICLES">COMMUNITY SERVICE ARTICLES</option>
                                                <option value="REVIEW ARTICLE">REVIEW ARTICLE</option>
                                                <option value="DATA REPORT">DATA REPORT (Tanpa Abstrak Naratif)</option>
                                                <option value="LETTER">LETTER (Tanpa Abstrak Naratif)</option>
                                                <option value="CASE REPORT">CASE REPORT</option>
                                                <option value="SHORT COMMUNICATION">SHORT COMMUNICATION</option>
                                                <option value="CUSTOM">Kustom (Manual)...</option>
                                            </select>
                                            <input type="text" id="f_article_type" style="margin-top:5px;display:none;" placeholder="Ketik kategori..." oninput="syncStateFromInputs(); applyArticleTypeLayoutMode();">
                                        </div>
                                        <div class="field-group"><label>ID (e-ID)</label><input type="text" id="f_elocation_id" placeholder="e32" oninput="syncStateFromInputs()"></div>
                                    </div>
                                    <div class="row-3">
                                        <div class="field-group"><label>Volume</label><input type="text" id="f_volume" oninput="syncStateFromInputs(); applyVolumeTemplateMode();"></div>
                                        <div class="field-group"><label>Nomor</label><input type="text" id="f_issue_number" oninput="syncStateFromInputs();"></div>
                                        <div class="field-group"><label>Tahun</label><input type="text" id="f_copyright_year" oninput="syncStateFromInputs();"></div>
                                    </div>
                                    <div id="volumeTemplateModeBadge" style="font-size:11px;font-weight:600;padding:5px 8px;border-radius:6px;margin:0 0 8px;"></div>
                                    <div id="vol3DatesRow" class="row-2" style="display:none;">
                                        <div class="field-group"><label>Received <span class="hint">(Vol 3+)</span></label><input type="text" id="f_received_date" placeholder="August 11, 2026" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></div>
                                        <div class="field-group"><label>Accepted <span class="hint">(Vol 3+)</span></label><input type="text" id="f_accepted_date" placeholder="September 25, 2026" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></div>
                                    </div>
                                    <div class="row-2">
                                        <div class="field-group"><label>Published</label><input type="text" id="f_published_date" placeholder="March 30, 2024" oninput="syncStateFromInputs()"></div>
                                        <div class="field-group"><label><span>Footer Edisi <span class="hint">(Bulan ID)</span></span><button type="button" class="btn btn-outline btn-xs" onclick="rebuildFooterIssueLine()">↻ ID</button></label><input type="text" id="f_footer_issue_line" placeholder="Volume 3 Nomor 3, Juli-September 2026" oninput="syncStateFromInputs()" onblur="normalizeFooterMonthsInput(this)"></div>
                                    </div>
                                    <div class="row-2">
                                        <div class="field-group"><label><span>DOI</span><?php if (!empty($zenodoDoiBoot['available'])): ?><button type="button" class="btn btn-outline btn-xs" id="btnReserveZenodoDoi" onclick="reserveZenodoDoi(false)" title="Pesan DOI Zenodo (pre-reserve) untuk artikel ini tanpa keluar dari Studio">🔖 Reserve DOI Zenodo</button><?php endif; ?></label><input type="text" id="f_doi" placeholder="10.5281/zenodo..." oninput="syncStateFromInputs()"></div>
                                        <div class="field-group"><label>URL Artikel</label><input type="text" id="f_article_url" oninput="syncStateFromInputs()"></div>
                                    </div>
                                </div>
                            </details>
                            <details class="meta-group" open>
                                <summary>2. Editorial &amp; Sitasi</summary>
                                <div class="meta-group-body">
                                    <div class="field-group"><label>Review Editor <span class="hint">(OJS Subject)</span></label><textarea id="f_review_editor" rows="2" placeholder="Nama Editor (Afiliasi)" oninput="syncStateFromInputs()"></textarea></div>
                                    <div class="field-group"><label><span>Sitasi Artikel</span><button type="button" class="btn btn-outline btn-xs" onclick="rebuildApaCitation()">↻ Auto</button></label><textarea id="f_citation" rows="2" oninput="syncStateFromInputs()"></textarea></div>
                                </div>
                            </details>
                            <details class="meta-group">
                                <summary>3. Funding, Konflik &amp; Contributor Roles</summary>
                                <div class="meta-group-body">
                                    <div class="field-group"><label>Funding</label><input type="text" id="f_funding" oninput="syncStateFromInputs()"></div>
                                    <div class="field-group"><label>Competing Interests</label><input type="text" id="f_competing_interests" oninput="syncStateFromInputs()"></div>
                                    <div class="field-group" id="vol3ContribRolesGroup" style="display:none;"><label><span>Contributor’s Roles <span class="hint">(Vol 3+)</span></span><button type="button" class="btn btn-outline btn-xs" onclick="rebuildContributorRolesDefault()">↻ Inisial</button></label><textarea id="f_contributor_roles" rows="2" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                                    <div class="field-group" id="retypesetNoteGroup"><label>Catatan Re-typeset 2026 <span class="hint" id="retypesetNoteHint">(Vol 1–2 Arsip)</span></label><textarea id="f_retypeset_note" rows="2" oninput="syncStateFromInputs()"></textarea></div>
                                </div>
                            </details>
                        </div>
                    </div>
                </section>

                <!-- View 2: Structured Abstracts, Keywords & SDGs -->
                <section id="view-abstracts" class="canvas-view">
                    <div id="noAbstractNotice" class="card" style="display:none;background:var(--kisi-ok-soft);border-color:var(--kisi-teal-border);font-size:12.5px;">📄 <strong>Mode <span id="noAbstractCatLabel">DATA REPORT / LETTER</span>:</strong> Abstrak naratif tidak dicetak, tetapi <strong>Keywords</strong> dan <strong>Kontribusi TPB/SDGs</strong> tetap wajib diisi.</div>
                    <div id="abstractInputsGrid" class="row-2 lang-single-grid">
                        <div id="abstractIdCard" class="card lang-panel-id">
                            <div class="card-title-row"><h3>🇮🇩 ABSTRAK &amp; SDGs (<span id="abstractIdRoleHint"><?php echo $initialEnOnly ? 'Khusus DOCX/PDF' : 'PDF &amp; JATS XML'; ?></span>)</h3><span id="idAbsWordCount" class="word-badge">0 kata</span></div>
                            <div class="abstract-only-fields">
                                <div class="field-group"><label>Pendahuluan dan Metode</label><textarea id="f_ab_id_pm" rows="4" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                                <div class="field-group"><label>Hasil</label><textarea id="f_ab_id_hasil" rows="3" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                                <div class="field-group"><label id="lbl_ab_id_kes">Kesimpulan dan Saran</label><textarea id="f_ab_id_kes" rows="3" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                            </div>
                            <div class="field-group"><label>Kata Kunci <span class="hint">(Pisah ;)</span></label><input type="text" id="f_keywords_id" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></div>
                            <div class="field-group" id="vol3SdgsIdGroup" style="display:none;margin-bottom:0;"><label>Kontribusi TPB/SDGs <span class="hint">(Vol 2+ / Letter)</span></label><textarea id="f_sdgs_id" rows="2" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                        </div>
                        <div id="abstractEnCard" class="card lang-panel-en">
                            <div class="card-title-row"><h3 id="abstractEnHeading"><?php echo $initialEnOnly ? '🇬🇧 ABSTRACT (English — PDF &amp; JATS XML)' : '🇬🇧 ABSTRACT (English — Italic)'; ?></h3><span id="enAbsWordCount" class="word-badge">0 words</span></div>
                            <div class="abstract-only-fields">
                                <div class="field-group"><label>Introduction and Methods</label><textarea id="f_ab_en_im" rows="4" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                                <div class="field-group"><label>Results</label><textarea id="f_ab_en_res" rows="3" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                                <div class="field-group"><label id="lbl_ab_en_conc">Conclusions and Recommendations</label><textarea id="f_ab_en_conc" rows="3" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                            </div>
                            <div class="field-group"><label>Keywords <span class="hint">(Separate with ;)</span></label><input type="text" id="f_keywords_en" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></div>
                            <div class="field-group" id="vol3SdgsEnGroup" style="display:none;margin-bottom:0;"><label>Contribution to SDGs <span class="hint">(Vol 2+ / Letter — Italic)</span></label><textarea id="f_sdgs_en" rows="2" oninput="syncStateFromInputs()" onblur="autoNormalizeInputElement(this)"></textarea></div>
                        </div>
                    </div>
                </section>

                <!-- View 3: Body Sections & Rich Scientific Block Editor -->
                <section id="view-body" class="canvas-view">
                    <div style="font-size:11.5px;color:var(--kisi-muted);margin-bottom:10px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;">
                        <span>💡 Sorot teks untuk tipografi <strong>Bold / Italic</strong> (`Ctrl+B` / `Ctrl+I`), tekan `Enter` untuk pecah paragraf (`Shift+Enter` baris baru).</span>
                        <span id="bodySectionFlowHint" style="font-weight:600;">PENDAHULUAN ↔ METODE ↔ HASIL ↔ PEMBAHASAN ↔ KESIMPULAN</span>
                    </div>
                    <div id="bodySectionsContainer"></div>
                </section>

                <!-- View 4: References -->
                <section id="view-references" class="canvas-view">
                    <div id="vancouverSyncStatusBox" style="font-size:12px;padding:8px 12px;border-radius:8px;margin-bottom:12px;border:1px solid var(--kisi-border);"></div>
                    <div class="card"><div class="field-group" style="margin-bottom:0;"><label>Daftar Sumber Pustaka — 1 Entri Per Baris <span class="hint">(Penulis Inisial. Judul. Jurnal. Tahun;Vol(No):Hal. doi:...)</span></label><textarea id="f_referensi" rows="18" oninput="syncReferencesFromInput()" placeholder="1. Author AA, Author BB..."></textarea></div></div>
                </section>
            </div>
        </div>
    </main>

    <!-- Panel C: Right Contextual Inspector Drawer -->
    <aside class="studio-right-inspector" id="studioRightInspector" aria-label="Inspector Audit &amp; Pratinjau">
        <div class="inspector-header">
            <div class="inspector-tabs">
                <button type="button" class="inspector-tab-btn active" data-inspector-tab="audit" onclick="switchInspectorTab('audit', this)">🔍 Audit Bahasa <span class="word-badge" id="auditCountBadge">0</span></button>
                <button type="button" class="inspector-tab-btn" data-inspector-tab="preview" onclick="switchInspectorTab('preview', this); loadFullTextDigestPreview();">👁️ Live Preview JATS</button>
            </div>
            <div style="display:flex;gap:4px;">
                <button type="button" class="btn btn-outline btn-xs" id="btnToggleInspectorWidth" onclick="toggleInspectorWidth()" title="Lebar 380px / 50% Split">⤢ 50%</button>
                <button type="button" class="btn btn-outline btn-xs" onclick="toggleRightInspector(false)" title="Tutup Panel Kanan">✕</button>
            </div>
        </div>
        <div class="inspector-body">
            <div id="inspector-tab-audit" class="inspector-pane active">
                <div class="card card-subtle" style="padding:10px 12px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                        <select id="auditBodyLang" style="width:auto;font-size:11.5px;padding:4px 8px;"><option value="auto">Auto (ID / EN)</option><option value="id">Indonesia (KBBI VI / EYD V)</option><option value="en">English (SCOWL / AMA)</option></select>
                        <button type="button" class="btn btn-primary btn-xs" onclick="runLanguageAudit()">🔍 Jalankan Audit</button>
                    </div>
                    <div style="display:flex;gap:10px;flex-wrap:wrap;font-size:11px;color:var(--kisi-text-soft);">
                        <label style="margin:0;cursor:pointer;"><input type="checkbox" id="auditUseLanguageTool" style="width:auto;"> LanguageTool EN</label>
                        <label style="margin:0;cursor:pointer;"><input type="checkbox" id="auditUseGemini" style="width:auto;"> Deep Audit Gemini AI</label>
                    </div>
                    <button type="button" class="btn btn-teal btn-xs" id="btnApplyAllSafeFixes" onclick="applyAllSafeAuditFixes()" style="display:none;margin-top:8px;width:100%;justify-content:center;"></button>
                </div>
                <div id="languageAuditResultsBox" style="font-size:12px;color:var(--kisi-muted);">Klik <strong>🔍 Jalankan Audit</strong> untuk memeriksa KBBI VI, EYD V, SCOWL &amp; AMA Style.</div>
            </div>
            <div id="inspector-tab-preview" class="inspector-pane">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;"><span style="font-size:11.5px;color:var(--kisi-muted);">Digest Live JATS 1.2 XML</span><button type="button" class="btn btn-teal btn-xs" onclick="loadFullTextDigestPreview()">🔄 Segarkan</button></div>
                <div id="fullTextDigestPreviewBox" class="jats-preview-host">Klik 🔄 Segarkan untuk memuat pratinjau Full-Text JATS XML...</div>
            </div>
        </div>
    </aside>
</div>

<!-- Source Switcher Modal -->
<div class="studio-modal-backdrop" id="sourceSwitcherModal" onclick="if (event.target === this) closeSourceSwitcherModal();">
    <div class="studio-modal-dialog" role="dialog" aria-modal="true" aria-label="Pilih Artikel OJS &amp; Sumber .docx">
        <div class="studio-modal-header"><h2>📂 Pilih Artikel OJS &amp; Sumber Naskah (.docx)</h2><button type="button" class="btn-topbar" onclick="closeSourceSwitcherModal()">✕</button></div>
        <div class="studio-modal-body">
            <form method="get" action="<?php echo $esc($baseUrl . '/studio'); ?>">
                <div class="row-2" style="margin-bottom:8px;">
                    <div class="field-group"><label>Filter Edisi</label>
                        <select name="issueId" onchange="this.form.submit()"><option value="0">— Semua Edisi (Berjalan &amp; Arsip) —</option>
                            <?php foreach ($issuesList as $iss): ?><option value="<?php echo (int) $iss['id']; ?>" <?php echo ($selectedIssueId === (int) $iss['id']) ? 'selected' : ''; ?>><?php echo $esc($iss['label']); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field-group"><label>Cari Cepat Artikel</label><input type="search" id="submissionSearchFilter" placeholder="Ketik ID, judul, atau penulis..." oninput="filterSubmissionOptions(this.value)"></div>
                </div>
                <div style="display:flex;gap:8px;align-items:end;margin-bottom:12px;">
                    <div style="flex:1 1 auto;"><label>Artikel OJS</label>
                        <select name="submissionId" id="ojsSubmissionSelect" onchange="this.form.submit()"><option value="0">— Pilih Artikel untuk Diformat —</option>
                            <?php foreach ($submissionsList as $sub): ?><option value="<?php echo (int) $sub['id']; ?>" <?php echo ($selectedSubmissionId === (int) $sub['id']) ? 'selected' : ''; ?>>[#<?php echo (int) $sub['id']; ?> / <?php echo $esc($sub['pages']); ?>] <?php echo $esc(mb_strimwidth($sub['title'], 0, 95, '...')); ?> (<?php echo $esc($sub['authors']); ?>)</option><?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-navy btn-sm">🔄 Muat</button>
                </div>
            </form>
            <div class="card card-subtle" style="padding:10px 12px;margin-bottom:10px;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <strong style="font-size:12px;">📄 Sumber .docx:</strong>
                    <?php if (!empty($attachedDocxFiles)): ?>
                        <select id="ojsDocxFileSelect" style="width:auto;max-width:340px;"><?php foreach ($attachedDocxFiles as $df): ?><option value="<?php echo (int) $df['id']; ?>">[#<?php echo (int) $df['id']; ?>] <?php echo $esc($df['name']); ?></option><?php endforeach; ?></select>
                        <button type="button" class="btn btn-outline btn-sm" onclick="parseOjsDocxFile()">📂 Ekstrak OJS</button>
                    <?php else: ?><span style="font-size:11.5px;color:var(--kisi-muted);">Belum ada .docx di OJS, unggah file lokal:</span><?php endif; ?>
                    <label class="btn btn-teal btn-sm" style="margin:0;cursor:pointer;">📤 Upload .docx<input type="file" id="uploadDocxInput" accept=".docx" style="display:none;" onchange="uploadAndParseLocalDocx(this)"></label>
                </div>
            </div>
            <div id="historyStatusBar" style="padding:8px 10px;border-radius:7px;border:1px solid var(--kisi-border);display:none;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;font-size:12px;">
                <span id="historyStatusText" style="font-weight:600;"></span>
                <div style="display:flex;gap:6px;"><button type="button" class="btn btn-outline btn-xs" onclick="saveArticleHistoryNow(true)">💾 Simpan Manual</button><button type="button" class="btn btn-outline btn-xs" onclick="resetArticleToFreshOjsDocx()">🔄 Reset ke OJS &amp; DOCX</button></div>
            </div>
        </div>
    </div>
</div>

<!-- Right Slide-Over Settings Drawer -->
<div class="studio-drawer-backdrop" id="settingsDrawerBackdrop" onclick="toggleSettingsDrawer(false)"></div>
<aside class="settings-slide-drawer" id="settingsDrawer" aria-label="Pengaturan AI &amp; Jurnal">
    <div class="studio-modal-header"><h2>⚙️ Pengaturan Plugin &amp; Gemini AI</h2><div style="display:flex;gap:6px;"><button type="button" class="btn btn-teal btn-xs" onclick="savePluginSettings()">💾 Simpan</button><button type="button" class="btn-topbar" onclick="toggleSettingsDrawer(false)">✕</button></div></div>
    <div class="settings-drawer-body">
        <div class="field-group"><label>Google Gemini API Key</label><input type="password" id="cfg_geminiApiKey" value="<?php echo $esc($settings['geminiApiKey'] ?? ''); ?>" placeholder="AIzaSy..."></div>
        <div class="row-2"><div class="field-group"><label>Model Gemini</label><input type="text" id="cfg_geminiModel" value="<?php echo $esc($settings['geminiModel'] ?? 'gemini-2.5-flash'); ?>"></div><div class="field-group"><label>E-ISSN Jurnal</label><input type="text" id="cfg_eissn" value="<?php echo $esc($settings['eissn'] ?? '3062-9063'); ?>"></div></div>
        <div class="field-group"><label>Nama Jurnal Lengkap</label><input type="text" id="cfg_journalTitle" value="<?php echo $esc(str_replace('Sains Medis Dan Kesehatan', 'Sains Medis dan Kesehatan', (string) ($settings['journalTitle'] ?? 'Kisi Berkelanjutan: Sains Medis dan Kesehatan'))); ?>"></div>
        <div class="row-2"><div class="field-group"><label>Nama Pendek Footer</label><input type="text" id="cfg_journalShortFooter" value="<?php echo $esc($settings['journalShortFooter'] ?? 'Kisi Berkelanjutan: SMK'); ?>"></div><div class="field-group"><label>Nama Penerbit</label><input type="text" id="cfg_publisherName" value="<?php echo $esc($settings['publisherName'] ?? 'PT Karya Inovasi Berkelanjutan'); ?>"></div></div>
        <div class="field-group"><label>Teks Catatan Publisher's Note Box</label><input type="text" id="cfg_retypesetNote" value="<?php echo $esc($settings['retypesetNote'] ?? ''); ?>"></div>
        <div class="field-group"><label>Format Referensi Menu References OJS</label>
            <select id="cfg_referenceStyle">
                <option value="auto" <?php echo (($settings['referenceStyle'] ?? 'auto') === 'auto') ? 'selected' : ''; ?>>🔄 Otomatis (CSL OJS / Vancouver)</option>
                <option value="vancouver" <?php echo (($settings['referenceStyle'] ?? 'auto') === 'vancouver') ? 'selected' : ''; ?>>📚 Vancouver</option>
                <option value="ieee" <?php echo (($settings['referenceStyle'] ?? 'auto') === 'ieee') ? 'selected' : ''; ?>>📘 IEEE</option>
                <option value="apa" <?php echo (($settings['referenceStyle'] ?? 'auto') === 'apa') ? 'selected' : ''; ?>>📙 APA</option>
            </select>
        </div>
        <div class="field-group"><label>Digest Otomatis JATS XML ke Halaman Artikel</label>
            <select id="cfg_enableFullTextDigest"><option value="1" <?php echo (($settings['enableFullTextDigest'] ?? '1') !== '0') ? 'selected' : ''; ?>>✅ Aktif (Full-Text + Abstrak di /article/view/{id})</option><option value="0" <?php echo (($settings['enableFullTextDigest'] ?? '1') === '0') ? 'selected' : ''; ?>>Plugin Eksternal (JATS Parser / Lens)</option></select>
        </div>
        <div class="field-group"><label>Tampilan Abstrak di Halaman Artikel</label>
            <select id="cfg_replaceDefaultAbstract"><option value="1" <?php echo (($settings['replaceDefaultAbstract'] ?? '1') !== '0') ? 'selected' : ''; ?>>✅ Tampilkan Abstrak Terstruktur JATS XML</option><option value="0" <?php echo (($settings['replaceDefaultAbstract'] ?? '1') === '0') ? 'selected' : ''; ?>>Pertahankan Abstrak Bawaan OJS</option></select>
        </div>
        <div class="field-group"><label>Mode Output JATS XML &amp; Bahasa Formulir</label>
            <select id="cfg_formLanguageMode" onchange="applyFormLanguageMode(); syncStateFromInputs();">
                <option value="en" <?php echo (($settings['formLanguageMode'] ?? 'en') === 'en') ? 'selected' : ''; ?>>🇬🇧 JATS English-Only (Studio/PDF tetap ID &amp; EN)</option>
                <option value="auto" <?php echo (($settings['formLanguageMode'] ?? 'en') === 'auto') ? 'selected' : ''; ?>>🔄 Otomatis Ikuti Konten JATS</option>
                <option value="bilingual" <?php echo (($settings['formLanguageMode'] ?? 'en') === 'bilingual') ? 'selected' : ''; ?>>🇮🇩🇬🇧 Bilingual Penuh (ID &amp; EN)</option>
            </select>
        </div>
    </div>
</aside>

<!-- Floating Rich Selection Popover -->
<div id="kisiTextFormatPopover" class="kisi-format-popover" role="toolbar" aria-label="Tipografi Teks Terpilih">
    <button type="button" class="kisi-fmt-btn" id="fmtBtnBold" onmousedown="event.preventDefault()" onclick="applySelectionTypography('bold')" title="Tebal (Ctrl+B)"><strong>B</strong></button>
    <button type="button" class="kisi-fmt-btn" id="fmtBtnItalic" onmousedown="event.preventDefault()" onclick="applySelectionTypography('italic')" title="Miring (Ctrl+I)"><em>I</em></button>
    <button type="button" class="kisi-fmt-btn" id="fmtBtnBoldItalic" onmousedown="event.preventDefault()" onclick="applySelectionTypography('bolditalic')" title="Tebal &amp; Miring"><strong><em>BI</em></strong></button>
    <button type="button" class="kisi-fmt-btn" id="fmtBtnSup" onmousedown="event.preventDefault()" onclick="applySelectionTypography('superscript')" title="Superscript (Ctrl+.)">X<sup>2</sup></button>
    <button type="button" class="kisi-fmt-btn" id="fmtBtnSub" onmousedown="event.preventDefault()" onclick="applySelectionTypography('subscript')" title="Subscript (Ctrl+,)">X<sub>2</sub></button>
    <span class="kisi-fmt-sep"></span>
    <button type="button" class="kisi-fmt-btn" id="fmtBtnClear" onmousedown="event.preventDefault()" onclick="applySelectionTypography('clear')" title="Hapus Format (Ctrl+\)">✕</button>
</div>

<!-- Global Floating Toast Stack -->
<div class="kisi-toast-stack" id="kisiToastStack">
    <div id="statusToast" class="status-toast" role="status" aria-live="polite">
        <span id="statusToastText"></span>
        <button type="button" class="toast-close-btn" onclick="hideToast()" aria-label="Tutup">✕</button>
    </div>
</div>

<script>
window.KISI_STUDIO_BOOT = <?php echo json_encode($studioBootPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
</script>
<script src="<?php echo $esc(($pluginAssetsUrl ?? '') . '/js/studio-editor.js?v=' . ($studioJsVersion ?? '1')); ?>"></script>
</body>
</html>

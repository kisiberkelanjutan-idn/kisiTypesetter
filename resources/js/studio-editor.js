/**
 * Kisi Berkelanjutan Typesetter — Modular 3-Panel Studio & Rich Scientific Block Editor
 * Plain ES2020+, zero external JS build step required for OJS 3.5 deployments.
 */
'use strict';

const BOOT = window.KISI_STUDIO_BOOT || {};
const BASE_URL = BOOT.baseUrl || '';
let articleState = BOOT.initialArticle || {};

const ARTICLE_TYPE_PRESETS = [
    'ORIGINAL ARTICLE',
    'ORIGINAL RESEARCH (QUALITATIVE STUDY)',
    'COMMUNITY SERVICE ARTICLES',
    'REVIEW ARTICLE',
    'DATA REPORT',
    'LETTER',
    'CASE REPORT',
    'SHORT COMMUNICATION'
];
const SECTION_KEYS = ['badan_artikel', 'pendahuluan', 'metode', 'hasil', 'pembahasan', 'kesimpulan_saran'];
const SECTION_LABELS = {
    badan_artikel: 'BADAN ARTIKEL LANGSUNG (Data Report / Letter)',
    pendahuluan: 'PENDAHULUAN',
    metode: 'METODE',
    hasil: 'HASIL (Paragraf & Tabel)',
    pembahasan: 'PEMBAHASAN',
    kesimpulan_saran: 'KESIMPULAN DAN SARAN'
};

let showOptionalImradForNoAbs = false;
let isPopulatingForm = false;
let hasPendingHistorySave = false;
let autoSaveHistoryTimer = null;
let isSavingHistory = false;
let dragBlockState = { srcSec: null, srcIdx: null };
let auditState = { issues: [], filter: 'all', sources: [], bodyLang: 'id' };
let activeRichEditor = null;
let activeSavedRange = null;
let toastAutoHideTimer = null;

// Undo/Redo 30-snapshot ring buffer state
const UNDO_MAX_SNAPSHOTS = 30;
const UNDO_TYPING_DEBOUNCE_MS = 600;
let undoHistoryStack = [];
let undoHistoryIndex = -1;
let undoTypingDebounceTimer = null;
let isApplyingUndoRedo = false;
const undoMediaBlobCache = new Map();

// Find & Replace state
let findReplaceMatches = [];
let findCurrentMatchIdx = -1;

// =========================================================================
// 1. General Utilities, Toast Notification, Theme & Shell Navigation
// =========================================================================

function escapeHtml(str) {
    return String(str == null ? '' : str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function escapeAttr(str) {
    return escapeHtml(str).replace(/'/g, '&#39;');
}

function showToast(msg, type = 'info') {
    const box = document.getElementById('statusToast');
    const txt = document.getElementById('statusToastText');
    if (!box) return;
    box.className = 'status-toast ' + type;
    if (txt) {
        txt.textContent = msg;
    } else {
        box.textContent = msg;
    }
    if (toastAutoHideTimer) {
        clearTimeout(toastAutoHideTimer);
        toastAutoHideTimer = null;
    }
    if (type !== 'error') {
        toastAutoHideTimer = setTimeout(hideToast, 4600);
    }
}

function hideToast() {
    const box = document.getElementById('statusToast');
    if (box) box.className = 'status-toast';
}

function toggleStudioTheme() {
    const cur = document.body.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    const next = cur === 'dark' ? 'light' : 'dark';
    document.body.setAttribute('data-theme', next);
    const btn = document.getElementById('btnToggleTheme');
    if (btn) btn.textContent = next === 'dark' ? '☀️' : '🌙';
    try { localStorage.setItem('kisiStudioTheme', next); } catch (_e) {}
}

function restoreStudioThemePreference() {
    try {
        const saved = localStorage.getItem('kisiStudioTheme');
        if (saved === 'dark') {
            document.body.setAttribute('data-theme', 'dark');
            const btn = document.getElementById('btnToggleTheme');
            if (btn) btn.textContent = '☀️';
        }
    } catch (_e) {}
}

function setStudioLangView(lang) {
    const view = (lang === 'en' || lang === 'both') ? lang : 'id';
    document.body.setAttribute('data-lang-view', view);
    document.querySelectorAll('.lang-toggle-btn').forEach(btn => {
        btn.classList.toggle('active', btn.getAttribute('data-lang-choice') === view);
    });
}

function switchStudioView(viewId, btnEl) {
    // Support legacy caller aliases cleanly
    if (viewId === 'tab-metadata') viewId = 'view-metadata';
    else if (viewId === 'tab-abstracts' || viewId === 'tab-abstracts-body') viewId = 'view-abstracts';
    else if (viewId === 'tab-body') viewId = 'view-body';
    else if (viewId === 'tab-references') viewId = 'view-references';
    else if (viewId === 'tab-language-audit' || viewId === 'tab-fulltext-preview' || viewId === 'tab-preview-audit') {
        toggleRightInspector(true, viewId === 'tab-fulltext-preview' ? 'preview' : 'audit');
        return;
    }

    document.querySelectorAll('.canvas-view').forEach(v => v.classList.remove('active'));
    document.querySelectorAll('.nav-btn[data-view]').forEach(b => b.classList.remove('active'));

    const target = document.getElementById(viewId);
    if (target) target.classList.add('active');

    const activeBtn = btnEl || document.querySelector(`.nav-btn[data-view="${viewId}"]`);
    if (activeBtn) activeBtn.classList.add('active');

    document.querySelectorAll('#canvasContextualBar .ctx-tools').forEach(el => {
        el.style.display = el.classList.contains('ctx-' + viewId) ? 'flex' : 'none';
    });

    const scrollHost = document.getElementById('canvasScrollArea');
    if (scrollHost) scrollHost.scrollTop = 0;
}

function switchTab(tabId, btnEl) {
    switchStudioView(tabId, btnEl);
}

function toggleLeftRailCollapse() {
    const ws = document.getElementById('studioWorkspace');
    const btn = document.getElementById('btnCollapseLeftRail');
    if (!ws) return;
    const collapsed = ws.classList.toggle('left-collapsed');
    if (btn) btn.textContent = collapsed ? '▶' : '◀';
}

function toggleRightInspector(forceOpen = null, targetTab = null) {
    const ws = document.getElementById('studioWorkspace');
    const btn = document.getElementById('btnToggleInspector');
    if (!ws) return;
    const open = (forceOpen === null) ? !ws.classList.contains('has-inspector') : !!forceOpen;
    ws.classList.toggle('has-inspector', open);
    if (btn) btn.classList.toggle('is-active', open);
    if (open && targetTab) {
        switchInspectorTab(targetTab);
    }
}

function switchInspectorTab(tabKey, btnEl) {
    const paneId = tabKey === 'preview' ? 'inspector-tab-preview' : 'inspector-tab-audit';
    document.querySelectorAll('.inspector-pane').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.inspector-tab-btn').forEach(b => b.classList.remove('active'));
    const pane = document.getElementById(paneId);
    if (pane) pane.classList.add('active');
    const resolvedBtn = btnEl || document.querySelector(`.inspector-tab-btn[data-inspector-tab="${tabKey}"]`);
    if (resolvedBtn) resolvedBtn.classList.add('active');
}

function toggleInspectorWidth() {
    const ws = document.getElementById('studioWorkspace');
    const btn = document.getElementById('btnToggleInspectorWidth');
    if (!ws) return;
    const wide = ws.classList.toggle('inspector-wide');
    if (btn) btn.textContent = wide ? '⤡ 380px' : '⤢ 50%';
}

function openSourceSwitcherModal() {
    const modal = document.getElementById('sourceSwitcherModal');
    if (modal) modal.classList.add('is-open');
    const search = document.getElementById('submissionSearchFilter');
    if (search) setTimeout(() => search.focus(), 40);
}

function closeSourceSwitcherModal() {
    const modal = document.getElementById('sourceSwitcherModal');
    if (modal) modal.classList.remove('is-open');
}

function filterSubmissionOptions(query) {
    const sel = document.getElementById('ojsSubmissionSelect');
    if (!sel) return;
    const q = String(query || '').toLowerCase().trim();
    Array.from(sel.options).forEach((opt, idx) => {
        if (idx === 0) {
            opt.hidden = false;
            return;
        }
        const match = !q || (opt.textContent || '').toLowerCase().includes(q);
        opt.hidden = !match;
    });
}

function toggleExportDropdown(ev) {
    if (ev) ev.stopPropagation();
    const wrap = document.getElementById('exportDropdownWrap');
    if (wrap) wrap.classList.toggle('is-open');
}

function closeExportDropdown() {
    const wrap = document.getElementById('exportDropdownWrap');
    if (wrap) wrap.classList.remove('is-open');
}

function toggleSettingsDrawer(forceOpen = null) {
    const d = document.getElementById('settingsDrawer');
    const bd = document.getElementById('settingsDrawerBackdrop');
    if (!d) return;
    const open = (forceOpen === null) ? !d.classList.contains('is-open') : !!forceOpen;
    d.classList.toggle('is-open', open);
    if (bd) bd.classList.toggle('is-open', open);
}

// =========================================================================
// 2. Autosave History & Server Payload Serialization
// =========================================================================

function formatHistoryTimestampJs(isoStr) {
    if (!isoStr) return '';
    try {
        const dt = new Date(isoStr);
        if (!isNaN(dt.getTime())) {
            return dt.toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' });
        }
    } catch (_e) {}
    return String(isoStr);
}

function updateTopbarSaveBadge(stateClass, text) {
    const pill = document.getElementById('topbarSaveStatus');
    if (!pill) return;
    pill.className = 'topbar-save-pill' + (stateClass ? (' ' + stateClass) : '');
    pill.textContent = text;
}

function updateHistoryStatusUi() {
    const bar = document.getElementById('historyStatusBar');
    const txt = document.getElementById('historyStatusText');
    const subId = parseInt(articleState && articleState.submission_id ? articleState.submission_id : 0, 10);
    if (!subId) {
        if (bar) bar.style.display = 'none';
        updateTopbarSaveBadge('', '● Draf Baru');
        return;
    }
    if (bar) bar.style.display = 'flex';
    const isPub = !!articleState._is_published;
    const hasSaved = !!articleState._has_saved_state;
    const tsLabel = formatHistoryTimestampJs(articleState._saved_at);

    if (hasPendingHistorySave) {
        if (bar && txt) {
            bar.style.background = '#fffbeb';
            bar.style.borderColor = '#fde68a';
            txt.style.color = '#92400e';
            txt.textContent = '✏️ Menyimpan perubahan riwayat edit...';
        }
        updateTopbarSaveBadge('is-dirty', '● Menyimpan...');
        return;
    }

    if (hasSaved) {
        if (bar && txt) {
            bar.style.background = isPub ? '#ecfdf5' : '#eff6ff';
            bar.style.borderColor = isPub ? '#a7f3d0' : '#bfdbfe';
            txt.style.color = isPub ? '#065f46' : '#1e40af';
            const prefix = isPub ? '✅ Artikel Terbit · Riwayat tersimpan' : '🕘 Riwayat tersimpan';
            txt.textContent = tsLabel ? `${prefix} (${tsLabel})` : prefix;
        }
        updateTopbarSaveBadge('is-saved', tsLabel ? `✓ Tersimpan (${tsLabel})` : '✓ Tersimpan');
    } else {
        if (bar && txt) {
            bar.style.background = '#f8fafc';
            bar.style.borderColor = 'var(--kisi-border)';
            txt.style.color = 'var(--kisi-navy)';
            txt.textContent = isPub
                ? '📄 Artikel Terbit (muat awal OJS/.docx — edit tersimpan otomatis)'
                : '📄 Muat awal dari metadata OJS & .docx';
        }
        updateTopbarSaveBadge('', '● Muat Awal OJS');
    }
}

function markHistorySavedUi(savedAt = '') {
    hasPendingHistorySave = false;
    if (autoSaveHistoryTimer) {
        clearTimeout(autoSaveHistoryTimer);
        autoSaveHistoryTimer = null;
    }
    if (articleState && typeof articleState === 'object') {
        articleState._has_saved_state = true;
        articleState._saved_at = savedAt || new Date().toISOString();
    }
    updateHistoryStatusUi();
}

function markArticleHistoryDirty(skipUndoSchedule = false) {
    if (isPopulatingForm) return;
    const subId = parseInt(articleState && articleState.submission_id ? articleState.submission_id : 0, 10);
    updateStudioStatusIndicators();
    if (!skipUndoSchedule && !isApplyingUndoRedo) {
        scheduleDebouncedUndoSnapshot();
    }
    if (!subId) return;
    hasPendingHistorySave = true;
    updateHistoryStatusUi();
    if (autoSaveHistoryTimer) clearTimeout(autoSaveHistoryTimer);
    autoSaveHistoryTimer = setTimeout(() => {
        saveArticleHistoryNow(false);
    }, 1200);
}

// --- Undo / Redo Snapshot Engine (Max 30 Snapshots) ---

function hashShortStringJs(str) {
    let h = 2166136261;
    for (let i = 0; i < str.length; i += Math.max(1, Math.floor(str.length / 128))) {
        h ^= str.charCodeAt(i);
        h = Math.imul(h, 16777619);
    }
    return (h >>> 0).toString(36) + '_' + str.length;
}

function captureHistorySnapshotJson() {
    let clone;
    try {
        clone = JSON.parse(JSON.stringify(articleState));
    } catch (_e) {
        return JSON.stringify(articleState || {});
    }
    if (clone && typeof clone === 'object') {
        delete clone.raw_text_for_ai;
        delete clone._ai_status;
        if (clone.sections && typeof clone.sections === 'object') {
            Object.keys(clone.sections).forEach(k => {
                const list = clone.sections[k];
                if (!Array.isArray(list)) return;
                list.forEach(blk => {
                    if (!blk || typeof blk !== 'object') return;
                    delete blk._ui_collapsed;
                    ['data', 'data2'].forEach(dk => {
                        const val = blk[dk];
                        if (typeof val === 'string' && val.length > 4096 && !val.startsWith('@blob:')) {
                            const key = '@blob:' + hashShortStringJs(val);
                            if (!undoMediaBlobCache.has(key)) undoMediaBlobCache.set(key, val);
                            blk[dk] = key;
                        }
                    });
                });
            });
        }
    }
    return JSON.stringify(clone);
}

function restoreHistorySnapshotJson(snapJson) {
    if (!snapJson) return null;
    const obj = JSON.parse(snapJson);
    if (obj && obj.sections && typeof obj.sections === 'object') {
        Object.keys(obj.sections).forEach(k => {
            const list = obj.sections[k];
            if (!Array.isArray(list)) return;
            list.forEach(blk => {
                if (!blk || typeof blk !== 'object') return;
                ['data', 'data2'].forEach(dk => {
                    const val = blk[dk];
                    if (typeof val === 'string' && val.startsWith('@blob:') && undoMediaBlobCache.has(val)) {
                        blk[dk] = undoMediaBlobCache.get(val);
                    }
                });
            });
        });
    }
    return obj;
}

function updateUndoRedoButtonsUi() {
    const btnUndo = document.getElementById('btnStudioUndo');
    const btnRedo = document.getElementById('btnStudioRedo');
    const hasPendingTypedDiff = (undoTypingDebounceTimer !== null && undoHistoryIndex >= 0);
    const canUndo = undoHistoryIndex > 0 || hasPendingTypedDiff;
    const canRedo = undoHistoryIndex >= 0 && undoHistoryIndex < undoHistoryStack.length - 1;
    if (btnUndo) btnUndo.disabled = !canUndo;
    if (btnRedo) btnRedo.disabled = !canRedo;
}

function pushSnapshotAtCurrentTip(snapJson) {
    if (!snapJson) return;
    if (undoHistoryIndex >= 0 && undoHistoryStack[undoHistoryIndex] === snapJson) {
        updateUndoRedoButtonsUi();
        return;
    }
    if (undoHistoryIndex < undoHistoryStack.length - 1) {
        undoHistoryStack.splice(undoHistoryIndex + 1);
    }
    undoHistoryStack.push(snapJson);
    while (undoHistoryStack.length > UNDO_MAX_SNAPSHOTS) {
        undoHistoryStack.shift();
    }
    undoHistoryIndex = undoHistoryStack.length - 1;
    updateUndoRedoButtonsUi();
}

function initUndoHistoryBaseline() {
    if (undoTypingDebounceTimer) {
        clearTimeout(undoTypingDebounceTimer);
        undoTypingDebounceTimer = null;
    }
    undoHistoryStack = [captureHistorySnapshotJson()];
    undoHistoryIndex = 0;
    updateUndoRedoButtonsUi();
}

function scheduleDebouncedUndoSnapshot() {
    if (isPopulatingForm || isApplyingUndoRedo) return;
    if (undoTypingDebounceTimer) clearTimeout(undoTypingDebounceTimer);
    updateUndoRedoButtonsUi();
    undoTypingDebounceTimer = setTimeout(() => {
        undoTypingDebounceTimer = null;
        if (!isPopulatingForm && !isApplyingUndoRedo) {
            pushSnapshotAtCurrentTip(captureHistorySnapshotJson());
        }
    }, UNDO_TYPING_DEBOUNCE_MS);
}

function capturePreActionUndoState() {
    if (isPopulatingForm || isApplyingUndoRedo) return;
    if (undoTypingDebounceTimer) {
        clearTimeout(undoTypingDebounceTimer);
        undoTypingDebounceTimer = null;
    }
    pushSnapshotAtCurrentTip(captureHistorySnapshotJson());
}

function commitCurrentUndoSnapshot() {
    if (isPopulatingForm || isApplyingUndoRedo) return;
    if (undoTypingDebounceTimer) {
        clearTimeout(undoTypingDebounceTimer);
        undoTypingDebounceTimer = null;
    }
    pushSnapshotAtCurrentTip(captureHistorySnapshotJson());
}

function applyHistoryStackIndex(targetIdx, toastLabel) {
    if (targetIdx < 0 || targetIdx >= undoHistoryStack.length) return;
    isApplyingUndoRedo = true;
    try {
        const restored = restoreHistorySnapshotJson(undoHistoryStack[targetIdx]);
        if (!restored) return;
        undoHistoryIndex = targetIdx;
        articleState = restored;
        populateFormFromState();
        markArticleHistoryDirty(true);
        const findBar = document.getElementById('studioFindReplaceBar');
        if (findBar && findBar.classList.contains('is-open')) refreshFindMatches(false);
        showToast(toastLabel, 'info');
    } finally {
        isApplyingUndoRedo = false;
        updateUndoRedoButtonsUi();
    }
}

function performUndo() {
    if (undoTypingDebounceTimer) {
        clearTimeout(undoTypingDebounceTimer);
        undoTypingDebounceTimer = null;
        const curSnap = captureHistorySnapshotJson();
        if (undoHistoryIndex >= 0 && curSnap !== undoHistoryStack[undoHistoryIndex]) {
            pushSnapshotAtCurrentTip(curSnap);
        }
    }
    if (undoHistoryIndex <= 0) {
        showToast('Tidak ada perubahan lagi untuk di-Undo.', 'info');
        updateUndoRedoButtonsUi();
        return;
    }
    applyHistoryStackIndex(undoHistoryIndex - 1, `↶ Undo (${undoHistoryIndex}/${undoHistoryStack.length - 1})`);
}

function performRedo() {
    if (undoTypingDebounceTimer) {
        clearTimeout(undoTypingDebounceTimer);
        undoTypingDebounceTimer = null;
    }
    if (undoHistoryIndex < 0 || undoHistoryIndex >= undoHistoryStack.length - 1) {
        showToast('Sudah di versi terbaru.', 'info');
        updateUndoRedoButtonsUi();
        return;
    }
    applyHistoryStackIndex(undoHistoryIndex + 1, `↷ Redo (${undoHistoryIndex + 1}/${undoHistoryStack.length - 1})`);
}

async function saveArticleHistoryNow(manual = false) {
    const subId = parseInt(articleState && articleState.submission_id ? articleState.submission_id : 0, 10);
    if (!subId || isSavingHistory) return;
    isSavingHistory = true;
    try {
        syncStateFromInputs();
        syncReferencesFromInput(true);
        const fd = await buildArticleFormData({ reason: manual ? 'manual' : 'autosave' });
        const res = await fetch(BASE_URL + '/saveState', {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
        });
        const data = await res.json();
        if (data.ok) {
            markHistorySavedUi(data.saved_at || new Date().toISOString());
            if (manual) showToast('💾 ' + (data.message || 'Riwayat edit tersimpan.'), 'success');
        } else if (manual) {
            showToast(data.error || 'Gagal menyimpan riwayat edit.', 'error');
        }
    } catch (e) {
        if (manual) showToast('Error jaringan saat menyimpan riwayat: ' + e.message, 'error');
    } finally {
        isSavingHistory = false;
    }
}

async function resetArticleToFreshOjsDocx() {
    const subId = parseInt(articleState && articleState.submission_id ? articleState.submission_id : 0, 10);
    if (!subId) return;
    if (!confirm('Muat ulang isian dari metadata OJS & file .docx terbaru? Riwayat edit terakhir di Typesetter akan diganti.')) {
        return;
    }
    showToast('🔄 Memuat ulang metadata OJS & mengekstrak .docx terbaru...', 'info');
    try {
        const fd = new FormData();
        fd.append('submissionId', String(subId));
        const res = await fetch(BASE_URL + '/resetSavedState', {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
        });
        const data = await res.json();
        if (data.ok && data.article) {
            hasPendingHistorySave = false;
            if (autoSaveHistoryTimer) {
                clearTimeout(autoSaveHistoryTimer);
                autoSaveHistoryTimer = null;
            }
            articleState = data.article;
            populateFormFromState();
            initUndoHistoryBaseline();
            showToast('🔄 ' + (data.message || 'Isian dimuat ulang dari OJS & DOCX.'), 'success');
            closeSourceSwitcherModal();
        } else {
            showToast(data.error || 'Gagal memuat ulang.', 'error');
        }
    } catch (e) {
        showToast('Error jaringan saat memuat ulang: ' + e.message, 'error');
    }
}

function serializeArticleForServer() {
    let snapshot;
    try {
        snapshot = JSON.parse(JSON.stringify(articleState));
    } catch (_e) {
        return JSON.stringify(articleState);
    }
    if (snapshot && typeof snapshot === 'object') {
        delete snapshot.raw_text_for_ai;
        delete snapshot._ai_status;
        delete snapshot._loaded_docx_name;
        delete snapshot._has_saved_state;
        delete snapshot._saved_at;
        delete snapshot._saved_reason;
        delete snapshot._saved_by;
        delete snapshot._is_published;
        if (snapshot.abstract_id && typeof snapshot.abstract_id === 'object' && String(snapshot.abstract_id.pendahuluan_metode || '').trim() !== '') {
            delete snapshot.abstract_id.raw;
        }
        if (snapshot.abstract_en && typeof snapshot.abstract_en === 'object' && String(snapshot.abstract_en.intro_methods || '').trim() !== '') {
            delete snapshot.abstract_en.raw;
        }
    }
    const sections = snapshot && snapshot.sections;
    if (sections) {
        Object.keys(sections).forEach(k => {
            const blocks = sections[k];
            if (!Array.isArray(blocks)) return;
            blocks.forEach(b => {
                if (b && typeof b === 'object') {
                    delete b._ui_collapsed;
                    if (b.type === 'image') {
                        if (b.media_key) { b.data = ''; b.src = ''; }
                        if (b.media_key2) { b.data2 = ''; b.src2 = ''; }
                    }
                }
            });
        });
    }
    return JSON.stringify(snapshot);
}

async function buildArticleFormData(extraFields = {}) {
    const fd = new FormData();
    Object.keys(extraFields || {}).forEach(k => {
        if (extraFields[k] !== undefined && extraFields[k] !== null) {
            fd.append(k, String(extraFields[k]));
        }
    });
    const jsonStr = serializeArticleForServer();
    if (typeof CompressionStream === 'function') {
        try {
            const bytes = new TextEncoder().encode(jsonStr);
            const compressedStream = new Blob([bytes]).stream().pipeThrough(new CompressionStream('gzip'));
            const gzBlob = await new Response(compressedStream).blob();
            const gzBuffer = await gzBlob.arrayBuffer();
            fd.append('articlePayloadFile', new Blob([gzBuffer], { type: 'application/gzip' }), 'article.json.gz');
            fd.append('articlePayloadEncoding', 'gzip');
            return fd;
        } catch (_gzErr) {
            // Fall back cleanly to uncompressed multipart JSON blob
        }
    }
    fd.append('articlePayloadFile', new Blob([jsonStr], { type: 'application/json' }), 'article.json');
    fd.append('articlePayloadEncoding', 'plain');
    return fd;
}

// =========================================================================
// 3. Article Type, Volume Mode, Language Mode & Metadata Sync
// =========================================================================

function isNoAbstractType(artType) {
    const u = String(artType || '').toUpperCase().trim();
    return /\b(DATA\s*REPORT|LETTER|LETTERS?\s+TO\s+(?:THE\s+)?EDITOR|LAPORAN\s*DATA|SURAT\s+(?:KE\s+)?REDAKSI)\b/.test(u);
}

function isCommunityServiceType(artType) {
    const u = String(artType || '').toUpperCase().trim();
    return /\b(?:COMMUNITY\s+SERVICE(?:\s+ARTICLES?)?|PENGABDIAN\s+(?:KEPADA\s+)?MASYARAKAT)\b/.test(u);
}

function isQualitativeOriginalResearchType(artType) {
    const u = String(artType || '').toUpperCase().trim();
    return /\b(?:ORIGINAL\s+(?:RESEARCH|ARTICLE)\s*[\(\-\–\:\/]*\s*QUALITATIVE(?:\s+STUDY)?\s*\)?|QUALITATIVE\s+STUDY|PENELITIAN\s+KUALITATIF|STUDI\s+KUALITATIF)\b/.test(u);
}

function hasCombinedResultsDiscussionType(artType) {
    return isCommunityServiceType(artType) || isQualitativeOriginalResearchType(artType);
}

function getSectionHeadingLabel(secKey) {
    const artType = articleState && articleState.article_type;
    if (isCommunityServiceType(artType)) {
        if (secKey === 'hasil') return 'HASIL DAN PEMBAHASAN';
        if (secKey === 'pembahasan') return 'PEMBAHASAN (Digabung ke Hasil & Pembahasan)';
        if (secKey === 'kesimpulan_saran') return 'IMPLIKASI PRAKTIS';
    }
    if (isQualitativeOriginalResearchType(artType)) {
        if (secKey === 'hasil') return 'HASIL DAN PEMBAHASAN';
        if (secKey === 'pembahasan') return 'PEMBAHASAN (Digabung ke Hasil & Pembahasan)';
    }
    return SECTION_LABELS[secKey] || secKey.toUpperCase();
}

function getMoveOptionSectionLabel(secKey) {
    const artType = articleState && articleState.article_type;
    if (secKey === 'badan_artikel') return 'BADAN LANGSUNG';
    if (hasCombinedResultsDiscussionType(artType) && secKey === 'hasil') return 'HASIL DAN PEMBAHASAN';
    if (isCommunityServiceType(artType) && secKey === 'kesimpulan_saran') return 'IMPLIKASI PRAKTIS';
    if (secKey === 'kesimpulan_saran') return 'KESIMPULAN DAN SARAN';
    return secKey.replace('_', ' ').toUpperCase();
}

function syncArticleTypeControlFromState() {
    const val = String(articleState.article_type || 'ORIGINAL ARTICLE').toUpperCase().trim();
    const sel = document.getElementById('f_article_type_preset');
    const customInput = document.getElementById('f_article_type');
    if (!sel || !customInput) return;
    customInput.value = val;
    if (ARTICLE_TYPE_PRESETS.includes(val)) {
        sel.value = val;
        customInput.style.display = 'none';
    } else {
        sel.value = 'CUSTOM';
        customInput.style.display = 'block';
    }
    applyArticleTypeLayoutMode();
}

function onArticleTypePresetChange() {
    const sel = document.getElementById('f_article_type_preset');
    const customInput = document.getElementById('f_article_type');
    if (!sel || !customInput) return;
    if (sel.value === 'CUSTOM') {
        customInput.style.display = 'block';
        customInput.focus();
    } else {
        customInput.style.display = 'none';
        customInput.value = sel.value;
    }
    syncStateFromInputs();
    applyArticleTypeLayoutMode(true);
}

function applyArticleTypeLayoutMode(userInitiated = false) {
    const noAbs = isNoAbstractType(articleState.article_type);
    const isComm = !noAbs && isCommunityServiceType(articleState.article_type);
    const isQual = !noAbs && isQualitativeOriginalResearchType(articleState.article_type);

    const lblIdKes = document.getElementById('lbl_ab_id_kes');
    const lblEnConc = document.getElementById('lbl_ab_en_conc');
    const flowHint = document.getElementById('bodySectionFlowHint');
    if (lblIdKes) lblIdKes.textContent = isComm ? 'Kesimpulan dan Implikasi Praktis' : 'Kesimpulan dan Saran';
    if (lblEnConc) lblEnConc.textContent = isComm ? 'Conclusions and Practical Implications' : 'Conclusions and Recommendations';
    if (flowHint) {
        if (isComm) flowHint.textContent = 'PENDAHULUAN ↔ METODE ↔ HASIL DAN PEMBAHASAN ↔ IMPLIKASI PRAKTIS';
        else if (isQual) flowHint.textContent = 'PENDAHULUAN ↔ METODE ↔ HASIL DAN PEMBAHASAN ↔ KESIMPULAN DAN SARAN';
        else flowHint.textContent = 'PENDAHULUAN ↔ METODE ↔ HASIL ↔ PEMBAHASAN ↔ KESIMPULAN';
    }

    const notice = document.getElementById('noAbstractNotice');
    const catLbl = document.getElementById('noAbstractCatLabel');
    if (notice) notice.style.display = noAbs ? 'block' : 'none';
    if (catLbl) catLbl.textContent = String(articleState.article_type || 'DATA REPORT / LETTER').toUpperCase();
    document.querySelectorAll('.abstract-only-fields').forEach(el => {
        el.style.display = noAbs ? 'none' : 'block';
    });

    const idCountEl = document.getElementById('idAbsWordCount');
    const enCountEl = document.getElementById('enAbsWordCount');
    if (idCountEl) idCountEl.style.display = noAbs ? 'none' : 'inline-block';
    if (enCountEl) enCountEl.style.display = noAbs ? 'none' : 'inline-block';

    const absBadge = document.getElementById('absTabStatusBadge');
    if (absBadge) {
        const modeLabel = (getActiveFormLanguageModeJs() === 'en') ? '(ID PDF & EN JATS)' : '(ID & EN)';
        absBadge.textContent = noAbs ? 'Keywords & TPB/SDGs Wajib' : modeLabel;
    }

    if (userInitiated && noAbs) {
        showToast(`Mode ${articleState.article_type}: abstrak naratif tidak dicetak, Keywords & TPB/SDGs tetap wajib diisi.`, 'info');
    } else if (userInitiated && isQual) {
        showToast('Mode Original Research (Qualitative Study): HASIL DAN PEMBAHASAN digabung, label atas tertulis ORIGINAL RESEARCH.', 'info');
    }

    applyVolumeTemplateMode();
    applyFormLanguageMode();
    renderBodySectionsEditor();
}

function toggleOptionalImradSections() {
    showOptionalImradForNoAbs = !showOptionalImradForNoAbs;
    renderBodySectionsEditor();
}

function mergePembahasanIntoHasilPembahasan() {
    capturePreActionUndoState();
    if (!articleState.sections) articleState.sections = {};
    if (!Array.isArray(articleState.sections.hasil)) articleState.sections.hasil = [];
    const pemb = articleState.sections.pembahasan || [];
    let moved = 0;
    while (pemb.length > 0) {
        articleState.sections.hasil.push(pemb.shift());
        moved++;
    }
    renderBodySectionsEditor({ sec: 'hasil', idx: Math.max(0, articleState.sections.hasil.length - 1) });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
    showToast(`📥 ${moved} blok PEMBAHASAN digabung ke HASIL DAN PEMBAHASAN.`, 'success');
}

function mergeImradSectionsIntoDirectBody() {
    capturePreActionUndoState();
    if (!articleState.sections) articleState.sections = {};
    if (!Array.isArray(articleState.sections.badan_artikel)) articleState.sections.badan_artikel = [];
    const imradKeys = ['pendahuluan', 'metode', 'hasil', 'pembahasan', 'kesimpulan_saran'];
    let moved = 0;
    imradKeys.forEach(k => {
        const blocks = articleState.sections[k] || [];
        while (blocks.length > 0) {
            articleState.sections.badan_artikel.push(blocks.shift());
            moved++;
        }
    });
    renderBodySectionsEditor({ sec: 'badan_artikel', idx: Math.max(0, articleState.sections.badan_artikel.length - 1) });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
    showToast(`📥 ${moved} blok IMRaD digabungkan ke Badan Artikel Langsung.`, 'success');
}

function isVolume2Plus(vol) {
    const num = parseInt(String(vol || '').replace(/\D+/g, ''), 10);
    return !isNaN(num) && num >= 2;
}

function isVolume3Plus(vol) {
    const num = parseInt(String(vol || '').replace(/\D+/g, ''), 10);
    return !isNaN(num) && num >= 3;
}

function translateFooterMonthsToId(str) {
    if (typeof str !== 'string' || !str.trim()) return '';
    const rules = [
        [/\bJanuary\b/gi, 'Januari'], [/\bJan\.?\b/gi, 'Januari'],
        [/\bFebruary\b/gi, 'Februari'], [/\bFeb\.?\b/gi, 'Februari'],
        [/\bMarch\b/gi, 'Maret'], [/\bMar\.?\b/gi, 'Maret'],
        [/\bApril\b/gi, 'April'], [/\bApr\.?\b/gi, 'April'],
        [/\bMay\b/g, 'Mei'],
        [/\bJune\b/gi, 'Juni'], [/\bJun\.?\b/gi, 'Juni'],
        [/\bJuly\b/gi, 'Juli'], [/\bJul\.?\b/gi, 'Juli'],
        [/\bAugust\b/gi, 'Agustus'], [/\bAug\.?\b/gi, 'Agustus'], [/\bAgt\.?\b/gi, 'Agustus'],
        [/\bSeptember\b/gi, 'September'], [/\bSept?\.?\b/gi, 'September'],
        [/\bOctober\b/gi, 'Oktober'], [/\bOct\.?\b/gi, 'Oktober'], [/\bOkt\.?\b/gi, 'Oktober'],
        [/\bNopember\b/gi, 'November'], [/\bNovember\b/gi, 'November'], [/\bNop\.?\b/gi, 'November'], [/\bNov\.?\b/gi, 'November'],
        [/\bDecember\b/gi, 'Desember'], [/\bDec\.?\b/gi, 'Desember'], [/\bDes\.?\b/gi, 'Desember']
    ];
    let out = str;
    rules.forEach(([re, rep]) => { out = out.replace(re, rep); });
    const idMonths = '(Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember)';
    out = out.replace(new RegExp(`\\b${idMonths}\\s*[–—-]\\s*${idMonths}\\b`, 'g'), '$1-$2');
    return normalizeParagraphSpacingJs(out);
}

function normalizeFooterMonthsInput(el) {
    if (!el || typeof el.value !== 'string') return;
    const translated = translateFooterMonthsToId(el.value);
    if (translated !== el.value) {
        el.value = translated;
        syncStateFromInputs();
    }
}

function rebuildFooterIssueLine() {
    syncStateFromInputs();
    const vol = String(articleState.volume || '1').trim() || '1';
    const no = String(articleState.issue_number || '1').trim() || '1';
    const yr = String(articleState.copyright_year || '2026').trim();
    const quarterDefaults = { '1': 'Januari-Maret', '2': 'April-Juni', '3': 'Juli-September', '4': 'Oktober-Desember' };
    let current = String(articleState.footer_issue_line || '');
    current = current.replace(/^Volume\s+\S+\s+Nomor\s+\S+\s*,?\s*/i, '');
    if (yr) current = current.replace(new RegExp(`(?:\\s*,)?\\s*\\b${yr}\\b\\s*$`), '');
    current = translateFooterMonthsToId(current);
    const period = current || quarterDefaults[no] || 'Januari-Maret';
    const rebuilt = `Volume ${vol} Nomor ${no}, ${period}${yr ? ' ' + yr : ''}`;
    articleState.footer_issue_line = rebuilt;
    document.getElementById('f_footer_issue_line').value = rebuilt;
    markArticleHistoryDirty();
    showToast('Footer edisi disusun ulang (Indonesia).', 'success');
}

function rebuildContributorRolesDefault() {
    syncStateFromInputs();
    const authors = Array.isArray(articleState.authors) ? articleState.authors : [];
    const parts = [];
    authors.forEach((a, idx) => {
        const nameOnly = String((a && a.name) || '').split(',')[0].trim();
        if (!nameOnly) return;
        const initials = nameOnly.split(/\s+/).map(w => w.charAt(0).toUpperCase()).filter(Boolean).join('');
        if (!initials) return;
        const roles = idx === 0
            ? 'Conceptualization, Data Curation, Investigation, Methodology, Writing – Original Draft Preparation, Writing – Review & Editing'
            : 'Supervision, Validation';
        parts.push(`${initials} (${roles})`);
    });
    if (!parts.length) {
        showToast('Isi nama penulis terlebih dahulu untuk membuat inisial Contributor Roles.', 'info');
        return;
    }
    const text = parts.join(', ') + '.';
    articleState.contributor_roles = text;
    document.getElementById('f_contributor_roles').value = text;
    markArticleHistoryDirty();
    showToast('Inisial Contributor’s Roles (CRediT) diperbarui.', 'success');
}

function applyVolumeTemplateMode() {
    const vol2Plus = isVolume2Plus(articleState.volume);
    const vol3Plus = isVolume3Plus(articleState.volume);
    const badge = document.getElementById('volumeTemplateModeBadge');
    const datesRow = document.getElementById('vol3DatesRow');
    const rolesGrp = document.getElementById('vol3ContribRolesGroup');
    const sdgsIdGrp = document.getElementById('vol3SdgsIdGroup');
    const sdgsEnGrp = document.getElementById('vol3SdgsEnGroup');
    const retNoteGrp = document.getElementById('retypesetNoteGroup');
    const retNoteHint = document.getElementById('retypesetNoteHint');

    if (badge) {
        if (vol3Plus) {
            badge.textContent = '✨ Vol 3+: Received/Accepted, CRediT, TPB/SDGs, Tanpa Boks Re-typeset';
            badge.style.background = 'var(--kisi-ok-soft)';
            badge.style.color = '#065f46';
            badge.style.border = '1px solid #a7f3d0';
        } else if (vol2Plus) {
            badge.textContent = '📚 Vol 2: Kontribusi TPB/SDGs, Boks Re-typeset 2026 & Footer ID';
            badge.style.background = '#eff6ff';
            badge.style.color = '#1e40af';
            badge.style.border = '1px solid #bfdbfe';
        } else {
            badge.textContent = '📚 Arsip Vol 1: Boks Re-typeset 2026 & Footer ID';
            badge.style.background = 'var(--kisi-surface-muted)';
            badge.style.color = 'var(--kisi-text-soft)';
            badge.style.border = '1px solid var(--kisi-border)';
        }
    }

    const hasSavedSdgs = Boolean(
        (articleState.sdgs_id && String(articleState.sdgs_id).trim()) ||
        (articleState.sdgs_en && String(articleState.sdgs_en).trim())
    );
    const showSdgs = vol2Plus || isNoAbstractType(articleState.article_type) || hasSavedSdgs;
    if (datesRow) datesRow.style.display = vol3Plus ? 'grid' : 'none';
    if (rolesGrp) rolesGrp.style.display = vol3Plus ? 'block' : 'none';
    if (sdgsIdGrp) sdgsIdGrp.style.display = showSdgs ? 'block' : 'none';
    if (sdgsEnGrp) sdgsEnGrp.style.display = showSdgs ? 'block' : 'none';
    if (retNoteGrp) retNoteGrp.style.opacity = vol3Plus ? '0.45' : '1';
    if (retNoteHint) retNoteHint.textContent = vol3Plus ? '(Otomatis dihapus di Vol 3+)' : '(Vol 1–2 Arsip)';
}

function getActiveFormLanguageModeJs() {
    const sel = document.getElementById('cfg_formLanguageMode');
    const cfg = sel ? String(sel.value || 'en').toLowerCase() : String(articleState.form_mode || 'en').toLowerCase();
    if (cfg === 'en' || cfg === 'english') return 'en';
    if (cfg === 'bilingual' || cfg === 'id_en') return 'bilingual';
    const hasDualTitles = !!(
        articleState.title_id && String(articleState.title_id).trim() &&
        articleState.title_en && String(articleState.title_en).trim()
    );
    return hasDualTitles ? 'bilingual' : 'en';
}

function applyFormLanguageMode() {
    const mode = getActiveFormLanguageModeJs();
    const enOnly = (mode === 'en');
    articleState.form_mode = mode;

    const titleIdLbl = document.getElementById('titleIdLabel');
    const titleEnLbl = document.getElementById('titleEnLabel');
    const absIdRoleHint = document.getElementById('abstractIdRoleHint');
    const absEnHead = document.getElementById('abstractEnHeading');
    const absBadge = document.getElementById('absTabStatusBadge');

    if (titleIdLbl) {
        titleIdLbl.textContent = enOnly
            ? 'Judul Artikel (Indonesia — Bold 14pt · Khusus DOCX/PDF)'
            : 'Judul Artikel (Indonesia — Bold 14pt)';
    }
    if (titleEnLbl) {
        titleEnLbl.textContent = enOnly
            ? 'Judul Artikel (Inggris — Italic 14pt · PDF & JATS XML)'
            : 'Judul Artikel (Inggris — Italic 14pt)';
    }
    if (absIdRoleHint) absIdRoleHint.textContent = enOnly ? 'Khusus DOCX/PDF' : 'PDF & JATS XML';
    if (absEnHead) absEnHead.textContent = enOnly ? '🇬🇧 ABSTRACT (English — PDF & JATS XML)' : '🇬🇧 ABSTRACT (English — Italic)';
    if (absBadge && !isNoAbstractType(articleState.article_type)) {
        absBadge.textContent = enOnly ? '(ID PDF & EN JATS)' : '(ID & EN)';
    }
}

function populateFormFromState() {
    isPopulatingForm = true;
    try {
        syncArticleTypeControlFromState();
        document.getElementById('f_elocation_id').value = articleState.elocation_id || ('e' + (articleState.submission_id || '76'));
        document.getElementById('f_volume').value = articleState.volume || '1';
        document.getElementById('f_issue_number').value = articleState.issue_number || '1';
        document.getElementById('f_copyright_year').value = articleState.copyright_year || '2024';
        document.getElementById('f_footer_issue_line').value = translateFooterMonthsToId(articleState.footer_issue_line || 'Volume 1 Nomor 1, Januari-Maret 2024');
        document.getElementById('f_article_url').value = articleState.article_url || '';
        document.getElementById('f_citation').value = articleState.citation || '';
        document.getElementById('f_doi').value = articleState.doi || '';
        document.getElementById('f_review_editor').value = articleState.review_editor || '';
        document.getElementById('f_received_date').value = articleState.received_date || '';
        document.getElementById('f_accepted_date').value = articleState.accepted_date || '';
        document.getElementById('f_published_date').value = articleState.published_date || '';
        document.getElementById('f_funding').value = articleState.funding || (isVolume3Plus(articleState.volume) ? 'None' : 'none');
        document.getElementById('f_competing_interests').value = articleState.competing_interests || '';
        document.getElementById('f_contributor_roles').value = articleState.contributor_roles || '';
        document.getElementById('f_retypeset_note').value = articleState.retypeset_note || '';

        document.getElementById('f_title_id').value = articleState.title_id || '';
        document.getElementById('f_title_en').value = articleState.title_en || '';
        document.getElementById('f_corresponding_name').value = articleState.corresponding_name || '';
        document.getElementById('f_corresponding_email').value = articleState.corresponding_email || '';

        const abId = articleState.abstract_id || {};
        document.getElementById('f_ab_id_pm').value = abId.pendahuluan_metode || '';
        document.getElementById('f_ab_id_hasil').value = abId.hasil || '';
        document.getElementById('f_ab_id_kes').value = abId.kesimpulan_saran || '';
        document.getElementById('f_keywords_id').value = articleState.keywords_id || '';
        document.getElementById('f_sdgs_id').value = articleState.sdgs_id || '';

        const abEn = articleState.abstract_en || {};
        document.getElementById('f_ab_en_im').value = abEn.intro_methods || '';
        document.getElementById('f_ab_en_res').value = abEn.results || '';
        document.getElementById('f_ab_en_conc').value = abEn.conclusions_recommendations || '';
        document.getElementById('f_keywords_en').value = articleState.keywords_en || '';
        document.getElementById('f_sdgs_en').value = articleState.sdgs_en || '';

        const refs = Array.isArray(articleState.referensi) ? articleState.referensi : [];
        const cleanRefs = refs.map(r => stripRefPrefixJs(r)).filter(Boolean);
        articleState.referensi = cleanRefs;
        const activeRefStyle = getActiveJournalRefStyleJs();
        const styleLbl = document.getElementById('journalRefStyleLabel');
        if (styleLbl) styleLbl.textContent = 'Gaya ' + activeRefStyle.toUpperCase();
        document.getElementById('f_referensi').value = formatRefsListForTextareaJs(cleanRefs, activeRefStyle);

        applyVolumeTemplateMode();
        applyFormLanguageMode();
        renderAuthorsEditor();
        renderBodySectionsEditor();
        updateAbstractWordCounts();
        refreshVancouverSyncBannerJs();
        updateHistoryStatusUi();
        updateStudioStatusIndicators();
    } finally {
        isPopulatingForm = false;
    }
}

function syncStateFromInputs() {
    articleState.form_mode = getActiveFormLanguageModeJs();
    articleState.article_type = document.getElementById('f_article_type').value;
    articleState.elocation_id = document.getElementById('f_elocation_id').value;
    articleState.volume = document.getElementById('f_volume').value;
    articleState.issue_number = document.getElementById('f_issue_number').value;
    articleState.copyright_year = document.getElementById('f_copyright_year').value;
    articleState.footer_issue_line = translateFooterMonthsToId(document.getElementById('f_footer_issue_line').value);
    articleState.article_url = document.getElementById('f_article_url').value;
    articleState.citation = document.getElementById('f_citation').value;
    articleState.doi = document.getElementById('f_doi').value;
    articleState.review_editor = document.getElementById('f_review_editor').value;
    articleState.received_date = document.getElementById('f_received_date').value;
    articleState.accepted_date = document.getElementById('f_accepted_date').value;
    articleState.published_date = document.getElementById('f_published_date').value;
    articleState.funding = document.getElementById('f_funding').value;
    articleState.competing_interests = document.getElementById('f_competing_interests').value;
    articleState.contributor_roles = document.getElementById('f_contributor_roles').value;
    articleState.retypeset_note = document.getElementById('f_retypeset_note').value;

    articleState.title_id = document.getElementById('f_title_id').value;
    articleState.title_en = document.getElementById('f_title_en').value;
    articleState.corresponding_name = document.getElementById('f_corresponding_name').value;
    articleState.corresponding_email = document.getElementById('f_corresponding_email').value;

    if (!articleState.abstract_id) articleState.abstract_id = {};
    articleState.abstract_id.pendahuluan_metode = document.getElementById('f_ab_id_pm').value;
    articleState.abstract_id.hasil = document.getElementById('f_ab_id_hasil').value;
    articleState.abstract_id.kesimpulan_saran = document.getElementById('f_ab_id_kes').value;
    articleState.keywords_id = document.getElementById('f_keywords_id').value;
    articleState.sdgs_id = document.getElementById('f_sdgs_id').value;

    if (!articleState.abstract_en) articleState.abstract_en = {};
    articleState.abstract_en.intro_methods = document.getElementById('f_ab_en_im').value;
    articleState.abstract_en.results = document.getElementById('f_ab_en_res').value;
    articleState.abstract_en.conclusions_recommendations = document.getElementById('f_ab_en_conc').value;
    articleState.keywords_en = document.getElementById('f_keywords_en').value;
    articleState.sdgs_en = document.getElementById('f_sdgs_en').value;

    updateAbstractWordCounts();
    updateStudioStatusIndicators();
}

function countWordsSafe(str) {
    const clean = String(str || '').trim();
    return clean ? clean.split(/\s+/).length : 0;
}

function updateAbstractWordCounts() {
    const idEl = document.getElementById('idAbsWordCount');
    const enEl = document.getElementById('enAbsWordCount');
    const abId = articleState.abstract_id || {};
    const abEn = articleState.abstract_en || {};
    const wId = countWordsSafe(abId.pendahuluan_metode) + countWordsSafe(abId.hasil) + countWordsSafe(abId.kesimpulan_saran);
    const wEn = countWordsSafe(abEn.intro_methods) + countWordsSafe(abEn.results) + countWordsSafe(abEn.conclusions_recommendations);
    if (idEl) idEl.textContent = `${wId} kata`;
    if (enEl) enEl.textContent = `${wEn} words`;

    const navAbsBadge = document.getElementById('navBadgeAbstractWords');
    if (navAbsBadge) navAbsBadge.textContent = `${wId + wEn}`;
}

function updateStudioStatusIndicators() {
    const hasTitle = Boolean(String(articleState.title_id || '').trim() || String(articleState.title_en || '').trim());
    const hasAuthor = Array.isArray(articleState.authors) && articleState.authors.some(a => a && String(a.name || '').trim() !== '');
    const metaDot = document.getElementById('navDotMetadata');
    if (metaDot) {
        metaDot.className = 'nav-status-dot ' + (hasTitle && hasAuthor ? 'is-ok' : 'is-warn');
    }

    const totalBlocks = getActiveSectionKeys().reduce((acc, k) => acc + ((articleState.sections && articleState.sections[k]) || []).length, 0);
    const bodyBadge = document.getElementById('navBadgeBodyBlocks');
    if (bodyBadge) bodyBadge.textContent = String(totalBlocks);

    const refsCount = Array.isArray(articleState.referensi) ? articleState.referensi.length : 0;
    const refBadge = document.getElementById('refCountBadge');
    if (refBadge) refBadge.textContent = String(refsCount);
}

// =========================================================================
// 4. References & Authors Management
// =========================================================================

function getActiveJournalRefStyleJs() {
    const sel = document.getElementById('cfg_referenceStyle');
    if (sel && sel.value && sel.value !== 'auto') return sel.value.toLowerCase();
    return String(articleState.reference_style || 'vancouver').toLowerCase();
}

function formatRefsListForTextareaJs(cleanRefs, style) {
    if (style === 'apa') return cleanRefs.join('\n');
    if (style === 'ieee') return cleanRefs.map((r, i) => `[${i + 1}] ${r}`).join('\n');
    return cleanRefs.map((r, i) => `${i + 1}. ${r}`).join('\n');
}

function stripRefPrefixJs(line) {
    let s = String(line || '').trim();
    s = s.replace(/^\s*(?:\[\s*\d+\s*\]|\(\s*\d+\s*\)|\d+\s*[\.\)])\s*/, '');
    s = s.replace(/^\s*(?:\[\s*\d+\s*\]|\(\s*\d+\s*\)|\d+\s*[\.\)])\s*/, '');
    return s.trim();
}

function refreshVancouverSyncBannerJs() {
    const box = document.getElementById('vancouverSyncStatusBox');
    const dot = document.getElementById('navSyncDotRef');
    const refs = Array.isArray(articleState.referensi) ? articleState.referensi.filter(Boolean) : [];
    const bodyTexts = [];
    SECTION_KEYS.forEach(secKey => {
        ((articleState.sections && articleState.sections[secKey]) || []).forEach(blk => {
            const t = typeof blk === 'string' ? blk : (blk && blk.text ? blk.text : '');
            if (t) bodyTexts.push(t);
        });
    });
    const fullText = bodyTexts.join('\n');
    const citedSet = new Set();
    const citeRx = /(\(|\[)([1-9]\d{0,2}(?:\s*(?:,|[-–—])\s*[1-9]\d{0,2})*)(\)|\])/g;
    let m;
    while ((m = citeRx.exec(fullText)) !== null) {
        if ((m[1] === '(' && m[3] !== ')') || (m[1] === '[' && m[3] !== ']')) continue;
        const spec = m[2];
        if (m[1] === '(' && !/[,–—-]/.test(spec)) {
            const prev = m.index > 0 ? fullText.charAt(m.index - 1) : '';
            if (!prev || /\s/.test(prev)) continue;
        }
        spec.split(',').forEach(part => {
            const rm = part.trim().match(/^(\d+)\s*[-–—]\s*(\d+)$/);
            if (rm) {
                const a = parseInt(rm[1], 10), b = parseInt(rm[2], 10);
                if (a >= 1 && b >= a && (b - a) <= 30) {
                    for (let k = a; k <= b; k++) citedSet.add(k);
                }
            } else if (/^\d+$/.test(part.trim())) {
                const n = parseInt(part.trim(), 10);
                if (n >= 1 && n <= 250) citedSet.add(n);
            }
        });
    }
    const apaRefs = refs.filter(r => /^[^(\[\]]{2,160}\(\s*(?:19|20)\d{2}[a-z]?\s*\)\.?/.test(r) || /^[^.;]{2,80},\s*(?:19|20)\d{2}[a-z]?\.\s+\S/.test(r));
    const overRange = Array.from(citedSet).filter(n => refs.length > 0 && n > refs.length).sort((a, b) => a - b);
    const hasWarn = apaRefs.length > 0 || overRange.length > 0;

    if (dot) dot.className = 'nav-status-dot ' + (hasWarn || refs.length === 0 ? 'is-warn' : 'is-ok');
    if (!box) return;

    if (hasWarn) {
        const warns = [];
        if (apaRefs.length > 0) warns.push(`${apaRefs.length} referensi masih berpola APA`);
        if (overRange.length > 0) warns.push(`nomor sitasi melebihi daftar pustaka: (${overRange.join(', ')})`);
        box.style.background = 'var(--kisi-danger-soft)';
        box.style.color = '#991b1b';
        box.style.borderColor = '#fecaca';
        box.innerHTML = `⚠️ <strong>Perlu Sinkronisasi:</strong> ${escapeHtml(warns.join(' · '))}. Klik <em>📚 Format Gaya Jurnal</em>.`;
    } else {
        box.style.background = 'var(--kisi-ok-soft)';
        box.style.color = '#065f46';
        box.style.borderColor = '#a7f3d0';
        box.innerHTML = `✅ <strong>Sinkron:</strong> ${refs.length} entri referensi bernomor · ${citedSet.size} sitasi naskah terdeteksi.`;
    }
}

function syncReferencesFromInput(silent = false) {
    const raw = document.getElementById('f_referensi').value;
    articleState.referensi = raw.split(/\r?\n/).map(s => stripRefPrefixJs(s)).filter(Boolean);
    refreshVancouverSyncBannerJs();
    updateStudioStatusIndicators();
    if (!silent) markArticleHistoryDirty();
}

async function formatVancouverReferencesAjax() {
    syncStateFromInputs();
    syncReferencesFromInput(true);
    showToast('📚 Mengonversi & menyinkronkan Sumber Pustaka...', 'info');
    const fd = await buildArticleFormData();
    try {
        const res = await fetch(BASE_URL + '/formatVancouverReferences', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (data.ok && data.article) {
            articleState = data.article;
            populateFormFromState();
            markHistorySavedUi(data.saved_at || '');
            showToast(data.message || 'Sumber pustaka disinkronkan ke gaya jurnal.', 'success');
        } else {
            showToast(data.error || 'Gagal menyinkronkan referensi.', 'error');
        }
    } catch (e) {
        showToast('Error jaringan saat konversi referensi: ' + e.message, 'error');
    }
}

async function syncReferencesToOjsMenu() {
    syncStateFromInputs();
    syncReferencesFromInput(true);
    showToast('📤 Memparser daftar pustaka langsung ke menu References OJS...', 'info');
    const fd = await buildArticleFormData();
    try {
        const res = await fetch(BASE_URL + '/syncReferencesToOjs', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (data.ok) {
            if (data.article) {
                articleState = data.article;
                populateFormFromState();
            }
            markHistorySavedUi(data.saved_at || '');
            showToast(data.message || 'Referensi berhasil diparser ke menu References OJS.', 'success');
        } else {
            showToast(data.error || 'Gagal memparser ke menu References OJS.', 'error');
        }
    } catch (e) {
        showToast('Error jaringan saat menyinkronkan References OJS: ' + e.message, 'error');
    }
}

function renderAuthorsEditor() {
    const container = document.getElementById('authorsContainer');
    if (!container) return;
    container.innerHTML = '';
    if (!Array.isArray(articleState.authors) || articleState.authors.length === 0) {
        articleState.authors = [{ name: '', affiliation: '', email: '', is_corresponding: true }];
    }

    articleState.authors.forEach((au, idx) => {
        const row = document.createElement('div');
        row.className = 'author-row';
        row.innerHTML = `
            <div style="display:flex;gap:3px;">
                <button type="button" class="btn btn-outline btn-xs" onclick="moveAuthorRow(${idx}, -1)" ${idx === 0 ? 'disabled' : ''} title="Naik">▲</button>
                <button type="button" class="btn btn-outline btn-xs" onclick="moveAuthorRow(${idx}, 1)" ${idx === articleState.authors.length - 1 ? 'disabled' : ''} title="Turun">▼</button>
            </div>
            <input type="text" placeholder="Nama Penulis" value="${escapeHtml(au.name || '')}" oninput="updateAuthor(${idx}, 'name', this.value)">
            <input type="text" placeholder="Afiliasi" value="${escapeHtml(au.affiliation || '')}" oninput="updateAuthor(${idx}, 'affiliation', this.value)">
            <input type="text" placeholder="Email" value="${escapeHtml(au.email || '')}" oninput="updateAuthor(${idx}, 'email', this.value)">
            <label style="margin:0;display:flex;align-items:center;gap:4px;cursor:pointer;white-space:nowrap;font-size:11px;">
                <input type="checkbox" style="width:auto;" ${au.is_corresponding ? 'checked' : ''} onchange="updateAuthor(${idx}, 'is_corresponding', this.checked)"> *Koresp
            </label>
            <button type="button" class="btn btn-outline btn-xs" onclick="removeAuthorRow(${idx})" title="Hapus">✕</button>
        `;
        container.appendChild(row);
    });
    updateAffDeduplicationPreview();
}

function moveAuthorRow(idx, delta) {
    const target = idx + delta;
    if (target < 0 || target >= articleState.authors.length) return;
    capturePreActionUndoState();
    const tmp = articleState.authors[idx];
    articleState.authors[idx] = articleState.authors[target];
    articleState.authors[target] = tmp;
    renderAuthorsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function updateAuthor(idx, key, val) {
    articleState.authors[idx][key] = val;
    if (key === 'is_corresponding' && val) {
        articleState.corresponding_name = articleState.authors[idx].name || '';
        articleState.corresponding_email = articleState.authors[idx].email || '';
        document.getElementById('f_corresponding_name').value = articleState.corresponding_name;
        document.getElementById('f_corresponding_email').value = articleState.corresponding_email;
    }
    updateAffDeduplicationPreview();
    updateStudioStatusIndicators();
}

function addAuthorRow() {
    capturePreActionUndoState();
    const defaultAff = (articleState.authors[0] && articleState.authors[0].affiliation) ? articleState.authors[0].affiliation : '';
    articleState.authors.push({ name: '', affiliation: defaultAff, email: '', is_corresponding: false });
    renderAuthorsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function removeAuthorRow(idx) {
    if (articleState.authors.length <= 1) return;
    capturePreActionUndoState();
    articleState.authors.splice(idx, 1);
    renderAuthorsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function updateAffDeduplicationPreview() {
    const box = document.getElementById('affDeduplicationPreview');
    if (!box) return;
    const uniqueAffs = [];
    const authorFormatted = [];
    (articleState.authors || []).forEach(au => {
        const aff = (au.affiliation || 'Indonesia').trim() || 'Indonesia';
        let pos = uniqueAffs.indexOf(aff);
        if (pos === -1) {
            uniqueAffs.push(aff);
            pos = uniqueAffs.length - 1;
        }
        authorFormatted.push(`${escapeHtml(au.name || 'Penulis')}<sup>${pos + 1}</sup>${au.is_corresponding ? '*' : ''}`);
    });
    const affLines = uniqueAffs.map((a, i) => `<div><strong>${i + 1}.</strong> ${escapeHtml(a)}</div>`).join('');
    box.innerHTML = `<div style="margin-bottom:4px;"><strong>Pratinjau Penulis:</strong> ${authorFormatted.join(', ')}</div>${affLines}`;
}

// =========================================================================
// 5. Bidirectional Sanitized Rich-Text Conversion (<b>/<i>/<sup>/<sub>) & Paste Guard
// =========================================================================

const SYMBOL_FONT_BYTE_MAP_JS = {
    0x20: ' ', 0x22: '\u2200', 0x24: '\u2203', 0x27: '\u220B', 0x2A: '\u2217', 0x2D: '\u2212', 0x40: '\u2245',
    0x41: '\u0391', 0x42: '\u0392', 0x43: '\u03A7', 0x44: '\u0394', 0x45: '\u0395', 0x46: '\u03A6', 0x47: '\u0393',
    0x48: '\u0397', 0x49: '\u0399', 0x4A: '\u03D1', 0x4B: '\u039A', 0x4C: '\u039B', 0x4D: '\u039C', 0x4E: '\u039D',
    0x4F: '\u039F', 0x50: '\u03A0', 0x51: '\u0398', 0x52: '\u03A1', 0x53: '\u03A3', 0x54: '\u03A4', 0x55: '\u03A5',
    0x56: '\u03C2', 0x57: '\u03A9', 0x58: '\u039E', 0x59: '\u03A8', 0x5A: '\u0396', 0x5C: '\u2234', 0x5E: '\u22A5',
    0x60: '\u203E',
    0x61: '\u03B1', 0x62: '\u03B2', 0x63: '\u03C7', 0x64: '\u03B4', 0x65: '\u03B5', 0x66: '\u03C6', 0x67: '\u03B3',
    0x68: '\u03B7', 0x69: '\u03B9', 0x6A: '\u03D5', 0x6B: '\u03BA', 0x6C: '\u03BB', 0x6D: '\u03BC', 0x6E: '\u03BD',
    0x6F: '\u03BF', 0x70: '\u03C0', 0x71: '\u03B8', 0x72: '\u03C1', 0x73: '\u03C3', 0x74: '\u03C4', 0x75: '\u03C5',
    0x76: '\u03D6', 0x77: '\u03C9', 0x78: '\u03BE', 0x79: '\u03C8', 0x7A: '\u03B6', 0x7E: '\u223C',
    0xA0: '\u20AC', 0xA1: '\u03D2', 0xA2: '\u2032', 0xA3: '\u2264', 0xA4: '\u2044', 0xA5: '\u221E', 0xA6: '\u0192',
    0xAB: '\u2194', 0xAC: '\u2190', 0xAD: '\u2191', 0xAE: '\u2192', 0xAF: '\u2193', 0xB0: '\u00B0', 0xB1: '\u00B1',
    0xB2: '\u2033', 0xB3: '\u2265', 0xB4: '\u00D7', 0xB5: '\u221D', 0xB6: '\u2202', 0xB7: '\u2022', 0xB8: '\u00F7',
    0xB9: '\u2260', 0xBA: '\u2261', 0xBB: '\u2248', 0xBC: '\u2026', 0xC4: '\u2297', 0xC5: '\u2295', 0xC6: '\u2205',
    0xC7: '\u2229', 0xC8: '\u222A', 0xC9: '\u2283', 0xCA: '\u2287', 0xCB: '\u2284', 0xCC: '\u2282', 0xCD: '\u2286',
    0xCE: '\u2208', 0xCF: '\u2209', 0xD0: '\u2220', 0xD1: '\u2207', 0xD2: '\u00AE', 0xD3: '\u00A9', 0xD4: '\u2122',
    0xD5: '\u220F', 0xD6: '\u221A', 0xD7: '\u22C5', 0xD8: '\u00AC', 0xD9: '\u2227', 0xDA: '\u2228', 0xDB: '\u21D4',
    0xDC: '\u21D0', 0xDD: '\u21D1', 0xDE: '\u21D2', 0xDF: '\u21D3', 0xE5: '\u2211', 0xF2: '\u222B'
};

function sanitizeStudioSymbolTextJs(str) {
    if (typeof str !== 'string' || str === '') return '';
    return str
        .replace(/[\uF020-\uF0FF]/g, ch => {
            const byte = ch.charCodeAt(0) & 0xFF;
            if (SYMBOL_FONT_BYTE_MAP_JS[byte] !== undefined) return SYMBOL_FONT_BYTE_MAP_JS[byte];
            return (byte >= 0x20 && byte <= 0x7E) ? String.fromCharCode(byte) : '';
        })
        .replace(/[\x0B\x0C]/g, ' ')
        .replace(/[\x00-\x08\x0E-\x1F\uFFFE\uFFFF]/g, '');
}

function decodeSymbolFontTextJs(str) {
    const clean = sanitizeStudioSymbolTextJs(str);
    let out = '';
    for (let i = 0; i < clean.length; i++) {
        const cp = clean.charCodeAt(i);
        if (cp >= 0x20 && cp <= 0xFF && SYMBOL_FONT_BYTE_MAP_JS[cp] !== undefined) {
            out += SYMBOL_FONT_BYTE_MAP_JS[cp];
        } else {
            out += clean[i];
        }
    }
    return out;
}

function splitInlineStyleSegmentsJs(str) {
    if (typeof str !== 'string' || str === '') return [];
    const tokens = str.split(/(<\s*\/?\s*(?:i|em|b|strong|sup|sub)\s*>)/gi).filter(Boolean);
    let boldDepth = 0;
    let italicDepth = 0;
    const vertStack = [];
    const out = [];
    for (const tok of tokens) {
        const m = tok.match(/^<\s*(\/?)\s*(i|em|b|strong|sup|sub)\s*>$/i);
        if (m) {
            const isClose = m[1] === '/';
            const tag = m[2].toLowerCase();
            if (tag === 'b' || tag === 'strong') {
                boldDepth = isClose ? Math.max(0, boldDepth - 1) : boldDepth + 1;
            } else if (tag === 'i' || tag === 'em') {
                italicDepth = isClose ? Math.max(0, italicDepth - 1) : italicDepth + 1;
            } else if (tag === 'sup' || tag === 'sub') {
                if (isClose) {
                    const pos = vertStack.lastIndexOf(tag);
                    if (pos !== -1) vertStack.splice(pos, 1);
                } else {
                    vertStack.push(tag);
                }
            }
            continue;
        }
        const b = boldDepth > 0;
        const i = italicDepth > 0;
        const activeVert = vertStack.length > 0 ? vertStack[vertStack.length - 1] : '';
        const sup = activeVert === 'sup';
        const sub = activeVert === 'sub';
        const last = out.length > 0 ? out[out.length - 1] : null;
        if (last && last.bold === b && last.italic === i && last.sup === sup && last.sub === sub) {
            last.text += tok;
        } else {
            out.push({ text: tok, bold: b, italic: i, sup, sub });
        }
    }
    return out;
}

function stateTextToEditorHtml(str) {
    if (typeof str !== 'string' || str === '') return '';
    return splitInlineStyleSegmentsJs(sanitizeStudioSymbolTextJs(str)).map(seg => {
        let html = escapeHtml(seg.text).replace(/\r?\n/g, '<br>');
        if (seg.sub) html = '<sub>' + html + '</sub>';
        else if (seg.sup) html = '<sup>' + html + '</sup>';
        if (seg.italic) html = '<i>' + html + '</i>';
        if (seg.bold) html = '<b>' + html + '</b>';
        return html;
    }).join('');
}

function editorHtmlToStateText(rootEl, singleLine = false) {
    if (!rootEl) return '';

    const BLOCK_TAGS = new Set(['div', 'p', 'li', 'blockquote', 'section', 'article', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6']);

    function serializeNode(node, activeBold, activeItalic, activeVert, activeSymbolFont) {
        if (node.nodeType === Node.TEXT_NODE) {
            const rawTxt = (node.nodeValue || '').replace(/\u00A0/g, ' ');
            return activeSymbolFont ? decodeSymbolFontTextJs(rawTxt) : sanitizeStudioSymbolTextJs(rawTxt);
        }
        if (node.nodeType !== Node.ELEMENT_NODE) {
            return '';
        }
        const tag = node.tagName.toLowerCase();
        if (tag === 'script' || tag === 'style' || tag === 'meta' || tag === 'link') {
            return '';
        }
        if (tag === 'br') {
            // Skip Chromium's trailing sentinel <br> when it is the sole/trailing element inside an empty block
            if (!node.nextSibling && node.parentNode && BLOCK_TAGS.has(node.parentNode.tagName.toLowerCase())) {
                return '';
            }
            return '\n';
        }

        const styleAttr = (node.getAttribute('style') || '').toLowerCase();
        const fontFaceAttr = (node.getAttribute('face') || '').toLowerCase();
        const ff = (node.style && node.style.fontFamily ? String(node.style.fontFamily).toLowerCase() : '');
        const isSymbolFontNode = /(?:^|[,'"\s])symbol(?:[,'"\s;]|$)/.test(ff)
            || /font-family\s*:\s*['"]?symbol\b/.test(styleAttr)
            || (tag === 'font' && fontFaceAttr.trim() === 'symbol');
        const fw = (node.style && node.style.fontWeight ? String(node.style.fontWeight).toLowerCase() : '');
        const fs = (node.style && node.style.fontStyle ? String(node.style.fontStyle).toLowerCase() : '');
        const va = (node.style && node.style.verticalAlign ? String(node.style.verticalAlign).toLowerCase() : '');
        const isBoldNode = tag === 'b' || tag === 'strong' || /(?:bold|[6-9]00)/.test(fw) || /font-weight\s*:\s*(?:bold|[6-9]00)/.test(styleAttr);
        const isItalicNode = tag === 'i' || tag === 'em' || fs === 'italic' || /font-style\s*:\s*italic/.test(styleAttr);
        const isSupNode = tag === 'sup' || va === 'super' || /vertical-align\s*:\s*super/.test(styleAttr);
        const isSubNode = tag === 'sub' || va === 'sub' || /vertical-align\s*:\s*sub/.test(styleAttr);

        const nextB = activeBold || isBoldNode;
        const nextI = activeItalic || isItalicNode;
        const nodeVert = isSubNode ? 'sub' : (isSupNode ? 'sup' : '');
        const nextVert = nodeVert || activeVert;
        const nextSym = activeSymbolFont || isSymbolFontNode;

        let inner = '';
        const children = Array.from(node.childNodes);
        children.forEach((child, idx) => {
            const isBlk = child.nodeType === Node.ELEMENT_NODE && BLOCK_TAGS.has(child.tagName.toLowerCase());
            const chunk = serializeNode(child, nextB, nextI, nextVert, nextSym);
            if (isBlk && idx > 0 && inner !== '' && !inner.endsWith('\n')) {
                inner += '\n';
            }
            inner += chunk;
            if (isBlk && idx < children.length - 1 && chunk !== '' && !chunk.endsWith('\n')) {
                inner += '\n';
            }
        });

        if (inner === '') return '';

        let out = inner;
        if (nodeVert && nodeVert !== activeVert) {
            out = nodeVert === 'sub' ? `<sub>${out}</sub>` : `<sup>${out}</sup>`;
        }
        if (isItalicNode && !activeItalic) out = `<i>${out}</i>`;
        if (isBoldNode && !activeBold) out = `<b>${out}</b>`;
        return out;
    }

    let raw = '';
    const topChildren = Array.from(rootEl.childNodes);
    topChildren.forEach((ch, idx) => {
        const isBlk = ch.nodeType === Node.ELEMENT_NODE && BLOCK_TAGS.has(ch.tagName.toLowerCase());
        if (isBlk && idx > 0 && raw !== '' && !raw.endsWith('\n')) {
            raw += '\n';
        }
        raw += serializeNode(ch, false, false, '', false);
    });

    raw = sanitizeStudioSymbolTextJs(raw)
        .replace(/<\/b>(\s*)<b>/g, '$1')
        .replace(/<\/i>(\s*)<i>/g, '$1')
        .replace(/<\/sup><sup>/g, '')
        .replace(/<\/sub><sub>/g, '')
        .replace(/<(b|i|sup|sub)>\s*<\/\1>/g, '');

    if (singleLine) {
        return normalizeParagraphSpacingJs(raw);
    }
    return raw.replace(/\r\n/g, '\n').replace(/\n+$/g, '');
}

function normalizeEditableBlockDomSpaces(editorEl, singleLine = false) {
    if (!editorEl) return '';
    const extracted = editorHtmlToStateText(editorEl, singleLine);
    const cleaned = normalizeParagraphSpacingJs(extracted);
    if (cleaned !== extracted) {
        editorEl.innerHTML = stateTextToEditorHtml(cleaned);
    }
    return cleaned;
}

function handleRichEditorPaste(ev) {
    const editorEl = ev.currentTarget;
    if (!editorEl) return;
    ev.preventDefault();

    const dt = ev.clipboardData || window.clipboardData;
    let cleanText = '';
    if (dt) {
        const htmlRaw = dt.getData('text/html') || '';
        const plainRaw = dt.getData('text/plain') || '';
        const hasWordMathComment = /msEquation|m:oMath/i.test(htmlRaw);
        if (htmlRaw && !hasWordMathComment) {
            const parsedDoc = new DOMParser().parseFromString(htmlRaw, 'text/html');
            cleanText = editorHtmlToStateText(parsedDoc.body, editorEl.dataset.singleLine === '1');
            if (!cleanText.trim() && plainRaw.trim()) {
                cleanText = plainRaw;
            }
        } else {
            cleanText = plainRaw;
        }
    }
    cleanText = sanitizeStudioSymbolTextJs(cleanText)
        .replace(/[\u00A0\u1680\u2000-\u200B\u202F\u205F\u3000]+/g, ' ')
        .replace(/[ \t]{2,}/g, ' ')
        .trim();

    if (!cleanText) return;
    const htmlToInsert = stateTextToEditorHtml(cleanText);

    const sel = window.getSelection();
    if (sel && sel.rangeCount > 0) {
        const range = sel.getRangeAt(0);
        range.deleteContents();
        const tmp = document.createElement('div');
        tmp.innerHTML = htmlToInsert;
        const frag = document.createDocumentFragment();
        let lastNode = null;
        while (tmp.firstChild) {
            lastNode = tmp.firstChild;
            frag.appendChild(lastNode);
        }
        range.insertNode(frag);
        if (lastNode) {
            const afterRange = document.createRange();
            afterRange.setStartAfter(lastNode);
            afterRange.collapse(true);
            sel.removeAllRanges();
            sel.addRange(afterRange);
        }
    } else {
        editorEl.insertAdjacentHTML('beforeend', htmlToInsert);
    }

    syncRichEditorStateFromDom(editorEl);
}

function syncRichEditorStateFromDom(editorEl, skipUndoSchedule = false) {
    if (!editorEl) return;
    const secKey = editorEl.dataset.secKey;
    const bIdx = parseInt(editorEl.dataset.bIdx || '-1', 10);
    if (!secKey || bIdx < 0 || !articleState.sections[secKey] || !articleState.sections[secKey][bIdx]) return;
    const blk = articleState.sections[secKey][bIdx];
    const isSingle = editorEl.dataset.singleLine === '1';
    const val = editorHtmlToStateText(editorEl, isSingle);
    const richTarget = editorEl.dataset.richTarget || '';

    if (richTarget === 'caption') {
        blk.caption = val;
    } else if (richTarget === 'footnote') {
        blk.footnote = val;
    } else if (richTarget === 'table-cell') {
        const rIdx = parseInt(editorEl.dataset.rowIdx || '-1', 10);
        const cIdx = parseInt(editorEl.dataset.colIdx || '-1', 10);
        if (blk.rows && blk.rows[rIdx] && blk.rows[rIdx][cIdx]) {
            blk.rows[rIdx][cIdx].text = val;
        }
    } else {
        blk.text = val;
    }
    markArticleHistoryDirty(skipUndoSchedule);
}

// =========================================================================
// 6. Floating Popover & Keyboard Shortcuts (Bold / Italic / Sup / Sub / Clear / Split / Merge)
// =========================================================================

function hideTextFormatPopover() {
    const pop = document.getElementById('kisiTextFormatPopover');
    if (pop) pop.classList.remove('is-open');
}

function updatePopoverButtonHighlights() {
    const btnB = document.getElementById('fmtBtnBold');
    const btnI = document.getElementById('fmtBtnItalic');
    const btnBI = document.getElementById('fmtBtnBoldItalic');
    const btnSup = document.getElementById('fmtBtnSup');
    const btnSub = document.getElementById('fmtBtnSub');
    let isB = false;
    let isI = false;
    let isSup = false;
    let isSub = false;
    try {
        isB = document.queryCommandState('bold');
        isI = document.queryCommandState('italic');
        isSup = document.queryCommandState('superscript');
        isSub = document.queryCommandState('subscript');
    } catch (_e) {}
    if (btnB) btnB.classList.toggle('is-active', isB && !isI);
    if (btnI) btnI.classList.toggle('is-active', isI && !isB);
    if (btnBI) btnBI.classList.toggle('is-active', isB && isI);
    if (btnSup) btnSup.classList.toggle('is-active', isSup);
    if (btnSub) btnSub.classList.toggle('is-active', isSub);
}

function captureCurrentRichSelection() {
    const sel = window.getSelection();
    if (!sel || sel.rangeCount === 0) return null;
    const range = sel.getRangeAt(0);
    const host = range.commonAncestorContainer && range.commonAncestorContainer.nodeType === Node.ELEMENT_NODE
        ? range.commonAncestorContainer.closest('[data-rich-editor="1"]')
        : (range.commonAncestorContainer && range.commonAncestorContainer.parentElement
            ? range.commonAncestorContainer.parentElement.closest('[data-rich-editor="1"]')
            : null);
    if (!host) return null;
    activeRichEditor = host;
    activeSavedRange = range.cloneRange();
    return { editor: host, range, selection: sel };
}

function showTextFormatPopoverForRichSelection() {
    const cap = captureCurrentRichSelection();
    if (!cap || cap.range.collapsed) {
        hideTextFormatPopover();
        return;
    }
    const pop = document.getElementById('kisiTextFormatPopover');
    if (!pop) return;

    updatePopoverButtonHighlights();
    pop.classList.add('is-open');

    const selRect = cap.range.getBoundingClientRect();
    const popRect = pop.getBoundingClientRect();
    const anchorRect = (selRect && selRect.width > 0) ? selRect : cap.editor.getBoundingClientRect();

    let posX = anchorRect.left + anchorRect.width / 2 - popRect.width / 2;
    let posY = anchorRect.top - popRect.height - 10;
    if (posY < 10) posY = anchorRect.bottom + 10;
    posX = Math.max(10, Math.min(window.innerWidth - popRect.width - 10, posX));
    posY = Math.max(10, Math.min(window.innerHeight - popRect.height - 10, posY));

    pop.style.left = `${Math.round(posX)}px`;
    pop.style.top = `${Math.round(posY)}px`;
}

function applySelectionTypography(mode) {
    let targetEditor = activeRichEditor;
    const sel = window.getSelection();
    if (!targetEditor && sel && sel.rangeCount > 0) {
        const cap = captureCurrentRichSelection();
        if (cap) targetEditor = cap.editor;
    }
    if (!targetEditor) {
        showToast('Sorot kata atau teks di dalam blok, caption, sel tabel, atau catatan kaki terlebih dahulu.', 'info');
        return;
    }

    capturePreActionUndoState();
    targetEditor.focus();
    if (activeSavedRange && sel) {
        sel.removeAllRanges();
        sel.addRange(activeSavedRange);
    }

    if (mode === 'bold') {
        document.execCommand('bold', false, null);
    } else if (mode === 'italic') {
        document.execCommand('italic', false, null);
    } else if (mode === 'bolditalic') {
        const isB = document.queryCommandState('bold');
        const isI = document.queryCommandState('italic');
        if (isB && isI) {
            document.execCommand('bold', false, null);
            document.execCommand('italic', false, null);
        } else {
            if (!isB) document.execCommand('bold', false, null);
            if (!isI) document.execCommand('italic', false, null);
        }
    } else if (mode === 'superscript') {
        if (document.queryCommandState('subscript')) document.execCommand('subscript', false, null);
        document.execCommand('superscript', false, null);
    } else if (mode === 'subscript') {
        if (document.queryCommandState('superscript')) document.execCommand('superscript', false, null);
        document.execCommand('subscript', false, null);
    } else if (mode === 'clear') {
        document.execCommand('removeFormat', false, null);
        if (document.queryCommandState('bold')) document.execCommand('bold', false, null);
        if (document.queryCommandState('italic')) document.execCommand('italic', false, null);
        if (document.queryCommandState('superscript')) document.execCommand('superscript', false, null);
        if (document.queryCommandState('subscript')) document.execCommand('subscript', false, null);
    }

    captureCurrentRichSelection();
    updatePopoverButtonHighlights();
    syncRichEditorStateFromDom(targetEditor, true);
    commitCurrentUndoSnapshot();
}

function setCaretOffsetInRichEditor(editorEl, targetOffset) {
    if (!editorEl) return;
    editorEl.focus();
    const sel = window.getSelection();
    if (!sel) return;
    const range = document.createRange();

    let remaining = Math.max(0, targetOffset);
    let placed = false;

    function walk(node) {
        if (placed) return;
        if (node.nodeType === Node.TEXT_NODE) {
            const len = (node.nodeValue || '').length;
            if (remaining <= len) {
                range.setStart(node, remaining);
                range.collapse(true);
                placed = true;
                return;
            }
            remaining -= len;
            return;
        }
        if (node.nodeType === Node.ELEMENT_NODE) {
            if (node.tagName === 'BR') {
                if (remaining === 0) {
                    range.setStartBefore(node);
                    range.collapse(true);
                    placed = true;
                    return;
                }
                remaining = Math.max(0, remaining - 1);
                return;
            }
            for (const ch of Array.from(node.childNodes)) {
                walk(ch);
                if (placed) return;
            }
        }
    }

    walk(editorEl);
    if (!placed) {
        range.selectNodeContents(editorEl);
        range.collapse(false);
    }
    sel.removeAllRanges();
    sel.addRange(range);
}

function isCaretAtStartOfRichEditor(editorEl) {
    const sel = window.getSelection();
    if (!sel || sel.rangeCount === 0 || !sel.isCollapsed) return false;
    const r = sel.getRangeAt(0);
    if (!editorEl.contains(r.startContainer)) return false;
    const beforeRange = document.createRange();
    beforeRange.setStart(editorEl, 0);
    beforeRange.setEnd(r.startContainer, r.startOffset);
    const holder = document.createElement('div');
    holder.appendChild(beforeRange.cloneContents());
    return holder.textContent === '' && holder.querySelectorAll('br').length === 0;
}

function splitParagraphAtCaret(editorEl) {
    const secKey = editorEl.dataset.secKey;
    const bIdx = parseInt(editorEl.dataset.bIdx || '-1', 10);
    const blocks = secKey && articleState.sections ? articleState.sections[secKey] : null;
    if (!blocks || bIdx < 0 || !blocks[bIdx]) return;

    const sel = window.getSelection();
    if (!sel || sel.rangeCount === 0) return;
    const curRange = sel.getRangeAt(0);

    capturePreActionUndoState();

    const beforeRange = document.createRange();
    beforeRange.setStart(editorEl, 0);
    beforeRange.setEnd(curRange.startContainer, curRange.startOffset);

    const afterRange = document.createRange();
    afterRange.setStart(curRange.endContainer, curRange.endOffset);
    afterRange.setEnd(editorEl, editorEl.childNodes.length);

    const beforeDiv = document.createElement('div');
    beforeDiv.appendChild(beforeRange.cloneContents());
    const afterDiv = document.createElement('div');
    afterDiv.appendChild(afterRange.cloneContents());

    blocks[bIdx].text = editorHtmlToStateText(beforeDiv, false);
    const newAfterText = editorHtmlToStateText(afterDiv, false);

    blocks.splice(bIdx + 1, 0, { type: 'paragraph', text: newAfterText });
    hideTextFormatPopover();
    renderBodySectionsEditor({ sec: secKey, idx: bIdx + 1, focusCaretOffset: 0 });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function mergeParagraphUp(secKey, bIdx) {
    const blocks = articleState.sections && articleState.sections[secKey];
    if (!blocks || bIdx <= 0) return;
    const prev = blocks[bIdx - 1];
    const cur = blocks[bIdx];
    if (!prev || !cur || prev.type !== 'paragraph') return;

    capturePreActionUndoState();

    const prevPlainLen = (() => {
        const tmp = document.createElement('div');
        tmp.innerHTML = stateTextToEditorHtml(prev.text || '');
        return (tmp.textContent || '').length;
    })();

    const left = String(prev.text || '').replace(/\s+$/, '');
    const right = String(cur.text || '').replace(/^\s+/, '');
    const needsSpace = left !== '' && right !== '' && !/[\n]$/.test(left);
    prev.text = left + (needsSpace ? ' ' : '') + right;
    const joinOffset = prevPlainLen + (needsSpace ? 1 : 0);

    blocks.splice(bIdx, 1);
    hideTextFormatPopover();
    renderBodySectionsEditor({ sec: secKey, idx: bIdx - 1, focusCaretOffset: joinOffset });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function handleRichEditorKeydown(ev) {
    const editorEl = ev.currentTarget;
    if (!editorEl) return;
    const secKey = editorEl.dataset.secKey;
    const bIdx = parseInt(editorEl.dataset.bIdx || '-1', 10);
    const isSingle = editorEl.dataset.singleLine === '1';
    const richTarget = editorEl.dataset.richTarget || '';

    if ((ev.ctrlKey || ev.metaKey) && !ev.altKey) {
        const k = String(ev.key || '').toLowerCase();
        const code = String(ev.code || '');
        if (k === 'b') {
            ev.preventDefault();
            captureCurrentRichSelection();
            applySelectionTypography('bold');
            return;
        }
        if (k === 'i') {
            ev.preventDefault();
            captureCurrentRichSelection();
            applySelectionTypography('italic');
            return;
        }
        if (k === '.' || code === 'Period') {
            ev.preventDefault();
            captureCurrentRichSelection();
            applySelectionTypography('superscript');
            return;
        }
        if (k === ',' || code === 'Comma') {
            ev.preventDefault();
            captureCurrentRichSelection();
            applySelectionTypography('subscript');
            return;
        }
        if (k === '\\') {
            ev.preventDefault();
            captureCurrentRichSelection();
            applySelectionTypography('clear');
            return;
        }
    }

    if (richTarget === 'table-cell') {
        return;
    }

    if (ev.key === 'Enter' && !ev.shiftKey) {
        if (richTarget === 'footnote') {
            return;
        }
        ev.preventDefault();
        if (richTarget === 'caption') {
            editorEl.blur();
        } else if (isSingle) {
            insertSectionBlockAfter(secKey, bIdx, 'paragraph');
        } else {
            splitParagraphAtCaret(editorEl);
        }
        return;
    }

    if (!richTarget && ev.key === 'Backspace' && !isSingle && bIdx > 0 && isCaretAtStartOfRichEditor(editorEl)) {
        const blocks = articleState.sections[secKey] || [];
        if (blocks[bIdx - 1] && blocks[bIdx - 1].type === 'paragraph') {
            ev.preventDefault();
            mergeParagraphUp(secKey, bIdx);
        }
    }
}

// =========================================================================
// 7. Body Sections Renderer, Outline Tree, Insert Below, Collapse & Drag
// =========================================================================

function getActiveSectionKeys() {
    if (!articleState.sections) articleState.sections = {};
    const noAbs = isNoAbstractType(articleState.article_type);
    const hasCombinedResDisc = !noAbs && hasCombinedResultsDiscussionType(articleState.article_type);
    return SECTION_KEYS.filter(secKey => {
        const blocks = Array.isArray(articleState.sections[secKey]) ? articleState.sections[secKey] : [];
        if (noAbs) {
            if (secKey === 'badan_artikel') return true;
            return showOptionalImradForNoAbs || blocks.length > 0;
        }
        if (hasCombinedResDisc && secKey === 'pembahasan') {
            return blocks.length > 0;
        }
        return secKey !== 'badan_artikel' || blocks.length > 0;
    });
}

function renderLeftDocumentOutline() {
    const host = document.getElementById('leftDocumentOutline');
    if (!host) return;
    host.innerHTML = '';

    const activeKeys = getActiveSectionKeys();
    let tableCounter = 0;
    let figureCounter = 0;

    activeKeys.forEach(secKey => {
        const blocks = Array.isArray(articleState.sections && articleState.sections[secKey]) ? articleState.sections[secKey] : [];
        const secBtn = document.createElement('button');
        secBtn.type = 'button';
        secBtn.className = 'outline-sec-btn';
        secBtn.innerHTML = `<span>${escapeHtml(getMoveOptionSectionLabel(secKey))}</span><span class="word-badge">${blocks.length}</span>`;
        secBtn.onclick = () => scrollToSectionHeading(secKey);
        host.appendChild(secBtn);

        const chipsWrap = document.createElement('div');
        chipsWrap.className = 'outline-sub-list';
        let hasChips = false;
        blocks.forEach((blk, bIdx) => {
            if (!blk || typeof blk !== 'object') return;
            if (blk.type === 'table') {
                tableCounter++;
                hasChips = true;
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'outline-chip';
                chip.textContent = (blk.is_cover ? '🌟 ' : '📊 ') + 'Tabel ' + tableCounter;
                chip.onclick = () => scrollToBodyBlock(secKey, bIdx);
                chipsWrap.appendChild(chip);
            } else if (blk.type === 'image') {
                figureCounter++;
                hasChips = true;
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'outline-chip';
                chip.textContent = (blk.is_cover ? '🌟 ' : '🖼️ ') + 'Gambar ' + figureCounter;
                chip.onclick = () => scrollToBodyBlock(secKey, bIdx);
                chipsWrap.appendChild(chip);
            }
        });
        if (hasChips) host.appendChild(chipsWrap);
    });
}

function scrollToSectionHeading(secKey) {
    switchStudioView('view-body');
    setTimeout(() => {
        const secEl = document.querySelector(`.section-card[data-sec-key="${secKey}"]`);
        if (secEl) secEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, 30);
}

function scrollToBodyBlock(secKey, bIdx) {
    switchStudioView('view-body');
    setTimeout(() => {
        const itemEl = document.querySelector(`.block-item[data-sec-key="${secKey}"][data-b-idx="${bIdx}"]`);
        if (!itemEl) return;
        itemEl.classList.remove('is-collapsed');
        const blk = articleState.sections && articleState.sections[secKey] && articleState.sections[secKey][bIdx];
        if (blk) blk._ui_collapsed = false;
        itemEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
        itemEl.classList.remove('block-flash');
        void itemEl.offsetWidth;
        itemEl.classList.add('block-flash');
    }, 35);
}

function buildInsertBelowHtml(secKey, bIdx) {
    return `
        <div class="block-insert-below">
            <span style="font-size:10.5px;color:var(--kisi-muted);font-weight:600;">Sisipkan di bawah:</span>
            <button type="button" class="btn btn-outline btn-xs" onclick="insertSectionBlockAfter('${secKey}', ${bIdx}, 'paragraph')">+ Paragraf</button>
            <button type="button" class="btn btn-outline btn-xs" onclick="insertSectionBlockAfter('${secKey}', ${bIdx}, 'subheading')">+ Sub-Judul L2</button>
            <button type="button" class="btn btn-outline btn-xs" onclick="insertSectionBlockAfter('${secKey}', ${bIdx}, 'subheading_l3')">+ Sub-Sub L3</button>
            <button type="button" class="btn btn-outline btn-xs" onclick="insertSectionBlockAfter('${secKey}', ${bIdx}, 'image')">+ Gambar</button>
            <button type="button" class="btn btn-teal btn-xs" onclick="insertSectionBlockAfter('${secKey}', ${bIdx}, 'table')">+ Tabel</button>
        </div>
    `;
}

function createEmptyBlockTemplate(type) {
    if (type === 'table') {
        const nextNum = countAllTables() + 1;
        return {
            type: 'table',
            caption: `Tabel ${nextNum}. Karakteristik Responden`,
            footnote: 'Keterangan: n, frekuensi; %, persentase.',
            col_alignments: ['left', 'center', 'center'],
            rows: [
                [
                    { text: 'Karakteristik', colspan: 1, rowspan: 1, vmerge: '', header: true, align: 'left', row_type: 'header' },
                    { text: 'Frekuensi (n)', colspan: 1, rowspan: 1, vmerge: '', header: true, align: 'center', row_type: 'header' },
                    { text: 'Persentase (%)', colspan: 1, rowspan: 1, vmerge: '', header: true, align: 'center', row_type: 'header' }
                ],
                [
                    { text: 'Kelompok Umur (tahun)', colspan: 3, rowspan: 1, vmerge: '', header: false, align: 'left', row_type: 'group' }
                ],
                [
                    { text: '20–30', colspan: 1, rowspan: 1, vmerge: '', header: false, align: 'left', row_type: 'subitem' },
                    { text: '0', colspan: 1, rowspan: 1, vmerge: '', header: false, align: 'center', row_type: 'subitem' },
                    { text: '0,0', colspan: 1, rowspan: 1, vmerge: '', header: false, align: 'center', row_type: 'subitem' }
                ],
                [
                    { text: 'Total', colspan: 1, rowspan: 1, vmerge: '', header: false, align: 'left', row_type: 'total' },
                    { text: '0', colspan: 1, rowspan: 1, vmerge: '', header: false, align: 'center', row_type: 'total' },
                    { text: '100,0', colspan: 1, rowspan: 1, vmerge: '', header: false, align: 'center', row_type: 'total' }
                ]
            ]
        };
    }
    if (type === 'image') {
        return {
            type: 'image', data: '', src: '', caption: `Gambar ${countAllFigures() + 1}. `, alt: '',
            width: 0, height: 0, data2: '', src2: '', alt2: '', width2: 0, height2: 0, media_key2: ''
        };
    }
    return { type: type || 'paragraph', text: '' };
}

function addSectionBlock(secKey, type) {
    capturePreActionUndoState();
    if (!articleState.sections[secKey]) articleState.sections[secKey] = [];
    articleState.sections[secKey].push(createEmptyBlockTemplate(type));
    const idx = articleState.sections[secKey].length - 1;
    renderBodySectionsEditor({ sec: secKey, idx, focusCaretOffset: (type === 'paragraph' || type === 'subheading' || type === 'subheading_l3') ? 0 : null });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function insertSectionBlockAfter(secKey, bIdx, type) {
    capturePreActionUndoState();
    if (!articleState.sections[secKey]) articleState.sections[secKey] = [];
    const insertAt = Math.min(articleState.sections[secKey].length, Math.max(0, bIdx + 1));
    articleState.sections[secKey].splice(insertAt, 0, createEmptyBlockTemplate(type));
    renderBodySectionsEditor({ sec: secKey, idx: insertAt, focusCaretOffset: (type === 'paragraph' || type === 'subheading' || type === 'subheading_l3') ? 0 : null });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function toggleBlockCollapsed(secKey, bIdx) {
    const blk = articleState.sections && articleState.sections[secKey] && articleState.sections[secKey][bIdx];
    if (!blk) return;
    blk._ui_collapsed = !blk._ui_collapsed;
    const item = document.querySelector(`.block-item[data-sec-key="${secKey}"][data-b-idx="${bIdx}"]`);
    if (item) {
        item.classList.toggle('is-collapsed', !!blk._ui_collapsed);
        const btn = item.querySelector('.btn-collapse-block');
        if (btn) btn.textContent = blk._ui_collapsed ? '▸' : '▾';
    }
}

function renderBodySectionsEditor(flashTarget = null) {
    const container = document.getElementById('bodySectionsContainer');
    if (!container) return;
    container.innerHTML = '';
    if (!articleState.sections) articleState.sections = {};

    const noAbs = isNoAbstractType(articleState.article_type);
    const hasCombinedResDisc = !noAbs && hasCombinedResultsDiscussionType(articleState.article_type);
    const imradKeys = ['pendahuluan', 'metode', 'hasil', 'pembahasan', 'kesimpulan_saran'];
    const hasAnyImradBlocks = imradKeys.some(k => Array.isArray(articleState.sections[k]) && articleState.sections[k].length > 0);
    const hasPembBlocks = Array.isArray(articleState.sections.pembahasan) && articleState.sections.pembahasan.length > 0;

    const btnMerge = document.getElementById('btnMergeImradToBody');
    const btnMergePemb = document.getElementById('btnMergePembahasanToHasil');
    const btnToggleOpt = document.getElementById('btnToggleOptionalImrad');
    if (btnMerge) btnMerge.style.display = (noAbs && hasAnyImradBlocks) ? 'inline-flex' : 'none';
    if (btnMergePemb) btnMergePemb.style.display = (hasCombinedResDisc && hasPembBlocks) ? 'inline-flex' : 'none';
    if (btnToggleOpt) {
        btnToggleOpt.style.display = noAbs ? 'inline-flex' : 'none';
        btnToggleOpt.textContent = showOptionalImradForNoAbs ? '➖ Sembunyikan IMRaD' : '➕ Bab IMRaD Opsional';
    }

    const activeSectionKeys = getActiveSectionKeys();

    activeSectionKeys.forEach((secKey, secPos) => {
        if (!Array.isArray(articleState.sections[secKey])) articleState.sections[secKey] = [];
        const blocks = articleState.sections[secKey];

        const secCard = document.createElement('div');
        secCard.className = 'section-card';
        secCard.dataset.secKey = secKey;

        secCard.addEventListener('dragover', ev => {
            if (!dragBlockState.srcSec) return;
            ev.preventDefault();
            secCard.classList.add('section-drag-over');
        });
        secCard.addEventListener('dragleave', ev => {
            if (!secCard.contains(ev.relatedTarget)) secCard.classList.remove('section-drag-over');
        });
        secCard.addEventListener('drop', ev => {
            if (!dragBlockState.srcSec) return;
            ev.preventDefault();
            secCard.classList.remove('section-drag-over');
            performBlockRelocation(dragBlockState.srcSec, dragBlockState.srcIdx, secKey, articleState.sections[secKey].length);
        });

        secCard.innerHTML = `
            <div class="section-card-header">
                <h3>${escapeHtml(getSectionHeadingLabel(secKey))} <span class="word-badge">${blocks.length} blok</span></h3>
                <div style="display:flex;gap:5px;flex-wrap:wrap;">
                    <button type="button" class="btn btn-outline btn-xs" onclick="addSectionBlock('${secKey}', 'paragraph')">+ Paragraf</button>
                    <button type="button" class="btn btn-outline btn-xs" onclick="addSectionBlock('${secKey}', 'subheading')">+ Sub-Judul L2</button>
                    <button type="button" class="btn btn-outline btn-xs" onclick="addSectionBlock('${secKey}', 'subheading_l3')">+ Sub-Sub L3</button>
                    <button type="button" class="btn btn-outline btn-xs" onclick="addSectionBlock('${secKey}', 'image')">+ Gambar</button>
                    <button type="button" class="btn btn-teal btn-xs" onclick="addSectionBlock('${secKey}', 'table')">+ Tabel</button>
                </div>
            </div>
        `;

        const blocksContainer = document.createElement('div');
        if (blocks.length === 0) {
            const emptyDrop = document.createElement('div');
            emptyDrop.className = 'section-dropzone-empty';
            emptyDrop.textContent = 'Belum ada blok di bab ini. Klik "+ Paragraf" atau seret blok ke sini.';
            blocksContainer.appendChild(emptyDrop);
        }

        blocks.forEach((blk, bIdx) => {
            if (typeof blk === 'string') {
                blk = { type: 'paragraph', text: blk };
                articleState.sections[secKey][bIdx] = blk;
            }
            const isCoverBlock = !!blk.is_cover && (blk.type === 'table' || blk.type === 'image');
            const isCollapsed = !!blk._ui_collapsed && (blk.type === 'table' || blk.type === 'image');
            const shouldFlash = flashTarget && flashTarget.sec === secKey && flashTarget.idx === bIdx;

            const item = document.createElement('div');
            item.className = 'block-item'
                + (isCoverBlock ? ' is-cover-active' : '')
                + (isCollapsed ? ' is-collapsed' : '')
                + (shouldFlash ? ' block-flash' : '');
            item.dataset.secKey = secKey;
            item.dataset.bIdx = String(bIdx);
            item.dataset.bType = blk.type || 'paragraph';

            const canMoveUp = !(secPos === 0 && bIdx === 0);
            const canMoveDown = !(secPos === activeSectionKeys.length - 1 && bIdx === blocks.length - 1);
            const canMergeUp = (blk.type === 'paragraph' || !blk.type) && bIdx > 0 && blocks[bIdx - 1] && (blocks[bIdx - 1].type === 'paragraph' || !blocks[bIdx - 1].type);

            const moveSecOptions = activeSectionKeys.map(k =>
                `<option value="${k}" ${k === secKey ? 'selected' : ''}>Bab: ${escapeHtml(getMoveOptionSectionLabel(k))}</option>`
            ).join('');

            const isTextBlock = (blk.type !== 'table' && blk.type !== 'image');
            const levelSelectHtml = isTextBlock ? `
                <select class="block-select-mini" title="Level Blok" onchange="changeBlockLevel('${secKey}', ${bIdx}, this.value)">
                    <option value="paragraph" ${(blk.type === 'paragraph' || !blk.type) ? 'selected' : ''}>Paragraf</option>
                    <option value="subheading" ${blk.type === 'subheading' ? 'selected' : ''}>Sub-Judul L2</option>
                    <option value="subheading_l3" ${blk.type === 'subheading_l3' ? 'selected' : ''}>Sub-Sub L3</option>
                </select>
            ` : '';

            const badgeText = blk.type === 'table'
                ? ('📊 TABEL' + (isCoverBlock ? ' · 🌟 COVER OJS' : ''))
                : (blk.type === 'image'
                    ? ('🖼️ GAMBAR' + (isCoverBlock ? ` · 🌟 COVER OJS${(blk.cover_slot || 1) === 2 ? ' (2)' : ''}` : ''))
                    : (blk.type === 'subheading' ? '🔖 SUB-JUDUL L2' : (blk.type === 'subheading_l3' ? '🏷️ SUB-SUB L3' : '¶ PARAGRAF')));

            const collapseBtnHtml = (blk.type === 'table' || blk.type === 'image')
                ? `<button type="button" class="btn btn-outline btn-xs btn-collapse-block" onclick="toggleBlockCollapsed('${secKey}', ${bIdx})" title="Lipat / Buka Blok">${isCollapsed ? '▸' : '▾'}</button>`
                : '';

            const mergeBtnHtml = canMergeUp
                ? `<button type="button" class="btn btn-outline btn-xs" onclick="mergeParagraphUp('${secKey}', ${bIdx})" title="Gabungkan paragraf ini dengan paragraf di atasnya">⤴ Gabung</button>`
                : '';

            const blockHeaderHtml = `
                <div class="block-item-header">
                    <div class="block-header-left">
                        <span class="block-drag-handle" title="Seret untuk pindah posisi" onmousedown="armBlockDrag(this)">⋮⋮</span>
                        ${collapseBtnHtml}
                        <span>${badgeText}</span>
                    </div>
                    <div class="block-header-controls">
                        ${mergeBtnHtml}
                        ${levelSelectHtml}
                        <select class="block-select-mini" onchange="moveBlockToSection('${secKey}', ${bIdx}, this.value)">${moveSecOptions}</select>
                        <button type="button" class="btn btn-outline btn-xs" onclick="moveBlockVertical('${secKey}', ${bIdx}, -1)" ${!canMoveUp ? 'disabled' : ''}>▲</button>
                        <button type="button" class="btn btn-outline btn-xs" onclick="moveBlockVertical('${secKey}', ${bIdx}, 1)" ${!canMoveDown ? 'disabled' : ''}>▼</button>
                        <button type="button" class="btn btn-outline btn-xs" onclick="removeSectionBlock('${secKey}', ${bIdx})" title="Hapus blok">✕</button>
                    </div>
                </div>
            `;

            if (blk.type === 'table') {
                const rowCount = Array.isArray(blk.rows) ? blk.rows.length : 0;
                item.innerHTML = blockHeaderHtml + `
                    <div class="block-collapsed-summary">${escapeHtml(blk.caption || 'Tabel')} · ${rowCount} baris</div>
                    <div class="block-collapsible-body">
                        <div class="field-group" style="margin-bottom:8px;">
                            <label>Judul Tabel (Caption — dukung B/I/Sup/Sub)</label>
                            <div class="kisi-rich-editor kisi-rich-caption" contenteditable="true" data-rich-editor="1" data-rich-target="caption" data-sec-key="${secKey}" data-b-idx="${bIdx}" data-single-line="1" data-placeholder="Tabel 1. ...">${stateTextToEditorHtml(blk.caption || '')}</div>
                        </div>
                        ${renderTablePreviewHtml(secKey, bIdx, blk)}
                        <div class="field-group" style="margin-top:8px;margin-bottom:0;">
                            <label>Catatan Kaki Tabel (Footnote — dukung B/I/Sup/Sub)</label>
                            <div class="kisi-rich-editor kisi-rich-footnote" contenteditable="true" data-rich-editor="1" data-rich-target="footnote" data-sec-key="${secKey}" data-b-idx="${bIdx}" data-single-line="0" data-placeholder="Keterangan: n, frekuensi; χ², Chi-square...">${stateTextToEditorHtml(blk.footnote || '')}</div>
                        </div>
                    </div>
                    ${buildInsertBelowHtml(secKey, bIdx)}
                `;
            } else if (blk.type === 'image') {
                const imgSrc = blk.data || blk.src || '';
                const imgSrc2 = blk.data2 || blk.src2 || '';
                const imgPreview = imgSrc
                    ? `<img src="${escapeHtml(imgSrc)}" alt="${escapeHtml(blk.alt || blk.caption || 'Gambar')}" style="max-width:100%;max-height:240px;display:block;margin:0 auto 8px;border:1px solid var(--kisi-border);border-radius:6px;">`
                    : '<div style="padding:14px;text-align:center;color:var(--kisi-muted);border:1px dashed var(--kisi-border-strong);border-radius:6px;margin-bottom:8px;">Belum ada gambar dipilih.</div>';
                const imgPreview2 = imgSrc2
                    ? `<img src="${escapeHtml(imgSrc2)}" alt="${escapeHtml(blk.alt2 || blk.caption || 'Gambar 2')}" style="max-width:100%;max-height:200px;display:block;margin:0 auto 8px;border:1px solid var(--kisi-border);border-radius:6px;">`
                    : '';
                const isSlot1Cover = isCoverBlock && parseInt(blk.cover_slot || 1, 10) !== 2;
                const isSlot2Cover = isCoverBlock && parseInt(blk.cover_slot || 1, 10) === 2;
                item.innerHTML = blockHeaderHtml + `
                    <div class="block-collapsed-summary">${escapeHtml(blk.caption || 'Gambar')} (${blk.width || 0}×${blk.height || 0})</div>
                    <div class="block-collapsible-body">
                        ${imgPreview}
                        <div class="row-2">
                            <div class="field-group">
                                <label>Gambar 1 (PNG/JPG/TIFF)</label>
                                <input type="file" accept="image/png,image/jpeg,image/gif,image/bmp,image/tiff" onchange="setBlockImageFromFile('${secKey}', ${bIdx}, this, 1)">
                                ${imgSrc ? `<div style="margin-top:6px;display:flex;gap:5px;flex-wrap:wrap;">
                                    <button type="button" class="btn ${isSlot1Cover ? 'btn-teal' : 'btn-outline'} btn-xs" onclick="toggleBlockCoverSelection('${secKey}', ${bIdx}, 1)">${isSlot1Cover ? '✅ Cover OJS (Batal)' : '🖼️ Jadikan Cover'}</button>
                                    <button type="button" class="btn btn-outline btn-xs" onclick="clearBlockImage('${secKey}', ${bIdx}, 1)">🗑️ Hapus</button>
                                </div>` : ''}
                            </div>
                            <div class="field-group">
                                <label>Gambar 2 (Opsional 1 Caption)</label>
                                ${imgPreview2}
                                <input type="file" accept="image/png,image/jpeg,image/gif,image/bmp,image/tiff" onchange="setBlockImageFromFile('${secKey}', ${bIdx}, this, 2)">
                                ${imgSrc2 ? `<div style="margin-top:6px;display:flex;gap:5px;flex-wrap:wrap;">
                                    <button type="button" class="btn ${isSlot2Cover ? 'btn-teal' : 'btn-outline'} btn-xs" onclick="toggleBlockCoverSelection('${secKey}', ${bIdx}, 2)">${isSlot2Cover ? '✅ Cover Gambar 2' : '🖼️ Cover Gambar 2'}</button>
                                    <button type="button" class="btn btn-outline btn-xs" onclick="clearBlockImage('${secKey}', ${bIdx}, 2)">🗑️ Hapus 2</button>
                                </div>` : ''}
                            </div>
                        </div>
                        <div class="row-2">
                            <div class="field-group" style="margin-bottom:0;">
                                <label>Judul Gambar (Caption — dukung B/I/Sup/Sub)</label>
                                <div class="kisi-rich-editor kisi-rich-caption" contenteditable="true" data-rich-editor="1" data-rich-target="caption" data-sec-key="${secKey}" data-b-idx="${bIdx}" data-single-line="1" data-placeholder="Gambar 1. ...">${stateTextToEditorHtml(blk.caption || '')}</div>
                            </div>
                            <div class="field-group" style="margin-bottom:0;">
                                <label>Alt Text Gambar 1</label>
                                <input type="text" value="${escapeHtml(blk.alt || '')}" placeholder="Deskripsi singkat isi gambar" oninput="articleState.sections['${secKey}'][${bIdx}].alt = this.value">
                            </div>
                        </div>
                    </div>
                    ${buildInsertBelowHtml(secKey, bIdx)}
                `;
            } else {
                const isSub = blk.type === 'subheading' || blk.type === 'subheading_l3';
                const editorCls = isSub
                    ? ('kisi-rich-editor kisi-rich-subheading' + (blk.type === 'subheading_l3' ? ' is-level-3' : ''))
                    : 'kisi-rich-editor';
                const ph = isSub ? 'Ketik sub-judul...' : 'Ketik isi paragraf... (Ctrl+B Tebal, Ctrl+I Miring, Ctrl+. Sup, Ctrl+, Sub, Enter pecah paragraf)';
                item.innerHTML = blockHeaderHtml
                    + `<div class="${editorCls}" contenteditable="true" data-rich-editor="1" data-sec-key="${secKey}" data-b-idx="${bIdx}" data-single-line="${isSub ? '1' : '0'}" data-placeholder="${escapeAttr(ph)}">${stateTextToEditorHtml(blk.text || '')}</div>`
                    + buildInsertBelowHtml(secKey, bIdx);
            }

            item.querySelectorAll('[data-rich-editor="1"]').forEach(ed => {
                ed.addEventListener('input', () => syncRichEditorStateFromDom(ed));
                ed.addEventListener('paste', handleRichEditorPaste);
                ed.addEventListener('keydown', handleRichEditorKeydown);
                ed.addEventListener('blur', () => {
                    const isSingle = ed.dataset.singleLine === '1';
                    const normalized = normalizeEditableBlockDomSpaces(ed, isSingle);
                    const rt = ed.dataset.richTarget || '';
                    const curBlk = articleState.sections[secKey] && articleState.sections[secKey][bIdx];
                    if (!curBlk) return;
                    if (rt === 'caption') curBlk.caption = normalized;
                    else if (rt === 'footnote') curBlk.footnote = normalized;
                    else if (rt === 'table-cell') {
                        const rI = parseInt(ed.dataset.rowIdx || '-1', 10);
                        const cI = parseInt(ed.dataset.colIdx || '-1', 10);
                        if (curBlk.rows && curBlk.rows[rI] && curBlk.rows[rI][cI]) curBlk.rows[rI][cI].text = normalized;
                    } else {
                        curBlk.text = normalized;
                    }
                });
            });

            item.addEventListener('dragstart', ev => {
                dragBlockState = { srcSec: secKey, srcIdx: bIdx };
                ev.dataTransfer.effectAllowed = 'move';
                ev.dataTransfer.setData('text/plain', secKey + ':' + bIdx);
                item.classList.add('is-dragging');
            });
            item.addEventListener('dragend', () => {
                item.classList.remove('is-dragging');
                item.setAttribute('draggable', 'false');
                document.querySelectorAll('.block-item').forEach(el => el.classList.remove('drop-above', 'drop-below'));
                document.querySelectorAll('.section-card').forEach(el => el.classList.remove('section-drag-over'));
                dragBlockState = { srcSec: null, srcIdx: null };
            });
            item.addEventListener('dragover', ev => {
                if (!dragBlockState.srcSec) return;
                ev.preventDefault();
                ev.stopPropagation();
                const rect = item.getBoundingClientRect();
                const isBefore = (ev.clientY - rect.top) < (rect.height / 2);
                item.classList.toggle('drop-above', isBefore);
                item.classList.toggle('drop-below', !isBefore);
            });
            item.addEventListener('dragleave', () => item.classList.remove('drop-above', 'drop-below'));
            item.addEventListener('drop', ev => {
                if (!dragBlockState.srcSec) return;
                ev.preventDefault();
                ev.stopPropagation();
                const rect = item.getBoundingClientRect();
                const isBefore = (ev.clientY - rect.top) < (rect.height / 2);
                item.classList.remove('drop-above', 'drop-below');
                performBlockRelocation(dragBlockState.srcSec, dragBlockState.srcIdx, secKey, isBefore ? bIdx : bIdx + 1);
            });

            blocksContainer.appendChild(item);

            if (shouldFlash) {
                setTimeout(() => {
                    if (typeof flashTarget.focusCaretOffset === 'number') {
                        const ed = item.querySelector('[data-rich-editor="1"]');
                        if (ed) setCaretOffsetInRichEditor(ed, flashTarget.focusCaretOffset);
                    }
                    item.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }, 25);
            }
        });

        secCard.appendChild(blocksContainer);
        container.appendChild(secCard);
    });

    updateCoverSelectionStatusBadge();
    renderLeftDocumentOutline();
    updateStudioStatusIndicators();
}

function armBlockDrag(handleEl) {
    const item = handleEl.closest('.block-item');
    if (item) item.setAttribute('draggable', 'true');
}

function performBlockRelocation(srcSec, srcIdx, targetSec, rawTargetIdx) {
    if (!articleState.sections[srcSec] || srcIdx < 0 || srcIdx >= articleState.sections[srcSec].length) return;
    capturePreActionUndoState();
    const [moved] = articleState.sections[srcSec].splice(srcIdx, 1);
    let targetIdx = Math.max(0, Math.min(rawTargetIdx, articleState.sections[targetSec].length));
    if (srcSec === targetSec && srcIdx < rawTargetIdx) targetIdx = Math.max(0, rawTargetIdx - 1);
    articleState.sections[targetSec].splice(targetIdx, 0, moved);
    dragBlockState = { srcSec: null, srcIdx: null };
    renderBodySectionsEditor({ sec: targetSec, idx: targetIdx });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function moveBlockVertical(secKey, bIdx, delta) {
    const blocks = articleState.sections[secKey] || [];
    const activeKeys = getActiveSectionKeys();
    const secPos = activeKeys.indexOf(secKey);
    capturePreActionUndoState();
    let changed = false;

    if (delta < 0) {
        if (bIdx > 0) {
            [blocks[bIdx - 1], blocks[bIdx]] = [blocks[bIdx], blocks[bIdx - 1]];
            renderBodySectionsEditor({ sec: secKey, idx: bIdx - 1 });
            changed = true;
        } else if (secPos > 0) {
            const prevSec = activeKeys[secPos - 1];
            const [moved] = blocks.splice(bIdx, 1);
            if (!Array.isArray(articleState.sections[prevSec])) articleState.sections[prevSec] = [];
            articleState.sections[prevSec].push(moved);
            renderBodySectionsEditor({ sec: prevSec, idx: articleState.sections[prevSec].length - 1 });
            changed = true;
        }
    } else if (delta > 0) {
        if (bIdx < blocks.length - 1) {
            [blocks[bIdx + 1], blocks[bIdx]] = [blocks[bIdx], blocks[bIdx + 1]];
            renderBodySectionsEditor({ sec: secKey, idx: bIdx + 1 });
            changed = true;
        } else if (secPos >= 0 && secPos < activeKeys.length - 1) {
            const nextSec = activeKeys[secPos + 1];
            const [moved] = blocks.splice(bIdx, 1);
            if (!Array.isArray(articleState.sections[nextSec])) articleState.sections[nextSec] = [];
            articleState.sections[nextSec].unshift(moved);
            renderBodySectionsEditor({ sec: nextSec, idx: 0 });
            changed = true;
        }
    }
    if (changed) {
        commitCurrentUndoSnapshot();
        markArticleHistoryDirty(true);
    }
}

function moveBlockToSection(srcSec, bIdx, targetSec) {
    if (srcSec === targetSec) return;
    capturePreActionUndoState();
    const [moved] = articleState.sections[srcSec].splice(bIdx, 1);
    articleState.sections[targetSec].push(moved);
    renderBodySectionsEditor({ sec: targetSec, idx: articleState.sections[targetSec].length - 1 });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
    showToast('Blok dipindahkan ke bab ' + getMoveOptionSectionLabel(targetSec), 'success');
}

function changeBlockLevel(secKey, bIdx, newType) {
    const blk = articleState.sections[secKey][bIdx];
    if (!blk || blk.type === 'table' || blk.type === 'image') return;
    capturePreActionUndoState();
    blk.type = newType;
    renderBodySectionsEditor({ sec: secKey, idx: bIdx });
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function removeSectionBlock(secKey, bIdx) {
    capturePreActionUndoState();
    articleState.sections[secKey].splice(bIdx, 1);
    renderBodySectionsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function countAllTables() {
    let count = 0;
    SECTION_KEYS.forEach(k => (articleState.sections[k] || []).forEach(b => { if (b && b.type === 'table') count++; }));
    return count;
}

function countAllFigures() {
    let count = 0;
    SECTION_KEYS.forEach(k => (articleState.sections[k] || []).forEach(b => { if (b && b.type === 'image') count++; }));
    return count;
}

// =========================================================================
// 8. Spreadsheet-Grade Health Table Editor & Grid Keyboard Navigation
// =========================================================================

function renderTablePreviewHtml(secKey, bIdx, blk) {
    const rows = Array.isArray(blk.rows) ? blk.rows : [];
    let maxCols = 1;
    rows.forEach(r => {
        let sum = 0;
        (r || []).forEach(c => { sum += Math.max(1, parseInt(c.colspan || 1, 10)); });
        if (sum > maxCols) maxCols = sum;
    });
    const aligns = Array.isArray(blk.col_alignments) ? blk.col_alignments : [];

    let alignHtml = '<div class="col-align-bar"><span><strong>Perataan Kolom:</strong></span>';
    for (let ci = 0; ci < maxCols; ci++) {
        const curA = aligns[ci] || (ci === 0 ? 'left' : 'center');
        alignHtml += `
            <label style="margin:0;display:inline-flex;align-items:center;gap:3px;font-weight:500;">
                K${ci + 1}:
                <select class="block-select-mini" onchange="setTableColAlign('${secKey}', ${bIdx}, ${ci}, this.value)">
                    <option value="left" ${curA === 'left' ? 'selected' : ''}>Kiri</option>
                    <option value="center" ${curA === 'center' ? 'selected' : ''}>Tengah</option>
                    <option value="right" ${curA === 'right' ? 'selected' : ''}>Kanan</option>
                </select>
            </label>
        `;
    }
    alignHtml += '</div>';

    const isTableCover = !!blk.is_cover;
    let html = `
        <div class="table-toolbar">
            <div style="display:flex;gap:5px;flex-wrap:wrap;">
                <button type="button" class="btn btn-outline btn-xs" onclick="addTableRow('${secKey}', ${bIdx}, 'data')">+ Baris Data</button>
                <button type="button" class="btn btn-outline btn-xs" onclick="addTableRow('${secKey}', ${bIdx}, 'group')">+ Grup Var</button>
                <button type="button" class="btn btn-outline btn-xs" onclick="addTableRow('${secKey}', ${bIdx}, 'total')">+ Total</button>
                <button type="button" class="btn btn-outline btn-xs" onclick="addTableColumn('${secKey}', ${bIdx})">+ Kolom</button>
                <button type="button" class="btn btn-outline btn-xs" onclick="removeLastTableColumn('${secKey}', ${bIdx})">- Kolom</button>
            </div>
            <div style="display:flex;gap:5px;flex-wrap:wrap;">
                <button type="button" class="btn ${isTableCover ? 'btn-teal' : 'btn-outline'} btn-xs" onclick="toggleBlockCoverSelection('${secKey}', ${bIdx}, 1)">${isTableCover ? '✅ Cover OJS (Batal)' : '🖼️ Jadikan Cover'}</button>
                ${isTableCover ? `<button type="button" class="btn btn-outline btn-xs" onclick="previewTableCoverImage('${secKey}', ${bIdx})">👁️ Cek PNG</button>` : ''}
                <button type="button" class="btn btn-teal btn-xs" onclick="formatAllTablesHealthStandard(true)">🏥 Standar Kesehatan</button>
            </div>
        </div>
        <div id="tableCoverPreview_${secKey}_${bIdx}" style="display:none;margin-bottom:8px;padding:10px;background:var(--kisi-surface-alt);border:1px dashed #10b981;border-radius:7px;text-align:center;"></div>
        ${alignHtml}
        <div style="overflow-x:auto;"><table class="preview-table" data-table-grid="1">
    `;

    let inThead = false;
    rows.forEach((r, rIdx) => {
        const rowType = (r[0] && r[0].row_type) ? r[0].row_type : ((rIdx === 0 || (r[0] && r[0].header)) ? 'header' : 'data');
        const isHdr = rowType === 'header';
        if (isHdr && !inThead) { html += '<thead>'; inThead = true; }
        else if (!isHdr && inThead) { html += '</thead><tbody>'; inThead = false; }
        else if (rIdx === 0 && !isHdr) { html += '<tbody>'; }

        html += `<tr class="row-type-${escapeHtml(rowType)}">`;
        let logicalCol = 0;
        r.forEach((c, cIdx) => {
            if (c.vmerge === 'continue') {
                logicalCol += Math.max(1, parseInt(c.colspan || 1, 10));
                return;
            }
            const tag = (isHdr || c.header) ? 'th' : 'td';
            const cs = (c.colspan && c.colspan > 1) ? ` colspan="${c.colspan}"` : '';
            const rs = (c.rowspan && c.rowspan > 1) ? ` rowspan="${c.rowspan}"` : '';
            const cellAlign = c.align || aligns[logicalCol] || (logicalCol === 0 ? 'left' : 'center');
            const isBold = isHdr || rowType === 'group' || rowType === 'total';
            html += `<${tag}${cs}${rs} style="text-align:${cellAlign};">
                <div class="kisi-rich-cell" contenteditable="true"
                    data-rich-editor="1" data-rich-target="table-cell" data-single-line="1"
                    data-sec-key="${secKey}" data-b-idx="${bIdx}" data-row-idx="${rIdx}" data-col-idx="${cIdx}"
                    data-grid-cell="1" data-grid-row="${rIdx}" data-grid-col="${logicalCol}"
                    style="text-align:${cellAlign};font-weight:${isBold ? '700' : '400'};">${stateTextToEditorHtml(c.text || '')}</div>
            </${tag}>`;
            logicalCol += Math.max(1, parseInt(c.colspan || 1, 10));
        });

        const ctrlTag = isHdr ? 'th' : 'td';
        html += `<${ctrlTag} style="width:155px;white-space:nowrap;text-align:right;background:var(--kisi-surface-alt);">
            <select class="block-select-mini" onchange="setTableRowType('${secKey}', ${bIdx}, ${rIdx}, this.value)">
                <option value="header" ${rowType === 'header' ? 'selected' : ''}>Header</option>
                <option value="group" ${rowType === 'group' ? 'selected' : ''}>Grup Var</option>
                <option value="subitem" ${rowType === 'subitem' ? 'selected' : ''}>Sub-item</option>
                <option value="data" ${rowType === 'data' ? 'selected' : ''}>Data</option>
                <option value="total" ${rowType === 'total' ? 'selected' : ''}>Total</option>
            </select>
            <button type="button" class="btn btn-outline btn-xs" onclick="moveTableRow('${secKey}', ${bIdx}, ${rIdx}, -1)" ${rIdx === 0 ? 'disabled' : ''}>▲</button>
            <button type="button" class="btn btn-outline btn-xs" onclick="moveTableRow('${secKey}', ${bIdx}, ${rIdx}, 1)" ${rIdx === rows.length - 1 ? 'disabled' : ''}>▼</button>
            <button type="button" class="btn btn-outline btn-xs" onclick="removeTableRow('${secKey}', ${bIdx}, ${rIdx})" ${rows.length <= 1 ? 'disabled' : ''}>✕</button>
        </${ctrlTag}>`;
        html += '</tr>';
    });
    if (inThead) html += '</thead>';
    else if (rows.length > 0) html += '</tbody>';
    html += '</table></div>';
    return html;
}

function selectAllEditableContents(el) {
    if (!el) return;
    el.focus();
    try {
        const range = document.createRange();
        range.selectNodeContents(el);
        const sel = window.getSelection();
        if (sel) {
            sel.removeAllRanges();
            sel.addRange(range);
        }
    } catch (_e) {}
}

function handleTableGridKeydown(ev) {
    const inp = ev.target && ev.target.closest ? ev.target.closest('[data-grid-cell="1"]') : null;
    if (!inp) return;
    const tbl = inp.closest('table[data-table-grid="1"]');
    if (!tbl) return;

    if (ev.key === 'Tab') {
        const allCells = Array.from(tbl.querySelectorAll('[data-grid-cell="1"]'));
        const curIdx = allCells.indexOf(inp);
        if (curIdx === -1) return;
        const nextIdx = curIdx + (ev.shiftKey ? -1 : 1);
        if (nextIdx >= 0 && nextIdx < allCells.length) {
            ev.preventDefault();
            selectAllEditableContents(allCells[nextIdx]);
        }
        return;
    }

    if (ev.key === 'Enter' && !ev.shiftKey) {
        ev.preventDefault();
        const curRow = parseInt(inp.dataset.gridRow || '0', 10);
        const curCol = parseInt(inp.dataset.gridCol || '0', 10);
        const nextRowInputs = Array.from(tbl.querySelectorAll(`[data-grid-cell="1"][data-grid-row="${curRow + 1}"]`));
        if (nextRowInputs.length === 0) return;
        let best = nextRowInputs[0];
        let bestDist = Infinity;
        nextRowInputs.forEach(cand => {
            const cCol = parseInt(cand.dataset.gridCol || '0', 10);
            const dist = Math.abs(cCol - curCol);
            if (dist < bestDist) { bestDist = dist; best = cand; }
        });
        if (best) {
            selectAllEditableContents(best);
        }
    }
}

function setTableColAlign(secKey, bIdx, colIdx, align) {
    capturePreActionUndoState();
    const blk = articleState.sections[secKey][bIdx];
    if (!blk.col_alignments) blk.col_alignments = [];
    blk.col_alignments[colIdx] = align;
    (blk.rows || []).forEach(r => {
        let g = 0;
        r.forEach(c => {
            if (g === colIdx && !(c.header && (c.colspan || 1) > 1)) c.align = align;
            g += Math.max(1, parseInt(c.colspan || 1, 10));
        });
    });
    renderBodySectionsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function setTableRowType(secKey, bIdx, rIdx, rowType) {
    const blk = articleState.sections[secKey][bIdx];
    const row = blk.rows[rIdx];
    if (!row) return;
    capturePreActionUndoState();
    if (rowType === 'group' && row.length > 1) {
        const hasOtherText = row.slice(1).some(c => (c.text || '').trim() !== '');
        if (!hasOtherText) {
            let totalCols = 0;
            row.forEach(c => { totalCols += Math.max(1, parseInt(c.colspan || 1, 10)); });
            blk.rows[rIdx] = [{ text: row[0].text || 'Variabel', colspan: totalCols, rowspan: 1, vmerge: '', header: false, align: 'left', row_type: 'group' }];
            renderBodySectionsEditor();
            commitCurrentUndoSnapshot();
            markArticleHistoryDirty(true);
            return;
        }
    }
    row.forEach(c => { c.row_type = rowType; c.header = (rowType === 'header'); });
    renderBodySectionsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function moveTableRow(secKey, bIdx, rIdx, delta) {
    const rows = articleState.sections[secKey][bIdx].rows;
    const target = rIdx + delta;
    if (target < 0 || target >= rows.length) return;
    capturePreActionUndoState();
    [rows[rIdx], rows[target]] = [rows[target], rows[rIdx]];
    renderBodySectionsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function addTableRow(secKey, bIdx, rowType) {
    capturePreActionUndoState();
    const rows = articleState.sections[secKey][bIdx].rows || [];
    let colCount = 3;
    if (rows.length > 0) {
        colCount = 0;
        rows[0].forEach(c => { colCount += Math.max(1, parseInt(c.colspan || 1, 10)); });
    }
    if (rowType === 'group') {
        rows.push([{ text: 'Karakteristik / Variabel', colspan: colCount, rowspan: 1, vmerge: '', header: false, align: 'left', row_type: 'group' }]);
    } else {
        const newRow = [];
        for (let i = 0; i < colCount; i++) {
            newRow.push({
                text: i === 0 ? (rowType === 'total' ? 'Jumlah' : '') : '',
                colspan: 1, rowspan: 1, vmerge: '', header: false,
                align: i === 0 ? 'left' : 'center', row_type: rowType
            });
        }
        rows.push(newRow);
    }
    renderBodySectionsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function removeTableRow(secKey, bIdx, rIdx) {
    const rows = articleState.sections[secKey][bIdx].rows;
    if (rows.length <= 1) return;
    capturePreActionUndoState();
    rows.splice(rIdx, 1);
    renderBodySectionsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function addTableColumn(secKey, bIdx) {
    capturePreActionUndoState();
    const blk = articleState.sections[secKey][bIdx];
    (blk.rows || []).forEach((r, rIdx) => {
        const rt = (r[0] && r[0].row_type) ? r[0].row_type : (rIdx === 0 ? 'header' : 'data');
        if (rt === 'group' && r.length === 1) r[0].colspan = (r[0].colspan || 1) + 1;
        else r.push({ text: rIdx === 0 ? 'Kolom Baru' : '', colspan: 1, rowspan: 1, vmerge: '', header: (rt === 'header'), align: 'center', row_type: rt });
    });
    renderBodySectionsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

function removeLastTableColumn(secKey, bIdx) {
    capturePreActionUndoState();
    const blk = articleState.sections[secKey][bIdx];
    (blk.rows || []).forEach(r => {
        if (r.length > 1) r.pop();
        else if (r.length === 1 && (r[0].colspan || 1) > 1) r[0].colspan = r[0].colspan - 1;
    });
    renderBodySectionsEditor();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
}

async function formatAllTablesHealthStandard(forceReclassify = true) {
    syncStateFromInputs();
    capturePreActionUndoState();
    showToast('🏥 Memformat seluruh tabel sesuai standar ilmiah kesehatan...', 'info');
    const fd = await buildArticleFormData({ forceReclassify: forceReclassify ? '1' : '0', suggestFootnote: '1' });
    try {
        const res = await fetch(BASE_URL + '/formatHealthTables', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (data.ok && data.article) {
            articleState = data.article;
            renderBodySectionsEditor();
            commitCurrentUndoSnapshot();
            markHistorySavedUi(data.saved_at || '');
            showToast(data.message || 'Tabel berhasil diformat.', 'success');
        } else {
            showToast(data.error || 'Gagal memformat tabel.', 'error');
        }
    } catch (e) {
        showToast('Error: ' + e.message, 'error');
    }
}

// =========================================================================
// 9. Image Uploads & 300-DPI Canvas Cover Rendering
// =========================================================================

async function uploadBlockImageFile(file) {
    const fd = new FormData();
    fd.append('image_file', file);
    const res = await fetch(BASE_URL + '/uploadImage', { method: 'POST', body: fd, credentials: 'same-origin' });
    const data = await res.json();
    if (!data.ok) throw new Error(data.error || 'Gagal menyimpan gambar ke server.');
    return data;
}

function setBlockImageFromFile(secKey, bIdx, inputEl, slot = 1) {
    const file = (inputEl && inputEl.files) ? inputEl.files[0] : null;
    if (!file) return;
    const blk = articleState.sections[secKey] && articleState.sections[secKey][bIdx];
    if (!blk) return;
    const suf = slot === 2 ? '2' : '';

    const applyImage = (dataUri, width, height, mediaKey) => {
        blk['data' + suf] = dataUri;
        blk['src' + suf] = '';
        blk['media_key' + suf] = mediaKey || '';
        blk['filename' + suf] = file.name;
        blk['mime' + suf] = file.type || 'image/png';
        blk['ext' + suf] = (String(file.name).split('.').pop() || 'png').toLowerCase();
        blk['width' + suf] = width || 0;
        blk['height' + suf] = height || 0;
    };

    const persistImage = async () => {
        try {
            const uploaded = await uploadBlockImageFile(file);
            const current = articleState.sections[secKey] && articleState.sections[secKey][bIdx];
            if (current) {
                current['media_key' + suf] = uploaded.media_key || '';
                if (uploaded.data) current['data' + suf] = uploaded.data;
                if (uploaded.mime) current['mime' + suf] = uploaded.mime;
                if (uploaded.ext) current['ext' + suf] = uploaded.ext;
            }
            showToast('Gambar disisipkan & tersimpan di server.', 'success');
            markArticleHistoryDirty();
        } catch (e) {
            showToast('Gambar tampil di pratinjau, gagal simpan di server: ' + e.message, 'error');
        }
    };

    const reader = new FileReader();
    reader.onload = () => {
        const dataUri = String(reader.result || '');
        const probe = new Image();
        probe.onload = () => {
            applyImage(dataUri, probe.naturalWidth, probe.naturalHeight, '');
            renderBodySectionsEditor({ sec: secKey, idx: bIdx });
            persistImage();
        };
        probe.onerror = () => {
            applyImage(dataUri, 0, 0, '');
            renderBodySectionsEditor({ sec: secKey, idx: bIdx });
            persistImage();
        };
        probe.src = dataUri;
    };
    reader.readAsDataURL(file);
}

function clearBlockImage(secKey, bIdx, slot = 1) {
    const blk = articleState.sections[secKey] && articleState.sections[secKey][bIdx];
    if (!blk) return;
    const suf = slot === 2 ? '2' : '';
    blk['data' + suf] = '';
    blk['src' + suf] = '';
    blk['media_key' + suf] = '';
    blk['width' + suf] = 0;
    blk['height' + suf] = 0;
    if (blk.is_cover && parseInt(blk.cover_slot || 1, 10) === slot) {
        blk.is_cover = false;
        delete blk.cover_slot;
    }
    renderBodySectionsEditor({ sec: secKey, idx: bIdx });
    markArticleHistoryDirty();
}

function findSelectedCoverInfo() {
    if (!articleState || !articleState.sections) return null;
    for (const secKey of SECTION_KEYS) {
        const blocks = articleState.sections[secKey] || [];
        for (let i = 0; i < blocks.length; i++) {
            const b = blocks[i];
            if (b && b.is_cover && (b.type === 'image' || b.type === 'table')) {
                return { secKey, bIdx: i, block: b, slot: parseInt(b.cover_slot || 1, 10) === 2 ? 2 : 1 };
            }
        }
    }
    return null;
}

function updateCoverSelectionStatusBadge() {
    const card = document.getElementById('coverSelectionCard');
    const badge = document.getElementById('coverSelectionStatusBadge');
    if (!card || !badge) return;
    const sel = findSelectedCoverInfo();
    if (!sel) {
        card.style.display = 'none';
        badge.textContent = '';
        return;
    }
    const label = sel.block.type === 'table'
        ? (String(sel.block.caption || '').split('.')[0].trim() || 'Tabel')
        : ((String(sel.block.caption || '').split('.')[0].trim() || 'Gambar') + (sel.slot === 2 ? ' (Panel 2)' : ''));
    card.style.display = 'flex';
    badge.textContent = `🌟 Cover Issue: ${label}`;
}

function jumpToActiveCoverBlock() {
    const sel = findSelectedCoverInfo();
    if (sel) scrollToBodyBlock(sel.secKey, sel.bIdx);
}

function clearActiveCoverSelection() {
    const sel = findSelectedCoverInfo();
    if (!sel) return;
    toggleBlockCoverSelection(sel.secKey, sel.bIdx, sel.slot);
}

function toggleBlockCoverSelection(secKey, bIdx, slot = 1) {
    const target = articleState.sections && articleState.sections[secKey] && articleState.sections[secKey][bIdx];
    if (!target) return;
    const normSlot = slot === 2 ? 2 : 1;
    const wasSelected = !!target.is_cover && (target.type !== 'image' || parseInt(target.cover_slot || 1, 10) === normSlot);

    SECTION_KEYS.forEach(k => {
        (articleState.sections[k] || []).forEach(b => {
            if (b && typeof b === 'object') {
                b.is_cover = false;
                delete b.cover_slot;
            }
        });
    });

    if (!wasSelected) {
        target.is_cover = true;
        target.cover_slot = normSlot;
        showToast(
            target.type === 'table'
                ? '🖼️ Tabel dipilih sebagai Cover Image Issue (tabel 3-garis bersih tanpa caption).'
                : `🖼️ Gambar${normSlot === 2 ? ' 2' : ''} dipilih sebagai Cover Image Issue.`,
            'success'
        );
    } else {
        showToast('Pilihan Cover Image dibatalkan.', 'info');
    }

    renderBodySectionsEditor({ sec: secKey, idx: bIdx });
    markArticleHistoryDirty();
}

function computeTableCoverSignatureJs(blk) {
    return JSON.stringify({ rows: blk.rows || [], aligns: blk.col_alignments || [] });
}

function stripInlineTagsPlainForCanvas(text) {
    const supMap = { '0': '⁰', '1': '¹', '2': '²', '3': '³', '4': '⁴', '5': '⁵', '6': '⁶', '7': '⁷', '8': '⁸', '9': '⁹', '+': '⁺', '-': '⁻' };
    const subMap = { '0': '₀', '1': '₁', '2': '₂', '3': '₃', '4': '₄', '5': '₅', '6': '₆', '7': '₇', '8': '₈', '9': '₉', '+': '₊', '-': '₋' };
    return String(text || '')
        .replace(/<sup>([^<]*)<\/sup>/gi, (_, inner) => inner.split('').map(ch => supMap[ch] || ch).join(''))
        .replace(/<sub>([^<]*)<\/sub>/gi, (_, inner) => inner.split('').map(ch => subMap[ch] || ch).join(''))
        .replace(/<\s*\/?\s*(?:b|strong|i|em|sup|sub)\s*>/gi, '');
}

function wrapCanvasTextLines(ctx, text, maxWidth) {
    const clean = stripInlineTagsPlainForCanvas(text).replace(/\s+/g, ' ').trim();
    if (!clean) return [''];
    const words = clean.split(' ');
    const lines = [];
    let cur = '';
    for (const w of words) {
        const trial = cur ? (cur + ' ' + w) : w;
        if (cur && ctx.measureText(trial).width > maxWidth) {
            lines.push(cur);
            cur = w;
        } else {
            cur = trial;
        }
    }
    if (cur) lines.push(cur);
    return lines.slice(0, 4);
}

function renderCleanTableToCanvas(blk) {
    const rawRows = Array.isArray(blk && blk.rows) ? blk.rows : [];
    if (!rawRows.length) return null;

    const maxRows = 14;
    const truncated = rawRows.length > maxRows;
    const rows = rawRows.slice(0, maxRows).map(r => (Array.isArray(r) ? r.slice() : []));

    let totalCols = 0;
    rows.forEach(r => {
        let sum = 0;
        r.forEach(c => { sum += Math.max(1, parseInt((c && c.colspan) || 1, 10)); });
        if (sum > totalCols) totalCols = sum;
    });
    if (totalCols <= 0) return null;

    if (truncated) {
        const dots = [];
        for (let ci = 0; ci < totalCols; ci++) {
            dots.push({ text: '...', colspan: 1, header: false, align: ci === 0 ? 'left' : 'center', row_type: 'data' });
        }
        rows.push(dots);
    }

    const canvasW = 1600;
    const outerPad = 44;
    const tableW = canvasW - outerPad * 2;
    const cellPadX = 18;
    const cellPadY = 14;
    const lineH = 30;
    const fontFamily = '"Plus Jakarta Sans", "Inter", "Segoe UI", Arial, sans-serif';
    const fontRegular = `400 21px ${fontFamily}`;
    const fontBold = `700 21px ${fontFamily}`;

    const colWidths = [];
    if (totalCols === 1) {
        colWidths.push(tableW);
    } else {
        const stubShare = totalCols >= 5 ? 0.30 : (totalCols === 4 ? 0.34 : 0.38);
        const stubW = Math.round(tableW * stubShare);
        const remW = tableW - stubW;
        const otherW = Math.floor(remW / (totalCols - 1));
        colWidths.push(stubW + (remW - otherW * (totalCols - 1)));
        for (let ci = 1; ci < totalCols; ci++) colWidths.push(otherW);
    }

    const measureCanvas = document.createElement('canvas');
    const mCtx = measureCanvas.getContext('2d');
    const colAligns = Array.isArray(blk.col_alignments) ? blk.col_alignments : [];

    const measured = [];
    let tableH = 0;
    rows.forEach((r, rIdx) => {
        if (!r.length) return;
        const first = r[0] || {};
        const rowType = first.row_type || ((rIdx === 0 || first.header) ? 'header' : 'data');
        const isHeader = rowType === 'header';
        const isBoldRow = isHeader || rowType === 'group' || rowType === 'total';
        let colCursor = 0;
        let maxLines = 1;
        const cells = [];

        r.forEach(c => {
            if (!c) return;
            const csRaw = Math.max(1, parseInt(c.colspan || 1, 10));
            if (c.vmerge === 'continue') { colCursor += csRaw; return; }
            const cs = Math.max(1, Math.min(totalCols - colCursor, csRaw));
            let spanW = 0;
            for (let k = 0; k < cs; k++) spanW += colWidths[colCursor + k] || 120;
            const indent = (colCursor === 0 && rowType === 'subitem') ? 22 : 0;
            const availW = Math.max(40, spanW - cellPadX * 2 - indent);
            const bold = isBoldRow || !!c.header;
            mCtx.font = bold ? fontBold : fontRegular;
            const lines = wrapCanvasTextLines(mCtx, c.text || '', availW);
            if (lines.length > maxLines) maxLines = lines.length;
            let align = c.align || colAligns[colCursor] || (colCursor === 0 ? 'left' : 'center');
            if (isHeader && cs > 1) align = 'center';
            cells.push({ col: colCursor, width: spanW, indent, lines, align, bold });
            colCursor += cs;
        });

        const rowH = maxLines * lineH + cellPadY * 2;
        measured.push({ rowType, isHeader, height: rowH, cells });
        tableH += rowH;
    });

    if (!measured.length) return null;

    const canvasH = Math.max(220, tableH + outerPad * 2);
    const canvas = document.createElement('canvas');
    canvas.width = canvasW;
    canvas.height = canvasH;
    const ctx = canvas.getContext('2d');

    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvasW, canvasH);

    const colX = [];
    let accX = outerPad;
    for (let ci = 0; ci < totalCols; ci++) { colX.push(accX); accX += colWidths[ci]; }

    let y = outerPad;
    let lastHeaderBottomY = null;
    ctx.textBaseline = 'top';

    measured.forEach((mRow, mIdx) => {
        if (mRow.isHeader) {
            ctx.fillStyle = '#f8fafc';
            ctx.fillRect(outerPad, y, tableW, mRow.height);
            lastHeaderBottomY = y + mRow.height;
        } else if (mRow.rowType === 'group') {
            ctx.fillStyle = '#fcfdfe';
            ctx.fillRect(outerPad, y, tableW, mRow.height);
        } else if (mRow.rowType === 'total' && mIdx > 0) {
            ctx.fillStyle = '#cbd5e1';
            ctx.fillRect(outerPad, y, tableW, 1.5);
        }

        mRow.cells.forEach(cell => {
            const left = colX[cell.col] || outerPad;
            const blockTextH = cell.lines.length * lineH;
            const startY = y + Math.round((mRow.height - blockTextH) / 2) + 4;
            ctx.font = cell.bold ? fontBold : fontRegular;
            ctx.fillStyle = '#0f172a';

            cell.lines.forEach((ln, lIdx) => {
                if (!ln) return;
                const lw = ctx.measureText(ln).width;
                let tx = left + cellPadX + cell.indent;
                if (cell.align === 'center') tx = left + Math.round((cell.width - lw) / 2);
                else if (cell.align === 'right') tx = left + cell.width - cellPadX - lw;
                tx = Math.max(left + 6, tx);
                ctx.fillText(ln, tx, startY + lIdx * lineH);
            });
        });

        y += mRow.height;
    });

    ctx.fillStyle = '#0f172a';
    ctx.fillRect(outerPad, outerPad, tableW, 3);
    if (lastHeaderBottomY !== null) ctx.fillRect(outerPad, lastHeaderBottomY - 2, tableW, 2);
    ctx.fillRect(outerPad, y - 3, tableW, 3);

    return canvas;
}

function previewTableCoverImage(secKey, bIdx) {
    const blk = articleState.sections && articleState.sections[secKey] && articleState.sections[secKey][bIdx];
    const box = document.getElementById(`tableCoverPreview_${secKey}_${bIdx}`);
    if (!blk || !box) return;
    if (box.style.display === 'block') {
        box.style.display = 'none';
        box.innerHTML = '';
        return;
    }
    const canvas = renderCleanTableToCanvas(blk);
    if (!canvas) {
        showToast('Tabel masih kosong.', 'error');
        return;
    }
    const dataUrl = canvas.toDataURL('image/png');
    box.style.display = 'block';
    box.innerHTML = `<div style="font-size:11px;font-weight:600;color:#065f46;margin-bottom:6px;">🌟 Pratinjau Cover Image OJS</div><img src="${dataUrl}" alt="Pratinjau Cover Tabel" style="max-width:100%;max-height:260px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;">`;
}

async function ensureSelectedTableCoverUploaded() {
    const sel = findSelectedCoverInfo();
    if (!sel || sel.block.type !== 'table') return;
    const sig = computeTableCoverSignatureJs(sel.block);
    if (sel.block.cover_media_key && sel.block._cover_sig_js === sig) return;

    sel.block.cover_media_key = '';
    try {
        const canvas = renderCleanTableToCanvas(sel.block);
        if (!canvas) return;
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
        if (!blob) return;

        const file = new File([blob], 'table_cover.png', { type: 'image/png' });
        const uploaded = await uploadBlockImageFile(file);
        if (uploaded && uploaded.media_key) {
            sel.block.cover_media_key = uploaded.media_key;
            sel.block.cover_hash = '';
            sel.block._cover_sig_js = sig;
        }
    } catch (_e) {
        // Fallback rendered server-side
    }
}

// =========================================================================
// 10. Right Inspector: Language Auditor (+ Jump to Field) & JATS Preview
// =========================================================================

function quickOpenLanguageAudit() {
    toggleRightInspector(true, 'audit');
    runLanguageAudit();
}

async function runLanguageAudit() {
    syncStateFromInputs();
    syncReferencesFromInput(true);
    toggleRightInspector(true, 'audit');
    const box = document.getElementById('languageAuditResultsBox');
    if (box) box.innerHTML = '<div style="padding:24px;text-align:center;color:var(--kisi-muted);">⏳ Memeriksa ejaan &amp; kata baku...</div>';

    const fd = await buildArticleFormData({
        bodyLang: document.getElementById('auditBodyLang').value,
        useLanguageTool: document.getElementById('auditUseLanguageTool').checked ? '1' : '0',
        useGemini: document.getElementById('auditUseGemini').checked ? '1' : '0'
    });

    try {
        const res = await fetch(BASE_URL + '/auditLanguage', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (!data.ok || !data.audit) {
            if (box) box.innerHTML = '<div style="color:#b91c1c;padding:10px;">Gagal menjalankan audit: ' + escapeHtml(data.error || 'Unknown error') + '</div>';
            return;
        }
        auditState.issues = data.audit.issues || [];
        auditState.sources = data.audit.sources || [];
        auditState.bodyLang = data.audit.body_lang_detected || 'id';
        auditState.filter = 'all';
        renderLanguageAuditResults();
        showToast(`Audit selesai: ditemukan ${auditState.issues.length} catatan.`, auditState.issues.length === 0 ? 'success' : 'info');
    } catch (e) {
        if (box) box.innerHTML = '<div style="color:#b91c1c;padding:10px;">Error jaringan: ' + escapeHtml(e.message) + '</div>';
    }
}

function renderLanguageAuditResults() {
    const issues = auditState.issues || [];
    const auditBadge = document.getElementById('auditCountBadge');
    if (auditBadge) auditBadge.textContent = issues.length;

    const safeFixCount = issues.filter(i => i.auto_fixable && i.suggestions && i.suggestions.length > 0).length;
    const btnSafeAll = document.getElementById('btnApplyAllSafeFixes');
    if (btnSafeAll) {
        btnSafeAll.style.display = safeFixCount > 0 ? 'inline-flex' : 'none';
        btnSafeAll.textContent = `✨ Terapkan ${safeFixCount} Perbaikan Aman`;
    }

    const box = document.getElementById('languageAuditResultsBox');
    if (!box) return;
    if (issues.length === 0) {
        box.innerHTML = `
            <div style="padding:18px;text-align:center;background:var(--kisi-ok-soft);border:1px solid #86efac;border-radius:8px;color:#065f46;">
                ✅ <strong>Bagus! Tidak ditemukan typo atau kata tidak baku.</strong>
                <div style="font-size:11px;margin-top:4px;">Bahasa terdeteksi: <strong>${auditState.bodyLang === 'en' ? 'English' : 'Bahasa Indonesia'}</strong></div>
            </div>
        `;
        return;
    }

    const cntTidakBaku = issues.filter(i => i.category === 'kata_tidak_baku' || i.category === 'serapan_medis').length;
    const cntTypo = issues.filter(i => i.category === 'typo' || i.category === 'english_typo').length;
    const cntEyd = issues.filter(i => ['eyd_v', 'imbuhan_eyd', 'preposisi_eyd', 'pleonasme', 'spasi_ganda'].includes(i.category)).length;
    const cntEn = issues.filter(i => ['english_uk_us_ama', 'english_nonstandard', 'languagetool'].includes(i.category)).length;
    const cntVan = issues.filter(i => ['vancouver_reference_style', 'vancouver_citation_sync'].includes(i.category)).length;

    const filtered = issues.filter(i => {
        if (auditState.filter === 'all') return true;
        if (auditState.filter === 'baku') return i.category === 'kata_tidak_baku' || i.category === 'serapan_medis';
        if (auditState.filter === 'typo') return i.category === 'typo' || i.category === 'english_typo';
        if (auditState.filter === 'eyd') return ['eyd_v', 'imbuhan_eyd', 'preposisi_eyd', 'pleonasme', 'spasi_ganda'].includes(i.category);
        if (auditState.filter === 'en') return ['english_uk_us_ama', 'english_nonstandard', 'languagetool'].includes(i.category);
        if (auditState.filter === 'vancouver') return ['vancouver_reference_style', 'vancouver_citation_sync'].includes(i.category);
        return true;
    });

    let html = `
        <div class="audit-summary-grid">
            <div class="audit-stat-box"><div class="audit-stat-num">${issues.length}</div><div class="audit-stat-label">Total</div></div>
            <div class="audit-stat-box"><div class="audit-stat-num">${cntTidakBaku}</div><div class="audit-stat-label">Tidak Baku</div></div>
            <div class="audit-stat-box"><div class="audit-stat-num">${cntTypo}</div><div class="audit-stat-label">Typo</div></div>
            <div class="audit-stat-box"><div class="audit-stat-num">${cntEyd}</div><div class="audit-stat-label">EYD V</div></div>
        </div>
        <div style="display:flex;gap:4px;flex-wrap:wrap;margin-bottom:10px;">
            <button type="button" class="btn btn-xs ${auditState.filter === 'all' ? 'btn-navy' : 'btn-outline'}" onclick="setAuditFilter('all')">Semua (${issues.length})</button>
            <button type="button" class="btn btn-xs ${auditState.filter === 'baku' ? 'btn-navy' : 'btn-outline'}" onclick="setAuditFilter('baku')">Baku (${cntTidakBaku})</button>
            <button type="button" class="btn btn-xs ${auditState.filter === 'typo' ? 'btn-navy' : 'btn-outline'}" onclick="setAuditFilter('typo')">Typo (${cntTypo})</button>
            <button type="button" class="btn btn-xs ${auditState.filter === 'eyd' ? 'btn-navy' : 'btn-outline'}" onclick="setAuditFilter('eyd')">EYD (${cntEyd})</button>
            <button type="button" class="btn btn-xs ${auditState.filter === 'en' ? 'btn-navy' : 'btn-outline'}" onclick="setAuditFilter('en')">EN (${cntEn})</button>
            <button type="button" class="btn btn-xs ${auditState.filter === 'vancouver' ? 'btn-navy' : 'btn-outline'}" onclick="setAuditFilter('vancouver')">Ref (${cntVan})</button>
        </div>
    `;

    filtered.forEach(iss => {
        const isErr = iss.severity === 'error';
        const suggs = Array.isArray(iss.suggestions) ? iss.suggestions : [];
        const defaultSugg = suggs[0] || '';
        const suggCtrl = suggs.length > 1
            ? `<select id="audit_sugg_${iss.id}" class="block-select-mini" style="max-width:160px;">${suggs.map(s => `<option value="${escapeHtml(s)}">${escapeHtml(s)}</option>`).join('')}</select>`
            : `<input type="text" id="audit_sugg_${iss.id}" value="${escapeHtml(defaultSugg)}" placeholder="Perbaikan..." style="width:150px;padding:3px 7px;font-size:11.5px;">`;

        html += `
            <div class="audit-issue-card ${isErr ? 'sev-error' : ''}">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:4px;">
                    <div style="display:flex;gap:4px;align-items:center;flex-wrap:wrap;">
                        <span class="audit-badge ${isErr ? 'audit-badge-err' : 'audit-badge-warn'}">${escapeHtml(iss.category_label || 'Temuan')}</span>
                        <span class="audit-badge audit-badge-lang">${iss.language === 'en' ? 'EN' : 'ID'}</span>
                        <strong style="font-size:11.5px;">${escapeHtml(iss.location_label || iss.field_path)}</strong>
                    </div>
                    <button type="button" class="btn btn-outline btn-xs" onclick="jumpToAuditField('${escapeAttr(iss.field_path || '')}')" title="Lompat ke bagian ini">🎯 Lompat</button>
                </div>
                <div class="audit-context">${escapeHtml(iss.context || iss.found)}</div>
                <div style="font-size:11.5px;color:var(--kisi-muted);margin-bottom:6px;">${escapeHtml(iss.reason || '')}</div>
                <div style="display:flex;flex-direction:column;gap:6px;">
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:11.5px;">
                        <code style="background:#fee2e2;color:#991b1b;padding:2px 5px;border-radius:4px;">${escapeHtml(iss.found)}</code>
                        <span>→</span>
                        ${suggCtrl}
                    </div>
                    <div style="display:flex;gap:5px;">
                        <button type="button" class="btn btn-teal btn-xs" onclick="applyAuditFix('${iss.id}')">✅ Terapkan</button>
                        <button type="button" class="btn btn-outline btn-xs" onclick="ignoreAuditIssue('${iss.id}')">🙈 Abaikan</button>
                    </div>
                </div>
            </div>
        `;
    });

    box.innerHTML = html;
}

function jumpToAuditField(fieldPath) {
    if (!fieldPath) return;
    if (fieldPath.startsWith('sections.')) {
        const parts = fieldPath.split('.');
        const secKey = parts[1];
        const bIdx = parseInt(parts[2] || '0', 10);
        if (!isNaN(bIdx)) {
            scrollToBodyBlock(secKey, bIdx);
            return;
        }
    }
    if (fieldPath.startsWith('referensi')) {
        switchStudioView('view-references');
        const el = document.getElementById('f_referensi');
        if (el) setTimeout(() => { el.focus(); el.scrollIntoView({ behavior: 'smooth', block: 'center' }); }, 35);
        return;
    }

    const fieldMap = {
        title_id: ['view-metadata', 'f_title_id', 'id'],
        title_en: ['view-metadata', 'f_title_en', 'en'],
        citation: ['view-metadata', 'f_citation', null],
        review_editor: ['view-metadata', 'f_review_editor', null],
        funding: ['view-metadata', 'f_funding', null],
        competing_interests: ['view-metadata', 'f_competing_interests', null],
        contributor_roles: ['view-metadata', 'f_contributor_roles', null],
        retypeset_note: ['view-metadata', 'f_retypeset_note', null],
        'abstract_id.pendahuluan_metode': ['view-abstracts', 'f_ab_id_pm', 'id'],
        'abstract_id.hasil': ['view-abstracts', 'f_ab_id_hasil', 'id'],
        'abstract_id.kesimpulan_saran': ['view-abstracts', 'f_ab_id_kes', 'id'],
        keywords_id: ['view-abstracts', 'f_keywords_id', 'id'],
        sdgs_id: ['view-abstracts', 'f_sdgs_id', 'id'],
        'abstract_en.intro_methods': ['view-abstracts', 'f_ab_en_im', 'en'],
        'abstract_en.results': ['view-abstracts', 'f_ab_en_res', 'en'],
        'abstract_en.conclusions_recommendations': ['view-abstracts', 'f_ab_en_conc', 'en'],
        keywords_en: ['view-abstracts', 'f_keywords_en', 'en'],
        sdgs_en: ['view-abstracts', 'f_sdgs_en', 'en']
    };

    const hit = fieldMap[fieldPath];
    if (hit) {
        if (hit[2] && document.body.getAttribute('data-lang-view') !== hit[2] && document.body.getAttribute('data-lang-view') !== 'both') {
            setStudioLangView('both');
        }
        switchStudioView(hit[0]);
        const el = document.getElementById(hit[1]);
        if (el) setTimeout(() => { el.focus(); el.scrollIntoView({ behavior: 'smooth', block: 'center' }); }, 35);
    }
}

function setAuditFilter(f) {
    auditState.filter = f;
    renderLanguageAuditResults();
}

function getFieldPathValue(path) {
    const parts = path.split('.');
    let cur = articleState;
    for (let i = 0; i < parts.length; i++) {
        if (cur == null) return null;
        cur = cur[parts[i]];
    }
    return cur;
}

function setFieldPathValue(path, newVal) {
    const parts = path.split('.');
    let cur = articleState;
    for (let i = 0; i < parts.length - 1; i++) {
        if (cur[parts[i]] == null) return false;
        cur = cur[parts[i]];
    }
    cur[parts[parts.length - 1]] = newVal;
    return true;
}

function replaceOccurrenceSafely(text, found, replacement) {
    if (typeof text !== 'string' || !found) return text;
    if (/^[A-Za-zÀ-ÿ0-9\-\s]+$/u.test(found)) {
        const escaped = found.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const rx = new RegExp('(^|[^A-Za-zÀ-ÿ0-9])' + escaped + '(?=$|[^A-Za-zÀ-ÿ0-9])', 'u');
        if (rx.test(text)) return text.replace(rx, (_, p1) => p1 + replacement);
    }
    return text.replace(found, () => replacement);
}

function applyAuditFix(issueId) {
    const idx = auditState.issues.findIndex(i => i.id === issueId);
    if (idx === -1) return;
    const iss = auditState.issues[idx];
    const el = document.getElementById('audit_sugg_' + issueId);
    const replacement = el ? el.value.trim() : ((iss.suggestions && iss.suggestions[0]) || '');
    if (!replacement) {
        showToast('Isi kata perbaikan terlebih dahulu.', 'error');
        return;
    }

    const curText = getFieldPathValue(iss.field_path);
    if (typeof curText !== 'string') {
        showToast('Lokasi field tidak ditemukan.', 'error');
        return;
    }

    capturePreActionUndoState();
    const cleanRep = iss.field_path.startsWith('referensi.') ? stripRefPrefixJs(replacement) : replacement;
    setFieldPathValue(iss.field_path, replaceOccurrenceSafely(curText, iss.found, cleanRep));
    auditState.issues.splice(idx, 1);

    populateFormFromState();
    renderLanguageAuditResults();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);
    showToast(`Diperbaiki: "${iss.found}" → "${cleanRep}"`, 'success');
}

function applyAllSafeAuditFixes() {
    capturePreActionUndoState();
    let applied = 0;
    const remaining = [];
    auditState.issues.forEach(iss => {
        if (iss.auto_fixable && Array.isArray(iss.suggestions) && iss.suggestions[0]) {
            const curText = getFieldPathValue(iss.field_path);
            if (typeof curText === 'string') {
                const updated = replaceOccurrenceSafely(curText, iss.found, iss.suggestions[0]);
                if (updated !== curText) {
                    setFieldPathValue(iss.field_path, updated);
                    applied++;
                    return;
                }
            }
        }
        remaining.push(iss);
    });
    auditState.issues = remaining;
    populateFormFromState();
    renderLanguageAuditResults();
    if (applied > 0) {
        commitCurrentUndoSnapshot();
        markArticleHistoryDirty(true);
    }
    showToast(`✨ ${applied} perbaikan aman berhasil diterapkan.`, 'success');
}

function ignoreAuditIssue(issueId) {
    auditState.issues = auditState.issues.filter(i => i.id !== issueId);
    renderLanguageAuditResults();
}

// =========================================================================
// 11. Settings, Source Parsing, AI Restructure, Auto-Italic & Production
// =========================================================================

function rebuildApaCitation() {
    syncStateFromInputs();
    const firstAuthor = (articleState.authors && articleState.authors[0] && articleState.authors[0].name)
        ? articleState.authors[0].name.trim().split(',')[0].trim().split(/\s+/).pop()
        : 'Author';
    const year = articleState.copyright_year || '2024';
    const title = (articleState.title_en || articleState.title_id || '').replace(/\.$/, '');
    const jTitleRaw = document.getElementById('cfg_journalTitle').value || 'Kisi Berkelanjutan: Sains Medis dan Kesehatan';
    const jTitle = jTitleRaw.replace(/Sains Medis Dan Kesehatan/g, 'Sains Medis dan Kesehatan');
    const vol = articleState.volume || '1';
    const num = articleState.issue_number || '1';
    const eloc = articleState.elocation_id || 'e76';
    const url = articleState.article_url || '';

    articleState.citation = `${firstAuthor} et al., (${year}). ${title}. ${jTitle}, ${vol}(${num}), ${eloc}. ${url}`;
    document.getElementById('f_citation').value = articleState.citation;
    markArticleHistoryDirty();
    showToast('Sitasi APA diperbarui.', 'success');
}

async function savePluginSettings() {
    showToast('Menyimpan pengaturan...', 'info');
    const fd = new FormData();
    ['geminiApiKey', 'geminiModel', 'eissn', 'journalTitle', 'journalShortFooter', 'publisherName', 'referenceStyle', 'formLanguageMode', 'retypesetNote', 'enableFullTextDigest', 'replaceDefaultAbstract'].forEach(k => {
        const el = document.getElementById('cfg_' + k);
        if (el) fd.append(k, el.value);
    });
    try {
        const res = await fetch(BASE_URL + '/saveSettings', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (data.ok) showToast(data.message, 'success');
        else showToast(data.error || 'Gagal menyimpan pengaturan.', 'error');
    } catch (e) {
        showToast('Error jaringan: ' + e.message, 'error');
    }
}

async function reserveZenodoDoi(force = false) {
    const cfg = BOOT.zenodoDoi || {};
    if (!cfg.available || !cfg.url) {
        showToast('Plugin kisiZenodo belum aktif pada jurnal ini.', 'error');
        return;
    }
    const subId = parseInt(articleState && articleState.submission_id ? articleState.submission_id : 0, 10);
    if (!subId) {
        showToast('Pilih artikel OJS terlebih dahulu sebelum Reserve DOI.', 'info');
        return;
    }
    if (!cfg.licensed) {
        showToast('kisiZenodo belum diaktifkan (Activation Token). Lengkapi pengaturan plugin kisiZenodo terlebih dahulu.', 'error');
        return;
    }
    if (force && !confirm('Pesan ulang DOI akan memperbarui draft Zenodo & mengunggah ulang file Production. Lanjutkan?')) {
        return;
    }

    const btn = document.getElementById('btnReserveZenodoDoi');
    const originalLabel = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '⏳ Memesan DOI...';
    }
    const envLabel = String(cfg.environment || '').toUpperCase();
    showToast(`🔖 Memesan DOI Zenodo${envLabel ? ' (' + envLabel + ')' : ''} — mengunggah file Production, mohon tunggu...`, 'info');

    try {
        const fd = new FormData();
        fd.append('submissionId', String(subId));
        fd.append('force', force ? '1' : '0');
        fd.append('csrfToken', cfg.csrfToken || '');
        const res = await fetch(cfg.url, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Csrf-Token': cfg.csrfToken || '', 'X-Requested-With': 'XMLHttpRequest' }
        });
        const raw = await res.text();
        let data = null;
        try { data = JSON.parse(raw); } catch (_e) { data = null; }
        if (!data) {
            showToast(`Respons server tidak valid (HTTP ${res.status}). Sesi login mungkin berakhir — muat ulang halaman.`, 'error');
            return;
        }
        if (!data.ok) {
            showToast(data.error || 'Gagal Reserve DOI Zenodo.', 'error');
            return;
        }

        capturePreActionUndoState();
        articleState.doi = data.doi || articleState.doi || '';
        const doiInput = document.getElementById('f_doi');
        if (doiInput) doiInput.value = articleState.doi;
        commitCurrentUndoSnapshot();
        markArticleHistoryDirty(true);
        showToast('🔖 ' + (data.message || ('DOI ' + data.doi + ' berhasil dipesan.')), 'success');
    } catch (e) {
        showToast('Error jaringan saat Reserve DOI: ' + e.message, 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = originalLabel;
        }
    }
}

async function parseOjsDocxFile() {
    const sel = document.getElementById('ojsDocxFileSelect');
    if (!sel || !sel.value) return;
    showToast('Mengekstrak isi .docx dari OJS...', 'info');
    const fd = new FormData();
    fd.append('submissionFileId', sel.value);
    await sendParseDocxRequest(fd);
}

async function uploadAndParseLocalDocx(inputEl) {
    if (!inputEl.files || !inputEl.files[0]) return;
    showToast('Mengunggah & mengekstrak file .docx lokal...', 'info');
    const fd = new FormData();
    fd.append('docx_file', inputEl.files[0]);
    await sendParseDocxRequest(fd);
    inputEl.value = '';
}

async function sendParseDocxRequest(formData) {
    try {
        capturePreActionUndoState();
        const res = await fetch(BASE_URL + '/parseDocx', { method: 'POST', body: formData, credentials: 'same-origin' });
        const data = await res.json();
        if (!data.ok) {
            showToast(data.error || 'Gagal mengekstrak .docx', 'error');
            return;
        }
        const p = data.parsed;
        if (p.article_type && (!articleState.article_type || articleState.article_type === 'ORIGINAL ARTICLE')) articleState.article_type = p.article_type;
        if (p.title_id && !articleState.title_id) articleState.title_id = p.title_id;
        if (p.title_en && !articleState.title_en) articleState.title_en = p.title_en;
        if (p.review_editor && !articleState.review_editor) articleState.review_editor = p.review_editor;
        if (p.received_date && !articleState.received_date) articleState.received_date = p.received_date;
        if (p.accepted_date && !articleState.accepted_date) articleState.accepted_date = p.accepted_date;
        if (p.published_date && !articleState.published_date) articleState.published_date = p.published_date;
        if (p.contributor_roles && !articleState.contributor_roles) articleState.contributor_roles = p.contributor_roles;
        if (p.footer_issue_line && !articleState.footer_issue_line) articleState.footer_issue_line = translateFooterMonthsToId(p.footer_issue_line);
        if (p.volume && !articleState.volume) articleState.volume = p.volume;
        if (p.issue_number && !articleState.issue_number) articleState.issue_number = p.issue_number;
        if (p.doi && !articleState.doi) articleState.doi = p.doi;
        if (p.keywords_id && !articleState.keywords_id) articleState.keywords_id = p.keywords_id;
        if (p.keywords_en && !articleState.keywords_en) articleState.keywords_en = p.keywords_en;
        if (p.sdgs_id && !articleState.sdgs_id) articleState.sdgs_id = p.sdgs_id;
        if (p.sdgs_en && !articleState.sdgs_en) articleState.sdgs_en = p.sdgs_en;
        if (p.authors && p.authors.length > 0 && (!articleState.authors || !articleState.authors[0].name)) {
            articleState.authors = p.authors;
            articleState.corresponding_name = p.corresponding_name || '';
            articleState.corresponding_email = p.corresponding_email || '';
        }
        if (p.abstract_id && (p.abstract_id.pendahuluan_metode || p.abstract_id.raw)) articleState.abstract_id = p.abstract_id;
        if (p.abstract_en && (p.abstract_en.intro_methods || p.abstract_en.raw)) articleState.abstract_en = p.abstract_en;
        articleState.sections = p.sections || articleState.sections;
        articleState.referensi = p.referensi || articleState.referensi;

        populateFormFromState();
        commitCurrentUndoSnapshot();
        markArticleHistoryDirty(true);
        closeSourceSwitcherModal();
        showToast('Berhasil mengekstrak naskah & tabel dari: ' + data.fileName, 'success');
    } catch (e) {
        showToast('Gagal memproses .docx: ' + e.message, 'error');
    }
}

async function runAutoItalicizeArticle() {
    syncStateFromInputs();
    syncReferencesFromInput(true);
    capturePreActionUndoState();
    showToast('✨ Menerapkan cetak miring Latin & bahasa Inggris...', 'info');
    const fd = await buildArticleFormData();
    try {
        const res = await fetch(BASE_URL + '/autoItalicize', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (data.ok && data.article) {
            const keptMode = getActiveFormLanguageModeJs();
            articleState = data.article;
            articleState.form_mode = keptMode;
            populateFormFromState();
            commitCurrentUndoSnapshot();
            markHistorySavedUi(data.saved_at || '');
            showToast(data.message || 'Auto-italic selesai.', 'success');
        } else {
            showToast(data.error || 'Gagal menjalankan auto-italic.', 'error');
        }
    } catch (e) {
        showToast('Error jaringan: ' + e.message, 'error');
    }
}

async function runAiRestructure() {
    syncStateFromInputs();
    capturePreActionUndoState();
    showToast('✨ Memproses restrukturisasi AI...', 'info');
    const fd = await buildArticleFormData();
    try {
        const res = await fetch(BASE_URL + '/aiRestructure', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (data.ok && data.article) {
            const keptMode = getActiveFormLanguageModeJs();
            articleState = data.article;
            articleState.form_mode = keptMode;
            populateFormFromState();
            commitCurrentUndoSnapshot();
            markHistorySavedUi(data.saved_at || '');
            showToast(data.message || 'Abstrak dirapikan.', 'success');
        } else {
            showToast(data.error || 'Gagal restrukturisasi AI.', 'error');
        }
    } catch (e) {
        showToast('Error jaringan AI: ' + e.message, 'error');
    }
}

function normalizeParagraphSpacingJs(str) {
    if (typeof str !== 'string') return '';
    return sanitizeStudioSymbolTextJs(str)
        .replace(/[\t\r\n\u00A0\u1680\u2000-\u200B\u202F\u205F\u3000]+/g, ' ')
        .replace(/ {2,}/g, ' ')
        .trim();
}

function autoNormalizeInputElement(el) {
    if (!el || typeof el.value !== 'string') return;
    const cleaned = normalizeParagraphSpacingJs(el.value);
    if (cleaned !== el.value) {
        el.value = cleaned;
        syncStateFromInputs();
    }
}

function normalizeAllArticleSpacing(showNotice = true) {
    syncStateFromInputs();
    syncReferencesFromInput(true);
    if (showNotice) capturePreActionUndoState();
    let changes = 0;
    const norm = val => {
        if (typeof val !== 'string') return val;
        const cleaned = normalizeParagraphSpacingJs(val);
        if (cleaned !== val) changes++;
        return cleaned;
    };

    ['article_type', 'title_id', 'title_en', 'keywords_id', 'keywords_en', 'sdgs_id', 'sdgs_en', 'citation',
     'review_editor', 'received_date', 'accepted_date', 'published_date', 'funding', 'competing_interests',
     'contributor_roles', 'corresponding_name', 'journal_short_footer', 'footer_issue_line', 'retypeset_note'].forEach(k => {
        if (typeof articleState[k] === 'string') articleState[k] = norm(articleState[k]);
    });
    if (typeof articleState.footer_issue_line === 'string') {
        const transFooter = translateFooterMonthsToId(articleState.footer_issue_line);
        if (transFooter !== articleState.footer_issue_line) {
            articleState.footer_issue_line = transFooter;
            changes++;
        }
    }
    if (Array.isArray(articleState.authors)) {
        articleState.authors.forEach(a => {
            if (a && typeof a.name === 'string') a.name = norm(a.name);
            if (a && typeof a.affiliation === 'string') a.affiliation = norm(a.affiliation);
        });
    }
    ['abstract_id', 'abstract_en'].forEach(abKey => {
        if (articleState[abKey] && typeof articleState[abKey] === 'object') {
            Object.keys(articleState[abKey]).forEach(sub => {
                if (typeof articleState[abKey][sub] === 'string') articleState[abKey][sub] = norm(articleState[abKey][sub]);
            });
        }
    });
    SECTION_KEYS.forEach(secKey => {
        const blocks = (articleState.sections && articleState.sections[secKey]) || [];
        blocks.forEach((blk, bIdx) => {
            if (typeof blk === 'string') { blocks[bIdx] = norm(blk); }
            else if (blk && typeof blk === 'object') {
                ['text', 'caption', 'footnote'].forEach(bk => { if (typeof blk[bk] === 'string') blk[bk] = norm(blk[bk]); });
                if (Array.isArray(blk.rows)) {
                    blk.rows.forEach(row => {
                        if (!Array.isArray(row)) return;
                        row.forEach((cell, cIdx) => {
                            if (cell && typeof cell === 'object' && typeof cell.text === 'string') cell.text = norm(cell.text);
                            else if (typeof cell === 'string') row[cIdx] = norm(cell);
                        });
                    });
                }
            }
        });
    });
    if (Array.isArray(articleState.referensi)) {
        articleState.referensi = articleState.referensi.map(r => stripRefPrefixJs(norm(r))).filter(Boolean);
    }

    if (changes > 0) {
        populateFormFromState();
        if (showNotice) {
            commitCurrentUndoSnapshot();
            markArticleHistoryDirty(true);
        }
        if (Array.isArray(auditState.issues) && auditState.issues.length > 0) {
            auditState.issues = auditState.issues.filter(i => i.category !== 'spasi_ganda');
            renderLanguageAuditResults();
        }
    }
    if (showNotice) {
        showToast(changes > 0 ? `✂️ ${changes} bagian dirapikan ke 1 spasi tunggal.` : '✅ Seluruh paragraf sudah rapi.', 'success');
    }
    return changes;
}

async function downloadGeneratedFile(endpointOp) {
    normalizeAllArticleSpacing(false);
    const isDocx = endpointOp === 'generateDocx';
    const isPdf = endpointOp === 'generatePdf';
    const loadingMsg = isPdf
        ? '⏳ Menyiapkan file PDF Template 2026...'
        : (isDocx ? '⏳ Menyiapkan file DOCX Template 2026...' : '⏳ Menyiapkan file JATS XML...');
    showToast(loadingMsg, 'info');
    const safeEloc = String(articleState.elocation_id || ('e' + (articleState.submission_id || '76'))).replace(/[^a-zA-Z0-9_-]/g, '') || 'e76';
    const fallbackName = isPdf
        ? `Kisi_Berkelanjutan_${safeEloc}_Layout2026.pdf`
        : (isDocx ? `Kisi_Berkelanjutan_${safeEloc}_Layout2026.docx` : `Kisi_Berkelanjutan_${safeEloc}_JATS.xml`);

    try {
        const fd = await buildArticleFormData();
        const res = await fetch(BASE_URL + '/' + endpointOp, { method: 'POST', body: fd, credentials: 'same-origin' });
        if (!res.ok) {
            showToast(`Gagal mengunduh file (HTTP ${res.status}).`, 'error');
            return;
        }
        const contentType = (res.headers.get('Content-Type') || '').toLowerCase();
        if (contentType.includes('text/html')) {
            showToast('Sesi login OJS berakhir. Muat ulang halaman.', 'error');
            return;
        }

        let fileName = fallbackName;
        const cd = res.headers.get('Content-Disposition') || '';
        const mUtf8 = cd.match(/filename\*=UTF-8''([^;\r\n]+)/i);
        const mPlain = cd.match(/filename="?([^";\r\n]+)"?/i);
        if (mUtf8 && mUtf8[1]) {
            try { fileName = decodeURIComponent(mUtf8[1].trim()); } catch (_e) { fileName = mUtf8[1].trim(); }
        } else if (mPlain && mPlain[1]) {
            fileName = mPlain[1].trim();
        }

        const blob = await res.blob();
        if (!blob || blob.size === 0) {
            showToast('File unduhan kosong.', 'error');
            return;
        }
        const objUrl = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = objUrl;
        a.download = fileName;
        a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(() => URL.revokeObjectURL(objUrl), 2000);

        const doneMsg = isPdf
            ? '📑 File PDF Template 2026 diunduh.'
            : (isDocx ? '📄 File DOCX Template 2026 diunduh.' : '🧬 File JATS XML diunduh.');
        showToast(doneMsg, 'success');
        markHistorySavedUi(new Date().toISOString());
    } catch (e) {
        showToast('Error jaringan saat unduh: ' + e.message, 'error');
    }
}

async function loadFullTextDigestPreview() {
    normalizeAllArticleSpacing(false);
    toggleRightInspector(true, 'preview');
    const box = document.getElementById('fullTextDigestPreviewBox');
    if (box) box.innerHTML = '<div style="padding:24px;text-align:center;color:var(--kisi-muted);">⏳ Membangun JATS 1.2 XML &amp; merender HTML...</div>';
    try {
        const fd = await buildArticleFormData();
        const res = await fetch(BASE_URL + '/previewFullText', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (box) {
            box.innerHTML = (data.ok && data.html)
                ? data.html
                : '<div style="color:#b91c1c;">Gagal memuat pratinjau: ' + escapeHtml(data.error || 'Unknown error') + '</div>';
        }
    } catch (e) {
        if (box) box.innerHTML = '<div style="color:#b91c1c;">Error: ' + escapeHtml(e.message) + '</div>';
    }
}

let activeZenodoPublishContext = null;

async function saveDirectlyToOjsGalley() {
    normalizeAllArticleSpacing(false);
    const btn = document.getElementById('btnSaveToGalleyOjs');
    const origLabel = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '⏳ Menyimpan Galley + PDF...';
    }
    const hasCover = !!findSelectedCoverInfo();
    showToast(
        hasCover
            ? '🚀 Menyimpan JATS XML, DOCX, PDF Galley, References & Cover Image ke OJS...'
            : '🚀 Menyimpan JATS XML, DOCX, PDF Galley & References ke OJS...',
        'info'
    );
    try {
        await ensureSelectedTableCoverUploaded();
        const fd = await buildArticleFormData({ syncReferences: '1' });
        const res = await fetch(BASE_URL + '/saveToGalley', { method: 'POST', body: fd, credentials: 'same-origin' });
        const raw = await res.text();
        let data = null;
        try { data = JSON.parse(raw); } catch (_e) { data = null; }
        if (!data) {
            showToast(`Respons server tidak valid (HTTP ${res.status}). Muat ulang halaman lalu coba lagi.`, 'error');
            return;
        }
        if (data.ok) {
            markHistorySavedUi(data.saved_at || '');
            showToast(data.message, 'success');
            const zCfg = BOOT.zenodoDoi || {};
            if (data.pdf_galley_id && data.zenodo_ready && zCfg.publishUrl) {
                openZenodoPublishConfirmModal(data);
            }
        } else {
            showToast(data.error || 'Gagal menyimpan ke Galley OJS.', 'error');
        }
    } catch (e) {
        showToast('Error simpan Galley OJS: ' + e.message, 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = origLabel;
        }
    }
}

function ensureZenodoPublishModalDom() {
    let backdrop = document.getElementById('zenodoPublishModalBackdrop');
    if (backdrop) return backdrop;
    backdrop = document.createElement('div');
    backdrop.id = 'zenodoPublishModalBackdrop';
    backdrop.className = 'studio-modal-backdrop';
    backdrop.setAttribute('role', 'dialog');
    backdrop.setAttribute('aria-modal', 'true');
    backdrop.setAttribute('aria-label', 'Konfirmasi Register DOI Permanen Zenodo');
    backdrop.addEventListener('click', ev => {
        if (ev.target === backdrop) closeZenodoPublishConfirmModal();
    });
    backdrop.innerHTML = `
        <div class="studio-modal" style="max-width:560px;" onclick="event.stopPropagation()">
            <div class="studio-modal-header">
                <h2 id="zenodoPublishModalTitle">🌐 Register DOI Permanen Zenodo</h2>
                <button type="button" class="btn-topbar" onclick="closeZenodoPublishConfirmModal()" aria-label="Tutup">✕</button>
            </div>
            <div class="studio-modal-body" id="zenodoPublishModalBody"></div>
        </div>
    `;
    document.body.appendChild(backdrop);
    return backdrop;
}

function openZenodoPublishConfirmModal(galleyData) {
    activeZenodoPublishContext = galleyData || null;
    const backdrop = ensureZenodoPublishModalDom();
    const body = document.getElementById('zenodoPublishModalBody');
    const titleEl = document.getElementById('zenodoPublishModalTitle');
    if (!body) return;

    const subId = parseInt(galleyData.submission_id || (articleState && articleState.submission_id) || 0, 10);
    const isPublished = String(galleyData.zenodo_status || '') === 'published';
    const envRaw = String(galleyData.zenodo_environment || (BOOT.zenodoDoi && BOOT.zenodoDoi.environment) || '').toLowerCase();
    const envLabel = envRaw ? envRaw.toUpperCase() : 'ZENODO';
    const envCls = envRaw === 'production' ? 'is-prod' : 'is-sandbox';
    const engineLabel = galleyData.pdf_engine === 'libreoffice'
        ? 'LibreOffice DOCX→PDF'
        : ('Built-in Vector PDF 2026' + (galleyData.pdf_pages ? (' · ' + galleyData.pdf_pages + ' hal.') : ''));
    const pdfStatusLabel = galleyData.pdf_replaced
        ? `Galley PDF #${galleyData.pdf_galley_id} (file PDF lama berhasil ditimpa)`
        : `Galley PDF #${galleyData.pdf_galley_id} (baru dibuat)`;
    const existingDoi = String(galleyData.zenodo_doi || (articleState && articleState.doi) || '').trim();
    const savedList = Array.isArray(galleyData.created_items) ? galleyData.created_items : [];

    if (titleEl) {
        titleEl.textContent = isPublished
            ? '🔄 Galley PDF Diperbarui — Sync Metadata Zenodo'
            : '🌐 Galley PDF Siap — Register DOI Permanen Zenodo';
    }

    const previewLinkHtml = galleyData.pdf_view_url
        ? `<a href="${escapeHtml(galleyData.pdf_view_url)}" target="_blank" rel="noopener" class="btn btn-outline btn-xs">👁️ Pratinjau PDF Galley ↗</a>`
        : '';

    const itemsHtml = savedList.length
        ? `<ul class="zenodo-confirm-list">${savedList.map(it => `<li>✓ ${escapeHtml(String(it))}</li>`).join('')}</ul>`
        : '';

    const statusNoticeHtml = isPublished
        ? `<div class="zenodo-warning-box is-info">
               <strong>Artikel #${subId} sudah berstatus Published di Zenodo</strong>${existingDoi ? ` (DOI: <code>${escapeHtml(existingDoi)}</code>)` : ''}.
               File PDF Galley di OJS sudah diperbarui. Klik tombol di bawah untuk menyinkronkan ulang metadata terbaru ke Zenodo tanpa mengubah nomor DOI permanen.
           </div>`
        : `<div class="zenodo-warning-box">
               <strong>Perhatian — Aksi Permanen (${escapeHtml(envLabel)}):</strong>
               Setelah DOI diregister permanen, file <strong>PDF Galley</strong> akan diunggah &amp; dikunci permanen di Zenodo (tidak bisa dihapus/diganti), serta status DOI di OJS otomatis berubah menjadi <strong>Registered</strong>.${existingDoi ? `<br>DOI Draft terdeteksi: <code>${escapeHtml(existingDoi)}</code>` : '<br>Draft Zenodo baru + DOI resmi akan dibuat &amp; diterbitkan otomatis.'}
           </div>`;

    body.innerHTML = `
        <div class="zenodo-confirm-meta">
            <span class="zenodo-env-pill ${envCls}">● ${escapeHtml(envLabel)}</span>
            <span class="zenodo-env-pill is-neutral">📑 ${escapeHtml(engineLabel)}</span>
            ${previewLinkHtml}
        </div>
        <div style="font-size:12.5px;font-weight:600;color:var(--kisi-text);">✓ ${escapeHtml(pdfStatusLabel)}</div>
        ${itemsHtml}
        ${statusNoticeHtml}
        <div id="zenodoPublishModalResult" class="zenodo-result-box" style="display:none;"></div>
        <div class="zenodo-confirm-actions" id="zenodoPublishModalActions">
            <button type="button" class="btn btn-outline" id="btnZenodoPublishSkip" onclick="closeZenodoPublishConfirmModal()">✓ Simpan ke Galley Saja Dulu</button>
            <button type="button" class="btn btn-primary" id="btnZenodoPublishConfirm" onclick="executeZenodoPermanentDoiPublish()">
                ${isPublished ? '🔄 Sync Ulang Metadata Zenodo' : '🌐 Ya, Register DOI Permanen Sekarang'}
            </button>
        </div>
    `;

    backdrop.classList.add('is-open');
}

function closeZenodoPublishConfirmModal() {
    const backdrop = document.getElementById('zenodoPublishModalBackdrop');
    if (backdrop) backdrop.classList.remove('is-open');
}

async function executeZenodoPermanentDoiPublish() {
    const ctx = activeZenodoPublishContext || {};
    const zCfg = BOOT.zenodoDoi || {};
    const subId = parseInt(ctx.submission_id || (articleState && articleState.submission_id) || 0, 10);
    if (!subId || !zCfg.publishUrl) {
        showToast('Endpoint publishDoiJson kisiZenodo tidak tersedia.', 'error');
        return;
    }

    const confirmBtn = document.getElementById('btnZenodoPublishConfirm');
    const skipBtn = document.getElementById('btnZenodoPublishSkip');
    const resultBox = document.getElementById('zenodoPublishModalResult');
    const origBtnHtml = confirmBtn ? confirmBtn.innerHTML : '';
    const isPublished = String(ctx.zenodo_status || '') === 'published';

    if (confirmBtn) {
        confirmBtn.disabled = true;
        confirmBtn.innerHTML = isPublished ? '⏳ Menyinkronkan Metadata...' : '⏳ Mengunggah PDF & Register DOI...';
    }
    if (skipBtn) skipBtn.disabled = true;
    if (resultBox) {
        resultBox.style.display = 'none';
        resultBox.className = 'zenodo-result-box';
        resultBox.innerHTML = '';
    }

    showToast(
        isPublished
            ? '🔄 Menyinkronkan ulang metadata ke Zenodo...'
            : '🌐 Mengunggah PDF Galley & mendaftarkan DOI permanen ke Zenodo...',
        'info'
    );

    try {
        const fd = new FormData();
        fd.append('submissionId', String(subId));
        fd.append('csrfToken', zCfg.csrfToken || '');
        const res = await fetch(zCfg.publishUrl, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Csrf-Token': zCfg.csrfToken || '', 'X-Requested-With': 'XMLHttpRequest' }
        });
        const raw = await res.text();
        let data = null;
        try { data = JSON.parse(raw); } catch (_e) { data = null; }
        if (!data) {
            throw new Error(`Respons server tidak valid (HTTP ${res.status}). Sesi login mungkin berakhir.`);
        }
        if (!data.ok) {
            throw new Error(data.error || 'Gagal mendaftarkan DOI permanen di Zenodo.');
        }

        if (data.doi) {
            capturePreActionUndoState();
            articleState.doi = data.doi;
            const doiInput = document.getElementById('f_doi');
            if (doiInput) doiInput.value = data.doi;
            commitCurrentUndoSnapshot();
            markArticleHistoryDirty(true);
            saveArticleHistoryNow(false);
        }

        const doiLink = data.doiUrl
            ? `<a href="${escapeHtml(data.doiUrl)}" target="_blank" rel="noopener"><strong>${escapeHtml(data.doi)}</strong> ↗</a>`
            : `<strong>${escapeHtml(data.doi || '-')}</strong>`;
        const zenLink = data.zenodoUrl
            ? ` &middot; <a href="${escapeHtml(data.zenodoUrl)}" target="_blank" rel="noopener">Zenodo Record #${escapeHtml(data.recordId || '')} ↗</a>`
            : '';

        if (resultBox) {
            resultBox.className = 'zenodo-result-box is-success';
            resultBox.style.display = 'block';
            resultBox.innerHTML = `✅ ${escapeHtml(data.message || 'DOI permanen berhasil terdaftar.')}<div style="margin-top:6px;">DOI: ${doiLink}${zenLink}</div>`;
        }
        if (confirmBtn) {
            confirmBtn.style.display = 'none';
        }
        if (skipBtn) {
            skipBtn.disabled = false;
            skipBtn.textContent = '✓ Selesai & Tutup';
        }
        showToast('🌐 ' + (data.message || ('DOI permanen ' + (data.doi || '') + ' aktif.')), 'success');
    } catch (err) {
        if (resultBox) {
            resultBox.className = 'zenodo-result-box is-error';
            resultBox.style.display = 'block';
            resultBox.textContent = '⚠ ' + (err && err.message ? err.message : String(err));
        }
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.innerHTML = origBtnHtml;
        }
        if (skipBtn) skipBtn.disabled = false;
        showToast('Gagal Register DOI Permanen: ' + (err && err.message ? err.message : String(err)), 'error');
    }
}

// =========================================================================
// 11B. Full-Manuscript Find & Replace Bar
// =========================================================================

function toggleFindReplaceBar(forceOpen = null) {
    const bar = document.getElementById('studioFindReplaceBar');
    const btn = document.getElementById('btnOpenFindReplace');
    if (!bar) return;
    const willOpen = (forceOpen === null) ? !bar.classList.contains('is-open') : !!forceOpen;
    bar.classList.toggle('is-open', willOpen);
    if (btn) btn.classList.toggle('btn-teal', willOpen);
    if (willOpen) {
        const qInp = document.getElementById('findQueryInput');
        if (qInp) {
            setTimeout(() => { qInp.focus(); qInp.select(); }, 15);
            refreshFindMatches(false);
        }
    }
}

function collectFindableSlots() {
    syncStateFromInputs();
    syncReferencesFromInput(true);
    const slots = [];
    const pushSimple = (view, domId, langPanel, path, getText, setText) => {
        slots.push({ view, domId, langPanel, path, getText, setText });
    };

    pushSimple('view-metadata', 'f_title_id', 'id', 'title_id', () => String(articleState.title_id || ''), v => { articleState.title_id = v; });
    pushSimple('view-metadata', 'f_title_en', 'en', 'title_en', () => String(articleState.title_en || ''), v => { articleState.title_en = v; });
    pushSimple('view-metadata', 'f_citation', null, 'citation', () => String(articleState.citation || ''), v => { articleState.citation = v; });
    pushSimple('view-metadata', 'f_review_editor', null, 'review_editor', () => String(articleState.review_editor || ''), v => { articleState.review_editor = v; });
    pushSimple('view-metadata', 'f_funding', null, 'funding', () => String(articleState.funding || ''), v => { articleState.funding = v; });
    pushSimple('view-metadata', 'f_competing_interests', null, 'competing_interests', () => String(articleState.competing_interests || ''), v => { articleState.competing_interests = v; });
    pushSimple('view-metadata', 'f_contributor_roles', null, 'contributor_roles', () => String(articleState.contributor_roles || ''), v => { articleState.contributor_roles = v; });
    pushSimple('view-metadata', 'f_retypeset_note', null, 'retypeset_note', () => String(articleState.retypeset_note || ''), v => { articleState.retypeset_note = v; });

    pushSimple('view-abstracts', 'f_ab_id_pm', 'id', 'abstract_id.pendahuluan_metode', () => String((articleState.abstract_id && articleState.abstract_id.pendahuluan_metode) || ''), v => { if (!articleState.abstract_id) articleState.abstract_id = {}; articleState.abstract_id.pendahuluan_metode = v; });
    pushSimple('view-abstracts', 'f_ab_id_hasil', 'id', 'abstract_id.hasil', () => String((articleState.abstract_id && articleState.abstract_id.hasil) || ''), v => { if (!articleState.abstract_id) articleState.abstract_id = {}; articleState.abstract_id.hasil = v; });
    pushSimple('view-abstracts', 'f_ab_id_kes', 'id', 'abstract_id.kesimpulan_saran', () => String((articleState.abstract_id && articleState.abstract_id.kesimpulan_saran) || ''), v => { if (!articleState.abstract_id) articleState.abstract_id = {}; articleState.abstract_id.kesimpulan_saran = v; });
    pushSimple('view-abstracts', 'f_keywords_id', 'id', 'keywords_id', () => String(articleState.keywords_id || ''), v => { articleState.keywords_id = v; });
    pushSimple('view-abstracts', 'f_sdgs_id', 'id', 'sdgs_id', () => String(articleState.sdgs_id || ''), v => { articleState.sdgs_id = v; });

    pushSimple('view-abstracts', 'f_ab_en_im', 'en', 'abstract_en.intro_methods', () => String((articleState.abstract_en && articleState.abstract_en.intro_methods) || ''), v => { if (!articleState.abstract_en) articleState.abstract_en = {}; articleState.abstract_en.intro_methods = v; });
    pushSimple('view-abstracts', 'f_ab_en_res', 'en', 'abstract_en.results', () => String((articleState.abstract_en && articleState.abstract_en.results) || ''), v => { if (!articleState.abstract_en) articleState.abstract_en = {}; articleState.abstract_en.results = v; });
    pushSimple('view-abstracts', 'f_ab_en_conc', 'en', 'abstract_en.conclusions_recommendations', () => String((articleState.abstract_en && articleState.abstract_en.conclusions_recommendations) || ''), v => { if (!articleState.abstract_en) articleState.abstract_en = {}; articleState.abstract_en.conclusions_recommendations = v; });
    pushSimple('view-abstracts', 'f_keywords_en', 'en', 'keywords_en', () => String(articleState.keywords_en || ''), v => { articleState.keywords_en = v; });
    pushSimple('view-abstracts', 'f_sdgs_en', 'en', 'sdgs_en', () => String(articleState.sdgs_en || ''), v => { articleState.sdgs_en = v; });

    getActiveSectionKeys().forEach(secKey => {
        const blocks = Array.isArray(articleState.sections && articleState.sections[secKey]) ? articleState.sections[secKey] : [];
        blocks.forEach((blk, bIdx) => {
            if (!blk || typeof blk !== 'object') return;
            if (blk.type === 'table') {
                slots.push({
                    view: 'view-body', secKey, bIdx, richTarget: 'caption',
                    path: `sections.${secKey}.${bIdx}.caption`,
                    getText: () => String(blk.caption || ''),
                    setText: v => { blk.caption = v; }
                });
                (blk.rows || []).forEach((r, rIdx) => {
                    (r || []).forEach((c, cIdx) => {
                        if (!c || c.vmerge === 'continue') return;
                        slots.push({
                            view: 'view-body', secKey, bIdx, richTarget: 'table-cell', rowIdx: rIdx, colIdx: cIdx,
                            path: `sections.${secKey}.${bIdx}.rows.${rIdx}.${cIdx}.text`,
                            getText: () => String(c.text || ''),
                            setText: v => { c.text = v; }
                        });
                    });
                });
                slots.push({
                    view: 'view-body', secKey, bIdx, richTarget: 'footnote',
                    path: `sections.${secKey}.${bIdx}.footnote`,
                    getText: () => String(blk.footnote || ''),
                    setText: v => { blk.footnote = v; }
                });
            } else if (blk.type === 'image') {
                slots.push({
                    view: 'view-body', secKey, bIdx, richTarget: 'caption',
                    path: `sections.${secKey}.${bIdx}.caption`,
                    getText: () => String(blk.caption || ''),
                    setText: v => { blk.caption = v; }
                });
                slots.push({
                    view: 'view-body', secKey, bIdx, richTarget: 'alt',
                    path: `sections.${secKey}.${bIdx}.alt`,
                    getText: () => String(blk.alt || ''),
                    setText: v => { blk.alt = v; }
                });
            } else {
                slots.push({
                    view: 'view-body', secKey, bIdx, richTarget: '',
                    path: `sections.${secKey}.${bIdx}.text`,
                    getText: () => String(blk.text || ''),
                    setText: v => { blk.text = v; }
                });
            }
        });
    });

    const refs = Array.isArray(articleState.referensi) ? articleState.referensi : [];
    refs.forEach((_, rIdx) => {
        slots.push({
            view: 'view-references', domId: 'f_referensi', refIndex: rIdx,
            path: `referensi.${rIdx}`,
            getText: () => String(articleState.referensi[rIdx] || ''),
            setText: v => { articleState.referensi[rIdx] = v; }
        });
    });

    return slots;
}

function computeInlineTagIntervals(str) {
    const intervals = [];
    const rx = /<\s*\/?\s*(?:i|em|b|strong|sup|sub)\s*>/gi;
    let m;
    while ((m = rx.exec(str)) !== null) {
        intervals.push([m.index, m.index + m[0].length]);
    }
    return intervals;
}

function rawOffsetToPlainOffset(rawText, rawOffset) {
    let plain = 0;
    let i = 0;
    const intervals = computeInlineTagIntervals(rawText);
    let ivIdx = 0;
    while (i < rawOffset && i < rawText.length) {
        while (ivIdx < intervals.length && intervals[ivIdx][1] <= i) ivIdx++;
        if (ivIdx < intervals.length && i >= intervals[ivIdx][0] && i < intervals[ivIdx][1]) {
            i = intervals[ivIdx][1];
            continue;
        }
        plain++;
        i++;
    }
    return plain;
}

function selectPlainRangeInRichEditor(editorEl, plainStart, plainEnd, stealFocus = true) {
    if (!editorEl) return;
    if (stealFocus) editorEl.focus();
    const sel = window.getSelection();
    if (!sel) return;
    const range = document.createRange();
    let startSet = false;
    let endSet = false;
    let cursor = 0;

    function walk(node) {
        if (startSet && endSet) return;
        if (node.nodeType === Node.TEXT_NODE) {
            const len = (node.nodeValue || '').length;
            if (!startSet && plainStart >= cursor && plainStart <= cursor + len) {
                range.setStart(node, plainStart - cursor);
                startSet = true;
            }
            if (!endSet && plainEnd >= cursor && plainEnd <= cursor + len) {
                range.setEnd(node, plainEnd - cursor);
                endSet = true;
            }
            cursor += len;
            return;
        }
        if (node.nodeType === Node.ELEMENT_NODE) {
            if (node.tagName === 'BR') {
                cursor += 1;
                return;
            }
            for (const ch of Array.from(node.childNodes)) {
                walk(ch);
                if (startSet && endSet) return;
            }
        }
    }

    walk(editorEl);
    if (startSet && endSet && stealFocus) {
        sel.removeAllRanges();
        sel.addRange(range);
    }
}

function buildFindRegex() {
    const qInp = document.getElementById('findQueryInput');
    const query = qInp ? qInp.value : '';
    if (!query) return null;
    const caseSensitive = !!(document.getElementById('findCaseSensitive') && document.getElementById('findCaseSensitive').checked);
    const wholeWord = !!(document.getElementById('findWholeWord') && document.getElementById('findWholeWord').checked);
    const escaped = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const pat = wholeWord ? `(?<![\\p{L}\\p{N}_])${escaped}(?![\\p{L}\\p{N}_])` : escaped;
    try {
        return new RegExp(pat, caseSensitive ? 'gu' : 'giu');
    } catch (_e) {
        return new RegExp(escaped, caseSensitive ? 'g' : 'gi');
    }
}

function updateFindCounterLabel() {
    const lbl = document.getElementById('findMatchCounter');
    if (!lbl) return;
    const total = findReplaceMatches.length;
    if (total === 0) {
        const hasQ = !!(document.getElementById('findQueryInput') && document.getElementById('findQueryInput').value);
        lbl.textContent = hasQ ? '0 ditemukan' : '0 hasil';
        return;
    }
    const cur = findCurrentMatchIdx >= 0 ? (findCurrentMatchIdx + 1) : 1;
    lbl.textContent = `${cur} dari ${total} ditemukan`;
}

function refreshFindMatches(scrollFirst = true) {
    findReplaceMatches = [];
    const rx = buildFindRegex();
    if (!rx) {
        findCurrentMatchIdx = -1;
        updateFindCounterLabel();
        return;
    }

    const slots = collectFindableSlots();
    slots.forEach((slot, sIdx) => {
        const text = slot.getText();
        if (!text) return;
        const tagIntervals = computeInlineTagIntervals(text);
        rx.lastIndex = 0;
        let m;
        while ((m = rx.exec(text)) !== null) {
            if (m[0].length === 0) {
                rx.lastIndex++;
                continue;
            }
            const mStart = m.index;
            const mEnd = mStart + m[0].length;
            const insideTag = tagIntervals.some(([ts, te]) => mStart < te && mEnd > ts);
            if (!insideTag) {
                findReplaceMatches.push({ ...slot, slotIdx: sIdx, start: mStart, end: mEnd, matchedText: m[0] });
            }
        }
    });

    if (findReplaceMatches.length === 0) {
        findCurrentMatchIdx = -1;
    } else if (findCurrentMatchIdx < 0 || findCurrentMatchIdx >= findReplaceMatches.length) {
        findCurrentMatchIdx = 0;
    }
    updateFindCounterLabel();
    if (scrollFirst && findReplaceMatches.length > 0) {
        focusAndSelectFindMatch(findReplaceMatches[findCurrentMatchIdx], false);
    }
}

function findNavigateMatch(delta) {
    if (!findReplaceMatches.length) {
        refreshFindMatches(false);
    }
    if (!findReplaceMatches.length) {
        showToast('Tidak ada kecocokan ditemukan di seluruh naskah.', 'info');
        return;
    }
    if (findCurrentMatchIdx < 0) findCurrentMatchIdx = 0;
    else findCurrentMatchIdx = (findCurrentMatchIdx + delta + findReplaceMatches.length) % findReplaceMatches.length;
    updateFindCounterLabel();
    focusAndSelectFindMatch(findReplaceMatches[findCurrentMatchIdx], true);
}

function focusAndSelectFindMatch(match, stealFocus = true) {
    if (!match) return;
    if (match.langPanel && document.body.getAttribute('data-lang-view') !== match.langPanel && document.body.getAttribute('data-lang-view') !== 'both') {
        setStudioLangView('both');
    }
    if (match.view === 'view-body') {
        const blk = articleState.sections && articleState.sections[match.secKey] && articleState.sections[match.secKey][match.bIdx];
        if (blk && blk._ui_collapsed) {
            blk._ui_collapsed = false;
            renderBodySectionsEditor();
        }
        switchStudioView('view-body');
        setTimeout(() => {
            const itemEl = document.querySelector(`.block-item[data-sec-key="${match.secKey}"][data-b-idx="${match.bIdx}"]`);
            if (!itemEl) return;
            itemEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            itemEl.classList.remove('block-flash');
            void itemEl.offsetWidth;
            itemEl.classList.add('block-flash');

            if (match.richTarget === 'alt') {
                const altInp = itemEl.querySelector('input[placeholder*="Deskripsi singkat"]');
                if (altInp) {
                    if (stealFocus) { altInp.focus(); altInp.setSelectionRange(match.start, match.end); }
                }
                return;
            }
            let ed = null;
            if (match.richTarget === 'table-cell') {
                ed = itemEl.querySelector(`[data-rich-editor="1"][data-rich-target="table-cell"][data-row-idx="${match.rowIdx}"][data-col-idx="${match.colIdx}"]`);
            } else if (match.richTarget) {
                ed = itemEl.querySelector(`[data-rich-editor="1"][data-rich-target="${match.richTarget}"]`);
            } else {
                ed = itemEl.querySelector('[data-rich-editor="1"]');
            }
            if (ed) {
                const rawVal = match.getText();
                const plainStart = rawOffsetToPlainOffset(rawVal, match.start);
                const plainEnd = rawOffsetToPlainOffset(rawVal, match.end);
                selectPlainRangeInRichEditor(ed, plainStart, plainEnd, stealFocus);
            }
        }, 35);
        return;
    }

    switchStudioView(match.view);
    setTimeout(() => {
        const el = document.getElementById(match.domId);
        if (!el) return;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (!stealFocus) return;
        el.focus();
        if (match.view === 'view-references' && typeof match.refIndex === 'number') {
            const lines = (el.value || '').split(/\n/);
            let charOffset = 0;
            for (let li = 0; li < match.refIndex && li < lines.length; li++) {
                charOffset += lines[li].length + 1;
            }
            const rawLine = lines[match.refIndex] || '';
            const prefixLen = rawLine.length - stripRefPrefixJs(rawLine).length;
            const selStart = charOffset + prefixLen + match.start;
            const selEnd = charOffset + prefixLen + match.end;
            el.setSelectionRange(selStart, selEnd);
        } else if (typeof el.setSelectionRange === 'function') {
            el.setSelectionRange(match.start, match.end);
        }
    }, 35);
}

function replaceCurrentFindMatch() {
    if (!findReplaceMatches.length) {
        refreshFindMatches(false);
    }
    if (!findReplaceMatches.length) {
        showToast('Tidak ada kecocokan untuk diganti.', 'info');
        return;
    }
    const idx = Math.max(0, Math.min(findCurrentMatchIdx, findReplaceMatches.length - 1));
    const match = findReplaceMatches[idx];
    const repVal = (document.getElementById('findReplaceInput') && document.getElementById('findReplaceInput').value) || '';
    const fullStr = match.getText();
    if (typeof fullStr !== 'string') return;

    capturePreActionUndoState();
    const updated = fullStr.slice(0, match.start) + repVal + fullStr.slice(match.end);
    match.setText(updated);
    populateFormFromState();
    commitCurrentUndoSnapshot();
    markArticleHistoryDirty(true);

    refreshFindMatches(false);
    if (findReplaceMatches.length > 0) {
        findCurrentMatchIdx = Math.min(idx, findReplaceMatches.length - 1);
        updateFindCounterLabel();
        focusAndSelectFindMatch(findReplaceMatches[findCurrentMatchIdx], true);
    } else {
        updateFindCounterLabel();
    }
    showToast(`Teks "${match.matchedText}" diganti menjadi "${repVal}".`, 'success');
}

function replaceAllFindMatches() {
    const qInp = document.getElementById('findQueryInput');
    if (!qInp || !qInp.value) {
        showToast('Masukkan kata yang ingin dicari terlebih dahulu.', 'info');
        return;
    }
    const rx = buildFindRegex();
    if (!rx) return;
    const repVal = (document.getElementById('findReplaceInput') && document.getElementById('findReplaceInput').value) || '';
    const slots = collectFindableSlots();

    capturePreActionUndoState();
    let count = 0;
    slots.forEach(slot => {
        const text = slot.getText();
        if (!text) return;
        const tagIntervals = computeInlineTagIntervals(text);
        rx.lastIndex = 0;
        const hits = [];
        let m;
        while ((m = rx.exec(text)) !== null) {
            if (m[0].length === 0) { rx.lastIndex++; continue; }
            const ms = m.index;
            const me = ms + m[0].length;
            if (!tagIntervals.some(([ts, te]) => ms < te && me > ts)) {
                hits.push([ms, me]);
            }
        }
        if (hits.length > 0) {
            let nextText = text;
            for (let hi = hits.length - 1; hi >= 0; hi--) {
                const [s, e] = hits[hi];
                nextText = nextText.slice(0, s) + repVal + nextText.slice(e);
                count++;
            }
            slot.setText(nextText);
        }
    });

    if (count > 0) {
        populateFormFromState();
        commitCurrentUndoSnapshot();
        markArticleHistoryDirty(true);
        refreshFindMatches(false);
        showToast(`✅ ${count} kemunculan berhasil diganti di seluruh naskah.`, 'success');
    } else {
        showToast('Tidak ada kecocokan untuk diganti.', 'info');
    }
}

// =========================================================================
// 12. Boot, Global Shortcuts & Listeners
// =========================================================================

document.addEventListener('DOMContentLoaded', () => {
    restoreStudioThemePreference();
    populateFormFromState();
    initUndoHistoryBaseline();
    if (!BOOT.selectedSubmissionId) {
        openSourceSwitcherModal();
    }

    const wsEl = document.getElementById('studioWorkspace');
    if (wsEl) {
        wsEl.addEventListener('input', () => markArticleHistoryDirty());
        wsEl.addEventListener('change', () => markArticleHistoryDirty());
        wsEl.addEventListener('keydown', handleTableGridKeydown);
    }

    const bodyHost = document.getElementById('bodySectionsContainer');
    if (bodyHost) {
        bodyHost.addEventListener('mouseup', () => setTimeout(showTextFormatPopoverForRichSelection, 15));
        bodyHost.addEventListener('keyup', ev => {
            if (ev.target && ev.target.closest && ev.target.closest('[data-rich-editor="1"]')) {
                showTextFormatPopoverForRichSelection();
            }
        });
    }

    const findInputEl = document.getElementById('findQueryInput');
    if (findInputEl) {
        findInputEl.addEventListener('keydown', ev => {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                findNavigateMatch(ev.shiftKey ? -1 : 1);
            }
        });
    }

    document.addEventListener('mousedown', ev => {
        const pop = document.getElementById('kisiTextFormatPopover');
        if (pop && pop.classList.contains('is-open') && !pop.contains(ev.target)) {
            if (!(ev.target && ev.target.closest && ev.target.closest('[data-rich-editor="1"]'))) {
                hideTextFormatPopover();
            }
        }
        const expWrap = document.getElementById('exportDropdownWrap');
        if (expWrap && expWrap.classList.contains('is-open') && !expWrap.contains(ev.target)) {
            closeExportDropdown();
        }
    });

    document.addEventListener('keydown', ev => {
        const keyLower = String(ev.key || '').toLowerCase();
        const inFindOrSettings = Boolean(ev.target && ev.target.closest && (ev.target.closest('#studioFindReplaceBar') || ev.target.closest('#settingsDrawer')));
        if ((ev.ctrlKey || ev.metaKey) && !ev.altKey) {
            if (keyLower === 's') {
                ev.preventDefault();
                saveArticleHistoryNow(true);
                return;
            }
            if (keyLower === 'f') {
                ev.preventDefault();
                toggleFindReplaceBar(true);
                return;
            }
            if (!inFindOrSettings) {
                if (keyLower === 'z' && !ev.shiftKey) {
                    ev.preventDefault();
                    performUndo();
                    return;
                }
                if ((keyLower === 'z' && ev.shiftKey) || (keyLower === 'y' && !ev.shiftKey)) {
                    ev.preventDefault();
                    performRedo();
                    return;
                }
            }
        }
        if (ev.key === 'Escape') {
            hideTextFormatPopover();
            closeExportDropdown();
            closeSourceSwitcherModal();
            closeZenodoPublishConfirmModal();
            toggleSettingsDrawer(false);
            toggleFindReplaceBar(false);
        }
    });

    const scrollHost = document.getElementById('canvasScrollArea');
    if (scrollHost) scrollHost.addEventListener('scroll', hideTextFormatPopover, { passive: true });
});

window.addEventListener('pagehide', () => {
    const subId = parseInt(articleState && articleState.submission_id ? articleState.submission_id : 0, 10);
    if (!subId || !hasPendingHistorySave) return;
    try {
        syncStateFromInputs();
        syncReferencesFromInput(true);
        const fd = new FormData();
        fd.append('reason', 'autosave');
        fd.append('articleJson', serializeArticleForServer());
        fetch(BASE_URL + '/saveState', { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true });
    } catch (_e) {}
});

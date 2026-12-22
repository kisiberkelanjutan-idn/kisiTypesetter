/**
 * Kisi Berkelanjutan Typesetter — OJS 3.5 Editorial Production Workflow Shortcut
 *
 * Injects a native-looking "KisiTypesetter Studio" action button directly above
 * "Schedule For Publication" inside OJS 3.5's Editorial Workflow -> Production panel.
 * Strictly hidden on Submission, Review, Copyediting, Publication, and non-editorial views.
 */
(function () {
    'use strict';

    if (window.__kisiTypesetterProdShortcutInit) {
        return;
    }
    window.__kisiTypesetterProdShortcutInit = true;

    var cfg = window.KisiTypesetterWorkflowConfig || null;
    if (!cfg || !cfg.studioUrl) {
        return;
    }

    var WRAP_ID = 'kisi-typesetter-production-wrap';
    var BTN_ID = 'kisi-typesetter-production-btn';
    var STYLE_ID = 'kisi-typesetter-production-style';
    var syncTimer = null;

    function normText(str) {
        return String(str || '').replace(/\s+/g, ' ').trim().toLowerCase();
    }

    function isVisibleElement(el) {
        if (!el || !el.isConnected) {
            return false;
        }
        var style = window.getComputedStyle(el);
        if (!style || style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0') {
            return false;
        }
        var rect = el.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0;
    }

    function ensureStylesInjected() {
        if (document.getElementById(STYLE_ID)) {
            return;
        }
        var styleEl = document.createElement('style');
        styleEl.id = STYLE_ID;
        styleEl.textContent = [
            '#' + WRAP_ID + ' {',
            '  display: flex;',
            '  justify-content: flex-start;',
            '  list-style: none;',
            '  margin: 0;',
            '  padding: 0;',
            '  box-sizing: border-box;',
            '}',
            '#' + WRAP_ID + '.kisi-prod-fullwidth {',
            '  width: 100%;',
            '}',
            '#' + WRAP_ID + '.kisi-prod-fullwidth #' + BTN_ID + ' {',
            '  width: 100%;',
            '}',
            '#' + WRAP_ID + '.kisi-prod-needs-gap {',
            '  margin-bottom: 10px;',
            '}',
            '#' + BTN_ID + ' {',
            '  display: inline-flex;',
            '  align-items: center;',
            '  justify-content: center;',
            '  min-height: 36px;',
            '  padding: 0.5rem 1rem;',
            '  border-radius: 4px;',
            '  border: 1px solid #0d635c;',
            '  background-color: #0f766e;',
            '  color: #ffffff;',
            '  font-family: inherit;',
            '  font-size: 0.875rem;',
            '  font-weight: 700;',
            '  line-height: 1.25rem;',
            '  text-align: center;',
            '  text-decoration: none;',
            '  white-space: nowrap;',
            '  box-sizing: border-box;',
            '  cursor: pointer;',
            '  transition: background-color 0.15s ease, border-color 0.15s ease, box-shadow 0.15s ease;',
            '}',
            '#' + BTN_ID + ':hover, #' + BTN_ID + ':focus-visible {',
            '  background-color: #115e59;',
            '  border-color: #0f4c48;',
            '  color: #ffffff;',
            '  text-decoration: none;',
            '  box-shadow: 0 2px 6px rgba(15, 118, 110, 0.25);',
            '  outline: none;',
            '}',
            '#' + BTN_ID + ':focus-visible {',
            '  box-shadow: 0 0 0 2px #ffffff, 0 0 0 4px #0f766e;',
            '}'
        ].join('\n');
        (document.head || document.documentElement).appendChild(styleEl);
    }

    function getActiveWorkflowScope() {
        var dialogs = document.querySelectorAll('[role="dialog"]');
        for (var i = dialogs.length - 1; i >= 0; i--) {
            if (isVisibleElement(dialogs[i])) {
                return dialogs[i];
            }
        }
        var wf = document.querySelector('.pkpWorkflow');
        if (wf && isVisibleElement(wf)) {
            return wf;
        }
        var main = document.querySelector('main');
        return main || document.body;
    }

    function resolveSubmissionId(scope) {
        var search = window.location.search || '';
        var path = window.location.pathname || '';

        var mSearch = search.match(/[?&](?:workflowSubmissionId|submissionId)=(\d+)/i);
        if (mSearch && mSearch[1]) {
            return mSearch[1];
        }

        var mPath = path.match(/\/workflow\/(?:index|access|production|submission|review|copyediting)\/(\d+)/i);
        if (mPath && mPath[1]) {
            return mPath[1];
        }

        if (scope) {
            var links = scope.querySelectorAll('a[href]');
            for (var i = 0; i < links.length; i++) {
                var href = links[i].getAttribute('href') || '';
                var mHref = href.match(/(?:workflowSubmissionId|submissionId)=(\d+)|\/workflow\/(?:index|access)\/(\d+)/i);
                if (mHref) {
                    return mHref[1] || mHref[2] || '';
                }
            }
        }

        return '';
    }

    function buildStudioHref(subId) {
        var baseUrl = String(cfg.studioUrl || '');
        if (!subId) {
            return baseUrl;
        }
        return baseUrl + (baseUrl.indexOf('?') === -1 ? '?' : '&') + 'submissionId=' + encodeURIComponent(subId);
    }

    function isScheduleButtonText(text) {
        var t = normText(text);
        return t === 'schedule for publication'
            || t === 'jadwalkan untuk penerbitan'
            || t === 'jadwalkan penerbitan'
            || t === 'jadwalkan untuk publikasi'
            || t === 'jadwalkan publikasi';
    }

    function isBackToCopyeditingText(text) {
        var t = normText(text);
        return t === 'back to copyediting'
            || t === 'kembali ke penyuntingan'
            || t === 'kembali ke copyediting';
    }

    function isProductionFilesHeading(text) {
        var t = normText(text);
        return t === 'production ready files'
            || t === 'berkas siap terbit'
            || t === 'file siap produksi'
            || t === 'berkas siap produksi';
    }

    function findScheduleOrFallbackButton(scope) {
        if (!scope) {
            return null;
        }
        var controls = scope.querySelectorAll('button, a');
        var fallbackBackBtn = null;

        for (var i = 0; i < controls.length; i++) {
            var el = controls[i];
            if (!el || el.id === BTN_ID || el.closest('#' + WRAP_ID) || !isVisibleElement(el)) {
                continue;
            }
            var txt = el.textContent || '';
            if (isScheduleButtonText(txt)) {
                return { button: el, kind: 'schedule' };
            }
            if (!fallbackBackBtn && isBackToCopyeditingText(txt)) {
                fallbackBackBtn = el;
            }
        }

        if (fallbackBackBtn) {
            return { button: fallbackBackBtn, kind: 'back_to_copyediting' };
        }
        return null;
    }

    function isProductionStageActive(scope) {
        var path = window.location.pathname || '';
        var search = window.location.search || '';

        if (/\/(?:decision\/record\/|authorDashboard|dashboard\/mySubmissions|dashboard\/reviewAssignments)/i.test(path)) {
            return false;
        }

        // 1. OJS 3.5 canonical workflowMenuKey parameter: workflow_5 = Production
        var mMenuKey = search.match(/[?&]workflowMenuKey=([^&#]+)/i);
        if (mMenuKey) {
            var menuKey = decodeURIComponent(mMenuKey[1] || '');
            return /^workflow_5(?:_|$)/i.test(menuKey);
        }

        // 2. Explicit stageId query parameter or /workflow/index/{subId}/{stageId}
        var mStageQuery = search.match(/[?&]stageId=(\d+)/i);
        if (mStageQuery) {
            return Number(mStageQuery[1]) === 5;
        }
        var mStagePath = path.match(/\/workflow\/index\/\d+\/(\d+)/i);
        if (mStagePath) {
            return Number(mStagePath[1]) === 5;
        }

        // 3. Active Workflow Dialog / Page Heading ("WORKFLOW: PRODUCTION")
        if (scope) {
            var headings = scope.querySelectorAll('h1, h2, h3, h4');
            var hasProductionFiles = false;
            for (var h = 0; h < headings.length; h++) {
                if (!isVisibleElement(headings[h])) {
                    continue;
                }
                var hTxt = normText(headings[h].textContent);
                if (headings[h].tagName === 'H1' || headings[h].tagName === 'H2') {
                    if (/^publication\s*:/.test(hTxt) || /\b(submission|pengajuan|review|penilaian|penelaahan|copyediting|penyuntingan)\b/.test(hTxt)) {
                        return false;
                    }
                    if (/workflow\s*:\s*(?:production|produksi)\b/.test(hTxt)) {
                        return true;
                    }
                }
                if (isProductionFilesHeading(hTxt)) {
                    hasProductionFiles = true;
                }
            }

            if (hasProductionFiles) {
                var found = findScheduleOrFallbackButton(scope);
                if (found) {
                    return true;
                }
            }
        }

        return false;
    }

    function hasOwnBoxPaddingOrBorder(el) {
        if (!el) {
            return false;
        }
        var cs = window.getComputedStyle(el);
        if (!cs) {
            return false;
        }
        var pTop = parseFloat(cs.paddingTop) || 0;
        var pLeft = parseFloat(cs.paddingLeft) || 0;
        var pRight = parseFloat(cs.paddingRight) || 0;
        var pBottom = parseFloat(cs.paddingBottom) || 0;
        var bBottom = parseFloat(cs.borderBottomWidth) || 0;
        var bTop = parseFloat(cs.borderTopWidth) || 0;
        return (pTop > 0 || pLeft > 0 || pRight > 0 || pBottom > 0 || bBottom > 0 || bTop > 0);
    }

    function resolveInsertionPoint(anchorBtn) {
        var parent = anchorBtn ? anchorBtn.parentElement : null;
        if (!parent) {
            return null;
        }

        // Handle <ul><li><button>Schedule For Publication</button></li></ul> lists cleanly
        if (parent.tagName === 'LI' && parent.parentElement && (parent.parentElement.tagName === 'UL' || parent.parentElement.tagName === 'OL')) {
            return { container: parent.parentElement, beforeNode: parent, wrapperTag: 'li' };
        }

        // Count visible sibling buttons/wrappers in parent excluding our own wrapper
        var otherActionSiblings = 0;
        for (var i = 0; i < parent.children.length; i++) {
            var ch = parent.children[i];
            if (ch === anchorBtn || ch.id === WRAP_ID || ch.id === BTN_ID) {
                continue;
            }
            if (isVisibleElement(ch)) {
                otherActionSiblings++;
            }
        }

        // Only step up to grandparent when `parent` is a bare unpadded single-button wrapper inside a
        // vertical action stack; if `parent` has its own section padding/border (as in OJS 3.5's
        // Production action panel), stay inside `parent` so both buttons stay strictly aligned!
        if (otherActionSiblings === 0 && parent.parentElement && parent.tagName === 'DIV' && !hasOwnBoxPaddingOrBorder(parent)) {
            var grand = parent.parentElement;
            if (grand.querySelectorAll('button, a').length >= 2) {
                return { container: grand, beforeNode: parent, wrapperTag: 'div' };
            }
        }

        return { container: parent, beforeNode: anchorBtn, wrapperTag: 'div' };
    }

    function removeExistingShortcut() {
        var existing = document.getElementById(WRAP_ID);
        if (existing && existing.parentNode) {
            existing.parentNode.removeChild(existing);
        }
    }

    function createStudioShortcutElement(href, wrapperTag) {
        var wrap = document.createElement(wrapperTag === 'li' ? 'li' : 'div');
        wrap.id = WRAP_ID;

        var link = document.createElement('a');
        link.id = BTN_ID;
        link.href = href;
        link.title = 'Buka KisiTypesetter Studio untuk naskah ini';
        link.textContent = String(cfg.buttonLabel || 'KisiTypesetter Studio');

        link.addEventListener('click', function () {
            var latestScope = getActiveWorkflowScope();
            link.href = buildStudioHref(resolveSubmissionId(latestScope));
        });
        link.addEventListener('mouseenter', function () {
            var latestScope = getActiveWorkflowScope();
            link.href = buildStudioHref(resolveSubmissionId(latestScope));
        });

        wrap.appendChild(link);
        return wrap;
    }

    function applyAnchorGeometry(wrap, btn, anchorBtn, container, needsGap) {
        if (!wrap || !btn || !anchorBtn || !container) {
            return;
        }
        var anchorRect = anchorBtn.getBoundingClientRect();
        var containerRect = container.getBoundingClientRect();
        var anchorStyle = window.getComputedStyle(anchorBtn);
        var containerStyle = window.getComputedStyle(container);

        var padL = containerStyle ? (parseFloat(containerStyle.paddingLeft) || 0) : 0;
        var padR = containerStyle ? (parseFloat(containerStyle.paddingRight) || 0) : 0;
        var innerContainerW = Math.max(0, containerRect.width - padL - padR);
        var isFullWidth = innerContainerW > 0 && anchorRect.width >= (innerContainerW * 0.94);

        wrap.classList.toggle('kisi-prod-needs-gap', needsGap);
        wrap.classList.toggle('kisi-prod-fullwidth', isFullWidth);

        if (isFullWidth) {
            btn.style.width = '100%';
            btn.style.minWidth = '';
        } else if (anchorRect.width > 80) {
            var exactW = Math.round(anchorRect.width) + 'px';
            btn.style.width = exactW;
            btn.style.minWidth = exactW;
        } else {
            btn.style.width = '';
            btn.style.minWidth = '';
        }

        if (anchorRect.height >= 28 && anchorRect.height <= 64) {
            btn.style.minHeight = Math.round(anchorRect.height) + 'px';
        }
        if (anchorStyle) {
            if (anchorStyle.borderRadius) {
                btn.style.borderRadius = anchorStyle.borderRadius;
            }
            if (anchorStyle.fontSize) {
                btn.style.fontSize = anchorStyle.fontSize;
            }
            if (anchorStyle.fontWeight) {
                btn.style.fontWeight = anchorStyle.fontWeight;
            }
            if (anchorStyle.lineHeight && anchorStyle.lineHeight !== 'normal') {
                btn.style.lineHeight = anchorStyle.lineHeight;
            }
            // Mirror horizontal alignment offset if the anchor button is centered or indented
            var anchorOffsetLeft = Math.round(anchorRect.left - (containerRect.left + padL));
            wrap.style.marginLeft = (anchorOffsetLeft > 1 && !isFullWidth) ? (anchorOffsetLeft + 'px') : '0px';
        }
    }

    function syncProductionShortcut() {
        var scope = getActiveWorkflowScope();
        if (!isProductionStageActive(scope)) {
            removeExistingShortcut();
            return;
        }

        var match = findScheduleOrFallbackButton(scope);
        if (!match || !match.button) {
            removeExistingShortcut();
            return;
        }

        var point = resolveInsertionPoint(match.button);
        if (!point || !point.container || !point.beforeNode) {
            return;
        }

        ensureStylesInjected();
        var subId = resolveSubmissionId(scope);
        var targetHref = buildStudioHref(subId);

        var existingWrap = document.getElementById(WRAP_ID);
        var containerStyle = window.getComputedStyle(point.container);
        var isFlexOrGrid = containerStyle && (containerStyle.display.indexOf('flex') !== -1 || containerStyle.display.indexOf('grid') !== -1);
        var rowGap = containerStyle ? String(containerStyle.rowGap || containerStyle.gap || '') : '';
        var needsGap = (!isFlexOrGrid || !rowGap || rowGap === 'normal' || rowGap === '0px');

        if (existingWrap && existingWrap.tagName.toLowerCase() !== point.wrapperTag) {
            removeExistingShortcut();
            existingWrap = null;
        }

        if (existingWrap) {
            var existingBtn = document.getElementById(BTN_ID);
            if (existingBtn && existingBtn.getAttribute('href') !== targetHref) {
                existingBtn.setAttribute('href', targetHref);
            }
            if (existingWrap.parentElement !== point.container || existingWrap.nextElementSibling !== point.beforeNode) {
                point.container.insertBefore(existingWrap, point.beforeNode);
            }
            applyAnchorGeometry(existingWrap, existingBtn, match.button, point.container, needsGap);
            return;
        }

        var wrap = createStudioShortcutElement(targetHref, point.wrapperTag);
        var newBtn = wrap.querySelector('#' + BTN_ID);
        point.container.insertBefore(wrap, point.beforeNode);
        applyAnchorGeometry(wrap, newBtn, match.button, point.container, needsGap);
    }

    function scheduleSync() {
        clearTimeout(syncTimer);
        syncTimer = setTimeout(syncProductionShortcut, 60);
    }

    function patchHistoryNavigation() {
        if (window.__kisiTypesetterHistoryPatched) {
            return;
        }
        window.__kisiTypesetterHistoryPatched = true;
        ['pushState', 'replaceState'].forEach(function (methodName) {
            var orig = window.history && window.history[methodName];
            if (typeof orig === 'function') {
                window.history[methodName] = function () {
                    var res = orig.apply(this, arguments);
                    scheduleSync();
                    return res;
                };
            }
        });
        window.addEventListener('popstate', scheduleSync);
        window.addEventListener('hashchange', scheduleSync);
    }

    function startObserver() {
        patchHistoryNavigation();
        syncProductionShortcut();

        if (typeof MutationObserver === 'function' && document.body) {
            var observer = new MutationObserver(function (mutations) {
                for (var i = 0; i < mutations.length; i++) {
                    var t = mutations[i].target;
                    if (t && t.id && (t.id === WRAP_ID || t.id === BTN_ID || t.id === STYLE_ID)) {
                        continue;
                    }
                    scheduleSync();
                    return;
                }
            });
            observer.observe(document.body, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startObserver);
    } else {
        startObserver();
    }
})();

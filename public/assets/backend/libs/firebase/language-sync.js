"use strict";

(function () {
    const config = document.getElementById('Firebase_Configuration_Config');
    if (!config) {
        return;
    }

    const LANGUAGE_CHANGED_EVENT = 'language_changed';
    const DEFAULT_LANGUAGE_CHANGED_EVENT = 'language:default-changed';
    const SYNC_MIN_INTERVAL_MS = 60000;
    const SYNC_RETRY_INTERVAL_MS = 10000;
    const SYNC_POLL_INTERVAL_MS = 300000;
    const BOOTSTRAP_TAB_LINK_SELECTOR = '[data-bs-toggle="pill"], [data-bs-toggle="tab"], [data-toggle="pill"], [data-toggle="tab"]';
    const LEGACY_TAB_LINK_SELECTOR = '.lang-link, .lang_link, .form-system-language-tab, .form-dynamic-language-tab';
    const TAB_LINK_SELECTOR = BOOTSTRAP_TAB_LINK_SELECTOR + ', ' + LEGACY_TAB_LINK_SELECTOR;
    const TAB_LIST_SELECTOR = 'ul, ol, .nav, [role="tablist"]';
    const FAQ_SCOPE_SELECTOR = '.faq-language-scope';
    const FAQ_TAB_SELECTOR = '.faq-language-tab[data-faq-lang]';
    const FAQ_PANE_SELECTOR = '.faq-language-pane[data-faq-lang]';
    const FAQ_ROW_LANGUAGE_INPUT_SELECTOR = '.faq-row-lang-input';
    const LEGACY_PANE_SELECTOR = '.lang-form, .lang_form, .form-system-language-form, .form-system-sub-title-language-form, .form-system-description-language-form';
    const LANGUAGE_PANE_SELECTOR = '.tab-pane, ' + LEGACY_PANE_SELECTOR + ', ' + FAQ_PANE_SELECTOR;
    const REQUIRABLE_FIELD_SELECTOR = 'input[name], textarea[name], select[name]';
    const SUBMITTABLE_FIELD_SELECTOR = 'input, textarea, select';
    const LANGUAGE_INPUT_SELECTOR = 'input[name^="lang"], input[name$="_lang[]"]';
    const AI_LANGUAGE_BUTTON_SELECTOR = 'button[data-lang]';
    const EDITOR_SELECTOR = '.quill-editor, .ql-container, .summernote, .note-editor, .text_editor_wrapper, [contenteditable="true"]';
    const DEFAULT_LANGUAGE_FIELD_CLASSES = ['product-title-default-language', 'product-description-default-language'];
    const LANGUAGE_CLASS_PATTERN = /-form$/;
    const DISABLED_MARKER = 'languageInactiveDisabled';
    const ORDER_MARKER = 'languageTabOrder';

    const isoLanguageCodes = readIsoLanguageCodes();
    let languageCodes = readLanguageCodes();
    let languageTokens = buildLanguageTokens();
    let currentDefaultLanguage = config.dataset.defaultLanguage || '';
    let currentActiveLanguages = readLanguageList(config.dataset.activeLanguages);
    let currentContentLanguages = readLanguageList(config.dataset.contentLanguages);
    let lastSyncedAt = Date.now();
    let lastSyncAttemptAt = 0;
    let isSyncing = false;
    let stateQueue = Promise.resolve();

    function sortByLength(codes) {
        return codes.filter(code => typeof code === 'string' && code.length > 0).sort((first, second) => second.length - first.length);
    }

    function readLanguageCodes() {
        try {
            const codes = JSON.parse(config.dataset.languageCodes || '[]');
            return Array.isArray(codes) ? sortByLength(codes) : [];
        } catch (e) {
            return [];
        }
    }

    function readIsoLanguageCodes() {
        try {
            const codes = JSON.parse(config.dataset.languageIsoCodes || '{}');
            return codes && typeof codes === 'object' && !Array.isArray(codes) ? codes : {};
        } catch (e) {
            return {};
        }
    }

    function readLanguageList(value) {
        if (Array.isArray(value)) {
            return value.filter(code => typeof code === 'string' && code.length > 0);
        }

        if (typeof value !== 'string' || value.length === 0) {
            return null;
        }

        try {
            const codes = JSON.parse(value);
            return Array.isArray(codes) ? codes.filter(code => typeof code === 'string' && code.length > 0) : null;
        } catch (e) {
            return null;
        }
    }

    function uniqueValues(values) {
        return Array.from(new Set(values));
    }

    function buildLanguageTokens() {
        const tokens = languageCodes.map(code => ({token: code, code}));
        Object.keys(isoLanguageCodes).forEach(code => {
            const isoCode = isoLanguageCodes[code];
            const isKnownToken = tokens.some(entry => entry.token === isoCode);
            if (typeof isoCode === 'string' && isoCode.length > 0 && !isKnownToken) {
                tokens.push({token: isoCode, code});
            }
        });

        return tokens.sort((first, second) => second.token.length - first.token.length);
    }

    function rememberLanguageCodes(codes) {
        languageCodes = sortByLength(uniqueValues([...languageCodes, ...codes]));
        languageTokens = buildLanguageTokens();
    }

    function toStoredLanguageCode(value) {
        if (typeof value !== 'string' || value.length === 0 || languageCodes.indexOf(value) !== -1) {
            return value || null;
        }

        const alias = languageTokens.find(entry => entry.token === value);
        return alias ? alias.code : value;
    }

    function escapeRegExp(value) {
        return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    function findLanguageTokenMatch(identifier) {
        for (const {token, code} of languageTokens) {
            const pattern = new RegExp('(^|[-_])' + escapeRegExp(token) + '(?=$|[-_])');
            if (pattern.test(identifier)) {
                return {code, template: identifier.replace(pattern, '$1{lang}')};
            }
        }

        return null;
    }

    function findLanguageMatch(reference, allowPrefix = true) {
        const identifier = (reference || '').trim().replace(/^[#.]/, '');
        if (identifier.length === 0) {
            return null;
        }

        const tokenMatch = findLanguageTokenMatch(identifier);
        if (tokenMatch || !allowPrefix) {
            return tokenMatch;
        }

        const prefix = languageTokens.find(entry => identifier.startsWith(entry.token));
        return prefix ? {code: prefix.code, template: '{lang}' + identifier.slice(prefix.token.length)} : null;
    }

    function findLanguageCodeIn(reference, allowPrefix = true) {
        const match = findLanguageMatch(reference, allowPrefix);
        return match ? match.code : null;
    }

    function getLinkTarget(link) {
        const href = link.getAttribute('href') || '';

        return link.getAttribute('data-bs-target')
            || link.getAttribute('data-target')
            || link.getAttribute('data-target-tab')
            || link.getAttribute('data-target-selector')
            || (href.startsWith('#') ? href : '');
    }

    function getLinkLanguageCode(link) {
        return toStoredLanguageCode(link.dataset.faqLang || link.dataset.lang)
            || findLanguageCodeIn(getLinkTarget(link))
            || findLanguageCodeIn(link.id);
    }

    function getPaneSelector(link) {
        const href = link.getAttribute('href') || '';
        const target = link.getAttribute('data-bs-target')
            || link.getAttribute('data-target')
            || link.getAttribute('data-target-tab')
            || (href.startsWith('#') ? href : '');

        return target.startsWith('#') && target.length > 1 ? target : null;
    }

    function getPaneLanguageCode(pane, allowIdPrefix) {
        if (pane.dataset.faqLang || pane.dataset.lang) {
            return toStoredLanguageCode(pane.dataset.faqLang || pane.dataset.lang);
        }

        const idCode = findLanguageCodeIn(pane.id, allowIdPrefix);
        if (idCode) {
            return idCode;
        }

        const languageClass = Array.from(pane.classList).find(name => LANGUAGE_CLASS_PATTERN.test(name) && findLanguageCodeIn(name, false));
        return languageClass ? findLanguageCodeIn(languageClass, false) : null;
    }

    function isInsideLanguagePane(element, boundary) {
        let ancestor = element.parentElement;
        while (ancestor && ancestor !== boundary) {
            if (ancestor.matches(LANGUAGE_PANE_SELECTOR) && getPaneLanguageCode(ancestor, false) !== null) {
                return true;
            }
            ancestor = ancestor.parentElement;
        }

        return false;
    }

    function findNearestElements(start, selector) {
        if (!selector) {
            return [];
        }

        try {
            let container = start.parentElement;
            while (container) {
                const elements = container.querySelectorAll(selector);
                if (elements.length > 0) {
                    return Array.from(elements);
                }
                container = container.parentElement;
            }
        } catch (e) {
            return [];
        }

        return [];
    }

    function findNearestPane(group, link) {
        return findNearestElements(group.container, getPaneSelector(link))[0] || null;
    }

    function getLegacyPaneScope(group) {
        const form = group.container.closest('form');
        if (form && form.querySelector(LEGACY_PANE_SELECTOR)) {
            return form;
        }

        let ancestor = group.container.parentElement;
        while (ancestor) {
            if (ancestor.querySelector(LEGACY_PANE_SELECTOR)) {
                return ancestor;
            }
            ancestor = ancestor.parentElement;
        }

        return null;
    }

    function findLegacyPanes(group, link, languageCode) {
        const scope = getLegacyPaneScope(group);
        if (!scope) {
            return [];
        }

        const panes = Array.from(scope.querySelectorAll(LEGACY_PANE_SELECTOR));
        const labelledPanes = panes.filter(pane => getPaneLanguageCode(pane, true) === languageCode);
        const unlabelledPanes = panes.filter(pane => getPaneLanguageCode(pane, true) === null);
        const linkCount = group.links.length;
        if (unlabelledPanes.length === 0 || unlabelledPanes.length % linkCount !== 0 || scope.matches('body, html')) {
            return labelledPanes;
        }

        const order = Number(link.dataset[ORDER_MARKER]);
        return [...labelledPanes, ...unlabelledPanes.filter((pane, index) => index % linkCount === order)];
    }

    function getLinkPanes(group, link, languageCode) {
        const panes = [];
        const targetPane = findNearestPane(group, link);
        if (targetPane) {
            panes.push(targetPane);
        }

        panes.push(...findNearestElements(group.container, link.getAttribute('data-target-selector')));

        if (group.scope) {
            panes.push(...Array.from(group.scope.querySelectorAll(FAQ_PANE_SELECTOR)).filter(pane => pane.dataset.faqLang === languageCode));
        }

        if (panes.length === 0 || link.matches(LEGACY_TAB_LINK_SELECTOR)) {
            panes.push(...findLegacyPanes(group, link, languageCode));
        }

        return uniqueValues(panes);
    }

    function findFieldCounterpart(field, sourcePane, targetPane) {
        const sameNameFields = Array.from(sourcePane.querySelectorAll(REQUIRABLE_FIELD_SELECTOR)).filter(candidate => candidate.name === field.name);
        const counterparts = Array.from(targetPane.querySelectorAll(REQUIRABLE_FIELD_SELECTOR)).filter(candidate => candidate.name === field.name);

        const sameNameCounterpart = counterparts[sameNameFields.indexOf(field)];
        if (sameNameCounterpart) {
            return sameNameCounterpart;
        }

        const sourceFields = Array.from(sourcePane.querySelectorAll(REQUIRABLE_FIELD_SELECTOR));
        const targetFields = Array.from(targetPane.querySelectorAll(REQUIRABLE_FIELD_SELECTOR));

        return sourceFields.length === targetFields.length ? targetFields[sourceFields.indexOf(field)] || null : null;
    }

    function moveRequiredFields(sourcePane, targetPane) {
        sourcePane.querySelectorAll(REQUIRABLE_FIELD_SELECTOR).forEach(field => {
            if (!field.required) {
                return;
            }

            const counterpart = findFieldCounterpart(field, sourcePane, targetPane);
            if (!counterpart || counterpart.required) {
                return;
            }

            field.required = false;
            counterpart.required = true;
        });
    }

    function moveDefaultLanguageClasses(sourcePane, targetPane) {
        DEFAULT_LANGUAGE_FIELD_CLASSES.forEach(className => {
            sourcePane.querySelectorAll('.' + className).forEach(field => {
                const counterpart = field.matches(REQUIRABLE_FIELD_SELECTOR) ? findFieldCounterpart(field, sourcePane, targetPane) : null;
                if (!counterpart) {
                    return;
                }

                field.classList.remove(className);
                counterpart.classList.add(className);
            });
        });
    }

    function isRequiredMark(element) {
        return element.children.length === 0 && element.textContent.trim() === '*';
    }

    function findRequiredMark(label) {
        return Array.from(label.querySelectorAll('*')).find(isRequiredMark) || null;
    }

    function moveRequiredMarks(sourcePane, targetPane) {
        const sourceLabels = Array.from(sourcePane.querySelectorAll('label'));
        const targetLabels = Array.from(targetPane.querySelectorAll('label'));
        if (sourceLabels.length !== targetLabels.length) {
            return;
        }

        sourceLabels.forEach((label, index) => {
            const mark = findRequiredMark(label);
            if (mark && !findRequiredMark(targetLabels[index])) {
                targetLabels[index].appendChild(mark);
            }
        });
    }

    function moveDefaultLanguageMarkers(sourcePane, targetPane) {
        if (!sourcePane || !targetPane || sourcePane === targetPane) {
            return;
        }

        moveRequiredFields(sourcePane, targetPane);
        moveRequiredMarks(sourcePane, targetPane);
        moveDefaultLanguageClasses(sourcePane, targetPane);
    }

    function getTabItem(link) {
        return link.closest('li') || link;
    }

    function moveLinkToFront(link) {
        const item = getTabItem(link);
        const list = item.parentElement;
        if (list && list.firstElementChild !== item) {
            list.insertBefore(item, list.firstElementChild);
        }
    }

    function assignTabOrder(links) {
        links.forEach((link, index) => {
            if (link.dataset[ORDER_MARKER] === undefined) {
                link.dataset[ORDER_MARKER] = String(index);
            }
        });
    }

    function createGroup(container, links, scope) {
        assignTabOrder(links);

        return {container, links, codes: links.map(getLinkLanguageCode), scope};
    }

    function getTabGroups(root) {
        const groups = [];
        const groupedLinks = new Set();

        root.querySelectorAll('.lang_tab').forEach(container => {
            const links = Array.from(container.querySelectorAll(TAB_LINK_SELECTOR)).filter(link => !groupedLinks.has(link));
            links.forEach(link => groupedLinks.add(link));
            if (links.length > 0) {
                groups.push(createGroup(container, links, null));
            }
        });

        root.querySelectorAll(FAQ_SCOPE_SELECTOR).forEach(scope => {
            const links = Array.from(scope.querySelectorAll(FAQ_TAB_SELECTOR)).filter(link => !groupedLinks.has(link));
            links.forEach(link => groupedLinks.add(link));
            if (links.length > 0) {
                groups.push(createGroup(links[0].closest(TAB_LIST_SELECTOR) || scope, links, scope));
            }
        });

        const legacyGroups = new Map();
        root.querySelectorAll(LEGACY_TAB_LINK_SELECTOR).forEach(link => {
            if (groupedLinks.has(link)) {
                return;
            }

            const container = link.closest(TAB_LIST_SELECTOR) || link.parentElement;
            if (!legacyGroups.has(container)) {
                legacyGroups.set(container, []);
            }
            legacyGroups.get(container).push(link);
        });
        legacyGroups.forEach((links, container) => groups.push(createGroup(container, links, null)));

        return groups;
    }

    function hasDistinctLanguageCodes(group) {
        return group.links.length > 0
            && group.codes.every(code => typeof code === 'string' && code.length > 0)
            && new Set(group.codes).size === group.codes.length;
    }

    function isLanguageTabGroup(group) {
        return hasDistinctLanguageCodes(group) && group.codes.indexOf(currentDefaultLanguage) !== -1;
    }

    function getLiveGroups() {
        return getTabGroups(document).filter(isLanguageTabGroup);
    }

    function switchGroupDefaultLanguage(group, languageCode) {
        const targetLink = group.links[group.codes.indexOf(languageCode)];
        const previousDefaultLink = group.links[group.codes.indexOf(currentDefaultLanguage)];
        if (!targetLink || targetLink === previousDefaultLink) {
            return;
        }

        const targetPanes = getLinkPanes(group, targetLink, languageCode);
        const previousDefaultPanes = getLinkPanes(group, previousDefaultLink, currentDefaultLanguage);

        moveLinkToFront(targetLink);
        if (!targetLink.classList.contains('active')) {
            targetLink.click();
        }

        previousDefaultPanes.forEach((pane, index) => moveDefaultLanguageMarkers(pane, targetPanes[index]));
    }

    function setJqueryData(element, key, value) {
        if (typeof window.jQuery === 'function') {
            window.jQuery(element).data(key, value);
        }
    }

    function updateDefaultLanguageAttributes(previousLanguage, languageCode) {
        document.querySelectorAll('[data-default-lang]').forEach(element => {
            if (element.getAttribute('data-default-lang') !== previousLanguage) {
                return;
            }

            element.setAttribute('data-default-lang', languageCode);
            setJqueryData(element, 'default-lang', languageCode);
        });
    }

    function isLanguageScopedButton(button) {
        return findLanguageCodeIn(button.id, false) !== null || isInsideLanguagePane(button, null);
    }

    function findPaneButtonLanguage(languageCode) {
        const button = Array.from(document.querySelectorAll(AI_LANGUAGE_BUTTON_SELECTOR)).find(candidate => {
            const pane = candidate.closest(LANGUAGE_PANE_SELECTOR);
            return pane && getPaneLanguageCode(pane, false) === languageCode;
        });

        return button ? button.getAttribute('data-lang') : null;
    }

    function updateAiLanguageButtons(previousLanguage, languageCode) {
        const previousCodes = uniqueValues([previousLanguage, isoLanguageCodes[previousLanguage]].filter(Boolean));
        const nextCode = isoLanguageCodes[languageCode] || findPaneButtonLanguage(languageCode) || languageCode;

        document.querySelectorAll(AI_LANGUAGE_BUTTON_SELECTOR).forEach(button => {
            if (previousCodes.indexOf(button.getAttribute('data-lang')) === -1 || isLanguageScopedButton(button)) {
                return;
            }

            button.setAttribute('data-lang', nextCode);
            setJqueryData(button, 'lang', nextCode);
        });
    }

    function switchDefaultLanguageTab(languageCode) {
        if (typeof languageCode !== 'string' || languageCode.length === 0 || languageCode === currentDefaultLanguage) {
            return;
        }

        const previousLanguage = currentDefaultLanguage;
        rememberLanguageCodes([languageCode]);
        getLiveGroups().forEach(group => switchGroupDefaultLanguage(group, languageCode));

        currentDefaultLanguage = languageCode;
        config.dataset.defaultLanguage = languageCode;
        updateDefaultLanguageAttributes(previousLanguage, languageCode);
        updateAiLanguageButtons(previousLanguage, languageCode);

        document.dispatchEvent(new CustomEvent(DEFAULT_LANGUAGE_CHANGED_EVENT, {detail: {previous: previousLanguage, current: languageCode}}));
    }

    function findFreeLanguageInputs(pane, languageCode) {
        const form = pane.closest('form');
        if (!form) {
            return [];
        }

        return Array.from(form.querySelectorAll(LANGUAGE_INPUT_SELECTOR))
            .filter(input => input.value === languageCode && !pane.contains(input) && !isInsideLanguagePane(input, form));
    }

    function getFaqRowFields(scope, languageCode) {
        const root = scope.closest('form') || document;
        const roots = [root, ...Array.from(root.querySelectorAll('template')).map(template => template.content)];

        return roots
            .flatMap(node => Array.from(node.querySelectorAll('[data-faq-lang], ' + FAQ_ROW_LANGUAGE_INPUT_SELECTOR)))
            .filter(field => field.matches(SUBMITTABLE_FIELD_SELECTOR))
            .filter(field => field.matches(FAQ_ROW_LANGUAGE_INPUT_SELECTOR) ? field.value === languageCode : field.dataset.faqLang === languageCode);
    }

    function getSubmittableFields(group, panes, languageCode) {
        const fields = [];
        panes.forEach(pane => {
            if (pane.matches(SUBMITTABLE_FIELD_SELECTOR)) {
                fields.push(pane);
            }
            fields.push(...pane.querySelectorAll(SUBMITTABLE_FIELD_SELECTOR));
            fields.push(...findFreeLanguageInputs(pane, languageCode));
        });

        if (group.scope) {
            fields.push(...getFaqRowFields(group.scope, languageCode));
        }

        return uniqueValues(fields);
    }

    function disableFields(fields) {
        fields.forEach(field => {
            if (!field.disabled) {
                field.disabled = true;
                field.dataset[DISABLED_MARKER] = '1';
            }
        });
    }

    function enableFields(fields) {
        fields.forEach(field => {
            if (field.dataset[DISABLED_MARKER]) {
                field.disabled = false;
                delete field.dataset[DISABLED_MARKER];
            }
        });
    }

    function hideLanguageTab(group, link, panes, defaultLink, languageCode) {
        const item = getTabItem(link);
        if (item.hidden) {
            return;
        }

        if (link.classList.contains('active') && defaultLink) {
            defaultLink.click();
        }

        item.hidden = true;
        panes.forEach(pane => pane.hidden = true);
        disableFields(getSubmittableFields(group, panes, languageCode));
    }

    function showLanguageTab(group, link, panes, languageCode) {
        const item = getTabItem(link);
        if (!item.hidden) {
            return;
        }

        item.hidden = false;
        panes.forEach(pane => pane.hidden = false);
        enableFields(getSubmittableFields(group, panes, languageCode));
    }

    function applyActiveLanguagesToGroups(activeLanguages) {
        getLiveGroups().forEach(group => {
            const defaultLink = group.links[group.codes.indexOf(currentDefaultLanguage)];
            group.links.forEach((link, index) => {
                const languageCode = group.codes[index];
                const panes = getLinkPanes(group, link, languageCode);
                if (languageCode === currentDefaultLanguage || activeLanguages.indexOf(languageCode) !== -1) {
                    showLanguageTab(group, link, panes, languageCode);
                } else {
                    hideLanguageTab(group, link, panes, defaultLink, languageCode);
                }
            });
        });
    }

    function isImportableGroup(group) {
        return group.links.some(link => link.matches(BOOTSTRAP_TAB_LINK_SELECTOR) && getPaneSelector(link) !== null);
    }

    function getMissingLanguages(group, languages) {
        return languages.filter(code => group.codes.indexOf(code) === -1);
    }

    function hasMissingLanguageTabs(languages) {
        return getLiveGroups().some(group => isImportableGroup(group) && getMissingLanguages(group, languages).length > 0);
    }

    function canImportPane(pane) {
        return pane && !pane.querySelector(EDITOR_SELECTOR) && !document.getElementById(pane.id);
    }

    function prepareImportedTab(item, link, pane) {
        item.hidden = false;
        link.classList.remove('active');
        link.setAttribute('aria-selected', 'false');
        pane.hidden = false;
        pane.classList.remove('show', 'active');
        pane.querySelectorAll(REQUIRABLE_FIELD_SELECTOR).forEach(field => field.required = false);
        pane.querySelectorAll('label *').forEach(element => isRequiredMark(element) && element.remove());
        DEFAULT_LANGUAGE_FIELD_CLASSES.forEach(className => pane.querySelectorAll('.' + className).forEach(field => field.classList.remove(className)));
    }

    function appendLanguageInput(remoteInput, defaultPane) {
        const liveInputs = findFreeLanguageInputs(defaultPane, currentDefaultLanguage);
        const anchor = liveInputs[liveInputs.length - 1];
        if (!anchor) {
            return false;
        }

        const siblings = Array.from(anchor.parentElement.querySelectorAll(LANGUAGE_INPUT_SELECTOR)).filter(input => input.parentElement === anchor.parentElement);
        const lastInput = siblings[siblings.length - 1] || anchor;
        lastInput.after(document.importNode(remoteInput, true));

        return true;
    }

    function importLanguageTab(liveGroup, remoteGroup, languageCode) {
        const remoteLink = remoteGroup.links.find((link, index) => remoteGroup.codes[index] === languageCode && link.matches(BOOTSTRAP_TAB_LINK_SELECTOR));
        const remotePane = remoteLink ? findNearestPane(remoteGroup, remoteLink) : null;
        const defaultLink = liveGroup.links[liveGroup.codes.indexOf(currentDefaultLanguage)];
        const defaultPane = defaultLink ? findNearestPane(liveGroup, defaultLink) : null;
        if (!canImportPane(remotePane) || !defaultPane) {
            return;
        }

        const remoteInputs = findFreeLanguageInputs(remotePane, languageCode);
        if (remoteInputs.length > 1 || (remoteInputs.length === 1 && findFreeLanguageInputs(defaultPane, currentDefaultLanguage).length === 0)) {
            return;
        }

        const liveItem = document.importNode(getTabItem(remoteLink), true);
        const liveLink = liveItem.matches(BOOTSTRAP_TAB_LINK_SELECTOR) ? liveItem : liveItem.querySelector(BOOTSTRAP_TAB_LINK_SELECTOR);
        const livePane = document.importNode(remotePane, true);
        prepareImportedTab(liveItem, liveLink, livePane);
        liveLink.dataset[ORDER_MARKER] = String(liveGroup.links.length);

        const lastLiveItem = getTabItem(liveGroup.links[liveGroup.links.length - 1]);
        lastLiveItem.parentElement.appendChild(liveItem);
        defaultPane.parentElement.appendChild(livePane);
        if (remoteInputs.length === 1) {
            appendLanguageInput(remoteInputs[0], defaultPane);
        }
    }

    function getGroupKey(group) {
        return uniqueValues(group.links.map(link => {
            const match = findLanguageMatch(getLinkTarget(link)) || findLanguageMatch(link.id);
            return match ? match.template : '';
        })).sort().join('|');
    }

    function getGroupFormKey(group) {
        const form = group.container.closest('form');
        return form ? (form.id || form.getAttribute('action') || '') : '';
    }

    function pairRemoteGroups(liveGroups, remoteGroups) {
        const pairs = new Map();
        const usedRemoteGroups = new Set();
        const claim = (liveGroup, remoteGroup) => {
            if (remoteGroup) {
                pairs.set(liveGroup, remoteGroup);
                usedRemoteGroups.add(remoteGroup);
            }
        };
        const available = () => remoteGroups.filter(group => !usedRemoteGroups.has(group));

        liveGroups.forEach(liveGroup => {
            const key = getGroupKey(liveGroup);
            claim(liveGroup, available().find(remoteGroup => getGroupKey(remoteGroup) === key));
        });

        liveGroups.filter(liveGroup => !pairs.has(liveGroup)).forEach(liveGroup => {
            const formKey = getGroupFormKey(liveGroup);
            claim(liveGroup, formKey ? available().find(remoteGroup => getGroupFormKey(remoteGroup) === formKey) : null);
        });

        liveGroups.forEach((liveGroup, index) => {
            const remoteGroup = remoteGroups[index];
            if (!pairs.has(liveGroup) && remoteGroup && !usedRemoteGroups.has(remoteGroup)) {
                claim(liveGroup, remoteGroup);
            }
        });

        return pairs;
    }

    function importMissingLanguageTabs(remoteDocument, languages) {
        const remoteGroups = getTabGroups(remoteDocument).filter(group => hasDistinctLanguageCodes(group) && isImportableGroup(group));
        const liveGroups = getLiveGroups().filter(isImportableGroup);

        pairRemoteGroups(liveGroups, remoteGroups).forEach((remoteGroup, liveGroup) => {
            getMissingLanguages(liveGroup, languages)
                .filter(code => remoteGroup.codes.indexOf(code) !== -1)
                .forEach(code => importLanguageTab(liveGroup, remoteGroup, code));
        });
    }

    function loadMissingLanguageTabs(languages) {
        if (!hasMissingLanguageTabs(languages)) {
            return Promise.resolve();
        }

        return fetch(window.location.href, {headers: {'Accept': 'text/html'}, credentials: 'same-origin'})
            .then(response => response.ok ? response.text() : null)
            .then(html => {
                if (html) {
                    importMissingLanguageTabs(new DOMParser().parseFromString(html, 'text/html'), languages);
                }
            })
            .catch(() => null);
    }

    function isSameLanguageList(first, second) {
        return first !== null && second !== null && first.length === second.length && first.every(code => second.indexOf(code) !== -1);
    }

    function applyLanguageState(defaultLanguage, activeLanguageList, contentLanguageList) {
        const activeLanguages = readLanguageList(activeLanguageList);
        const contentLanguages = readLanguageList(contentLanguageList);
        const hasDefaultChanged = typeof defaultLanguage === 'string' && defaultLanguage.length > 0 && defaultLanguage !== currentDefaultLanguage;
        const haveActiveLanguagesChanged = activeLanguages !== null && !isSameLanguageList(activeLanguages, currentActiveLanguages);
        const haveContentLanguagesChanged = contentLanguages !== null && !isSameLanguageList(contentLanguages, currentContentLanguages);
        if (!hasDefaultChanged && !haveActiveLanguagesChanged && !haveContentLanguagesChanged) {
            return Promise.resolve(false);
        }

        const visibleLanguages = activeLanguages || currentActiveLanguages || [];
        const shownLanguages = hasDefaultChanged ? uniqueValues([...visibleLanguages, defaultLanguage]) : visibleLanguages;
        const importedLanguages = contentLanguages === null ? shownLanguages : contentLanguages.filter(code => shownLanguages.indexOf(code) !== -1);
        rememberLanguageCodes([...shownLanguages, ...(contentLanguages || [])]);

        return loadMissingLanguageTabs(importedLanguages).then(() => {
            if (activeLanguages !== null || hasDefaultChanged) {
                applyActiveLanguagesToGroups(shownLanguages);
            }
            if (hasDefaultChanged) {
                switchDefaultLanguageTab(defaultLanguage);
            }
            if (activeLanguages !== null) {
                applyActiveLanguagesToGroups(activeLanguages);
                currentActiveLanguages = activeLanguages;
                config.dataset.activeLanguages = JSON.stringify(activeLanguages);
            }
            if (contentLanguages !== null) {
                currentContentLanguages = contentLanguages;
                config.dataset.contentLanguages = JSON.stringify(contentLanguages);
            }

            return true;
        });
    }

    function enqueueLanguageState(state) {
        const data = state || {};
        stateQueue = stateQueue
            .then(() => applyLanguageState(data.default_language, data.active_languages, data.content_languages))
            .catch(() => false);

        return stateQueue;
    }

    function syncLanguageState() {
        const route = config.dataset.languageStateRoute;
        const now = Date.now();
        if (!route || isSyncing || now - lastSyncedAt < SYNC_MIN_INTERVAL_MS || now - lastSyncAttemptAt < SYNC_RETRY_INTERVAL_MS) {
            return;
        }

        isSyncing = true;
        lastSyncAttemptAt = now;
        fetch(route, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'})
            .then(response => response.ok ? response.json() : Promise.reject(response.status))
            .then(data => {
                lastSyncedAt = Date.now();
                return data ? enqueueLanguageState(data) : null;
            })
            .catch(() => null)
            .finally(() => {
                isSyncing = false;
            });
    }

    function syncWhenVisible() {
        if (document.visibilityState === 'visible') {
            syncLanguageState();
        }
    }

    window.switchDefaultLanguageTab = switchDefaultLanguageTab;
    window.applyLanguageState = enqueueLanguageState;

    if (typeof onFcmMessage === 'function') {
        onFcmMessage(function (payload) {
            const data = payload && payload.data;
            if (data && data.event === LANGUAGE_CHANGED_EVENT) {
                lastSyncedAt = Date.now();
                enqueueLanguageState(data);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => getTabGroups(document));
    } else {
        getTabGroups(document);
    }

    document.addEventListener('visibilitychange', syncWhenVisible);
    window.addEventListener('pageshow', syncWhenVisible);
    window.addEventListener('focus', syncWhenVisible);
    window.setInterval(syncWhenVisible, SYNC_POLL_INTERVAL_MS);
})();

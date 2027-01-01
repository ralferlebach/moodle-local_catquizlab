// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * What stood open, what was searched for, where the reader was: kept over a look elsewhere and back (Entwurf 01).
 *
 * Somebody who searches a sitting three levels down, opens it and comes back finds the levels open, the search as it was, the
 * focus on the link they left by and the page where it stood. Kept for this tab only, by page and experiment.
 *
 * @module     local_catquizlab/viewstate
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** @type {number} Older than this, in milliseconds, a view is of another visit. */
const FRESH = 3600000;

/** @type {number} How long the parts of the page may take to come back, and how long the reader is held after the last one. */
const PATIENCE = 8000;

/** @type {string[]} Pages under a level: whoever comes from one of them comes back. */
const BELOW = ['runs.php', 'diagnosis.php', 'logs.php', 'remeasure.php', 'results.php', 'operations.php'];

/** @type {string} What the place of the focus is told by. */
const PARTS = '[data-section-id], [data-sitting], [data-region]';

const key = () => {
    const query = new URLSearchParams(window.location.search);
    return `local_catquizlab/view:${window.location.pathname}:${query.get('experimentid') || 0}:${query.get('runid') || 0}`;
};

/**
 * How to find the element with the focus again.
 *
 * @param {Element} node It.
 * @returns {object|null} The closest part there is one of, its place among the elements that take the focus there, and how
 *     far below the window's upper edge it stood.
 */
const placeOf = (node) => {
    let level = node && node !== document.body ? node.closest(PARTS) : null;
    while (level) {
        let name = `[data-region="${level.dataset.region}"]`;
        if (level.dataset.sectionId) {
            name = `[data-section="${level.dataset.section}"][data-section-id="${level.dataset.sectionId}"]`;
        } else if (level.dataset.sitting) {
            name = `[data-sitting="${level.dataset.sitting}"]`;
        }
        // Every row has its bar of actions: only what is there once says where.
        if (document.querySelectorAll(name).length === 1) {
            return {level: name, index: [...level.querySelectorAll('a[href], button, input, select, summary')].indexOf(node),
                top: node.getBoundingClientRect().top};
        }
        level = level.parentElement && level.parentElement.closest(PARTS);
    }
    return null;
};

const keep = () => {
    const open = {};
    document.querySelectorAll('details[data-keep]').forEach((part) => {
        open[part.dataset.keep] = part.open;
    });
    const filters = {};
    document.querySelectorAll('[data-section][data-section-filter]').forEach((part) => {
        filters[`${part.dataset.section}:${part.dataset.sectionId}`] = part.dataset.sectionFilter;
    });
    try {
        window.sessionStorage.setItem(key(), JSON.stringify({
            at: Date.now(), open, filters, y: window.scrollY, focus: placeOf(document.activeElement),
        }));
    } catch (error) {
        // No storage in this browser: the page opens as it is drawn.
        window.console.debug(error);
    }
};

/**
 * Whether the reader comes back to this view, not to it anew.
 *
 * @returns {boolean}
 */
const returning = () => {
    const entry = window.performance.getEntriesByType('navigation')[0];
    if (entry && ['back_forward', 'reload'].includes(entry.type)) {
        return true;
    }
    try {
        const from = new URL(document.referrer);
        return from.origin === window.location.origin && BELOW.some((page) => from.pathname.endsWith(`/local/catquizlab/${page}`));
    } catch (error) {
        return false;
    }
};

/**
 * Open and select what is there as it was. Parts brought later hold parts of their own, so this is asked again for them.
 *
 * @param {object} view What was kept.
 */
const apply = (view) => {
    document.querySelectorAll('[data-section]').forEach((part) => {
        const filter = view.filters[`${part.dataset.section}:${part.dataset.sectionId}`];
        if (filter && part.dataset.sectionFilter === undefined) {
            part.dataset.sectionFilter = filter;
        }
    });
    document.querySelectorAll('details[data-keep]:not([data-kept])').forEach((part) => {
        part.dataset.kept = '1';
        if (view.open[part.dataset.keep] !== undefined && !part.hasAttribute('data-asked')) {
            part.open = view.open[part.dataset.keep];
        }
    });
};

/**
 * Put the reader where they were, and keep them there while the page is still being made: the element they left by where it
 * stood in the window.
 *
 * What stands above it may have grown or shrunk meanwhile - another experiment started or ended - and goes on doing so after
 * the page is there: the processes at work and the parts of open levels arrive on their own. Put back once, the reader was
 * 183 pixels off when the last of it had come (CI of 31.12.2026). So the place is taken again whenever the element has been
 * moved by the page. Whoever scrolls, types, points or takes the focus elsewhere is let go at once and for good: a window that
 * has moved while the element kept its place in the page was moved by the reader.
 *
 * @param {object} view What was kept.
 * @returns {object} put(): take the place, and say whether the reader is still held; more(): something was brought, hold on.
 */
const holdPlace = (view) => {
    let held = true;
    let until = Date.now() + PATIENCE;
    let target = null;
    // Where the element stood in the page, and the window in it, when they were last put in place.
    let offset = 0;
    let at = 0;
    const offsetOf = (node) => node.getBoundingClientRect().top + window.scrollY;
    const scrollTo = (top) => window.scrollTo({left: window.scrollX, top, behavior: 'instant'});

    const moves = ['wheel', 'touchmove', 'keydown', 'pointerdown', 'mousedown'];
    let watcher = null;
    const letGo = () => {
        held = false;
        moves.forEach((type) => window.removeEventListener(type, letGo));
        window.removeEventListener('scroll', check);
        document.removeEventListener('focusin', check);
        if (watcher) {
            watcher.disconnect();
        }
    };

    const put = () => {
        if (!held) {
            return false;
        }
        if (!view.focus) {
            scrollTo(view.y);
            return true;
        }
        const level = document.querySelector(view.focus.level);
        const found = level && level.querySelectorAll('a[href], button, input, select, summary')[view.focus.index];
        if (!found) {
            // Not there yet, or gone for good: the distance, as long as nothing better is known.
            if (!target) {
                scrollTo(view.y);
            }
            return true;
        }
        target = found;
        target.focus({preventScroll: true});
        scrollTo(offsetOf(target) - view.focus.top);
        offset = offsetOf(target);
        at = window.scrollY;
        return true;
    };

    /**
     * After the page was laid out anew, scrolled, or the focus went somewhere.
     */
    function check() {
        if (!held || !target) {
            return;
        }
        if (Date.now() > until) {
            letGo();
            return;
        }
        if (!target.isConnected) {
            // Drawn again: taken up when it is there.
            put();
            return;
        }
        if (![target, document.body].includes(document.activeElement)) {
            letGo();
            return;
        }
        const shifted = offsetOf(target) - offset;
        const scrolled = window.scrollY - at;
        // The window has moved: by as much as the page did, which is the browser's own way of holding the place, or because the
        // page is too short now. Anything else was the reader, by the scroll bar for instance, which sends nothing else.
        const end = document.documentElement.scrollHeight - window.innerHeight;
        if (Math.abs(scrolled) >= 1 && Math.abs(scrolled - shifted) >= 1 && !(scrolled < 0 && window.scrollY >= end - 1)) {
            letGo();
        } else if (Math.abs(scrolled) >= 1 || Math.abs(shifted) >= 1) {
            put();
        }
    }

    moves.forEach((type) => window.addEventListener(type, letGo, {passive: true}));
    window.addEventListener('scroll', check, {passive: true});
    document.addEventListener('focusin', check);
    watcher = new ResizeObserver(check);
    [document.body, ...document.querySelectorAll('#page, #region-main')].forEach((box) => watcher.observe(box));

    return {
        put,
        more: () => {
            until = Date.now() + PATIENCE;
        },
    };
};

/**
 * Keep the view from now on, and bring back the one that was left. Before section.js starts: what is open is then loaded.
 */
export const init = () => {
    let view = null;
    try {
        view = JSON.parse(window.sessionStorage.getItem(key()) || 'null');
    } catch (error) {
        view = null;
    }
    // A link into a folded part opens it, script or not.
    const opened = () => {
        const part = window.location.hash.length > 1 && document.getElementById(window.location.hash.slice(1));
        if (part instanceof HTMLDetailsElement) {
            part.dataset.asked = '1';
            part.open = true;
        }
    };
    document.addEventListener('click', (e) => {
        const link = e.target.closest('a[href*="#"]');
        const to = link && new URL(link.href);
        const part = to && to.pathname === window.location.pathname && to.hash.length > 1
            && document.getElementById(to.hash.slice(1));
        if (part instanceof HTMLDetailsElement && !e.ctrlKey && !e.metaKey) {
            e.preventDefault();
            part.open = true;
            part.querySelector('summary').focus({preventScroll: true});
            part.scrollIntoView();
        }
    });
    opened();
    window.history.scrollRestoration = 'auto';
    window.addEventListener('pagehide', keep);
    if (!view || Date.now() - view.at > FRESH || !returning()) {
        return;
    }
    apply(view);
    if (window.location.hash === '') {
        // Not by the browser as well: it knows the distance only, and would go there after the page has loaded.
        window.history.scrollRestoration = 'manual';
    }
    const place = window.location.hash === '' ? holdPlace(view) : {put: () => false, more: () => undefined};
    const settle = () => {
        const waiting = [...document.querySelectorAll('details[open] [data-section]')].some((part) =>
            part.closest('details').open && part.offsetParent !== null && !part.dataset.sectionState);
        place.put();
        return waiting;
    };
    if (settle()) {
        const until = Date.now() + PATIENCE;
        const later = () => {
            apply(view);
            place.more();
            if (Date.now() > until || !settle()) {
                document.removeEventListener('catquizlab:sectionloaded', later);
            }
        };
        document.addEventListener('catquizlab:sectionloaded', later);
    }
};

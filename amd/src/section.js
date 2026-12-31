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

/**
/**
 * The folded parts of a page (data-section), loaded when their details element is opened, and the request for the
 * snapshot of a finished selection (#199 AK03/AK04).
 *
 * @module     local_catquizlab/section
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {getStrings} from 'core/str';
import Templates from 'core/templates';
import {reload} from 'local_catquizlab/page_reload';
import {createLoader} from 'local_catquizlab/section_loader';
import {init as keepView} from 'local_catquizlab/viewstate';

/** @type {Map<Element, object>} The loader of each part. */
const loaders = new Map();

/** @type {boolean} Whether the page is listened to already. */
let listening = false;

/**
 * A filter as the services take it.
 *
 * @param {object} filter Name and value.
 * @returns {object[]}
 */
const pairs = (filter) => Object.entries(filter || {}).map(([name, value]) => ({name, value: String(value)}));

/**
 * The loader of a part.
 *
 * @param {Element} part The element with data-section.
 * @param {string[]} strings loading, failed, retry.
 * @returns {object}
 */
const loaderOf = (part, strings) => {
    if (loaders.has(part)) {
        return loaders.get(part);
    }
    const say = (text) => {
        const line = document.createElement('p');
        line.className = 'small text-muted mb-1';
        line.textContent = text;
        part.replaceChildren(line);
        return line;
    };
    const loader = createLoader({
        request: () => Ajax.call([{methodname: 'local_catquizlab_section', args: {
            name: part.dataset.section,
            id: parseInt(part.dataset.sectionId, 10) || 0,
            filter: pairs(JSON.parse(part.dataset.sectionFilter || '{}')),
        }}])[0].then((answer) => answer.html),
        loading: () => {
            part.setAttribute('aria-busy', 'true');
            say(strings[0]);
        },
        show: (html) => {
            part.removeAttribute('aria-busy');
            part.dataset.sectionState = 'loaded';
            Templates.replaceNodeContents(part, html, '');
            part.dispatchEvent(new CustomEvent('catquizlab:sectionloaded', {bubbles: true}));
        },
        failed: () => {
            part.removeAttribute('aria-busy');
            part.dataset.sectionState = 'failed';
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-link btn-sm p-0 ms-2';
            button.textContent = strings[2];
            button.addEventListener('click', () => loader.retry());
            const line = say(strings[1]);
            line.setAttribute('role', 'alert');
            line.append(button);
        },
    });
    loaders.set(part, loader);
    return loader;
};

/**
 * The parts that belong to a details element itself, not to one folded inside it.
 *
 * @param {Element} details The element.
 * @returns {Element[]}
 */
const partsOf = (details) => Array.from(details.querySelectorAll('[data-section]'))
    .filter((part) => part.closest('details') === details);

/**
 * Make a part again for another selection of its own: its search, its pages.
 *
 * @param {Element} part The part.
 * @param {object} filter The selection by name.
 * @param {string[]} strings What it says while loading and when it failed.
 */
const reselect = (part, filter, strings) => {
    part.dataset.sectionFilter = JSON.stringify(filter);
    // Where the reader is, once it is made again: at the search, not at the top of the page.
    part.addEventListener('catquizlab:sectionloaded', () => {
        const target = part.querySelector('[data-section-form] input[type="search"]');
        if (target && (document.activeElement === document.body || part.contains(document.activeElement))) {
            target.focus({preventScroll: true});
        }
    }, {once: true});
    const loader = loaderOf(part, strings);
    loader.stale();
    loader.open();
};

/** @type {number} Between two questions whether another request has finished computing, in milliseconds. */
const PENDING_INTERVAL = 3000;

/** @type {number} Questions after which the page says that it takes longer (each waits for some seconds itself). */
const PENDING_ROUNDS = 60;

/**
 * The figures that were not there when the page was made (#199 AK04): asked for, once for everybody who waits for them,
 * and the page shown again when they are there.
 *
 * @param {Element} box The place that stands for them.
 * @returns {Promise<void>}
 */
const awaitFigures = async(box) => {
    const args = {
        experimentid: parseInt(box.dataset.experimentid, 10) || 0,
        filter: pairs(JSON.parse(box.dataset.filter || '{}')),
        tab: box.dataset.tab,
    };
    try {
        for (let round = 0; round < PENDING_ROUNDS; round++) {
            const answer = await Ajax.call([{methodname: 'local_catquizlab_prepare_results', args}])[0];
            if (answer.ready) {
                box.dataset.state = 'ready';
                reload();
                return;
            }
            if (answer.direct) {
                // They cannot be kept: the page computes them itself.
                window.location.assign(box.dataset.here);
                return;
            }
            await new Promise((resolve) => window.setTimeout(resolve, PENDING_INTERVAL));
        }
    } catch (error) {
        window.console.debug(error);
    }
    const [failed, retry] = await getStrings(['snapshot:pendingfailed', 'section:retry']
        .map((key) => ({key, component: 'local_catquizlab'})));
    box.dataset.state = 'failed';
    box.removeAttribute('aria-busy');
    const text = box.querySelector('[data-region="catquizlab-pending-text"]');
    text.textContent = failed;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-link btn-sm p-0 ms-2';
    button.textContent = retry;
    button.addEventListener('click', () => reload());
    text.append(button);
};

/**
 * Load the parts of whatever is opened, now and later.
 *
 * @returns {Promise<void>}
 */
export const init = async() => {
    if (listening) {
        return;
    }
    listening = true;
    // What stood open stands open again before anything is loaded for it.
    keepView();
    const strings = await getStrings(['section:loading', 'section:failed', 'section:retry']
        .map((key) => ({key, component: 'local_catquizlab'})));
    const open = (details) => partsOf(details).forEach((part) => loaderOf(part, strings).open());
    // The toggle event does not bubble: caught on its way down.
    document.addEventListener('toggle', (e) => {
        if (e.target instanceof HTMLDetailsElement && e.target.open) {
            open(e.target);
        }
    }, true);
    document.addEventListener('submit', (e) => {
        const part = e.target.closest('[data-section]');
        if (part && e.target.matches('[data-section-form]')) {
            e.preventDefault();
            const fields = Object.fromEntries(new FormData(e.target));
            delete fields.runid;
            reselect(part, fields, strings);
        }
    });
    document.addEventListener('click', (e) => {
        const link = e.target.closest('a[data-section-set]');
        const part = link && link.closest('[data-section]');
        // Another tab or window is asked for: the page without script answers there.
        if (part && !e.ctrlKey && !e.metaKey && !e.shiftKey && e.button === 0) {
            e.preventDefault();
            reselect(part, JSON.parse(link.dataset.sectionSet), strings);
        }
    });
    // Open already: a link into the part, or a card the page remembered as open.
    document.querySelectorAll('details[open]').forEach(open);
    const pending = document.querySelector('[data-region="catquizlab-pending"]');
    if (pending) {
        awaitFigures(pending);
    }
    document.documentElement.setAttribute('data-catquizlab-sections', 'ready');
};

/**
 * Say that what the parts in an element show has changed.
 *
 * @param {Element} within The element.
 */
export const stale = (within) => {
    within.querySelectorAll('[data-section]').forEach((part) => {
        const loader = loaders.get(part);
        if (loader) {
            loader.stale();
            const details = part.closest('details');
            if (details && details.open && loader.state() === 'stale') {
                loader.open();
            }
        }
    });
};

/**
 * Ask for the snapshot of the finished selection this page had to compute. Not waited for, and no matter if it fails:
 * the page is complete without it.
 *
 * @param {number} experimentid The experiment.
 * @param {object} filter The selection.
 */
export const prepare = (experimentid, filter) => {
    Ajax.call([{methodname: 'local_catquizlab_prepare_results', args: {experimentid, filter: pairs(filter)}}])[0]
        .catch(() => undefined);
};

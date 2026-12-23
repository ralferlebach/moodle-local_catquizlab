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
import {createLoader} from 'local_catquizlab/section_loader';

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
 * Load the parts of whatever is opened, now and later.
 *
 * @returns {Promise<void>}
 */
export const init = async() => {
    if (listening) {
        return;
    }
    listening = true;
    const strings = await getStrings(['section:loading', 'section:failed', 'section:retry']
        .map((key) => ({key, component: 'local_catquizlab'})));
    const open = (details) => partsOf(details).forEach((part) => loaderOf(part, strings).open());
    // The toggle event does not bubble: caught on its way down.
    document.addEventListener('toggle', (e) => {
        if (e.target instanceof HTMLDetailsElement && e.target.open) {
            open(e.target);
        }
    }, true);
    // Open already: a link into the part, or a card the page remembered as open.
    document.querySelectorAll('details[open]').forEach(open);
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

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
 * The page reloading itself, without losing what it was just telling somebody (#199).
 *
 * Moodle shows a message such as "Start accepted" once: the next page view no longer has it. A page that reloads itself
 * because a run or a worker appeared did that within a second of the start, and whoever had pressed the button never
 * saw that it was accepted (Interface CI run 51362250131, Moodle 5.2). So the messages still standing are kept for this
 * tab over the page's own reload, and shown again; one that was closed is not. A reload by the reader keeps none, as
 * everywhere in Moodle.
 *
 * @module     local_catquizlab/page_reload
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {addNotification} from 'core/notification';

/** @type {string} Where they are kept: this tab only, until the next page view. */
const KEY = 'local_catquizlab/notices';

/** @type {number} Older than this, in milliseconds, they are of another page view. */
const FRESH = 60000;

/** @type {number} How long, in milliseconds, a click has to bring its page before the page may reload itself again. */
const PATIENCE = 30000;

/** @type {number} The same for a form that was sent: a slow server may take minutes over it, and it is sent once. */
const PATIENCE_SENT = 300000;

/**
 * How long the page may not reload itself yet, in milliseconds: somebody sent a form or followed a link.
 *
 * Noted by a script in the page itself (page_leaving.php), not here: whoever clicks before this module is loaded was not
 * seen, and the first poll then took the place of what they had clicked (#212).
 *
 * @returns {number}
 */
const leaving = () => {
    const noted = window.catquizlabLeaving || {left: 0, sent: 0};
    return Math.max(noted.left ? noted.left + PATIENCE : 0, noted.sent ? noted.sent + PATIENCE_SENT : 0) - Date.now();
};

/** @type {string[]} Moodle's kinds of message. */
const KINDS = ['success', 'info', 'warning', 'danger'];

/**
 * The messages that stand on the page.
 *
 * @returns {object[]} kind and text of each.
 */
const standing = () => Array.from(document.querySelectorAll('#user-notifications .alert')).map((alert) => {
    const copy = alert.cloneNode(true);
    copy.querySelectorAll('button, .sr-only, .visually-hidden').forEach((node) => node.remove());
    return {
        kind: KINDS.find((kind) => alert.classList.contains(`alert-${kind}`)) || 'info',
        text: copy.textContent.trim(),
    };
}).filter((notice) => notice.text !== '');

/**
 * Reload the page and keep its messages.
 *
 * Not while the page is being left: a reload takes the place of what somebody just clicked. The start of an experiment
 * then lost its confirmation, and a form could be dropped altogether. A click that brings no page, a download for
 * instance, puts the reload off, no more.
 */
export const reload = () => {
    const wait = leaving();
    if (wait > 0) {
        window.setTimeout(reload, wait);
        return;
    }
    try {
        window.sessionStorage.setItem(KEY, JSON.stringify({
            at: Date.now(),
            page: window.location.pathname,
            notices: standing(),
        }));
    } catch (error) {
        // No storage in this browser: the page is reloaded without them, as before.
        window.console.debug(error);
    }
    window.location.reload();
};

/**
 * Show the messages again that the page kept over its own reload. Once.
 *
 * @returns {Promise<void>}
 */
export const restore = async() => {
    let kept = null;
    try {
        kept = JSON.parse(window.sessionStorage.getItem(KEY) || 'null');
        window.sessionStorage.removeItem(KEY);
    } catch (error) {
        return;
    }
    if (!kept || kept.page !== window.location.pathname || Date.now() - kept.at > FRESH) {
        return;
    }
    const there = standing().map((notice) => notice.text);
    for (const notice of kept.notices.filter((n) => !there.includes(n.text))) {
        // As text: what was read from the page is not trusted as markup.
        const text = document.createElement('span');
        text.textContent = notice.text;
        await addNotification({message: text.innerHTML, type: notice.kind === 'danger' ? 'error' : notice.kind});
    }
};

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
 * A folded part of a page, loaded when it is first opened (#199 AK03).
 *
 * Pure: the request and the page are given (section.js is its one user; worker/test/section_loader.test.js reads this
 * file as it is). One request at the first opening, none while one is under way; opened again, the part stands there
 * without a request, unless it was said to be out of date; a failure is said and can be tried again.
 *
 * @module     local_catquizlab/section_loader
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Make the loader of one part.
 *
 * @param {object} o What it is given.
 * @param {function(): Promise<string>} o.request Ask the server for the part.
 * @param {function(): void} o.loading Say that it is being loaded.
 * @param {function(string): void} o.show Put it on the page.
 * @param {function(): void} o.failed Say that it could not be loaded, and offer to try again.
 * @returns {object} open(), retry(), stale() and state().
 */
export const createLoader = (o) => {
    let state = 'closed';
    // Raised when the part is said to be out of date: an answer asked for before that is of an older state.
    let revision = 0;

    const load = () => {
        const asked = revision;
        state = 'loading';
        o.loading();
        return o.request().then((html) => {
            if (asked !== revision) {
                // Out of date before it arrived: asked for once more, not shown.
                return load();
            }
            state = 'loaded';
            o.show(html);
            return state;
        }).catch(() => {
            state = 'failed';
            o.failed();
            return state;
        });
    };

    return {
        /**
         * The part was opened.
         *
         * @returns {Promise<string>} The state after it.
         */
        open: () => state === 'closed' || state === 'stale' ? load() : Promise.resolve(state),

        /**
         * Try again after a failure.
         *
         * @returns {Promise<string>} The state after it.
         */
        retry: () => state === 'failed' ? load() : Promise.resolve(state),

        /**
         * What the part shows has changed: asked for again at the next opening.
         *
         * @returns {string} The state after it.
         */
        stale: () => {
            revision++;
            if (state === 'loaded' || state === 'failed') {
                state = 'stale';
            }
            return state;
        },

        /**
         * The state.
         *
         * @returns {string} closed, loading, loaded, failed or stale.
         */
        state: () => state,
    };
};

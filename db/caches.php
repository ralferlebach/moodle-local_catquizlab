<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Cache definitions.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$definitions = [
    // The drawings a page made, for their PDF download (#108): kept outside the session (#147), a day long.
    'plotdrawings' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => false,
        'staticacceleration' => false,
        'ttl' => DAYSECS,
    ],
    // The fingerprint of the engine's strategies the engine's own strategy cache was last checked against (#182
    // DoD02, re-audit 05.12.2026): kept here, not in the plugin's config, so that reading a definition — a readiness
    // plan, a preview — writes nothing to the database.
    'enginefingerprint' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'staticacceleration' => true,
    ],
    // What a binary (Node, the PHP command line) said of its version, by the file as it is (path, time, size): asking is
    // a process of up to a quarter of a second, and the live view asked three times at every poll (#199 AK06). Another
    // file is another key, and no answer is not kept.
    'binaryversion' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'staticacceleration' => true,
        'ttl' => DAYSECS,
    ],
    // Whether the two download hosts answered, as a page view learned it: a view stores nothing in the database (#199),
    // and a server without a way out must not wait for them on every page.
    'preflight' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'staticacceleration' => true,
        'ttl' => DAYSECS,
    ],
];

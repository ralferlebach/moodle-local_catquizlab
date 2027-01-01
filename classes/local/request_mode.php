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

namespace local_catquizlab\local;

/**
 * Whether this request may write the plugin's derived state, or only read it (#199, re-audit 2026122200).
 *
 * Looking at a page wrote: the load guard's verdict and the run log's throttle entries (worker_capacity::load_guard()),
 * the network preflight's answers (worker_runtime::reachable()), and the engine's validity measures into old traces
 * (results_query::engine_measure()). A view changed what it showed, raced the workers' heartbeats for the guard's lock,
 * and made "unchanged" impossible. A read-only request computes the same values and keeps them for itself; the
 * workers' heartbeats, the scheduled task and the operator's actions (all of them writes anyway) keep them stored.
 *
 * Read-only: a web request with the GET method, and any request that declares itself so (the live poll and the other
 * views that come over AJAX, which Moodle sends as POST). Never CLI, cron, the workers' web services or a form post.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_mode {
    /** @var bool|null Declared for this request: true read-only, false writing, null by its method. */
    protected static ?bool $declared = null;

    /**
     * Whether this request only reads.
     *
     * @return bool
     */
    public static function read_only(): bool {
        if (self::$declared !== null) {
            return self::$declared;
        }
        if (defined('CLI_SCRIPT') && CLI_SCRIPT) {
            return false;
        }
        if (defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
            return false;
        }

        return strtoupper($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
    }

    /**
     * What this request declared (null: nothing, by its method).
     *
     * @return bool|null
     */
    public static function declared(): ?bool {
        return self::$declared;
    }

    /**
     * Declare this request a view: nothing derived is stored.
     *
     * @return void
     */
    public static function view(): void {
        self::$declared = true;
    }

    /**
     * Forget the declaration (tests, and code that runs a view and then acts).
     *
     * @param bool|null $declared What to declare instead (null: by the request's method).
     * @return void
     */
    public static function reset(?bool $declared = null): void {
        self::$declared = $declared;
    }
}

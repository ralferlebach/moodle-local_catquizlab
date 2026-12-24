<?php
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
 * Runtime environment checks for local_catquizlab.
 *
 * The experiment suite drives the CAT engine (local_catquiz) and its host
 * activity (mod_adaptivequiz) strictly as a black box. Both, and the bridge
 * between them, are hard dependencies in version.php: Moodle does not install
 * the suite without them. What a version number cannot say is asked here, at
 * runtime: are their files still there, and do they offer what a step needs?
 * The settings page displays the result, and the components that depend on it
 * (provisioning, attempt runner) refuse to start without it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Detects whether the CAT engine plugins are installed on this site.
 */
class environment {
    /** @var string[] Components the tests say are not installed, though they are (#140): set only by tests. */
    protected static array $absent = [];

    /**
     * Tests: behave as if these components were not installed, so that the guards against a missing engine are run
     * where the engine is installed (as in CI) instead of being skipped (#140). Never called by the plugin itself.
     *
     * @param string[] $components Frankenstyle names, e.g. local_catquiz, mod_adaptivequiz.
     * @return void
     */
    public static function simulate_absent(array $components): void {
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST) && !(defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING)) {
            throw new \coding_exception('environment::simulate_absent() is for tests only.');
        }
        self::$absent = array_values($components);
    }

    /**
     * Tests: the components as installed again.
     *
     * @return void
     */
    public static function reset(): void {
        self::$absent = [];
    }

    /**
     * Is the CAT engine (local_catquiz) present on disk?
     *
     * @return bool
     */
    public static function catquiz_available(): bool {
        return !in_array('local_catquiz', self::$absent, true)
            && \core_component::get_component_directory('local_catquiz') !== null;
    }

    /**
     * Is the host activity (mod_adaptivequiz) present on disk?
     *
     * @return bool
     */
    public static function adaptivequiz_available(): bool {
        return !in_array('mod_adaptivequiz', self::$absent, true)
            && \core_component::get_component_directory('mod_adaptivequiz') !== null;
    }

    /**
     * Whether Moodle is still moving question banks into question bank activities (Moodle 5.0 and later).
     *
     * From Moodle 5.0 questions live in question bank activities; an installation
     * or upgrade queues an ad-hoc task that moves the older banks there. Until
     * it has run — with cron — mod_adaptivequiz offers nobody an attempt ("Item
     * bank is not configured properly"), and a run waits for sittings no worker
     * can start. Found by the Moodle 5.2 end-to-end job (#135).
     *
     * @return bool False before Moodle 5.0, where there is no such transfer.
     */
    public static function question_bank_transfer_pending(): bool {
        // Moodle 5.0 and later: the class does not exist before. The analysis reads Moodle 4.5, where this is always so.
        $helper = 'core_question\\local\\bank\\question_bank_helper';
        if (!class_exists($helper) || !method_exists($helper, 'has_bank_migration_task_completed_successfully')) {
            return false;
        }
        return !$helper::has_bank_migration_task_completed_successfully();
    }

    /**
     * Are all engine plugins available so that experiments could run?
     *
     * @return bool
     */
    public static function engine_available(): bool {
        return self::catquiz_available() && self::adaptivequiz_available();
    }
}

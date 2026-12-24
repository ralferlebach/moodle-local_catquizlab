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

namespace local_catquizlab\local;

/**
 * The engine's prior population minimum, said where experiments are prepared and followed (#193).
 *
 * Read only, from the one policy the guard itself reads (population_guard::policy(), the engine's
 * population_policy::effective() or the legacy constants) — no threshold logic of its own, no write, no start blocked.
 * With a positive effective minimum the warning names the value, what it can hold up (the population guard hands out no
 * more sittings of a run while the admissible abilities and the sittings in play would reach it) and the recommendation
 * 0 for simulations, with the link to the engine's setting for whoever may change it. A legacy engine and one whose
 * policy cannot be read are explained, not reported as switched off. At 0 nothing is said.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class population_notice {
    /** @var string The engine's settings page with the prior population minimum. */
    public const SETTINGS_SECTION = 'local_catquiz_settings';

    /**
     * What to say, or null when there is nothing to say (the minimum is 0).
     *
     * @param mixed[]|null $policy The policy (tests of legacy and unknown
     *     engines); null: the guard's own reading.
     * @return array{state: string, threshold: ?int, source: string, text: string, url: string, canconfigure: bool}|null
     */
    public static function notice(?array $policy = null): ?array {
        $policy = $policy ?? population_guard::policy();
        if ($policy['state'] === 'disabled') {
            return null;
        }
        $canconfigure = has_capability('moodle/site:config', \context_system::instance());
        $component = 'local_catquizlab';
        $key = $policy['state'] === 'enabled'
            ? ($policy['source'] === 'legacy' ? 'population:noticelegacy' : 'population:notice')
            : 'population:noticeunknown';

        return [
            'state' => $policy['state'],
            'threshold' => $policy['threshold'],
            'source' => $policy['source'],
            'text' => get_string($key, $component, (int) ($policy['threshold'] ?? 0)),
            'url' => (new \moodle_url('/admin/settings.php', ['section' => self::SETTINGS_SECTION]))->out(false),
            'canconfigure' => $canconfigure,
        ];
    }

    /**
     * The warning as HTML, or '' when there is nothing to say.
     *
     * @return string
     */
    public static function render(): string {
        global $OUTPUT;

        $notice = self::notice();
        if ($notice === null) {
            return '';
        }
        $component = 'local_catquizlab';
        $action = $notice['canconfigure']
            ? \html_writer::link($notice['url'], get_string('population:noticelink', $component))
            : get_string('population:noticeaskadmin', $component);
        // The region around the notification: a notification's own markup keeps no data attributes.
        return \html_writer::div(
            $OUTPUT->notification(s($notice['text']) . ' ' . $action, \core\output\notification::NOTIFY_WARNING, false),
            '',
            ['data-region' => 'catquizlab-population-notice', 'data-state' => $notice['state'],
                'data-threshold' => (string) ($notice['threshold'] ?? '')]
        );
    }
}

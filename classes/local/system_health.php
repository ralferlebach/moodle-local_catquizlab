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
 * Every question an operator has to answer, answered in the interface.
 *
 * The rule this class exists to keep: running, diagnosing and recovering an
 * experiment has to be possible from the plugin's own pages. A shell and a
 * database client are how one investigates a defect, not how one operates a
 * plugin — and the reported installation needed both to find out why 1600
 * queued attempts were not moving.
 *
 * Each check reports three things: whether it passes, what it found, and where
 * to go to fix it. A check that only says "failed" moves the work to the reader
 * rather than doing it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class system_health {
    /** @var string Everything this check needs is in place. */
    public const OK = 'ok';

    /** @var string Usable, but something will bite later. */
    public const WARN = 'warn';

    /** @var string This stops experiments from running. */
    public const FAIL = 'fail';

    /** @var string The minimum Node version, semantic (#196): runtime_generation::NODE_MIN. */
    public const NODE_MIN = runtime_generation::NODE_MIN;

    /**
     * The whole health picture.
     *
     * @return array{status: string, ok: bool, checks: array<array<mixed>>, blockers: int, warnings: int}
     */
    public static function health(): array {
        $checks = array_merge(
            self::engine_checks(),
            self::course_checks(),
            self::worker_checks(),
            self::pipeline_checks()
        );

        $blockers = 0;
        $warnings = 0;
        foreach ($checks as $check) {
            if ($check['status'] === self::FAIL) {
                $blockers++;
            } else if ($check['status'] === self::WARN) {
                $warnings++;
            }
        }

        return [
            'status'   => $blockers > 0 ? self::FAIL : ($warnings > 0 ? self::WARN : self::OK),
            'ok'       => $blockers === 0 && $warnings === 0,
            'checks'   => $checks,
            'blockers' => $blockers,
            'warnings' => $warnings,
        ];
    }

    /**
     * Is the CAT engine present?
     *
     * @return array<array<mixed>>
     */
    protected static function engine_checks(): array {
        $component = 'local_catquizlab';
        $engine = environment::catquiz_available();
        $activity = environment::adaptivequiz_available();

        return [
            self::check(
                'engine',
                get_string('health:engine', $component),
                $engine ? self::OK : self::FAIL,
                $engine
                    ? get_string('health:enginefound', $component)
                    : get_string('preflight:noengine', $component)
            ),
            self::check(
                'activity',
                get_string('health:activity', $component),
                $activity ? self::OK : self::FAIL,
                $activity
                    ? get_string('health:activityfound', $component)
                    : get_string('preflight:noactivity', $component)
            ),
        ];
    }

    /**
     * Is there a course to provision into?
     *
     * @return array<array<mixed>>
     */
    protected static function course_checks(): array {
        global $DB;

        $component = 'local_catquizlab';
        $courseid = (int) get_config($component, 'experimentcourseid');
        $label = get_string('health:course', $component);
        $settings = registry::settings_url()->out(false);

        if ($courseid <= 0) {
            return [self::check(
                'course',
                $label,
                self::FAIL,
                get_string('preflight:nocourse', $component),
                $settings
            )];
        }

        if (!$DB->record_exists('course', ['id' => $courseid])) {
            // Worse than none at all: the setting looks right, and the failure
            // then happens deep inside a provisioning stage.
            return [self::check(
                'course',
                $label,
                self::FAIL,
                get_string('preflight:coursemissing', $component),
                $settings
            )];
        }

        return [self::check(
            'course',
            $label,
            self::OK,
            format_string((string) $DB->get_field('course', 'fullname', ['id' => $courseid]))
        )];
    }

    /**
     * Can a worker be started, and will it be able to work?
     *
     * @return array<array<mixed>>
     */
    protected static function worker_checks(): array {
        $component = 'local_catquizlab';
        $checks = [];

        // The token is the piece that used to require leaving the plugin
        // entirely: it had to be created by hand outside the workflow.
        $token = self::worker_token();
        $checks[] = self::check(
            'workertoken',
            get_string('health:workertoken', $component),
            $token !== null ? self::OK : self::FAIL,
            $token !== null
                ? get_string('health:workertokenfound', $component)
                : get_string('health:workertokenmissing', $component)
        );

        $node = self::node_version();
        if ($node === null) {
            $checks[] = self::check(
                'node',
                get_string('health:node', $component),
                self::FAIL,
                get_string('health:nodemissing', $component),
                registry::settings_url()->out(false)
            );
        } else {
            // A worker that starts on Node 18 and dies on its first dependency
            // is worse than one that refuses to start: the queue looks served.
            // Semantic, not by major (#196): Puppeteer 26 loads as an ES module through require(), which Node has
            // without a flag from 22.12.0 on; 22.11 has the same major and fails.
            $oldenough = runtime_generation::node_ok($node['version']);
            $checks[] = self::check(
                'node',
                get_string('health:node', $component),
                $oldenough ? self::OK : self::FAIL,
                $oldenough ? $node['version'] : get_string('health:nodetooold', $component, (object) [
                    'found'    => $node['version'],
                    'required' => runtime_generation::NODE_MIN,
                ])
            );
        }

        $modules = self::worker_modules_installed();
        $checks[] = self::check(
            'workermodules',
            get_string('health:workermodules', $component),
            $modules ? self::OK : self::FAIL,
            $modules
                ? get_string('health:workermodulesfound', $component)
                : get_string('health:workermodulesmissing', $component)
        );

        $fleet = worker_registry::summary();
        $checks[] = self::check(
            'workerfleet',
            get_string('health:workerfleet', $component),
            $fleet['live'] > 0 ? self::OK : self::WARN,
            $fleet['live'] > 0
                ? get_string('health:workerslive', $component, $fleet['live'])
                : get_string('health:workersnone', $component)
        );
        // Registrations of before 2026122100 without a pid (#184 DoD04): said while there are any.
        if ($fleet['legacylost'] + $fleet['legacydraining'] > 0) {
            $checks[] = self::check(
                'workerlegacy',
                get_string('health:workerlegacy', $component),
                $fleet['legacylost'] > 0 ? self::WARN : self::OK,
                get_string(
                    'health:workerlegacydetail',
                    $component,
                    (object) ['lost' => $fleet['legacylost'], 'draining' => $fleet['legacydraining']]
                )
            );
        }

        return $checks;
    }

    /**
     * Is work moving, or only waiting?
     *
     * @return array<array<mixed>>
     */
    protected static function pipeline_checks(): array {
        global $DB;

        $component = 'local_catquizlab';
        $queued = $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_QUEUED]);
        $live = worker_registry::summary()['live'];

        // Work waiting with nobody to do it is the one combination that never
        // resolves itself, and it is the state the reported installation sat in
        // with 1600 attempts.
        if ($queued > 0 && $live === 0) {
            return [self::check(
                'pipeline',
                get_string('health:pipeline', $component),
                self::FAIL,
                get_string('health:pipelinestalled', $component, $queued)
            )];
        }

        return [self::check(
            'pipeline',
            get_string('health:pipeline', $component),
            self::OK,
            get_string('health:pipelinemoving', $component, $queued)
        )];
    }

    /**
     * A token for the worker web service, if one exists.
     *
     * @return string|null
     */
    public static function worker_token(): ?string {
        global $DB;

        $service = $DB->get_record('external_services', ['shortname' => 'local_catquizlab_worker']);
        if (!$service || (int) $service->enabled !== 1) {
            return null;
        }

        $tokens = $DB->get_records('external_tokens', ['externalserviceid' => (int) $service->id], 'id DESC', '*', 0, 1);

        return $tokens ? (string) reset($tokens)->token : null;
    }

    /**
     * The Node version the configured binary reports.
     *
     * @return array{version: string, major: int}|null
     */
    public static function node_version(): ?array {
        $path = trim((string) get_config('local_catquizlab', 'worker_node_path'));
        if ($path === '' || !is_executable($path)) {
            return null;
        }
        $version = self::answer_of($path, '--version');
        if ($version === '') {
            return null;
        }

        return ['version' => $version, 'major' => (int) ltrim(explode('.', $version)[0], 'v')];
    }

    /**
     * The first line a binary prints for some arguments, '' where it ends with an error or prints nothing. Asked once a day
     * per file: a replaced binary has another time or size and is asked again.
     *
     * @param string $path The binary, checked by the caller to be there and executable.
     * @param string $arguments Its arguments as a shell writes them: constants of the code, never input.
     * @return string
     */
    public static function answer_of(string $path, string $arguments): string {
        $file = @stat($path);
        $state = $file ? $file['mtime'] . '|' . $file['size'] . '|' . $file['ino'] : '';
        $key = hash('sha256', $path . '|' . $arguments . '|' . $state);
        $cache = \cache::make('local_catquizlab', 'binaryversion');
        $known = $cache->get($key);
        if (is_string($known) && $known !== '') {
            return $known;
        }
        $output = [];
        $exit = 0;
        @exec(escapeshellarg($path) . ' ' . $arguments . ' 2>/dev/null', $output, $exit);
        $answer = $exit === 0 ? trim((string) ($output[0] ?? '')) : '';
        if ($answer !== '') {
            $cache->set($key, $answer);
        }

        return $answer;
    }

    /**
     * Whether the worker's dependencies have been installed.
     *
     * @return bool
     */
    public static function worker_modules_installed(): bool {
        global $CFG;

        // Either place: the dataroot is where they are installed now, and the
        // plugin directory is where a developer's checkout still has them.
        return is_dir(worker_launcher::runtime_dir() . '/node_modules/puppeteer')
            || is_dir($CFG->dirroot . '/local/catquizlab/worker/node_modules/puppeteer');
    }

    /**
     * Build one check result.
     *
     * @param string $id Stable identifier.
     * @param string $label What is being checked.
     * @param string $status One of OK, WARN, FAIL.
     * @param string $detail What was found.
     * @param string|null $actionurl Where to go to fix it.
     * @return array<mixed>
     */
    protected static function check(
        string $id,
        string $label,
        string $status,
        string $detail,
        ?string $actionurl = null
    ): array {
        return [
            'id'        => $id,
            'label'     => $label,
            'status'    => $status,
            'ok'        => $status === self::OK,
            'warn'      => $status === self::WARN,
            'fail'      => $status === self::FAIL,
            'detail'    => $detail,
            'actionurl' => $actionurl,
        ];
    }
}

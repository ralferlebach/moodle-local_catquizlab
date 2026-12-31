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
 * A finished run as one self-contained package, for the central installation (#203).
 *
 * What a package carries, and how the hub reads it, is one contract with a version. It holds the run's design, seeds and
 * manifest, its people with their true abilities and twins, every sitting with its whole trace, the items with their true
 * and stored parameters, the scale tree, the node's figures, and what they were computed from: how each sitting ended and
 * whether it counts. That is decided where the engine is. A hub has no engine record of a sitting that was played
 * elsewhere, so it does not decide again; it computes every figure anew from these decisions and the traces and says where
 * the two differ.
 *
 * Reading is strict: a field that is missing, unknown, of another type, out of range or that refers to nothing refuses the
 * whole package. Ids of the node (sittings of its engine, accounts) are not part of it; the ids of its scales are names
 * inside the package and never looked up here.
 *
 * docs/dev/hub-vertrag.md
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_package {
    /** @var string What the payload is. */
    public const SCHEMA = 'catquizlab-run';

    /** @var int The version of the contract. */
    public const VERSION = 2;

    /** @var int The largest payload, in bytes. A larger run is handed on as a research package. */
    public const MAX_BYTES = 67108864;

    /** @var int The most entries of one list. */
    public const MAX_ENTRIES = 100000;

    /** @var int The largest single JSON text (a trace, a manifest), in bytes. */
    public const MAX_JSON = 16777216;

    /**
     * @var array<string, array<string, string>> The fields of each part. A type may be followed by a limit; '?' allows null.
     *     int: from 0; id: any integer above 0; num: a finite number; bool; str; json: the text of a JSON object or list.
     */
    protected const FIELDS = [
        'source' => ['instance' => 'hex:32', 'pluginversion' => 'int', 'release' => 'str:32'],
        'counts' => ['persons' => 'int', 'attempts' => 'int', 'observations' => 'int', 'items' => 'int', 'scales' => 'int',
            'results' => 'int'],
        'experiment' => ['name' => 'str:255', 'tier' => 'str:32', 'configjson' => 'json?'],
        'run' => ['cellkey' => 'str:255', 'masterseed' => 'int', 'seed' => 'int', 'replication' => 'id',
            'manifestjson' => 'json?'],
        'persons' => ['twinid' => 'str:64?', 'twinindex' => 'int', 'severity' => 'str:32', 'stratum' => 'str:64',
            'abilityglobal' => 'num?', 'profilejson' => 'json?'],
        'attempts' => ['person' => 'int', 'status' => 'int', 'runtimems' => 'int?', 'tracejson' => 'json?'],
        'observations' => ['attempt' => 'int', 'truetheta' => 'num', 'esttheta' => 'num', 'se' => 'num?', 'nitems' => 'int',
            'items' => 'list', 'stratum' => 'str:64', 'stopreason' => 'str:64', 'stopreached' => 'bool', 'valid' => 'bool',
            'runtimems' => 'int'],
        'items' => ['itemkey' => 'str:64?', 'fingerprint' => 'str:64?', 'questionid' => 'id', 'itemname' => 'str:255',
            'model' => 'str:64', 'truedifficulty' => 'num', 'storeddifficulty' => 'num', 'discrimination' => 'num',
            'guessing' => 'num', 'stepsjson' => 'json?', 'truecategory' => 'int', 'truesubscale' => 'int',
            'miscalibrated' => 'int', 'mistagged' => 'int'],
        'scales' => ['id' => 'id', 'parent' => 'int', 'level' => 'int', 'category' => 'int?', 'subscale' => 'int?',
            'nodekey' => 'str:40', 'name' => 'str:255'],
        'results' => ['metric' => 'str:64', 'scope' => 'str:64', 'value' => 'num?', 'detailjson' => 'json?'],
    ];

    /** @var string[] The parts that are lists. */
    protected const LISTS = ['persons', 'attempts', 'observations', 'items', 'scales', 'results'];

    /**
     * The package of a finished run.
     *
     * The same run gives the same bytes: nothing in it depends on when it is built.
     *
     * @param int $runid The run.
     * @return array{payload: string, hash: string, runref: string}
     * @throws \moodle_exception When the run is not finished or too large.
     */
    public static function build(int $runid): array {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        [$open, $params] = $DB->get_in_or_equal(attempt_scheduler::TERMINAL, SQL_PARAMS_NAMED, 's', false);
        if (
            (int) $run->status !== registry::STATUS_FINISHED
            || $DB->record_exists_select(
                'local_catquizlab_attempt',
                "runid = :runid AND status $open",
                ['runid' => $runid] + $params
            )
            || !$DB->record_exists('local_catquizlab_result', ['runid' => $runid])
        ) {
            throw new \moodle_exception('hub:notfinished', 'local_catquizlab', '', $runid);
        }
        $data = self::assemble($run);
        self::check($data);
        $payload = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($payload) > self::MAX_BYTES) {
            throw new \moodle_exception('hub:toolarge', 'local_catquizlab', '', (object) [
                'size' => display_size(strlen($payload)), 'limit' => display_size(self::MAX_BYTES)]);
        }

        return ['payload' => $payload, 'hash' => hash('sha256', $payload), 'runref' => $data['runref']];
    }

    /**
     * This installation among others: a random name, made once.
     *
     * Every run's reference at a hub is made from it. One that is there but is no such name (cut short, typed over) is
     * neither used nor replaced: a new name would make every run sent before look like another installation's (#213).
     *
     * @return string 32 hexadecimal digits.
     * @throws \moodle_exception hub:instanceinvalid, with what a person can do.
     */
    public static function instance(): string {
        $valid = static fn(string $name): bool => preg_match('/^[0-9a-f]{32}\z/', $name) === 1;
        $known = (string) get_config('local_catquizlab', 'instanceid');
        if ($valid($known)) {
            return $known;
        }
        try {
            return kept_state::once('instanceid', bin2hex(random_bytes(16)), $valid);
        } catch (\moodle_exception $e) {
            throw $e->errorcode === 'state:invalid' ? new \moodle_exception('hub:instanceinvalid', 'local_catquizlab') : $e;
        }
    }

    /**
     * What a run is called between two installations: the same on every submission, and no other run's.
     *
     * @param \stdClass $run The run's row.
     * @return string 64 hexadecimal digits.
     */
    public static function runref(\stdClass $run): string {
        return hash('sha256', self::instance() . ':' . (int) $run->id . ':' . (int) $run->timecreated);
    }

    /**
     * Collect the parts of a package.
     *
     * @param \stdClass $run The run's row.
     * @return array<string, mixed>
     */
    protected static function assemble(\stdClass $run): array {
        global $DB;

        $runid = (int) $run->id;
        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $run->experimentid], '*', MUST_EXIST);
        $number = static fn(mixed $value): ?float => $value === null ? null : (float) $value;
        $integer = static fn(mixed $value): ?int => $value === null ? null : (int) $value;
        $json = static fn(mixed $value): ?string => trim((string) $value) === '' ? null : (string) $value;

        $persons = [];
        $personindex = [];
        foreach ($DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id') as $row) {
            $personindex[(int) $row->id] = count($persons);
            $persons[] = ['twinid' => $row->twinid, 'twinindex' => (int) $row->twinindex, 'severity' => (string) $row->severity,
                'stratum' => (string) $row->stratum, 'abilityglobal' => $number($row->abilityglobal),
                'profilejson' => $json($row->profilejson)];
        }
        // In batches bounded by bytes (#147): the package carries every trace, but not a second copy of them all in the
        // database driver's buffer.
        $attempts = [];
        $attemptindex = [];
        $columns = 'a.id, a.personid, a.status, a.tracejson, a.runtimems';
        $batches = trace_reader::batches('a.runid = :runid', ['runid' => $runid], $columns);
        foreach ($batches as $batch) {
            foreach ($batch as $row) {
                $attemptindex[(int) $row->id] = count($attempts);
                $attempts[] = ['person' => $personindex[(int) $row->personid] ?? -1, 'status' => (int) $row->status,
                    'runtimems' => $integer($row->runtimems), 'tracejson' => $json($row->tracejson)];
            }
        }
        $observations = [];
        foreach (result_aggregator::observations($runid) as $row) {
            $attempt = $attemptindex[$row['attemptid']] ?? -1;
            unset($row['attemptid']);
            $observations[] = ['attempt' => $attempt, 'se' => $number($row['se']), 'items' => array_values($row['items'])] + $row;
        }
        $items = [];
        foreach ($DB->get_records('local_catquizlab_item', ['runid' => $runid], 'id') as $row) {
            $items[] = ['itemkey' => $row->itemkey, 'fingerprint' => $row->fingerprint, 'questionid' => (int) $row->questionid,
                'itemname' => (string) $row->itemname, 'model' => (string) $row->model,
                'truedifficulty' => (float) $row->truedifficulty, 'storeddifficulty' => (float) $row->storeddifficulty,
                'discrimination' => (float) $row->discrimination, 'guessing' => (float) $row->guessing,
                'stepsjson' => $json($row->stepsjson), 'truecategory' => (int) $row->truecategory,
                'truesubscale' => (int) $row->truesubscale, 'miscalibrated' => (int) $row->miscalibrated,
                'mistagged' => (int) $row->mistagged];
        }
        $scales = [];
        foreach ($DB->get_records('local_catquizlab_scalemap', ['runid' => $runid], 'id') as $row) {
            $scales[] = ['id' => (int) $row->catscaleid, 'parent' => (int) $row->parentcatscaleid, 'level' => (int) $row->level,
                'category' => $integer($row->categoryindex), 'subscale' => $integer($row->subscaleindex),
                'nodekey' => (string) $row->nodekey, 'name' => (string) $row->name];
        }
        $results = [];
        foreach ($DB->get_records('local_catquizlab_result', ['runid' => $runid], 'scope, metric, id') as $row) {
            $results[] = ['metric' => (string) $row->metric, 'scope' => (string) $row->scope, 'value' => $number($row->value),
                'detailjson' => $json($row->detailjson)];
        }

        return [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'runref' => self::runref($run),
            'source' => ['instance' => self::instance(),
                'pluginversion' => (int) get_config('local_catquizlab', 'version'),
                'release' => (string) (\core_plugin_manager::instance()->get_plugin_info('local_catquizlab')->release ?? '')],
            'counts' => ['persons' => count($persons), 'attempts' => count($attempts), 'observations' => count($observations),
                'items' => count($items), 'scales' => count($scales), 'results' => count($results)],
            'experiment' => ['name' => (string) $experiment->name, 'tier' => (string) $experiment->tier,
                'configjson' => $json($experiment->configjson)],
            'run' => ['cellkey' => (string) $run->cellkey, 'masterseed' => (int) $run->masterseed, 'seed' => (int) $run->seed,
                'replication' => (int) $run->replication, 'manifestjson' => self::manifest($run, $attemptindex)],
            'persons' => $persons,
            'attempts' => $attempts,
            'observations' => $observations,
            'items' => $items,
            'scales' => $scales,
            'results' => $results,
        ];
    }

    /**
     * The run's manifest as it is stored, and, where sittings were measured again (#215), which and why.
     *
     * The results of such a run come from another measurement than the first: whoever compares it must be able to see that.
     *
     * @param \stdClass $run The run's row.
     * @param int[] $attemptindex The place in the package of each sitting, by its id.
     * @return string|null JSON, or null where there is no manifest.
     */
    protected static function manifest(\stdClass $run, array $attemptindex): ?string {
        global $DB;

        $stored = trim((string) $run->manifestjson) === '' ? null : (string) $run->manifestjson;
        $again = [];
        foreach (
            $DB->get_records(
                'local_catquizlab_remeasure',
                ['runid' => $run->id, 'state' => remeasure::REQUEUED],
                'attemptid, generation',
                'id, attemptid, generation, kind, reasoncode'
            ) as $row
        ) {
            $again[] = ['attempt' => $attemptindex[(int) $row->attemptid] ?? -1, 'number' => (int) $row->generation,
                'kind' => (string) $row->kind, 'previousend' => (string) $row->reasoncode];
        }
        if ($again === []) {
            return $stored;
        }

        return json_encode(
            ['remeasurements' => $again] + (json_decode((string) $stored, true) ?: []),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Read a package, or refuse it.
     *
     * @param string $payload The payload.
     * @param string $hash The SHA-256 it was sent with: that nothing was lost on the way. It says nothing about who sent it.
     * @return array<string, mixed> The parts.
     * @throws \moodle_exception Naming the first thing that is wrong.
     */
    public static function read(string $payload, string $hash): array {
        if (strlen($payload) > self::MAX_BYTES) {
            throw new \moodle_exception('hub:toolarge', 'local_catquizlab', '', (object) [
                'size' => display_size(strlen($payload)), 'limit' => display_size(self::MAX_BYTES)]);
        }
        if (!hash_equals(hash('sha256', $payload), $hash)) {
            throw new \moodle_exception('hub:hashmismatch', 'local_catquizlab');
        }
        $data = json_decode($payload, true, 16);
        if (!is_array($data)) {
            self::refuse('payload: ' . json_last_error_msg());
        }
        self::check($data);

        return $data;
    }

    /**
     * Hold the parts of a package to the contract.
     *
     * @param mixed[] $data The parts.
     * @return void
     * @throws \moodle_exception
     */
    protected static function check(array $data): void {
        if (($data['schema'] ?? null) !== self::SCHEMA || ($data['version'] ?? null) !== self::VERSION) {
            self::refuse('schema: ' . self::SCHEMA . ' ' . self::VERSION . ' expected');
        }
        self::same_keys(array_merge(['schema', 'version', 'runref'], array_keys(self::FIELDS)), $data, 'payload');
        self::field('runref', $data['runref'], 'hex:64');
        foreach (self::FIELDS as $part => $fields) {
            if (!is_array($data[$part] ?? null)) {
                self::refuse("$part: not an object or list");
            }
            if (!in_array($part, self::LISTS, true)) {
                self::entry($part, $data[$part], $fields);
                continue;
            }
            if (!array_is_list($data[$part]) || count($data[$part]) > self::MAX_ENTRIES) {
                self::refuse("$part: not a list of at most " . self::MAX_ENTRIES);
            }
            if (count($data[$part]) !== ($data['counts'][$part] ?? -1)) {
                self::refuse("$part: not as many as counted");
            }
            foreach ($data[$part] as $i => $entry) {
                self::entry("{$part}[$i]", $entry, $fields);
            }
        }
        self::relations($data);
    }

    /**
     * What the parts say about each other.
     *
     * @param mixed[] $data The parts, each valid by itself.
     * @return void
     */
    protected static function relations(array $data): void {
        foreach ($data['attempts'] as $i => $attempt) {
            if (!isset($data['persons'][$attempt['person']])) {
                self::refuse("attempts[$i].person: nobody of this package");
            }
            if (!in_array($attempt['status'], attempt_scheduler::TERMINAL, true)) {
                self::refuse("attempts[$i].status: not ended");
            }
        }
        $counted = [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED];
        $seen = [];
        foreach ($data['observations'] as $i => $observation) {
            $of = $data['attempts'][$observation['attempt']] ?? null;
            if ($of === null || isset($seen[$observation['attempt']])) {
                self::refuse("observations[$i].attempt: " . ($of === null ? 'no sitting of this package' : 'a second one'));
            }
            if (!in_array($of['status'], $counted, true) || $of['tracejson'] === null) {
                self::refuse("observations[$i].attempt: a sitting without a result");
            }
            $seen[$observation['attempt']] = true;
        }
        $scales = array_column($data['scales'], 'id');
        if (count(array_unique($scales)) !== count($scales)) {
            self::refuse('scales: an id twice');
        }
        foreach ($data['scales'] as $i => $scale) {
            // The root's parent is a scale of the site, not of the run.
            if ($scale['level'] > 0 && !in_array($scale['parent'], $scales, true)) {
                self::refuse("scales[$i].parent: no scale of this package");
            }
        }
        if (!in_array(['run', 'n'], array_map(static fn(array $r): array => [$r['scope'], $r['metric']], $data['results']), true)) {
            self::refuse('results: without the figures of the run');
        }
    }

    /**
     * One object of a part.
     *
     * @param string $where What to call it.
     * @param mixed $entry The object.
     * @param string[] $fields Its fields.
     * @return void
     */
    protected static function entry(string $where, $entry, array $fields): void {
        if (!is_array($entry)) {
            self::refuse("$where: not an object");
        }
        self::same_keys(array_keys($fields), $entry, $where);
        foreach ($fields as $name => $type) {
            self::field("$where.$name", $entry[$name], $type);
        }
    }

    /**
     * That an object has exactly these fields.
     *
     * @param string[] $expected The fields.
     * @param mixed[] $entry The object.
     * @param string $where What to call it.
     * @return void
     */
    protected static function same_keys(array $expected, array $entry, string $where): void {
        $missing = array_diff($expected, array_keys($entry));
        $unknown = array_diff(array_keys($entry), $expected);
        if ($missing !== [] || $unknown !== []) {
            self::refuse($where . ($missing !== [] ? ': without ' . reset($missing) : ': unknown field'));
        }
    }

    /**
     * One value.
     *
     * @param string $where What to call it.
     * @param mixed $value The value.
     * @param string $type Its type (FIELDS).
     * @return void
     */
    protected static function field(string $where, $value, string $type): void {
        if (str_ends_with($type, '?')) {
            if ($value === null) {
                return;
            }
            $type = substr($type, 0, -1);
        }
        [$type, $limit] = array_pad(explode(':', $type), 2, '0');
        $ok = match ($type) {
            'int' => is_int($value) && $value >= 0,
            'id' => is_int($value) && $value > 0,
            'num' => (is_int($value) || is_float($value)) && is_finite((float) $value),
            'bool' => is_bool($value),
            'str' => is_string($value) && \core_text::strlen($value) <= (int) $limit,
            'hex' => is_string($value) && strlen($value) === (int) $limit && ctype_xdigit($value),
            'list' => is_array($value) && array_is_list($value) && count($value) <= self::MAX_ENTRIES
                && array_filter($value, static fn($v): bool => !is_int($v) && !is_string($v)) === [],
            'json' => is_string($value) && strlen($value) <= self::MAX_JSON && is_array(json_decode($value, true)),
            default => false,
        };
        if (!$ok) {
            self::refuse("$where: not " . $type . ($limit !== '0' ? " of $limit" : ''));
        }
    }

    /**
     * Refuse a package.
     *
     * @param string $why What is wrong, for the log of either side: no value of the package is repeated.
     * @return never
     * @throws \moodle_exception
     */
    protected static function refuse(string $why): void {
        throw new \moodle_exception('hub:malformed', 'local_catquizlab', '', $why, $why);
    }

    /**
     * Every figure of a run, computed from its package alone.
     *
     * @param mixed[] $data The parts (read()).
     * @return array<int, array{metric: string, scope: string, value: float|int|null, detailjson: string|null}>
     */
    public static function figures(array $data): array {
        $index = [];
        foreach ($data['scales'] as $scale) {
            $subscale = $scale['level'] === scale_provisioner::LEVEL_SUBSCALE;
            if ($subscale && $scale['category'] !== null && $scale['subscale'] !== null) {
                $index[$scale['id']] = $scale['category'] . ':' . $scale['subscale'];
            }
        }
        $sittings = (static function () use ($data): \Generator {
            foreach ($data['attempts'] as $attempt) {
                if ($attempt['tracejson'] !== null) {
                    yield (object) ['tracejson' => $attempt['tracejson'], 'digestjson' => null,
                        'profilejson' => $data['persons'][$attempt['person']]['profilejson']];
                }
            }
        })();

        return array_merge(
            result_aggregator::rows($data['observations']),
            subscale_evaluator::rows(subscale_evaluator::summarise($sittings, $index))
        );
    }

    /**
     * Where two lists of figures differ. Values are compared as they are stored, with ten decimals.
     *
     * @param mixed[] $mine Figures (metric, scope, value, detailjson).
     * @param mixed[] $theirs Figures.
     * @return array{equal: int, different: string[]}
     */
    public static function compare(array $mine, array $theirs): array {
        $table = static function (array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $detail = $row['detailjson'] === null ? null : json_decode((string) $row['detailjson'], true);
                if (is_array($detail)) {
                    ksort($detail);
                }
                $value = $row['value'] === null ? null : number_format((float) $row['value'], 10, '.', '');
                $value = $value === '-0.0000000000' ? '0.0000000000' : $value;
                $out[$row['scope'] . '/' . $row['metric']] = json_encode([$value, $detail]);
            }
            return $out;
        };
        [$mine, $theirs] = [$table($mine), $table($theirs)];
        $different = [];
        foreach (array_keys($mine + $theirs) as $name) {
            if (($mine[$name] ?? null) !== ($theirs[$name] ?? null)) {
                $different[] = $name;
            }
        }
        sort($different);

        return ['equal' => count($mine + $theirs) - count($different), 'different' => $different];
    }
}

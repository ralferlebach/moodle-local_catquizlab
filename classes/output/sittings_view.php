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

namespace local_catquizlab\output;

use local_catquizlab\local\artefact_store;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\object_actions;
use local_catquizlab\local\reason_catalog;
use local_catquizlab\local\remeasure;
use local_catquizlab\local\sitting_recovery;

/**
 * The sittings of a run: found by state, number, person or diagnosis, a page of them at a time (Entwurf 01).
 *
 * On the run's own page with the history of each; under the run in the progress view as a folded part, made when it is
 * opened, without the histories: a sitting's own page has them. Reads only.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sittings_view {
    /** @var string Component name for strings. */
    protected const C = 'local_catquizlab';

    /** @var int Sittings a page, on the run's own page. */
    public const PERPAGE = 25;

    /** @var int The same in the folded part. */
    public const PERPART = 10;

    /** @var string[] What the selection may name. */
    public const FILTERS = ['show', 'reason', 'q', 'page', 'attemptid'];

    /** @var int The run. */
    protected int $runid;

    /** @var string Which sittings, by what is wrong with them (#98). */
    protected string $show;

    /** @var string The normalised reason an execution ended with (#107), or ''. */
    protected string $reason;

    /** @var string What is looked for, or ''. */
    protected string $q;

    /** @var int The page, from 0. */
    protected int $page;

    /** @var int The one sitting looked at, or 0. */
    protected int $attemptid;

    /**
     * A selection.
     *
     * @param int $runid The run.
     * @param mixed[] $filter By name, one of FILTERS.
     */
    public function __construct(int $runid, array $filter = []) {
        $this->runid = $runid;
        $this->reason = clean_param((string) ($filter['reason'] ?? ''), PARAM_ALPHANUMEXT);
        $this->q = trim(\core_text::substr(clean_param((string) ($filter['q'] ?? ''), PARAM_TEXT), 0, 100));
        $this->page = max(0, (int) ($filter['page'] ?? 0));
        $this->attemptid = max(0, (int) ($filter['attemptid'] ?? 0));
        // Those that failed, were retried or have an error on record; searched for, all of them.
        $show = (string) ($filter['show'] ?? '');
        $this->show = isset(self::conditions()[$show]) ? $show : ($this->q !== '' ? 'all' : 'problems');
    }

    /**
     * What each choice selects, on the alias a.
     *
     * @return array<string, string>
     */
    protected static function conditions(): array {
        [$failed, $cancelled, $queued, $running, $collected, $pending] = [attempt_scheduler::STATUS_FAILED,
            attempt_scheduler::STATUS_CANCELLED, attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_RUNNING,
            attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_TRACEPENDING];
        $now = time();

        return [
            // Ever failed or put back, read from the history: the sitting's own row is cleared by the retry, and a filter on
            // that row alone hid the very sittings whose history the page exists to show. One closed by an operator (#166)
            // is no problem by that alone: its reason is the stop.
            'problems' => "(a.status = {$failed} OR a.tries > 1 OR (a.lasterror IS NOT NULL AND a.status <> {$cancelled})"
                . ' OR a.id IN (SELECT l.attemptid FROM {local_catquizlab_attemptlog} l WHERE l.runid = a.runid'
                . " AND l.outcome IN ('" . attempt_history::FAILED . "', '" . attempt_history::REQUEUED . "')))",
            'all' => '1 = 1',
            'failed' => "a.status = {$failed}",
            // Collected, but ended by the host's time limit or an engine error (#215): no result.
            'technical' => remeasure::technical_sql(),
            'cancelled' => "a.status = {$cancelled}",
            'retrydelay' => "a.status = {$queued} AND a.nextruntime > {$now}",
            'running' => "a.status = {$running}",
            'stale' => "a.status = {$running} AND a.leaseexpires < {$now}",
            'queued' => "a.status = {$queued}",
            'noengine' => "a.status IN ({$collected}, {$failed}) AND (a.engineattemptid IS NULL OR a.engineattemptid = 0)",
            // Finished without a trace (#138): waiting for it now, or stored as collected by an earlier version.
            'notrace' => "((a.status = {$collected} AND a.tracejson IS NULL) OR a.status = {$pending})",
        ];
    }

    /**
     * The selection in SQL, on the aliases a (sitting) and p (person).
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected function selected(): array {
        global $DB;

        $params = ['runid' => $this->runid];
        if ($this->attemptid > 0) {
            return ['a.runid = :runid AND a.id = :attemptid', $params + ['attemptid' => $this->attemptid]];
        }
        $where = 'a.runid = :runid AND ' . self::conditions()[$this->reason !== '' ? 'all' : $this->show];
        if ($this->reason !== '') {
            $where .= ' AND a.id IN (SELECT r.attemptid FROM {local_catquizlab_attemptlog} r'
                . ' WHERE r.runid = :reasonrunid AND r.reasoncode = :reason)';
            $params += ['reasonrunid' => $this->runid, 'reason' => $this->reason];
        }
        if ($this->q !== '') {
            $like = '%' . $DB->sql_like_escape($this->q) . '%';
            $any = [$DB->sql_like('p.twinid', ':qtwin', false), $DB->sql_like('a.lasterror', ':qerror', false),
                'a.id IN (SELECT q.attemptid FROM {local_catquizlab_attemptlog} q WHERE q.runid = :qrunid AND '
                    . $DB->sql_like('q.reasoncode', ':qreason', false) . ')'];
            $params += ['qtwin' => $like, 'qerror' => $like, 'qreason' => $like, 'qrunid' => $this->runid];
            if (preg_match('/^#?(\d{1,18})$/', $this->q, $number)) {
                foreach (['a.id', 'a.personid', 'a.engineattemptid', 'p.moodleuserid'] as $i => $column) {
                    $any[] = "{$column} = :qnumber{$i}";
                    $params["qnumber{$i}"] = (int) $number[1];
                }
            }
            $where .= ' AND (' . implode(' OR ', $any) . ')';
        }

        return [$where, $params];
    }

    /**
     * The page of sittings, and how many there are in all.
     *
     * @param int $perpage Sittings a page.
     * @return array{0: \stdClass[], 1: int}
     */
    public function rows(int $perpage = self::PERPAGE): array {
        global $DB;

        [$where, $params] = $this->selected();
        $from = "FROM {local_catquizlab_attempt} a LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid WHERE {$where}";

        return [$DB->get_records_sql(
            "SELECT a.id, a.runid, a.personid, p.twinid, a.status, a.tries, a.engineattemptid, a.leaseowner, a.lasterror,
                    a.nextruntime, a.leaseexpires, a.timemodified, a.completionjson {$from} ORDER BY a.id",
            $params,
            $this->page * $perpage,
            $perpage
        ), $DB->count_records_sql("SELECT COUNT(1) {$from}", $params)];
    }

    /**
     * The address of another selection of this run.
     *
     * @param mixed[] $change What is different, by name.
     * @return \moodle_url
     */
    protected function url(array $change): \moodle_url {
        $now = array_filter(
            ['show' => $this->reason === '' ? $this->show : '', 'reason' => $this->reason, 'q' => $this->q],
            static fn(string $v): bool => $v !== ''
        );

        return new \moodle_url('/local/catquizlab/runs.php', array_filter(
            ['runid' => $this->runid] + $change + $now,
            static fn($v): bool => $v !== '' && $v !== 0
        ), 'catquizlab-sittings');
    }

    /**
     * A link to another selection: the page without script, the part itself where it is one.
     *
     * @param string $label What it says.
     * @param mixed[] $change What is different.
     * @param mixed[] $attributes More attributes.
     * @return string
     */
    protected function pick(string $label, array $change, array $attributes = []): string {
        $set = ['show' => $this->reason === '' ? $this->show : '', 'reason' => $this->reason, 'q' => $this->q];

        return \html_writer::link($this->url($change), s($label), $attributes
            + ['data-section-set' => json_encode(array_map('strval', $change + $set))]);
    }

    /**
     * Everything: the selection, and what it selects.
     *
     * @param bool $full With the history of each sitting, on the run's own page.
     * @return string
     */
    public function render(bool $full = true): string {
        $perpage = $full ? self::PERPAGE : self::PERPART;
        [$rows, $total] = $this->rows($perpage);

        return \html_writer::div(
            $this->form($full) . $this->choices() . $this->table($rows, $full) . $this->pager($total, $perpage),
            '',
            ['data-region' => 'catquizlab-sittings-view', 'data-total' => $total]
        );
    }

    /**
     * The search.
     *
     * @param bool $full Whether this is the run's own page.
     * @return string
     */
    protected function form(bool $full): string {
        $id = 'catquizlab-sittings-q-' . $this->runid;
        $menu = [];
        foreach (array_keys(self::conditions()) as $key) {
            $menu[$key] = get_string('attemptfilter:' . $key, self::C);
        }
        $out = \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'runid', 'value' => $this->runid]);
        $out .= \html_writer::label(get_string('sittings:show', self::C), $id . '-show', true, ['class' => 'small me-1 mb-0']);
        $out .= \html_writer::select($menu, 'show', $this->show, false, ['id' => $id . '-show', 'class' => bs::select() . ' me-2']);
        $out .= \html_writer::label(get_string('sittings:search', self::C), $id, true, ['class' => 'small me-1 mb-0']);
        $out .= \html_writer::empty_tag('input', ['type' => 'search', 'name' => 'q', 'id' => $id, 'value' => $this->q,
            'maxlength' => 100, 'class' => 'form-control form-control-sm w-auto me-2']);
        $out .= \html_writer::tag('button', get_string('sittings:find', self::C), ['type' => 'submit',
            'class' => 'btn btn-sm btn-secondary']);

        return \html_writer::tag('form', $out, ['method' => 'get', 'class' => 'd-flex flex-wrap align-items-center mb-2',
            'action' => (new \moodle_url('/local/catquizlab/runs.php'))->out(false) . ($full ? '#catquizlab-sittings' : ''),
            'role' => 'search', 'aria-label' => get_string('sittings:searchof', self::C, $this->runid), 'data-section-form' => 1]);
    }

    /**
     * The reasons executions of this run ended with, each a selection, apart from what the history only notes.
     *
     * @return string
     */
    protected function choices(): string {
        global $DB;

        $out = $this->attemptid > 0 ? \html_writer::tag('p', get_string('sittings:one', self::C, $this->attemptid) . ' '
            . $this->pick(get_string('sittings:back', self::C), ['attemptid' => 0]), ['class' => 'small']) : '';
        $codes = $DB->get_records_sql(
            'SELECT MIN(id) AS id, reasoncode, outcome, COUNT(1) AS n FROM {local_catquizlab_attemptlog}
              WHERE runid = :runid AND reasoncode IS NOT NULL GROUP BY reasoncode, outcome ORDER BY reasoncode',
            ['runid' => $this->runid]
        );
        $ends = $recorded = [];
        foreach ($codes as $code) {
            $label = reason_catalog::label((string) $code->reasoncode) . ' (' . (int) $code->n . ')';
            $link = $code->reasoncode === $this->reason ? \html_writer::tag('strong', s($label))
                : $this->pick($label, ['reason' => $code->reasoncode, 'show' => ''], ['data-reason' => $code->reasoncode]);
            // A cleanup is no end.
            if (in_array($code->outcome, attempt_history::NOTES, true)) {
                $recorded[] = $link;
            } else {
                $ends[] = $link;
            }
        }
        foreach ([['reasons', 'reason:filter', $ends], ['recorded', 'reason:recordedfilter', $recorded]] as $line) {
            [$region, $heading, $links] = $line;
            if ($links !== []) {
                $all = $this->reason === '' ? '' : ' · ' . $this->pick(get_string('sittings:anyreason', self::C), ['reason' => '']);
                $out .= \html_writer::tag(
                    'p',
                    get_string($heading, self::C) . ': ' . implode(' · ', $links) . $all,
                    ['class' => 'small mb-1', 'data-region' => 'catquizlab-' . $region]
                );
            }
        }

        return $out;
    }

    /**
     * The pages of the selection.
     *
     * @param int $total Sittings in it.
     * @param int $perpage Sittings a page.
     * @return string
     */
    protected function pager(int $total, int $perpage): string {
        if ($total <= $perpage) {
            return '';
        }
        $out = [\html_writer::span(get_string('sittings:range', self::C, (object) ['from' => $this->page * $perpage + 1,
            'to' => min($total, ($this->page + 1) * $perpage), 'total' => $total,
        ]), '', ['data-region' => 'catquizlab-sittings-range'])];
        if ($this->page > 0) {
            $out[] = $this->pick(get_string('sittings:previous', self::C), ['page' => $this->page - 1], ['rel' => 'prev']);
        }
        if (($this->page + 1) * $perpage < $total) {
            $out[] = $this->pick(get_string('sittings:next', self::C), ['page' => $this->page + 1], ['rel' => 'next']);
        }

        return \html_writer::tag('nav', implode(' · ', $out), ['class' => 'small',
            'aria-label' => get_string('sittings:pages', self::C, $this->runid)]);
    }

    /**
     * The sittings of the page.
     *
     * @param \stdClass[] $rows The sittings.
     * @param bool $full With the history of each.
     * @return string
     */
    protected function table(array $rows, bool $full): string {
        if ($rows === []) {
            return \html_writer::tag('p', get_string('attemptfilter:none', self::C), ['class' => 'text-muted small',
                'role' => 'status', 'data-region' => 'catquizlab-sittings-none']);
        }
        // Whether its failed sittings can be started again (#181 AK06): its activity is there, it was not cancelled.
        $restartable = sitting_recovery::restartable($this->runid);
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm local-catquizlab-sittings';
        $table->head = array_map(static fn(string $k): string => get_string('attempt:' . $k, self::C), $full
            ? ['id', 'person', 'status', 'tries', 'engineattempt', 'worker', 'when', 'error', 'actions']
            : ['id', 'person', 'status', 'when', 'error', 'actions']);
        foreach ($rows as $row) {
            $history = attempt_history::of_attempt((int) $row->id);
            $state = attempt_scheduler::state_in_words($row, $history);
            $error = $this->error_of($row);
            $lines = $full ? $this->history_of($row, $history) : '';
            $cells = [
                // Straight into the log, filtered to this sitting (#98): one click from "this failed" to everything that was
                // recorded about it — under its own name since 0.7.13: "attemptno" is the lifecycle attempt of a run.
                'id' => \html_writer::link(new \moodle_url('/local/catquizlab/logs.php', ['runid' => $this->runid,
                    'attemptid' => (int) $row->id, 'hours' => 0]), $row->id, ['title' => get_string('attempt:openlog', self::C)]),
                'person' => $row->personid . ((string) $row->twinid !== ''
                    ? \html_writer::div(s((string) $row->twinid), 'small text-muted') : ''),
                'status' => \html_writer::span(s($state['label']), '', ['data-state' => $state['code']]),
                'tries' => $row->tries,
                'engineattempt' => $row->engineattemptid ?: '-',
                'worker' => $row->leaseowner ?: '-',
                'when' => userdate((int) $row->timemodified, get_string('strftimedatetimeshort', 'langconfig')),
                'error' => ($error !== '' ? \html_writer::div(s(\core_text::substr($error, 0, 300))) : '')
                    . ($lines !== '' ? \html_writer::tag('ul', $lines, ['class' => 'small mb-0 ps-3']) : ''),
                'actions' => object_actions::render(object_actions::sitting(
                    $row,
                    $state['code'],
                    $restartable,
                    $this->attemptid === (int) $row->id
                )),
            ];
            $line = new \html_table_row(array_values($full ? $cells
                : array_diff_key($cells, ['tries' => 1, 'engineattempt' => 1, 'worker' => 1])));
            $line->attributes['data-sitting'] = (int) $row->id;
            $table->data[] = $line;
        }

        return accessible_table::render($table, get_string('sittings:ofrun', 'local_catquizlab', $this->runid));
    }

    /**
     * What a sitting last reported.
     *
     * @param \stdClass $row The sitting.
     * @return string
     */
    protected function error_of(\stdClass $row): string {
        if ((int) $row->status === attempt_scheduler::STATUS_CANCELLED) {
            // The stop's own reason, in the reader's language (#166): stored as a code, not as text.
            return attempt_scheduler::status_label((int) $row->status);
        }
        $error = attempt_history::redact((string) ($row->lasterror ?? ''));

        // Cleared by a retry; the history still has it.
        return $error !== '' ? $error : attempt_history::last_failure((int) $row->id);
    }

    /**
     * What a sitting went through, a line an entry.
     *
     * @param \stdClass $row The sitting.
     * @param mixed[][] $history attempt_history::of_attempt().
     * @return string
     */
    protected function history_of(\stdClass $row, array $history): string {
        $lines = '';
        foreach ($history as $entry) {
            // The diagnosis in its fields where it could be taken apart
            // (#98); the reported text only where it could not.
            $facts = [];
            foreach (['phase', 'slot', 'page', 'errorcode', 'exception', 'error'] as $field) {
                if (isset($entry['diagnosis'][$field]) && $entry['diagnosis'][$field] !== '') {
                    $facts[] = get_string('diagnosis:' . $field, self::C) . ': '
                        . s((string) $entry['diagnosis'][$field]);
                }
            }
            if (isset($entry['diagnosis']['file'])) {
                $facts[] = s($entry['diagnosis']['file'] . ':' . ($entry['diagnosis']['line'] ?? '?'));
            }
            // The transport failure in its fields, and the browser's last
            // events before the failure (#100).
            if (!empty($entry['diagnosis']['transport']['wsfunction'])) {
                $t = $entry['diagnosis']['transport'];
                $facts[] = get_string('diagnosis:transport', self::C) . ': ' . s(trim(
                    $t['wsfunction'] . ' ' . ($t['status'] ? 'HTTP ' . $t['status'] . ' ' : '')
                    . ($t['code'] ?? '') . ' ' . ($t['elapsedms'] ?? '') . ' ms'
                ));
            }
            $browserevents = array_slice((array) ($entry['diagnosis']['browser']['events'] ?? []), -6);
            foreach ($browserevents as $event) {
                $facts[] = s(($event['type'] ?? '') . ': ' . \core_text::substr((string) ($event['detail'] ?? ''), 0, 160));
            }
            if (!empty($entry['diagnosis']['artefacts']['path'])) {
                $facts[] = get_string('diagnosis:artefacts', self::C) . ': '
                    . s($entry['diagnosis']['artefacts']['path']) . ' ('
                    . s(implode(', ', (array) ($entry['diagnosis']['artefacts']['files'] ?? []))) . ')';
            }
            $text = $facts !== []
                ? implode(' · ', $facts)
                : s(\core_text::substr($entry['text'], 0, 400));
            // A failed execution in its parts (#187 AK05): primary and follow-up error, engine attempt and question
            // usage with the answers stored, the execution, and what to do next.
            if ($entry['failed']) {
                $parts = attempt_history::failure_parts($entry);
                $said = [];
                foreach (['primary', 'followup', 'unbound', 'earlier', 'server', 'next'] as $part) {
                    $partvalue = $parts[$part] ?? '';
                    if ($partvalue !== '') {
                        $said[] = \html_writer::tag(
                            'span',
                            get_string('failure:' . $part, self::C) . ': ' . s($partvalue),
                            ['data-failure' => $part]
                        );
                    }
                }
                $said[] = \html_writer::tag('span', s($parts['execution']), ['data-failure' => 'execution']);
                $text .= \html_writer::div(implode(' · ', $said), 'small', ['data-region' => 'catquizlab-failure',
                    'data-category' => $parts['category']]);
            }

            $link = '';
            if ($entry['correlationid'] !== '') {
                $link = ' ' . \html_writer::link(
                    new \moodle_url('/local/catquizlab/logs.php', [
                        'correlationid' => $entry['correlationid'],
                        'hours'         => 0,
                    ]),
                    get_string('attempt:logofthis', self::C)
                );
            }

            $lines .= \html_writer::tag(
                'li',
                get_string('attempt:historyline', self::C, (object) [
                    'try'     => $entry['tryno'],
                    'outcome' => s($entry['outcomelabel']),
                    'when'    => $entry['when'],
                ]) . ($entry['reasonlabel'] !== ''
                    ? ' ' . \html_writer::tag('span', s($entry['reasonlabel']), [
                        'class' => 'badge bg-secondary text-dark', 'data-reason' => $entry['reasoncode'],
                    ])
                    : '') . $link
                . ($text !== '' ? \html_writer::tag('div', $text, ['class' => 'text-muted']) : ''),
                ['class' => $entry['failed'] ? 'text-danger' : '']
            );
        }

        // Which artefacts exist for this sitting, and when they were written.
        $artefacts = '';
        foreach (artefact_store::list_for_attempt((int) $row->id) as $execution) {
            $names = array_map(static fn(array $f): string => $f['name'], $execution['files']);
            $written = max(array_map(static fn(array $f): int => (int) $f['time'], $execution['files']) ?: [0]);
            $artefacts .= \html_writer::div(get_string('artefacts:line', self::C, (object) [
                'execution' => $execution['execution'],
                'files'     => implode(', ', $names),
                'written'   => $written > 0 ? userdate($written) : '—',
            ]), 'small text-muted', ['data-region' => 'catquizlab-artefacts']);
        }
        if ($artefacts !== '') {
            $lines .= \html_writer::tag('li', $artefacts);
        }

        return $lines;
    }
}

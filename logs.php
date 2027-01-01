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
 * Step 5: what happened, in order, from every source at once.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\local\log_view;
use local_catquizlab\local\registry;

admin_externalpage_setup(registry::ADMIN_PAGE);

$context = context_system::instance();
$component = 'local_catquizlab';
$pageurl = new moodle_url('/local/catquizlab/logs.php');
$PAGE->set_url($pageurl);

require_capability('local/catquizlab:view', $context);

$filter = [
    'experimentid' => optional_param('experimentid', 0, PARAM_INT),
    'runid'        => optional_param('runid', 0, PARAM_INT),
    'channel'      => optional_param('channel', '', PARAM_ALPHA),
    'search'       => optional_param('search', '', PARAM_TEXT),
    'hours'        => optional_param('hours', 24, PARAM_INT),
    // The filters the stored fields can actually answer. What is not here is
    // not coyness: the log tables have no millisecond column and no worker or
    // task id of their own, so a filter for those would be a promise the data
    // cannot keep.
    'from'          => optional_param('from', '', PARAM_TEXT),
    'to'            => optional_param('to', '', PARAM_TEXT),
    'severity'      => optional_param('severity', '', PARAM_ALPHA),
    'action'        => optional_param('logaction', '', PARAM_TEXT),
    'correlationid' => optional_param('correlationid', '', PARAM_ALPHANUMEXT),
    'attemptno'     => optional_param('attemptno', 0, PARAM_INT),
    'userid'        => optional_param('userid', 0, PARAM_INT),
    'newestfirst'   => optional_param('newestfirst', 0, PARAM_BOOL),
    'workerid'      => optional_param('workerid', '', PARAM_ALPHANUMEXT),
    'taskid'        => optional_param('taskid', 0, PARAM_INT),
    'attemptid'     => optional_param('attemptid', 0, PARAM_INT),
    // Which execution of the sitting (#176), and the sittings' and runs' records without the requests.
    'execution'     => optional_param('execution', 0, PARAM_INT),
    // The execution's identity (#173): unique where try numbers repeat after a reset.
    'executionid'   => optional_param('executionid', 0, PARAM_INT),
    'lifecycleonly' => optional_param('lifecycleonly', 0, PARAM_BOOL),
];

// An explicit window wins over "the last N hours": somebody who knows when it
// happened should not have to convert that into hours ago.
$from = (int) strtotime((string) $filter['from']);
$to = (int) strtotime((string) $filter['to']);

if ($from > 0) {
    $filter['since'] = $from;
    if ($to > 0) {
        $filter['until'] = $to;
    }
} else if ($filter['hours'] > 0) {
    $filter['since'] = time() - ($filter['hours'] * HOURSECS);
}

// The filtered selection as a file, for when it is too long to select by hand.
// The same filtered lines as JSON, for a ticket, a script or a spreadsheet.
// Text is for reading; this is for anything that has to process it.
// Live tail (#90): the lines newer than the last one shown, for the page to
// append without a reload. The same filter, the same redaction.
if (optional_param('tail', 0, PARAM_BOOL)) {
    $after = optional_param('after', 0, PARAM_INT);
    $new = [];
    // Only from the last line shown on: every poll used to read the whole
    // window again, request traces included (#132).
    $tailfilter = ['newestfirst' => 0] + $filter;
    if ($after > 0) {
        $tailfilter['since'] = max((int) ($tailfilter['since'] ?? 0), intdiv($after, 1000));
    }
    foreach (log_view::lines($tailfilter, 500) as $line) {
        if ((int) $line['ms'] > $after) {
            $new[] = [
                'ms' => (int) $line['ms'],
                'stamp' => $line['stamp'],
                'text' => $line['stamp'] . '  ' . str_pad($line['source'], 9) . '  ' . $line['text'],
            ];
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['lines' => $new]);
    die();
}

// Both downloads say what they hold: filter, time range, limit, whether they
// are cut (#132 AK 5).
if (optional_param('downloadjson', 0, PARAM_BOOL)) {
    // By the download button's POST only (#149): its session key never in a URL.
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest', 'error');
    }
    require_sesskey();

    send_file(
        log_view::export($filter, 'json'),
        'catquizlab-log-' . date('Ymd-His') . '.json',
        0,
        0,
        true,
        true,
        'application/json'
    );
    exit;
}

// The lifecycle of the selection, complete (#176): no line limit, streamed, one JSON object per line, the first saying
// what was asked for and the last what the file covers.
if (optional_param('downloadlifecycle', 0, PARAM_BOOL)) {
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest', 'error');
    }
    require_sesskey();
    \core\session\manager::write_close();
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Content-Disposition: attachment; filename="catquizlab-lifecycle-' . date('Ymd-His') . '.ndjson"');
    header('Cache-Control: private, must-revalidate');
    $since = (int) ($filter['since'] ?? 0);
    $requested = array_filter($filter, static fn($value): bool => $value !== '' && $value !== 0 && $value !== null);
    echo json_encode(
        ['meta' => ['generated' => gmdate('Y-m-d\TH:i:s\Z'), 'timezone' => 'UTC', 'filter' => $requested,
        'requested' => ['from' => $since > 0 ? gmdate('Y-m-d\TH:i:s\Z', $since) : null,
            'to' => gmdate('Y-m-d\TH:i:s\Z', !empty($filter['until']) ? $filter['until'] : time())],
        'sources' => ['attempt', 'lifecycle'], 'redacted' => get_string('logs:redactednote', $component)]],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    ) . "\n";
    $end = log_view::stream_lifecycle($filter, static function (array $line): void {
        echo json_encode(['time' => log_view::utc_ms((int) $line['ms']), 'cursor' => log_view::cursor_of($line)]
            + array_diff_key($line, ['stamp' => 1, 'hasms' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    });
    echo json_encode(['end' => $end + ['complete' => $end['nextcursor'] === null]], JSON_UNESCAPED_SLASHES) . "\n";
    exit;
}

if (optional_param('download', 0, PARAM_BOOL)) {
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest', 'error');
    }
    require_sesskey();

    send_file(
        log_view::export($filter, 'txt'),
        'catquizlab-log-' . date('Ymd-His') . '.txt',
        0,
        0,
        true,
        true,
        'text/plain'
    );
    exit;
}

// Paged (#132): page 0 is the newest PAGE lines, page 1 the ones before them.
$page = optional_param('page', 0, PARAM_INT);
$window = log_view::window($filter, log_view::PAGE, $page);
$lines = $window['lines'];
$page = $window['page'];

echo $OUTPUT->header();
echo \local_catquizlab\output\shell::render('logs', (int) $filter['experimentid']);

echo $OUTPUT->heading(get_string('logs:heading', $component), 3);
echo html_writer::tag('p', get_string('logs:explain', $component), ['class' => 'text-muted']);

// Quick filters (#131): the five views asked for most, one click each,
// keeping the experiment, the run and the time window.
$keep = array_filter([
    'experimentid' => $filter['experimentid'], 'runid' => $filter['runid'], 'hours' => $filter['hours'],
], static fn($v): bool => $v !== 0 && $v !== '');
if (!isset($keep['hours'])) {
    $keep['hours'] = 0;
}
$quick = [
    'errors'    => ['severity' => log_view::ERROR],
    'warnings'  => ['severity' => log_view::WARNING],
    'lifecycle' => ['channel' => 'lifecycle'],
    'workers'   => ['channel' => 'worker'],
    'attempts'  => ['channel' => 'attempt'],
];
$quicklinks = [];
foreach ($quick as $key => $params) {
    $active = true;
    foreach ($params as $param => $value) {
        $active = $active && (string) $filter[$param] === $value;
    }
    $active = $active && count(array_filter([$filter['severity'], $filter['channel']])) === count($params);
    $quicklinks[] = html_writer::link(
        new moodle_url($pageurl, $keep + $params),
        get_string('logs:quick' . $key, $component),
        ['class' => 'btn btn-sm me-1 mb-1 ' . ($active ? 'btn-primary' : 'btn-outline-secondary'),
            'data-quick' => $key] + ($active ? ['aria-current' => 'true'] : [])
    );
}
$quicklinks[] = html_writer::link(
    new moodle_url($pageurl, array_filter(['experimentid' => $filter['experimentid']])),
    get_string('logs:quickall', $component),
    ['class' => 'btn btn-sm btn-link mb-1', 'data-quick' => 'reset']
);
echo html_writer::tag('nav', implode('', $quicklinks), [
    'class' => 'mb-2', 'aria-label' => get_string('logs:quickheading', $component), 'data-region' => 'catquizlab-log-quick',
]);

// The filters, as a plain GET form: a filtered log is a thing people link to.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $pageurl->out(false),
    'class' => 'd-flex flex-wrap align-items-center mb-3']);
// Carried, not shown: what the page was opened for stays when a filter changes (#131 AK 4).
foreach (['experimentid', 'userid'] as $carried) {
    if (!empty($filter[$carried])) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $carried, 'value' => (int) $filter[$carried]]);
    }
}

echo html_writer::label(get_string('logs:hours', $component), 'catquizlab-hours', true, ['class' => 'me-2']);
echo \local_catquizlab\output\menu::select(
    [1 => '1', 6 => '6', 24 => '24', 168 => '168', 0 => get_string('logs:allhours', $component)],
    'hours',
    $filter['hours'],
    false,
    ['id' => 'catquizlab-hours', 'class' => \local_catquizlab\output\bs::select() . ' me-3']
);

echo html_writer::label(get_string('debug:channel', $component), 'catquizlab-channel', true, ['class' => 'me-2']);
echo \local_catquizlab\output\menu::select(
    [
        ''          => get_string('logs:allchannels', $component),
        'ui'        => 'ui',
        'lifecycle' => 'lifecycle',
        'task'      => 'task',
        'service'   => 'service',
        'worker'    => 'worker',
        'attempt'   => 'attempt',
        'request'   => 'request',
    ],
    'channel',
    $filter['channel'],
    false,
    ['id' => 'catquizlab-channel', 'class' => \local_catquizlab\output\bs::select() . ' me-3']
);

echo html_writer::label(get_string('logs:run', $component), 'catquizlab-runid', true, ['class' => 'me-2']);
echo html_writer::empty_tag('input', [
    'type' => 'number', 'name' => 'runid', 'id' => 'catquizlab-runid',
    'value' => $filter['runid'] ?: '', 'class' => 'form-control me-3', 'style' => 'width: 7rem;',
]);

echo html_writer::label(get_string('logs:search', $component), 'catquizlab-search', true, ['class' => 'me-2']);
echo html_writer::empty_tag('input', [
    'type' => 'search', 'name' => 'search', 'id' => 'catquizlab-search',
    'value' => $filter['search'], 'class' => 'form-control me-3',
]);

// The second row of the filter: a window with two ends, a level, and the
// identifiers a support thread is usually about — folded as "Advanced
// filters" (#131), open whenever one of them is set.
$advanced = $filter['from'] !== '' || $filter['to'] !== '' || $filter['action'] !== '' || $filter['correlationid'] !== ''
    || $filter['workerid'] !== '' || $filter['taskid'] > 0 || $filter['attemptno'] > 0 || $filter['attemptid'] > 0
    || $filter['severity'] !== '' || !empty($filter['newestfirst']) || $filter['execution'] > 0
    || $filter['executionid'] > 0 || !empty($filter['lifecycleonly']);
echo html_writer::empty_tag('input', [
    'type' => 'submit', 'class' => 'btn btn-secondary me-3', 'value' => get_string('logs:apply', $component),
]);
echo html_writer::start_tag('details', ['class' => 'w-100 mt-2', 'data-region' => 'catquizlab-log-advanced']
    + ($advanced ? ['open' => 'open'] : []));
echo html_writer::tag('summary', get_string('logs:advanced', $component), ['class' => 'small mb-2']);
echo html_writer::start_div('d-flex flex-wrap align-items-center');

$fields = [
    'from'          => ['logs:from', 'datetime-local'],
    'to'            => ['logs:to', 'datetime-local'],
    'logaction'     => ['logs:action', 'text'],
    'correlationid' => ['logs:correlationid', 'text'],
    'workerid'      => ['logs:workerid', 'text'],
    'taskid'        => ['logs:taskid', 'number'],
    'attemptno'     => ['logs:attemptno', 'number'],
    'attemptid'     => ['logs:attemptid', 'number'],
    'execution'     => ['logs:execution', 'number'],
    'executionid'   => ['logs:executionid', 'number'],
];
foreach ($fields as $name => [$label, $type]) {
    $value = $name === 'logaction' ? $filter['action'] : ($filter[$name] ?? '');
    if (in_array($name, ['taskid', 'attemptno', 'attemptid', 'execution', 'executionid'], true) && (int) $value === 0) {
        $value = '';
    }
    echo html_writer::label(get_string($label, $component), 'catquizlab-' . $name, true, ['class' => 'me-2']);
    echo html_writer::empty_tag('input', [
        'type' => $type, 'name' => $name, 'id' => 'catquizlab-' . $name,
        'value' => $value, 'class' => 'form-control me-3',
    ] + ($type === 'datetime-local' ? ['step' => 1] : []));
}

$levels = [];
foreach (log_view::SEVERITIES as $level) {
    $levels[$level] = get_string('severity:' . $level, $component);
}
echo html_writer::label(get_string('logs:severity', $component), 'catquizlab-severity', true, ['class' => 'me-2']);
echo \local_catquizlab\output\menu::select(
    $levels,
    'severity',
    $filter['severity'],
    ['' => get_string('logs:anyseverity', $component)],
    ['id' => 'catquizlab-severity', 'class' => \local_catquizlab\output\bs::select() . ' me-3']
);

echo html_writer::checkbox(
    'newestfirst',
    '1',
    !empty($filter['newestfirst']),
    get_string('logs:newestfirst', $component),
    ['id' => 'catquizlab-newestfirst', 'class' => 'me-3']
);
echo html_writer::checkbox(
    'lifecycleonly',
    '1',
    !empty($filter['lifecycleonly']),
    get_string('logs:lifecycleonly', $component),
    ['id' => 'catquizlab-lifecycleonly', 'class' => 'me-3']
);

echo html_writer::end_div();
echo html_writer::end_tag('details');
echo html_writer::end_tag('form');

if ($window['scan']['partial']) {
    echo $OUTPUT->notification(get_string('logs:partial', $component, (object) [
        'limit' => round(\local_catquizlab\local\request_trace::SCAN_BYTES / 1048576),
        'skipped' => round($window['scan']['skippedbytes'] / 1048576, 1),
    ]), \core\output\notification::NOTIFY_WARNING);
}

if ($lines === []) {
    // Three different empties (#131): nothing logged at all, nothing matching
    // the filters, nothing in this time window — each with its way back.
    $latest = log_view::latest();
    $filtered = array_filter(array_intersect_key($filter, array_flip(['channel', 'search', 'severity', 'action',
        'correlationid', 'workerid', 'from', 'to', 'runid', 'attemptid', 'taskid', 'attemptno', 'execution', 'executionid',
        'lifecycleonly'])));
    if ($latest === 0) {
        $message = get_string('logs:emptynothing', $component);
    } else if ($filtered !== []) {
        $message = get_string('logs:emptynomatch', $component) . ' ' . html_writer::link(
            new moodle_url($pageurl, array_filter(['experimentid' => $filter['experimentid']])),
            get_string('filter:reset', $component),
            ['data-action' => 'catquizlab-log-reset']
        );
    } else {
        $message = get_string('logs:empty', $component);
    }
    if ($latest > 0 && $filtered === []) {
        $message .= ' ' . get_string('logs:latest', $component, (object) [
            'when' => userdate($latest),
            'ago'  => \local_catquizlab\local\duration::ago($latest),
        ]) . ' ' . html_writer::link(
            new moodle_url($pageurl, ['hours' => 0] + array_filter($filter, static function ($v): bool {
                return $v !== '' && $v !== 0 && $v !== null;
            })),
            get_string('logs:showall', $component)
        );
    }
    echo html_writer::div($message, 'alert alert-info', ['data-region' => 'catquizlab-log-empty',
        'data-empty' => $latest === 0 ? 'nothing' : ($filtered !== [] ? 'nomatch' : 'window')]);
} else {
    $pagefilter = array_filter($filter + ['logaction' => $filter['action']], static function ($v): bool {
        return $v !== '' && $v !== 0 && $v !== null;
    });
    unset($pagefilter['action'], $pagefilter['since'], $pagefilter['until']);
    $pager = [];
    if ($window['hasnewer']) {
        $pager[] = html_writer::link(
            new moodle_url($pageurl, $pagefilter + ['page' => $page - 1]),
            get_string('logs:newer', $component),
            ['class' => 'btn btn-sm btn-outline-secondary me-1', 'data-action' => 'catquizlab-log-newer']
        );
    }
    if ($window['hasolder']) {
        $pager[] = html_writer::link(
            new moodle_url($pageurl, $pagefilter + ['page' => $page + 1]),
            get_string('logs:older', $component),
            ['class' => 'btn btn-sm btn-outline-secondary me-1', 'data-action' => 'catquizlab-log-older']
        );
    }
    $count = $page === 0 && !$window['hasolder']
        ? get_string('logs:count', $component, count($lines))
        : get_string('logs:pageinfo', $component, (object) [
            'page' => $page + 1, 'count' => count($lines), 'max' => log_view::MAX_PAGES,
        ]);
    echo html_writer::div(
        html_writer::tag('span', $count, ['class' => 'small text-muted me-3']) . implode('', $pager),
        'd-flex flex-wrap align-items-center mb-2',
        ['data-region' => 'catquizlab-log-pager']
    );
    // What the view read, and whether it read all of it (#132).
    $scanned = $window['scan'];
    echo html_writer::tag('p', get_string('logs:scan', $component, (object) [
        'lines' => $scanned['requestlines'],
        'mb' => round($scanned['requestbytes'] / 1048576, 1),
        'seconds' => $scanned['seconds'],
        'peakmb' => $scanned['peakmb'],
    ]), ['class' => 'small text-muted mb-1', 'data-region' => 'catquizlab-log-scan']);

    // One <pre> holding the whole selection. Selecting a table gives somebody
    // the markup around the text; this gives them the text, which is what they
    // are about to paste into a support thread.
    // Each line its own span, carrying its time, so that it can be picked
    // as the start or end of the time filter — the text copied stays the text.
    $spans = [];
    foreach ($lines as $line) {
        // An error or warning reads as its short status; the technical part
        // (JSON, trace) is folded in the same line (#131). Copying the log
        // still copies all of it.
        [$head, $tail] = log_view::split_detail((string) $line['text']);
        $text = s($line['stamp'] . '  ' . str_pad($line['source'], 9) . '  ' . $head);
        if ($tail !== '' && in_array($line['severity'] ?? '', [log_view::ERROR, log_view::WARNING], true)) {
            $text .= html_writer::tag('details', html_writer::tag('summary', get_string('logs:details', $component))
                . s($tail), ['class' => 'd-inline', 'data-region' => 'catquizlab-log-detail']);
        } else if ($tail !== '') {
            $text .= s(' ' . $tail);
        }
        $spans[] = html_writer::tag(
            'span',
            $text,
            ['data-ms' => (int) $line['ms'], 'data-stamp' => $line['stamp'], 'class' => 'catquizlab-logline',
                'data-severity' => (string) ($line['severity'] ?? '')]
        );
    }
    echo html_writer::tag(
        'p',
        get_string('logs:timezone', $component, usertimezone()),
        ['class' => 'small text-muted mb-1', 'data-region' => 'catquizlab-log-timezone']
    );
    echo html_writer::div(
        html_writer::tag('span', get_string('logs:pickline', $component), ['data-region' => 'catquizlab-log-picked'])
        . html_writer::tag('button', get_string('logs:asfrom', $component), [
            'type' => 'button', 'class' => 'btn btn-sm btn-outline-secondary ms-2', 'data-action' => 'catquizlab-log-from',
            'disabled' => 'disabled',
        ])
        . html_writer::tag('button', get_string('logs:asto', $component), [
            'type' => 'button', 'class' => 'btn btn-sm btn-outline-secondary ms-1', 'data-action' => 'catquizlab-log-to',
            'disabled' => 'disabled',
        ])
        . html_writer::label(get_string('logs:live', $component), 'catquizlab-live', true, ['class' => 'ms-4 me-1'])
        . html_writer::checkbox('live', '1', false, '', ['id' => 'catquizlab-live', 'data-action' => 'catquizlab-log-live'])
        . html_writer::tag('span', '', ['class' => 'small text-muted ms-2', 'data-region' => 'catquizlab-live-status']),
        'd-flex flex-wrap align-items-center small mb-1'
    );
    echo html_writer::tag(
        'pre',
        implode("\n", $spans),
        [
            'class' => 'border rounded p-3 small',
            'style' => 'max-height: 34rem; overflow: auto; white-space: pre;',
            'data-region' => 'catquizlab-log',
            // Scrolled by keyboard too, and named (WCAG 2.1.1).
            'tabindex' => '0',
            'role' => 'region',
            'aria-label' => get_string('logs:selection', $component),
        ]
    );

    echo html_writer::div(
        $OUTPUT->single_button(
            new moodle_url($pageurl, $filter + ['download' => 1, 'sesskey' => sesskey()]),
            get_string('logs:download', $component),
            'post'
        )
        . $OUTPUT->single_button(
            new moodle_url($pageurl, $filter + ['downloadjson' => 1, 'sesskey' => sesskey()]),
            get_string('logs:downloadjson', $component),
            'post'
        )
        . $OUTPUT->single_button(
            new moodle_url($pageurl, $filter + ['downloadlifecycle' => 1, 'sesskey' => sesskey()]),
            get_string('logs:downloadlifecycle', $component),
            'post'
        )
        . html_writer::tag(
            'button',
            get_string('logs:copy', $component),
            [
                'type' => 'button',
                'class' => 'btn btn-secondary ms-1',
                'data-action' => 'catquizlab-copy-log',
            ]
        ),
        'd-flex flex-wrap align-items-start'
    );
    // What each of the three holds, so they cannot be mistaken for each other (#131 AK 3).
    echo html_writer::tag('p', get_string('logs:outputs', $component, (object) [
        'shown' => count($lines), 'limit' => log_view::EXPORT_LIMIT,
    ]), ['class' => 'small text-muted', 'data-region' => 'catquizlab-log-outputs']);

    // Selecting thirty screens of text with a mouse is not a reasonable ask of
    // somebody who is already having a bad day.
    $tailurl = (new moodle_url($pageurl, array_filter($filter, static function ($v): bool {
        return $v !== '' && $v !== 0 && $v !== null;
    }) + ['tail' => 1, 'logaction' => $filter['action']]))->out(false);
    $PAGE->requires->js_amd_inline('
        require([], function() {
            var log = document.querySelector("[data-region=\\"catquizlab-log\\"]");
            var picked = document.querySelector("[data-region=\\"catquizlab-log-picked\\"]");
            var asfrom = document.querySelector("[data-action=\\"catquizlab-log-from\\"]");
            var asto = document.querySelector("[data-action=\\"catquizlab-log-to\\"]");
            var live = document.querySelector("[data-action=\\"catquizlab-log-live\\"]");
            var status = document.querySelector("[data-region=\\"catquizlab-live-status\\"]");
            if (!log) {
                return;
            }
            var chosen = null;
            var local = function(ms) {
                var d = new Date(ms);
                var pad = function(n) { return (n < 10 ? "0" : "") + n; };
                return d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()) + "T"
                    + pad(d.getHours()) + ":" + pad(d.getMinutes()) + ":" + pad(d.getSeconds());
            };
            log.addEventListener("click", function(e) {
                var line = e.target.closest(".catquizlab-logline");
                if (!line) {
                    return;
                }
                log.querySelectorAll(".catquizlab-logline").forEach(function(l) { l.style.background = ""; });
                line.style.background = "rgba(44, 127, 184, 0.15)";
                chosen = parseInt(line.getAttribute("data-ms"), 10);
                picked.textContent = line.getAttribute("data-stamp");
                asfrom.disabled = false;
                asto.disabled = false;
            });
            var apply = function(field, ms) {
                var input = document.getElementById("catquizlab-" + field);
                if (!input || ms === null) {
                    return;
                }
                input.value = local(ms);
                if (input.form) {
                    input.form.submit();
                }
            };
            asfrom.addEventListener("click", function() { apply("from", chosen); });
            asto.addEventListener("click", function() { apply("to", chosen); });

            var last = 0;
            log.querySelectorAll(".catquizlab-logline").forEach(function(l) {
                last = Math.max(last, parseInt(l.getAttribute("data-ms"), 10) || 0);
            });
            var timer = null;
            var poll = function() {
                fetch(' . json_encode($tailurl) . ' + "&after=" + last, {credentials: "same-origin"})
                    .then(function(r) { return r.json(); })
                    .then(function(data) {
                        var atbottom = log.scrollTop + log.clientHeight >= log.scrollHeight - 8;
                        (data.lines || []).forEach(function(line) {
                            var span = document.createElement("span");
                            span.className = "catquizlab-logline";
                            span.setAttribute("data-ms", line.ms);
                            span.setAttribute("data-stamp", line.stamp);
                            span.textContent = line.text;
                            log.appendChild(document.createTextNode("\\n"));
                            log.appendChild(span);
                            last = Math.max(last, line.ms);
                        });
                        if (atbottom) {
                            log.scrollTop = log.scrollHeight;
                        }
                        status.textContent = new Date().toLocaleTimeString();
                    })
                    .catch(function(error) { status.textContent = String(error); });
            };
            live.addEventListener("change", function() {
                if (live.checked) {
                    poll();
                    timer = setInterval(poll, 3000);
                } else if (timer) {
                    clearInterval(timer);
                    timer = null;
                }
            });
        });
    ');

    $PAGE->requires->js_amd_inline(<<<'JS'
        require(['core/notification'], function(notification) {
            var button = document.querySelector('[data-action="catquizlab-copy-log"]');
            var log = document.querySelector('[data-region="catquizlab-log"]');
            if (!button || !log) {
                return;
            }
            button.addEventListener('click', function() {
                // The text, without the "Details" toggles (#131).
                var copy = log.cloneNode(true);
                copy.querySelectorAll("summary").forEach(function(el) { el.remove(); });
                navigator.clipboard.writeText(copy.textContent).then(function() {
                    button.classList.add('btn-success');
                }).catch(function(error) {
                    notification.exception(error);
                });
            });
        });
JS);
}

echo $OUTPUT->footer();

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
 * The CLASSIC reference of an experiment from another campaign (#198): see it, check a source, assign, revoke, export.
 *
 * Seeing takes the view capability, assigning and revoking the edit capability, the pair list the export
 * capability. Nothing here writes to the source experiment or to the target's sittings.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\local\classic_reference;

$action = optional_param('action', '', PARAM_ALPHA);
$sourceid = (int) optional_param('sourceid', 0, PARAM_INT);

admin_externalpage_setup('local_catquizlab_manage');
$targetid = required_param('experimentid', PARAM_INT);
$context = context_system::instance();
$component = 'local_catquizlab';
$pageurl = new moodle_url('/local/catquizlab/classicref.php', ['experimentid' => $targetid]);
$PAGE->set_url($pageurl);
require_capability('local/catquizlab:view', $context);
$target = $DB->get_record('local_catquizlab_experiment', ['id' => $targetid], '*', MUST_EXIST);

if ($action === 'export') {
    require_capability('local/catquizlab:export', $context);
    $filename = clean_filename('catquizlab-classicref-' . $targetid . '.csv');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    if ($out === false) {
        throw new \coding_exception('The pair list cannot be written to the response.');
    }
    \local_catquizlab\local\spreadsheet_csv::row($out, classic_reference::PAIR_COLUMNS);
    foreach (classic_reference::pair_rows($targetid) as $row) {
        \local_catquizlab\local\spreadsheet_csv::row($out, array_map(
            static fn($c) => $c === null ? '' : (string) $c,
            array_values(array_merge(array_fill_keys(classic_reference::PAIR_COLUMNS, null), $row))
        ));
    }
    fclose($out);
    exit;
}

if ($action === 'assign' || $action === 'revoke') {
    \local_catquizlab\local\page_guard::require_post();
    require_sesskey();
    require_capability('local/catquizlab:edit', $context);
    try {
        if ($action === 'assign') {
            classic_reference::assign($targetid, $sourceid, optional_param('note', '', PARAM_TEXT), (int) $USER->id);
            $message = get_string('classicref:assigned', $component);
        } else {
            // Only the reference of the experiment this page is about.
            $id = required_param('id', PARAM_INT);
            if (!$DB->record_exists('local_catquizlab_classicref', ['id' => $id, 'targetexperimentid' => $targetid])) {
                throw new moodle_exception('classicref:notactive', $component);
            }
            classic_reference::revoke(
                $id,
                (int) $USER->id,
                optional_param('reason', '', PARAM_TEXT)
            );
            $message = get_string('classicref:revoked', $component);
        }
        redirect($pageurl, $message, null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $e) {
        redirect($pageurl, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
}

$PAGE->set_title(get_string('classicref:title', $component));
$PAGE->set_heading(get_string('classicref:title', $component));
echo $OUTPUT->header();
echo html_writer::tag('h2', get_string('classicref:title', $component) . ': ' . format_string($target->name));
echo html_writer::tag('p', get_string('classicref:explain', $component), ['class' => 'text-muted']);

$names = $DB->get_records_menu('local_catquizlab_experiment', null, 'id ASC', 'id, name');
$name = static fn(int $id): string => format_string(($names[$id] ?? '?') . ' (#' . $id . ')');
$active = classic_reference::active($targetid);
$canedit = has_capability('local/catquizlab:edit', $context);
// The engine every compared run was played under, what proves it, and the commit its setup noted — which proves nothing.
$engines = static function (array $compared, array $cells) use ($component): string {
    $sources = array_filter(array_column($cells, 'source'));
    $groups = [];
    foreach ($compared as $runid => $of) {
        $side = in_array($runid, $sources, true) ? 'source' : 'target';
        $groups[json_encode([$side, $of['engine'], $of['proof'], $of['setupcommit']])][] = $runid;
    }
    if ($groups === []) {
        return '';
    }
    $table = new html_table();
    $table->attributes['data-region'] = 'catquizlab-classicref-engines';
    $table->head = array_map(static fn(string $key): string => get_string($key, $component), ['classicref:side',
        'classicref:runs', 'classicref:engineplayed', 'classicref:engineproof', 'classicref:setupcommit']);
    foreach ($groups as $group => $runids) {
        [$side, $engine, $proof, $setup] = json_decode((string) $group, true);
        $commit = (string) substr((string) strrchr($engine, '/'), 1);
        $table->data[] = [get_string('classicref:side' . $side, $component), s(implode(', ', $runids)),
            s(implode(' / ', array_slice(explode('/', $engine), 0, -1))) . html_writer::empty_tag('br')
                . ($commit === '-' ? get_string('classicref:commitnone', $component)
                    : ($commit === '?' ? get_string('classicref:commitunknown', $component)
                        : html_writer::tag('code', s($commit)))),
            implode(', ', array_map(
                static fn(string $by): string => get_string('classicref:proof' . str_replace('-', '', $by), $component),
                explode('+', $proof)
            )),
            $setup === null ? '–' : html_writer::tag('code', s($setup))];
    }

    return html_writer::tag('h3', get_string('classicref:enginesheading', $component), ['class' => 'h5'])
        . \local_catquizlab\output\accessible_table::render($table);
};
if ($active !== null) {
    $reference = classic_reference::sittings($targetid);
    $a = (object) ['source' => $name((int) $active->sourceexperimentid), 'time' => userdate((int) $active->timecreated),
        'sittings' => count($reference['sittings']), 'excluded' => count($reference['excluded'])];
    echo html_writer::div(get_string('classicref:active', $component, $a), $reference['current']
        ? 'alert alert-info' : 'alert alert-warning', ['data-region' => 'catquizlab-classicref-active']);
    if (!$reference['current']) {
        echo html_writer::div(get_string('classicref:suspended', $component), 'alert alert-warning');
    }
    echo html_writer::tag('p', get_string('classicref:contrast', $component), ['class' => 'small']);
    $counts = [];
    foreach ($reference['excluded'] as $excluded) {
        $why = explode(':', (string) $excluded['reason'])[0];
        $counts[$why] = ($counts[$why] ?? 0) + 1;
    }
    if ($counts !== []) {
        $table = new html_table();
        $table->head = [get_string('classicref:reason', $component), get_string('classicref:count', $component)];
        foreach ($counts as $why => $count) {
            $table->data[] = [s($why), $count];
        }
        echo html_writer::tag('h3', get_string('classicref:excludedheading', $component), ['class' => 'h5']);
        echo \local_catquizlab\output\accessible_table::render($table);
    }
    echo $engines($reference['engines'], $reference['cells']);
    if (has_capability('local/catquizlab:export', $context)) {
        echo html_writer::link(
            new moodle_url($pageurl, ['action' => 'export']),
            get_string('classicref:export', $component),
            ['class' => 'btn btn-secondary mb-3']
        );
    }
    if ($canedit) {
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false)]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'revoke']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => (int) $active->id]);
        echo html_writer::label(get_string('classicref:revokereason', $component), 'classicref-reason');
        echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'reason', 'id' => 'classicref-reason',
            'class' => 'form-control mb-2']);
        echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-danger',
            'value' => get_string('classicref:revoke', $component)]);
        echo html_writer::end_tag('form');
    }
} else {
    echo html_writer::div(
        get_string('classicref:none', $component),
        'alert alert-secondary',
        ['data-region' => 'catquizlab-classicref-none']
    );
    if ($canedit) {
        // A source checked before it is assigned: every cell, what was compared, and why a cell or twin is out.
        $options = [];
        foreach ($names as $id => $label) {
            if ((int) $id !== $targetid) {
                $options[(int) $id] = format_string($label, true, ['escape' => false]) . ' (#' . (int) $id . ')';
            }
        }
        echo html_writer::start_tag('form', ['method' => 'get', 'action' => $pageurl->out(false)]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'experimentid', 'value' => $targetid]);
        echo html_writer::label(get_string('classicref:source', $component), 'classicref-source');
        echo \local_catquizlab\output\menu::select(
            $options,
            'sourceid',
            $sourceid,
            ['' => 'choosedots'],
            ['id' => 'classicref-source', 'class' => 'custom-select mb-2']
        );
        echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-secondary ml-2',
            'value' => get_string('classicref:check', $component)]);
        echo html_writer::end_tag('form');
        if ($sourceid > 0) {
            $compat = classic_reference::compatibility($targetid, $sourceid);
            $table = new html_table();
            $table->head = [get_string('classicref:cell', $component), get_string('classicref:sourcerun', $component),
                get_string('classicref:twins', $component), get_string('classicref:problems', $component)];
            $explain = static fn(string $p): string => s(classic_reference::explain($p));
            foreach ($compat['cells'] as $cell) {
                $table->data[] = [s($cell['condition']), $cell['source'] ?? '–', get_string(
                    'classicref:twincounts',
                    $component,
                    (object) ['compatible' => count($cell['twins']['compatible']),
                    'missing' => count($cell['twins']['missing']),
                    'differs' => count($cell['twins']['differs'])]
                ),
                    $cell['problems'] === [] ? get_string('classicref:compatible', $component)
                        : html_writer::alist(
                            array_map($explain, $cell['problems']),
                            ['class' => 'mb-0 ps-3']
                        )];
            }
            $table->attributes['data-region'] = 'catquizlab-classicref-check';
            echo \local_catquizlab\output\accessible_table::render($table);
            echo $engines($compat['engines'], $compat['cells']);
            if ($compat['problems'] !== []) {
                echo html_writer::div(s(implode(', ', $compat['problems'])), 'alert alert-warning');
            }
            if ($compat['ok']) {
                echo html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false)]);
                echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
                echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'assign']);
                echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sourceid', 'value' => $sourceid]);
                echo html_writer::label(get_string('classicref:note', $component), 'classicref-note');
                echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'note', 'id' => 'classicref-note',
                    'class' => 'form-control mb-2']);
                echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary',
                    'value' => get_string('classicref:assign', $component)]);
                echo html_writer::end_tag('form');
            }
        }
    }
}

$history = classic_reference::history($targetid);
if ($history !== []) {
    $table = new html_table();
    $table->head = [get_string('classicref:source', $component), get_string('classicref:assignedon', $component),
        get_string('classicref:revokedon', $component), get_string('classicref:note', $component)];
    foreach ($history as $row) {
        $table->data[] = [$name((int) $row->sourceexperimentid), userdate((int) $row->timecreated),
            (int) $row->status === classic_reference::REVOKED ? userdate((int) $row->timerevoked) . ' — '
                . s((string) $row->revokereason) : '–', s((string) $row->note)];
    }
    echo html_writer::tag('h3', get_string('classicref:history', $component), ['class' => 'h5 mt-3']);
    echo \local_catquizlab\output\accessible_table::render($table);
}
echo $OUTPUT->footer();

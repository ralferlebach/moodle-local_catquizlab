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
 * The archive import's pages (#195): the preview of every entry with its choice, and what was stored.
 *
 * File names and messages from the archive are shown escaped, never as markup; the archive is read from the person's own
 * draft area only.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archive_ui {
    /**
     * The archive in the current person's draft area, copied to a request directory; null when there is none.
     *
     * @param int $itemid The draft item.
     * @return string|null The path of the copy (removed with the request).
     */
    public static function draft_archive(int $itemid): ?string {
        global $USER;

        $fs = get_file_storage();
        $context = \context_user::instance((int) $USER->id);
        $files = $fs->get_area_files($context->id, 'user', 'draft', $itemid, 'id DESC', false);
        foreach ($files as $file) {
            if (\core_text::strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) !== 'zip') {
                continue;
            }
            if ($file->get_filesize() > archive_import::MAX_ARCHIVE) {
                return null;
            }
            $path = make_request_directory() . '/import.zip';
            $file->copy_content_to($path);

            return $path;
        }

        return null;
    }

    /**
     * The preview with its choices, or — after storing — what was stored and the way to start it.
     *
     * @param mixed[] $archive archive_import::inspect().
     * @param int $draftitemid The draft item the archive is in.
     * @param string $token The import's token.
     * @param mixed[][]|null $stored archive_import::store(), or null before.
     * @return string HTML.
     */
    public static function render(array $archive, int $draftitemid, string $token, ?array $stored): string {
        global $OUTPUT, $USER;

        $component = 'local_catquizlab';
        $out = $OUTPUT->heading(get_string('import:archiveheading', $component), 3);
        if (empty($archive['ok'])) {
            return $out . $OUTPUT->notification(get_string(
                'import:archive_' . str_replace('-', '', (string) $archive['error']),
                $component
            ), \core\output\notification::NOTIFY_ERROR);
        }
        if ($stored !== null) {
            return $out . self::result($archive, $stored);
        }
        $out .= \html_writer::tag('p', get_string('import:archivesummary', $component, (object) [
            'valid' => (int) $archive['totals']['valid'], 'invalid' => (int) $archive['totals']['invalid'],
            'runs' => (int) $archive['totals']['runs'], 'sittings' => (int) $archive['totals']['sittings'],
        ]), ['data-region' => 'catquizlab-archive-summary']);
        $url = new \moodle_url('/local/catquizlab/import.php');
        $out .= \html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false),
            'data-region' => 'catquizlab-archive-form']);
        // What this preview shows, signed (#195 AK05): the second step stores only what was seen here.
        $hidden = ['sesskey' => sesskey(), 'action' => 'storearchive', 'draftitemid' => $draftitemid, 'token' => $token,
            'preview' => archive_import::preview_signature($archive, (int) $USER->id, $draftitemid, $token)];
        foreach ($hidden as $k => $v) {
            $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $k, 'value' => $v]);
        }
        $table = new \html_table();
        $table->attributes = ['class' => 'generaltable table-sm', 'data-region' => 'catquizlab-archive-entries'];
        $table->caption = get_string('import:archiveentries', $component);
        $table->head = [get_string('import:col_choose', $component), get_string('import:col_file', $component),
            get_string('form:name', $component), get_string('import:col_design', $component),
            get_string('preview:runs', $component), get_string('batch:col_sittings', $component),
            get_string('import:col_findings', $component)];
        foreach ($archive['entries'] as $i => $entry) {
            $id = 'catquizlab-archive-entry-' . $i;
            $findings = array_merge(
                array_map('s', (array) $entry['errors']),
                array_map('s', (array) $entry['warnings']),
                array_map('s', (array) $entry['migrations'])
            );
            if (!empty($entry['conflict'])) {
                $findings[] = get_string('import:conflict', $component, (object) ['name' => s((string) $entry['conflict']['name']),
                    'runs' => (int) $entry['conflict']['runs']]);
            }
            if ((string) $entry['duplicateof'] !== '') {
                $findings[] = get_string('import:duplicateinarchive', $component, s((string) $entry['duplicateof']));
            }
            $choice = '';
            if (!empty($entry['ok'])) {
                // Default: not overwriting anything — a new experiment, or a new version where the name is taken.
                $default = empty($entry['conflict']) && (string) $entry['duplicateof'] === '' ? experiment_io::CONFLICT_NEW
                    : experiment_io::CONFLICT_VERSION;
                // Only the modes allowed now (#195 AK05): replacing only where the conflict allows it — no runs and no
                // order in the line (canreplace), not merely no runs.
                $labels = [experiment_io::CONFLICT_NEW => get_string('import:asnew', $component),
                    experiment_io::CONFLICT_VERSION => get_string('import:asversion', $component),
                    experiment_io::CONFLICT_REPLACE => get_string('import:replacedraft', $component)];
                $options = array_intersect_key($labels, array_flip(archive_import::modes($entry)));
                $choice = \html_writer::label(
                    get_string('import:choose', $component, s((string) $entry['path'])),
                    $id,
                    false,
                    ['class' => 'visually-hidden']
                )
                    . \html_writer::select(
                        ['' => get_string('import:dontimport', $component)] + $options,
                        'entry[' . $i . ']',
                        $default,
                        false,
                        ['id' => $id, 'class' => \local_catquizlab\output\bs::select(true)]
                    );
            } else {
                $choice = \html_writer::span(get_string('import:notimportable', $component), 'badge bg-danger');
            }
            $definition = (array) $entry['definition'];
            $table->data[] = [
                $choice,
                \html_writer::tag('code', s((string) $entry['path'])),
                s((string) ($definition['name'] ?? '')),
                s(self::design($definition)),
                (int) ($entry['preview']['runs'] ?? 0),
                (int) ($entry['preview']['sittings'] ?? 0),
                $findings === [] ? '—' : \html_writer::alist($findings, ['class' => 'small mb-0']),
            ];
        }
        $out .= \html_writer::div(\html_writer::table($table), 'table-responsive');
        $out .= \html_writer::div(\html_writer::checkbox(
            'confirmpartial',
            '1',
            false,
            get_string('import:confirmpartial', $component),
            ['id' => 'catquizlab-archive-partial']
        ), 'mb-2');
        $out .= \html_writer::tag(
            'button',
            get_string('import:storearchive', $component),
            ['type' => 'submit', 'class' => 'btn btn-primary']
        );
        $out .= \html_writer::end_tag('form');

        return $out;
    }

    /**
     * Strategy and sweep in words.
     *
     * @param mixed[] $definition The definition.
     * @return string
     */
    protected static function design(array $definition): string {
        $strategy = (string) ($definition['strategy'] ?? '');
        $factors = (array) ($definition['sweep']['factors'] ?? []);
        $swept = (array) ($factors['strategy'] ?? []);

        return ($swept !== [] ? implode(', ', array_map('strval', $swept)) : $strategy)
            . ($factors !== [] ? ' · ' . implode(', ', array_map('strval', array_keys($factors))) : '');
    }

    /**
     * What was stored, entry by entry, and the experiments to start together.
     *
     * @param mixed[] $archive The inspection.
     * @param mixed[][] $stored Path => status, id, error.
     * @return string HTML.
     */
    protected static function result(array $archive, array $stored): string {
        $component = 'local_catquizlab';
        $table = new \html_table();
        $table->attributes = ['class' => 'generaltable table-sm', 'data-region' => 'catquizlab-archive-result'];
        $table->caption = get_string('import:archiveresult', $component);
        $table->head = [get_string('import:col_file', $component), get_string('import:col_result', $component)];
        $ids = [];
        foreach ($archive['entries'] as $entry) {
            $path = (string) $entry['path'];
            $r = $stored[$path] ?? ['status' => 'skipped', 'id' => 0, 'error' => ''];
            $text = get_string('import:result_' . $r['status'], $component);
            if ((int) $r['id'] > 0) {
                $ids[] = (int) $r['id'];
                $text = \html_writer::link(new \moodle_url('/local/catquizlab/experiment.php', ['id' => $r['id']]), $text);
            } else if ((string) $r['error'] !== '') {
                $text .= ': ' . s((string) $r['error']);
            }
            $table->data[] = [\html_writer::tag('code', s($path)), $text];
        }
        $out = \html_writer::div(\html_writer::table($table), 'table-responsive');
        if ($ids !== [] && has_capability('local/catquizlab:execute', \context_system::instance())) {
            $out .= \html_writer::link(
                new \moodle_url('/local/catquizlab/batch.php', execution_queue::batch_params($ids)),
                get_string('batch:startimported', $component),
                ['class' => 'btn btn-primary', 'data-region' => 'catquizlab-archive-batch']
            );
        }

        return $out;
    }
}

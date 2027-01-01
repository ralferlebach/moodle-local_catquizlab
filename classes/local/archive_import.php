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
 * Import of several experiment definitions from one ZIP archive (#195 AK01/AK02).
 *
 * The archive is untrusted input. It is never extracted to disk and nothing in it is executed or included: every entry
 * is checked from the archive's own directory first — and its actual bytes again while it is read, in bounded chunks —
 * and a JSON entry is then read into memory and goes through exactly the inspection a single JSON import gets
 * (experiment_io::inspect(): schema, migration, the editor's validation, #191/#192 included). Refused, with the reason:
 * an archive that cannot be opened or is encrypted; more than MAX_ENTRIES entries; an absolute path, a path that leaves
 * the archive ("..", a drive, a backslash), a symbolic link, the same normalised path twice; an entry, or the sum of
 * entries, larger than allowed or compressed beyond MAX_RATIO (a ZIP bomb); a nested archive (not opened, no recursion);
 * any other file type. Directories are paths only. An archive whose limits are broken is refused as a whole, before any
 * entry is read; a JSON entry that is invalid is refused on its own and never imported.
 *
 * Storing is done only after the preview, entry by entry, each in a transaction with its row in local_catquizlab_importlog
 * (the import token and the entry's content hash, unique): a resubmitted or retried import finds the entries it has
 * already stored and does not store them again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archive_import {
    /** @var int The largest archive accepted (compressed). */
    public const MAX_ARCHIVE = 10485760;
    /** @var int Entries in one archive, directories included. */
    public const MAX_ENTRIES = 200;
    /** @var int Uncompressed bytes of one entry: the single import's limit. */
    public const MAX_ENTRY = experiment_io::MAX_BYTES;
    /** @var int Uncompressed bytes of all entries together. */
    public const MAX_TOTAL = 20971520;
    /** @var int The largest ratio of uncompressed to compressed size of an entry. */
    public const MAX_RATIO = 100;
    /** @var int Chunk read at a time. */
    protected const CHUNK = 65536;

    /**
     * Read and inspect an archive, storing nothing.
     *
     * @param string $path The uploaded archive (a temporary copy the caller owns and removes).
     * @return array{ok: bool, error: string, entries: array<int, array<string, mixed>>, totals: array<string, int>}
     *     entries: path, hash, ok, errors, warnings, migrations, definition, preview, conflict, duplicateof (another
     *     entry of this archive with the same name).
     */
    public static function inspect(string $path): array {
        $out = ['ok' => false, 'error' => '', 'entries' => [], 'totals' => ['valid' => 0, 'invalid' => 0, 'runs' => 0,
            'sittings' => 0]];
        if (!is_readable($path) || filesize($path) === false) {
            $out['error'] = 'unreadable';

            return $out;
        }
        if ((int) filesize($path) > self::MAX_ARCHIVE) {
            $out['error'] = 'archive-too-large';

            return $out;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            $out['error'] = 'not-an-archive';

            return $out;
        }
        try {
            $listing = self::listing($zip);
            if ($listing['error'] !== '') {
                $out['error'] = $listing['error'];

                return $out;
            }
            $names = [];
            foreach ($listing['files'] as $file) {
                $bytes = self::read($zip, $file['index'], (int) $file['size']);
                if ($bytes === null) {
                    // The bytes did not match the directory's word: refused as a whole, nothing partial.
                    $out['error'] = 'entry-size-mismatch';
                    $out['entries'] = [];

                    return $out;
                }
                $inspection = experiment_io::inspect($bytes);
                // The entry's identity within an import: its path and its bytes (two equal files at two paths are two entries).
                $hash = sha1($file['path'] . "\0" . $bytes);
                $entry = ['path' => $file['path'], 'hash' => $hash] + $inspection + ['duplicateof' => ''];
                $name = \core_text::strtolower(trim((string) ($inspection['definition']['name'] ?? '')));
                if ($inspection['ok'] && $name !== '') {
                    if (isset($names[$name])) {
                        $entry['duplicateof'] = $names[$name];
                    } else {
                        $names[$name] = $file['path'];
                    }
                }
                $out['entries'][] = $entry;
                if ($inspection['ok']) {
                    $out['totals']['valid']++;
                    $out['totals']['runs'] += (int) ($inspection['preview']['runs'] ?? 0);
                    $out['totals']['sittings'] += (int) ($inspection['preview']['sittings'] ?? 0);
                } else {
                    $out['totals']['invalid']++;
                }
            }
            foreach ($listing['refused'] as $refused) {
                $out['entries'][] = ['path' => $refused['path'], 'hash' => '', 'ok' => false,
                    'errors' => [get_string('import:entry_' . $refused['why'], 'local_catquizlab')], 'warnings' => [],
                    'migrations' => [], 'definition' => [], 'preview' => [], 'conflict' => null, 'duplicateof' => ''];
                $out['totals']['invalid']++;
            }
        } finally {
            $zip->close();
        }
        // Something to import is a JSON entry, valid or not; an archive of other files only has nothing to import.
        $out['ok'] = $out['totals']['valid'] + $out['totals']['invalid'] > count($listing['refused']);
        if (!$out['ok']) {
            $out['error'] = 'no-json';
        }

        return $out;
    }

    /**
     * The archive's directory, checked as a whole: what is read, what is refused, or why the archive is.
     *
     * @param \ZipArchive $zip The open archive.
     * @return array{error: string, files: array<int, array{index: int, path: string, size: int}>,
     *     refused: array<int, array{path: string, why: string}>}
     */
    public static function listing(\ZipArchive $zip): array {
        $out = ['error' => '', 'files' => [], 'refused' => []];
        if ($zip->numFiles > self::MAX_ENTRIES) {
            $out['error'] = 'too-many-entries';

            return $out;
        }
        $seen = [];
        $sizes = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i, \ZipArchive::FL_UNCHANGED);
            if ($stat === false) {
                $out['error'] = 'broken';

                return $out;
            }
            $raw = (string) $stat['name'];
            if ((int) ($stat['encryption_method'] ?? 0) !== 0) {
                $out['error'] = 'encrypted';

                return $out;
            }
            $path = self::normalise($raw);
            if ($path === null) {
                $out['error'] = 'unsafe-path';

                return $out;
            }
            $key = \core_text::strtolower($path);
            if (isset($seen[$key])) {
                $out['error'] = 'duplicate-path';

                return $out;
            }
            $seen[$key] = true;
            $opsys = 0;
            $attr = 0;
            if (
                $zip->getExternalAttributesIndex($i, $opsys, $attr, \ZipArchive::FL_UNCHANGED)
                    && $opsys === \ZipArchive::OPSYS_UNIX && ((($attr >> 16) & 0170000) === 0120000)
            ) {
                $out['error'] = 'symlink';

                return $out;
            }
            if (substr($raw, -1) === '/') {
                continue;
            }
            $size = (int) $stat['size'];
            $compressed = max(1, (int) $stat['comp_size']);
            if ($size > self::MAX_ENTRY) {
                $out['error'] = 'entry-too-large';

                return $out;
            }
            if ($size > 1024 && intdiv($size, $compressed) > self::MAX_RATIO) {
                $out['error'] = 'ratio';

                return $out;
            }
            $sizes[] = $size;
            if (array_sum($sizes) > self::MAX_TOTAL) {
                $out['error'] = 'total-too-large';

                return $out;
            }
            $extension = \core_text::strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (in_array($extension, ['zip', 'gz', 'tgz', 'tar', '7z', 'rar', 'bz2', 'xz'], true)) {
                $out['refused'][] = ['path' => $path, 'why' => 'nested'];
                continue;
            }
            if ($extension !== 'json') {
                $out['refused'][] = ['path' => $path, 'why' => 'type'];
                continue;
            }
            $out['files'][] = ['index' => $i, 'path' => $path, 'size' => $size];
        }

        return $out;
    }

    /**
     * An entry's path made safe to show and compare, or null when it is not one inside the archive.
     *
     * @param string $raw The path as the archive stores it.
     * @return string|null
     */
    public static function normalise(string $raw): ?string {
        if (
            $raw === '' || strpos($raw, "\0") !== false || strpos($raw, '\\') !== false || $raw[0] === '/'
                || preg_match('/^[A-Za-z]:/', $raw)
        ) {
            return null;
        }
        $parts = [];
        foreach (explode('/', $raw) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return null;
            }
            $parts[] = $part;
        }
        if ($parts === []) {
            return null;
        }
        $path = implode('/', $parts);

        return clean_param($path, PARAM_PATH) === $path ? $path : null;
    }

    /**
     * An entry's bytes, read in bounded chunks: null when they are more than the directory said (or than allowed).
     *
     * @param \ZipArchive $zip The archive.
     * @param int $index The entry.
     * @param int $size What the directory says.
     * @return string|null
     */
    protected static function read(\ZipArchive $zip, int $index, int $size): ?string {
        // By the entry's own name (getStream(): every supported PHP); the listing refused duplicate names.
        $stat = $zip->statIndex($index, \ZipArchive::FL_UNCHANGED);
        $stream = $stat === false ? false : $zip->getStream((string) $stat['name']);
        if ($stream === false) {
            return null;
        }
        $bytes = '';
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK);
                if ($chunk === false) {
                    return null;
                }
                $bytes .= $chunk;
                if (strlen($bytes) > min($size, self::MAX_ENTRY)) {
                    return null;
                }
            }
        } finally {
            fclose($stream);
        }

        return strlen($bytes) === $size ? $bytes : null;
    }

    /**
     * What a confirmation of the preview stands for (#195 AK05): who looked, at which draft and token, at which entries
     * (path and bytes), with which conflict targets, and which modes each entry offered — signed with the session key.
     *
     * A second step whose archive, targets, offered modes, user or session differ from the preview the person saw gets
     * another signature, so it stores nothing and shows the new preview to be confirmed afresh.
     *
     * @param mixed[] $archive inspect().
     * @param int $userid Who looks at the preview.
     * @param int $draftitemid The draft item the archive is in.
     * @param string $token The import's token.
     * @return string The signature (hex).
     */
    public static function preview_signature(array $archive, int $userid, int $draftitemid, string $token): string {
        $entries = [];
        foreach ((array) ($archive['entries'] ?? []) as $entry) {
            $conflict = is_array($entry['conflict'] ?? null) ? $entry['conflict'] : null;
            $entries[] = [(string) $entry['path'], (string) $entry['hash'], !empty($entry['ok']),
                $conflict === null ? 0 : (int) $conflict['id'], $conflict === null ? 0 : (int) ($conflict['runs'] ?? 0),
                self::modes($entry), (string) ($entry['duplicateof'] ?? '')];
        }

        return hash_hmac('sha256', json_encode([$userid, $draftitemid, $token, $entries], JSON_THROW_ON_ERROR), sesskey());
    }

    /**
     * The modes an entry may be stored in now: none for an invalid one; new and version always; replace only where the
     * conflict allows it (no runs, no order in the line — experiment_io's canreplace), never for a mere absence of runs.
     *
     * @param mixed[] $entry An entry of inspect().
     * @return string[] experiment_io::CONFLICT_*.
     */
    public static function modes(array $entry): array {
        if (empty($entry['ok'])) {
            return [];
        }
        $modes = [experiment_io::CONFLICT_NEW, experiment_io::CONFLICT_VERSION];
        if (!empty($entry['conflict']['canreplace'])) {
            $modes[] = experiment_io::CONFLICT_REPLACE;
        }

        return $modes;
    }

    /**
     * The second step's choices checked against the preview the person confirmed (#195 AK05): the same archive, targets,
     * modes, user and session (the signature), and every chosen mode one the entry offers. Anything else stores nothing.
     *
     * @param mixed[] $archive inspect(), read again for the second step.
     * @param string[] $chosen Entry index => mode, as submitted ('' = not imported).
     * @param string $signature The preview's signature, as submitted.
     * @param int $userid Who confirms.
     * @param int $draftitemid The draft item.
     * @param string $token The import's token.
     * @return array{ok: bool, error: string, selected: array<string, string>}
     *     error: previewchanged or modenotoffered; selected: path => mode.
     */
    public static function confirmed_selection(
        array $archive,
        array $chosen,
        string $signature,
        int $userid,
        int $draftitemid,
        string $token
    ): array {
        if (!hash_equals(self::preview_signature($archive, $userid, $draftitemid, $token), $signature)) {
            return ['ok' => false, 'error' => 'previewchanged', 'selected' => []];
        }
        $selected = [];
        foreach ((array) ($archive['entries'] ?? []) as $i => $entry) {
            $mode = (string) ($chosen[$i] ?? '');
            if ($mode === '') {
                continue;
            }
            if (!in_array($mode, self::modes($entry), true)) {
                return ['ok' => false, 'error' => 'modenotoffered', 'selected' => []];
            }
            $selected[(string) $entry['path']] = $mode;
        }

        return ['ok' => true, 'error' => '', 'selected' => $selected];
    }

    /**
     * Store the selected valid entries of an inspected archive, each once (#195 AK02).
     *
     * @param mixed[][] $entries inspect()'s entries.
     * @param string[] $selected Path => conflict mode (experiment_io::CONFLICT_*), for the entries chosen.
     * @param string $token The import's token (the form's), the same on a resubmission.
     * @param int $userid Who imports.
     * @return array<string, array{status: string, id: int, error: string}> Path => stored, already, skipped or failed.
     */
    public static function store(array $entries, array $selected, string $token, int $userid): array {
        global $DB;

        $out = [];
        foreach ($entries as $entry) {
            $path = (string) $entry['path'];
            if (!isset($selected[$path])) {
                $out[$path] = ['status' => 'skipped', 'id' => 0, 'error' => ''];
                continue;
            }
            if (empty($entry['ok']) || $entry['hash'] === '') {
                $out[$path] = ['status' => 'failed', 'id' => 0, 'error' => 'invalid'];
                continue;
            }
            // The token is the import of one person (#195 AK05): another person's import of the same token and entry is
            // not "already" theirs, and nothing of it is shown.
            $done = $DB->get_record('local_catquizlab_importlog', ['token' => $token, 'entryhash' => $entry['hash']]);
            if ($done && (int) $done->userid !== $userid) {
                $out[$path] = ['status' => 'failed', 'id' => 0, 'error' => 'foreign-token'];
                continue;
            }
            if ($done) {
                $out[$path] = ['status' => 'already', 'id' => (int) $done->experimentid, 'error' => ''];
                continue;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $mode = (string) $selected[$path];
                $target = $mode === experiment_io::CONFLICT_REPLACE ? (int) ($entry['conflict']['id'] ?? 0) : 0;
                $stored = experiment_io::store((array) $entry['definition'], $mode, $target > 0 ? $target : null);
                $DB->insert_record('local_catquizlab_importlog', (object) ['token' => $token, 'entryhash' => $entry['hash'],
                    'path' => \core_text::substr($path, 0, 255), 'experimentid' => (int) $stored['id'], 'userid' => $userid,
                    'timecreated' => time()]);
                $transaction->allow_commit();
                $out[$path] = ['status' => 'stored', 'id' => (int) $stored['id'], 'error' => ''];
            } catch (\moodle_exception $e) {
                try {
                    $transaction->rollback($e);
                } catch (\moodle_exception $ignored) {
                    // Rolled back: this entry is not stored; the others go on.
                    unset($ignored);
                }
                // A second submission of the same import that raced this one stored the entry first (the unique
                // token+entry key refused this one): that is "already", not a failure.
                $done = $DB->get_record('local_catquizlab_importlog', ['token' => $token, 'entryhash' => $entry['hash'],
                    'userid' => $userid]);
                $out[$path] = $done ? ['status' => 'already', 'id' => (int) $done->experimentid, 'error' => '']
                    : ['status' => 'failed', 'id' => 0, 'error' => $e->getMessage()];
            }
        }

        return $out;
    }
}

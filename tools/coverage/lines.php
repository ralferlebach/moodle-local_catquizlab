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
 * Which lines of the plugin belong to one statement, as PHPUnit's own report has them (#205).
 *
 * A statement over several lines is covered as a whole when one of its lines is executed: PHPUnit counts so, and what
 * tools/coverage/merge.py adds has to count the same way. Asked of the same library that wrote the report.
 *
 * php lines.php --vendor=MOODLE/vendor --plugin=PLUGIN > lines.json   {"file": {"line": statement, …}, …}
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$given = array_map(static fn(mixed $v): string => is_string($v) ? $v : '', (array) getopt('', ['vendor:', 'plugin:']));
require($given['vendor'] . '/autoload.php');
$plugin = rtrim($given['plugin'], '/');
$analyser = new \SebastianBergmann\CodeCoverage\StaticAnalysis\ParsingFileAnalyser(true, true);
$out = [];
$files = [];
foreach (new FilesystemIterator($plugin) as $file) {
    if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
        $files[] = $file->getPathname();
    }
}
foreach (['classes', 'cli', 'db'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin . '/' . $directory)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}
foreach ($files as $file) {
    $out[substr($file, strlen($plugin) + 1)] = (object) $analyser->executableLinesIn($file);
}
echo json_encode($out);

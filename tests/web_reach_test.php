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

namespace local_catquizlab;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * What a web server hands out of the plugin's directory besides its pages does nothing (#204, #205).
 *
 * Moodle's directory is served as a whole. A file that is not a page therefore either stops before it does anything —
 * it is for the command line, or for being included by Moodle — or only declares classes and functions.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class web_reach_test extends \basic_testcase {
    /** @var string[] What a file that stops says, as its first statement that does something. */
    private const STOPS = [
        '~^define\(\'CLI_SCRIPT\',true\)~',
        '~^defined\(\'MOODLE_INTERNAL\'\)\|\|die\(\)~',
        '~^if\((?:PHP_SAPI|php_sapi_name\(\))!==\'cli\'\)\{(?:http_response_code\(40\d\);)?'
            . '(?:exit|die)(?:\((?:\d*|\'[^\']*\')\))?;?\}~',
        // Moodle's way to begin a Behat context: the base class, and nothing else.
        '~^require_once\(__DIR__\.\'(?:/\.\.){4}/lib/behat/behat_base\.php\'\);$~',
    ];

    /** @var string[] Put in front of other scripts by a measurement, which names its log in the environment; no log, nothing. */
    private const PREPENDED = ['cli/bench_http_prepend.php', 'cli/phase_request.php', 'tools/coverage/prepend.php'];

    /**
     * The code of a file without comments and blanks, and without what only declares.
     *
     * @param string $code The file.
     * @return string What is left: '' for a file that only declares.
     */
    private static function doing(string $code): string {
        $declarations = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_FUNCTION, T_ABSTRACT, T_FINAL, T_READONLY, T_NAMESPACE,
            T_USE, T_DECLARE, T_ATTRIBUTE, T_CONST];
        $out = '';
        $depth = 0;
        $declaring = false;
        $statement = true;
        foreach (token_get_all($code) as $token) {
            [$id, $text] = is_array($token) ? $token : [0, $token];
            if (in_array($id, [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML], true)) {
                if ($id === T_INLINE_HTML) {
                    $out .= $text;
                }
                continue;
            }
            if ($statement && !$declaring && in_array($id, $declarations, true)) {
                $declaring = true;
                $depth = 0;
            }
            if (!$declaring) {
                $out .= $text;
                $statement = $id === 0 && ($text === ';' || $text === '}');
                continue;
            }
            $opens = in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true) || ($id === 0 && $text === '{');
            $depth += $opens ? 1 : ($id === 0 && $text === '}' ? -1 : 0);
            if ($depth === 0 && $id === 0 && ($text === ';' || $text === '}')) {
                $declaring = false;
                $statement = true;
            }
        }

        return $out;
    }

    /**
     * The way of reading files tells the two kinds apart.
     */
    public function test_the_reading(): void {
        $declares = '<?php namespace a; use b\c; /* x */ final class d { function e() { f("{$g}"); } } function h() {}';
        $this->assertSame('', self::doing($declares));
        $this->assertSame('sleep(9);', self::doing('<?php class a {} sleep(9);'));
        $this->assertSame('$a=function(){b();};', self::doing('<?php $a = function() { b(); };'));
        $this->assertMatchesRegularExpression(self::STOPS[0], self::doing("<?php define('CLI_SCRIPT', true); require('x');"));
        $this->assertMatchesRegularExpression(self::STOPS[2], self::doing("<?php if (PHP_SAPI !== 'cli') { exit(1); } b();"));
        $this->assertDoesNotMatchRegularExpression(self::STOPS[2], self::doing("<?php b(); if (PHP_SAPI !== 'cli') { exit(1); }"));
    }

    /**
     * Every PHP file that is not a page stops first or only declares.
     */
    public function test_nothing_but_the_pages_does_anything(): void {
        $root = dirname(__DIR__);
        $open = [];
        $seen = 0;
        $all = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($all) as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            $foreign = preg_match('~node_modules/|(^|/)vendor/|^\.git/~', $path) === 1;
            if ($file->getExtension() !== 'php' || $foreign || !str_contains($path, '/')) {
                continue;
            }
            $seen++;
            $doing = self::doing((string) file_get_contents($file->getPathname()));
            $stops = array_filter(self::STOPS, static fn(string $s): bool => preg_match($s, $doing) === 1);
            if ($doing !== '' && $stops === [] && !in_array($path, self::PREPENDED, true)) {
                $open[$path] = substr($doing, 0, 80);
            }
        }
        $this->assertGreaterThan(400, $seen);
        $this->assertSame([], $open);
        foreach (self::PREPENDED as $path) {
            $code = (string) file_get_contents($root . '/' . $path);
            $this->assertMatchesRegularExpression('~getenv\(\'(?:CATQUIZLAB|CQL)_[A-Z_]+\'\)~', $code);
        }
    }

    /**
     * The files directly in the plugin's directory are its pages, which ask who somebody is, and Moodle's own files.
     */
    public function test_the_pages(): void {
        foreach (glob(dirname(__DIR__) . '/*.php') as $file) {
            $code = (string) file_get_contents($file);
            if (in_array(basename($file), ['lib.php', 'settings.php', 'version.php'], true)) {
                $doing = self::doing($code);
                $this->assertTrue($doing === '' || preg_match(self::STOPS[1], $doing) === 1, basename($file));
                continue;
            }
            $this->assertMatchesRegularExpression('/\brequire_login\(|\badmin_externalpage_setup\(/', $code, basename($file));
        }
    }
}

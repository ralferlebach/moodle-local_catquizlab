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
 * Sentences kept in the database, said in the language of whoever reads them.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * The history of a sitting keeps finished sentences. They were written by a background task or a worker, in the language
 * of that process: a page in English showed "neuer Versuch nach 190 s". Rewriting what is stored would change a record.
 * So the sentence is recognised here by the language file it was made from, its values are taken out of it, and it is
 * said again in the reader's language. One that is not recognised — a worker's own report — is shown as it is stored.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stored_text {
    /** @var string[] The languages this plugin brings with it. */
    protected const LANGUAGES = ['en', 'de'];

    /** @var string[] Values somebody typed or a system reported: never taken for a code. */
    protected const VERBATIM = ['note', 'error', 'worker'];

    /** @var array<string, array<mixed>>|null What the stored sentences were made from, and the reasons in words => code. */
    protected static ?array $known = null;

    /**
     * A sentence of the history for the lines written in English by the code itself, whatever language the process has.
     *
     * @param string $key The string, without "history:".
     * @param mixed $a Its values.
     * @return string
     */
    public static function to_store(string $key, $a): string {
        return get_string_manager()->get_string('history:' . $key, 'local_catquizlab', $a, 'en');
    }

    /**
     * A stored sentence in the reader's language.
     *
     * @param string $stored The sentence.
     * @return string
     */
    public static function say(string $stored): string {
        // The class of a failed submission leads the sentence for the reason catalogue; the reader has its reason beside it.
        $text = trim((string) preg_replace('/^\[submit:[a-z0-9_]+\] /', '', $stored));
        // Two parts: "lease_expired (worker …)".
        if (preg_match('/^([a-z]+_[a-z]+) (\(.+\))$/su', $text, $m)) {
            return self::value($m[1]) . ' ' . self::say($m[2]);
        }
        foreach (self::known()['endings'] as $ending) {
            if (str_ends_with($text, $ending)) {
                return self::say(substr($text, 0, -strlen($ending))) . get_string('history:sessionlost', 'local_catquizlab');
            }
        }
        foreach (self::known()['sentences'] as $sentence) {
            if (strpos($text, $sentence['literal']) === false || !preg_match($sentence['pattern'], $text, $found)) {
                continue;
            }
            $values = [];
            foreach ($sentence['names'] as $i => $name) {
                $values[$name] = in_array($name, self::VERBATIM, true) ? $found[$i + 1] : self::value($found[$i + 1]);
            }
            $a = isset($values['']) ? $values[''] : (object) $values;

            return get_string($sentence['key'], 'local_catquizlab', $a);
        }

        return $text;
    }

    /**
     * A value of a stored sentence: a code in words, a time in the reader's, anything else as it is.
     *
     * @param string $value The value.
     * @return string
     */
    public static function value(string $value): string {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $value)) {
            return userdate((int) strtotime($value));
        }
        // A cleanup decision says first what kind it is: "deferred:claim-lock-busy".
        $code = (string) preg_replace('/^(deferred|blocked|nothing):/', '', str_replace('artefact:', 'artefact-', $value));
        if (preg_match('/^[a-z][a-z_-]*$/', $code)) {
            foreach (['said:', 'reason:'] as $kind) {
                if (get_string_manager()->string_exists($kind . $code, 'local_catquizlab')) {
                    return get_string($kind . $code, 'local_catquizlab');
                }
            }

            return $value;
        }
        $reason = self::known()['reasons'][$value] ?? '';

        return $reason !== '' ? get_string($reason, 'local_catquizlab')
            : (strpos($value, ' ') !== false ? self::say($value) : $value);
    }

    /**
     * The plugin's strings in one of its languages, from its own file: Moodle reads it only where that language pack is
     * installed, and a sentence may have come from another site with the data.
     *
     * @param string $language The language.
     * @return array<string, string>
     */
    protected static function strings_of(string $language): array {
        $string = [];
        include(__DIR__ . '/../../lang/' . $language . '/local_catquizlab.php');

        return $string;
    }

    /**
     * What the stored sentences were made from: the history strings in every language the plugin has, as patterns, the
     * longest first, and the reasons in words.
     *
     * @return array<string, array<mixed>>
     */
    protected static function known(): array {
        if (self::$known !== null) {
            return self::$known;
        }
        $sentences = [];
        $reasons = [];
        $endings = [];
        foreach (self::LANGUAGES as $language) {
            foreach (self::strings_of($language) as $key => $string) {
                if (preg_match('/^reason(text)?:/', $key) && strpos($string, '{$a') === false) {
                    $reasons[$string] = $key;
                }
                if ($key === 'history:sessionlost') {
                    $endings[] = $string;
                    continue;
                }
                if (strpos($key, 'history:') !== 0 && $key !== 'attempt:leaseexpired') {
                    continue;
                }
                preg_match_all('/\{\$a(?:->([a-z]+))?\}/', $string, $names);
                $parts = explode("\0", str_replace($names[0], "\0", $string));
                $lengths = array_map('strlen', $parts);
                $sentences[] = [
                    'key' => $key,
                    'names' => $names[1],
                    'literal' => $parts[(int) array_search(max($lengths), $lengths, true)],
                    'length' => array_sum($lengths),
                    'pattern' => '/^' . implode('(.*?)', array_map(
                        static fn(string $part): string => preg_quote($part, '/'),
                        $parts
                    )) . '$/su',
                ];
            }
        }
        usort($sentences, static fn(array $a, array $b): int => $b['length'] <=> $a['length']);
        self::$known = ['sentences' => $sentences, 'reasons' => $reasons, 'endings' => $endings];

        return self::$known;
    }
}

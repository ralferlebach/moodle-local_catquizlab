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
 * Summary statistics of a group of sittings, gathered while streaming.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * The overview's figures for one group, without holding its sittings.
 *
 * Means and correlations need only running sums. Medians and quartiles need
 * the values — so the values are kept, packed as eight-byte floats in a
 * string: fifty thousand of them are 400 kB, where fifty thousand observation
 * arrays were most of a gigabyte. The figures come out exactly as the
 * array-based computation gave them, because the quantiles are computed from
 * the same numbers by the same function.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stream_summary implements \JsonSerializable {
    /** @var string[] The fields whose distribution is reported. */
    public const FIELDS = ['nitems', 'se', 'error', 'runtimems'];

    /** @var array<string, string> Field => packed values. */
    protected array $values = [];

    /** @var int Sittings added. */
    protected int $n = 0;

    /** @var array<string, string> Field => the packed index of each value's person (#127). */
    protected array $units = [];

    /** @var array<string, int> Person key => its index. */
    protected array $unitindex = [];

    /** @var array<int, true> The runs the sittings came from. */
    protected array $runs = [];

    /** @var int Sittings whose stopping rule was met. */
    protected int $stopped = 0;

    /** @var array<mixed> Running sums for ability recovery. */
    protected array $sums = ['n' => 0, 't' => 0.0, 'e' => 0.0, 'tt' => 0.0, 'ee' => 0.0, 'te' => 0.0,
        'err' => 0.0, 'errsq' => 0.0, 'abserr' => 0.0];

    /**
     * Add one sitting.
     *
     * @param mixed[] $row An observation, or any array with the same fields.
     * @return void
     */
    public function add(array $row): void {
        $this->n++;

        if (!empty($row['stopreached'])) {
            $this->stopped++;
        }

        if (isset($row['runid'])) {
            $this->runs[(int) $row['runid']] = true;
        }
        $key = results_query::unit_key($row);
        $unit = $this->unitindex[$key] ??= count($this->unitindex);
        foreach (self::FIELDS as $field) {
            if (isset($row[$field]) && is_numeric($row[$field])) {
                // Appended in place. "$a = ($a ?? '') . $b" built a new string and copied the whole buffer on every
                // sitting — quadratic: 0.7 s for 9,000 sittings, 18 s for 50,000 (re-audit 2026-11-09).
                $this->values[$field] ??= '';
                $this->values[$field] .= pack('e', (float) $row[$field]);
                $this->units[$field] ??= '';
                $this->units[$field] .= pack('V', $unit);
            }
        }

        // The same pairs metrics::ability_recovery() uses. A sitting without an estimate has no error: it is left
        // out of RMSE and correlation, not counted as an estimate of 0 (#156 AK7, #157 AK3).
        if (
            !isset($row['truetheta'], $row['esttheta']) || !is_numeric($row['truetheta'])
                || !is_numeric($row['esttheta'])
        ) {
            return;
        }
        $t = (float) $row['truetheta'];
        $e = (float) $row['esttheta'];
        $err = $e - $t;
        $this->sums['n']++;
        $this->sums['t'] += $t;
        $this->sums['e'] += $e;
        $this->sums['tt'] += $t * $t;
        $this->sums['ee'] += $e * $e;
        $this->sums['te'] += $t * $e;
        $this->sums['err'] += $err;
        $this->sums['errsq'] += $err * $err;
        $this->sums['abserr'] += abs($err);
    }

    /**
     * How many sittings were added.
     *
     * @return int
     */
    public function count(): int {
        return $this->n;
    }

    /**
     * The share of sittings that met their stopping rule, in percent.
     *
     * @return float
     */
    public function stop_rate(): float {
        return $this->n > 0 ? 100 * $this->stopped / $this->n : 0.0;
    }

    /**
     * The distribution of one field, as results_query::summarise() reports it.
     *
     * @param string $field One of FIELDS.
     * @return array<mixed>
     */
    public function describe(string $field): array {
        $packed = $this->values[$field] ?? '';
        $values = $packed === '' ? [] : self::unpacked('e*', $packed);
        $units = ($this->units[$field] ?? '') === '' ? [] : self::unpacked('V*', $this->units[$field]);

        return results_query::describe_values($values, $units);
    }

    /**
     * How many runs the sittings came from (#127).
     *
     * @return int
     */
    public function runs(): int {
        return count($this->runs);
    }

    /**
     * How many simulated people — the independent units — the sittings came from (#127).
     *
     * @return int
     */
    public function people(): int {
        return count($this->unitindex);
    }

    /**
     * Root mean squared error.
     *
     * @return float
     */
    public function rmse(): float {
        return $this->sums['n'] > 0 ? sqrt($this->sums['errsq'] / $this->sums['n']) : 0.0;
    }

    /**
     * Pearson correlation of true and estimated ability.
     *
     * @return float|null Null when either has no variance.
     */
    public function correlation(): ?float {
        $n = $this->sums['n'];
        if ($n < 2) {
            return null;
        }

        $cov = $this->sums['te'] - $this->sums['t'] * $this->sums['e'] / $n;
        $vt = $this->sums['tt'] - $this->sums['t'] ** 2 / $n;
        $ve = $this->sums['ee'] - $this->sums['e'] ** 2 / $n;

        if ($vt <= 0 || $ve <= 0) {
            return null;
        }

        return round($cov / sqrt($vt * $ve), 6);
    }

    /**
     * A packed string's values, in order; none where it cannot be unpacked.
     *
     * @param string $format The unpack() format.
     * @param string $packed The packed string.
     * @return array<mixed>
     */
    protected static function unpacked(string $format, string $packed): array {
        $values = unpack($format, $packed);

        return $values === false ? [] : array_values($values);
    }

    /**
     * Its state as an entry of result_snapshots keeps it: the packed columns as text.
     *
     * @return mixed[]
     */
    public function jsonSerialize(): array {
        return ['@aggregate' => 'stream_summary', 'state' => ['values' => array_map('base64_encode', $this->values),
            'units' => array_map('base64_encode', $this->units), 'n' => $this->n, 'unitindex' => $this->unitindex,
            'runs' => $this->runs, 'stopped' => $this->stopped, 'sums' => $this->sums]];
    }

    /**
     * The summary of a stored state.
     *
     * @param mixed[] $state jsonSerialize()'s state, read again.
     * @return self
     */
    public static function from_stored(array $state): self {
        $summary = new self();
        $summary->values = array_map(static fn(string $v): string => (string) base64_decode($v, true), $state['values']);
        $summary->units = array_map(static fn(string $v): string => (string) base64_decode($v, true), $state['units']);
        foreach (['n', 'unitindex', 'runs', 'stopped', 'sums'] as $field) {
            $summary->$field = $state[$field];
        }

        return $summary;
    }
}

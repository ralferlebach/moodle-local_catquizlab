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
 * The subscale results of a selection, held as packed numbers (#147).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * The valid scale results of runs that have ended, sitting by sitting, stored once per run (#199 AK04).
 *
 * The robustness analysis compares cells made of whole runs: it cannot go on from a sum over the runs that have ended.
 * What it needs of each sitting it can read from here, without the sitting's trace digest and its person's profile —
 * for every sitting of every ended run they were read again at each view while one run still played.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class kept_scale_rows {
    /** @var int Runs read ahead in one query, and held at once. */
    protected const AHEAD = 10;

    /** @var array<int, int> The runs that have ended => experiment, in the order they are read. */
    protected array $runs = [];

    /** @var mixed[] Run => scale map. */
    protected array $maps;

    /** @var string The validity rule. */
    protected string $rule;

    /** @var array<int, array{counts: array<int, int>, rows: subscale_store}> The runs in hand. */
    protected array $inhand = [];

    /** @var array<int, array<int, int>> Per run in hand: sitting => its first row. */
    protected array $offsets = [];

    /**
     * The runs of a selection.
     *
     * @param int[] $runs Run => experiment.
     * @param mixed[] $maps Run => scale map (results_query::scale_maps()).
     * @param string $rule The validity rule.
     */
    public function __construct(
        array $runs,
        array $maps,
        string $rule
    ) {
        $this->maps = $maps;
        $this->rule = $rule;
        $ended = result_snapshots::ended(array_keys($runs));
        if (!result_snapshots::is_building()) {
            // A page takes what is there; the rest it reads with the runs that play, in batches over all of them — where
            // it may compute that many.
            $there = result_snapshots::runs_with(self::name($rule), $ended);
            result_snapshots::demanded(array_values(array_diff($ended, $there)));
            $ended = $there;
        }
        $this->runs = array_intersect_key($runs, array_flip($ended));
    }

    /**
     * Whether a run has ended and its rows come from here.
     *
     * @param int $runid The run.
     * @return bool
     */
    public function has(int $runid): bool {
        return isset($this->runs[$runid]);
    }

    /**
     * The valid scale results of one sitting of an ended run, as local_analysis::valid_rows() gives them, in what the
     * summaries and the rankings read of them.
     *
     * @param mixed[] $observation runid, attemptid and valid of the sitting.
     * @return array<array<mixed>>
     */
    public function of(array $observation): array {
        if (empty($observation['valid'])) {
            return [];
        }
        $runid = (int) $observation['runid'];
        if (!isset($this->inhand[$runid])) {
            $this->take($runid);
        }
        $n = $this->inhand[$runid]['counts'][(int) $observation['attemptid']] ?? null;
        if ($n === null) {
            // The run holds a valid sitting its rows do not know: read at two revisions.
            throw new \moodle_exception('snapshot:changed', 'local_catquizlab');
        }

        return $this->inhand[$runid]['rows']->slice($this->offsets[$runid][(int) $observation['attemptid']], $n);
    }

    /**
     * Take a run in hand, and the next ones with it; those before it are let go.
     *
     * @param int $runid The run.
     * @return void
     */
    protected function take(int $runid): void {
        $ids = array_keys($this->runs);
        $chunk = array_slice($ids, (int) array_search($runid, $ids, true), self::AHEAD);
        $this->inhand = result_snapshots::of_runs(self::name($this->rule), $chunk);
        // Built now, or evicted since this began.
        $this->inhand[$runid] ??= self::keep($runid, $this->runs[$runid], $this->maps[$runid] ?? [], $this->rule);
        $this->offsets = [];
        foreach ($this->inhand as $id => $kept) {
            $at = 0;
            foreach ($kept['counts'] as $attemptid => $n) {
                $this->offsets[$id][(int) $attemptid] = $at;
                $at += $n;
            }
        }
    }

    /**
     * The rows of a run that has ended: stored, or computed (and stored by a build).
     *
     * @param int $runid The run.
     * @param int $experimentid Its experiment.
     * @param mixed[] $map Its scale map.
     * @param string $rule The validity rule.
     * @return array{counts: array<int, int>, rows: subscale_store}
     */
    public static function keep(int $runid, int $experimentid, array $map, string $rule): array {
        return result_snapshots::of_run(self::name($rule), $runid, $experimentid, static function () use (
            $runid,
            $map,
            $rule
        ): array {
            $counts = [];
            $store = new subscale_store();
            $query = new results_query(['runid' => $runid, 'validity' => result_validity::VALID, 'validityrule' => $rule]);
            foreach ($query->each_observation() as $observation) {
                $rows = $map === [] ? []
                    : local_analysis::valid_rows($observation + results_query::detail($observation), $map, $rule);
                foreach ($rows as $row) {
                    $store->add($row);
                }
                $counts[(int) $observation['attemptid']] = count($rows);
            }

            return ['counts' => $counts, 'rows' => $store];
        });
    }

    /**
     * The entry's name.
     *
     * @param string $rule The validity rule.
     * @return string
     */
    protected static function name(string $rule): string {
        return 'scalerows-' . $rule;
    }
}

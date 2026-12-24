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

namespace local_catquizlab\local;

/**
 * The overview of a selection, added up sitting by sitting (results_query::overview()).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class overview_pass implements pass_aggregate {
    /** @var stream_summary Every sitting. */
    protected stream_summary $all;

    /** @var stream_summary[] By strategy. */
    protected array $bystrategy = [];

    /** @var stream_summary[] By cell. */
    protected array $bycell = [];

    /** @var int[] Item => how often it was given. */
    protected array $itemcounts = [];

    /** @var stable_sample The abilities plotted on the global tab (#99). */
    protected stable_sample $sample;

    /** @var stable_sample The points of the length and precision plot. */
    protected stable_sample $points;

    /** @var int Sittings with a true and an estimated ability. */
    protected int $sampled = 0;

    /** @var int Of them, those whose true ability lies outside the range of their run (#105). */
    protected int $outside = 0;

    /** @var float[] The simulated people, each once (twins share their ability). */
    protected array $people = [];

    /** @var array<int, mixed> The ability range of each run, read once. */
    protected array $ranges = [];

    /**
     * An overview with at most so many points in its plots.
     *
     * @param int $maxpoints Points at most.
     * @param \Closure $record Gives a run's record by its id.
     */
    public function __construct(
        /** @var int Points at most. */
        protected int $maxpoints,
        /** @var \Closure Gives a run's record by its id. */
        protected \Closure $record
    ) {
        $this->all = new stream_summary();
        // Both samples are drawn the same way on every reading (#147): a plot looks the same each time it is opened.
        $this->sample = new stable_sample($maxpoints, 'abilities');
        $this->points = new stable_sample($maxpoints, 'lengthprecision');
    }

    /**
     * Take one sitting's row in.
     *
     * @param mixed[] $row An observation.
     * @return void
     */
    public function add(array $row): void {
        if ($row['esttheta'] !== null && $row['truetheta'] !== null) {
            $this->sampled++;
            $runid = (int) $row['runid'];
            $this->sample->offer((string) $row['attemptid'], [
                'truetheta' => (float) $row['truetheta'],
                'esttheta'  => (float) $row['esttheta'],
                'error'     => (float) $row['error'],
                'runid'     => $runid,
            ]);
            if (!isset($this->ranges[$runid])) {
                $record = ($this->record)($runid);
                $this->ranges[$runid] = ability_distribution::of($record ? run_registry::definition_for($record) : []);
            }
            if (!ability_distribution::inside($this->ranges[$runid], (float) $row['truetheta'])) {
                $this->outside++;
            }
        }
        foreach ((array) ($row['items'] ?? []) as $item) {
            $key = (string) $item;
            $this->itemcounts[$key] = ($this->itemcounts[$key] ?? 0) + 1;
        }
        $this->all->add($row);
        // The people for the overview's people section: in this pass, not in a pass of its own (#147).
        $this->people[(string) $row['twinid'] !== '' ? 'twin:' . $row['twinid'] : 'person:' . $row['personid']]
            = (float) $row['truetheta'];
        ($this->bystrategy[(string) $row['strategy']] ??= new stream_summary())->add($row);
        ($this->bycell[results_query::cell_key($row)] ??= new stream_summary())->add($row);
        // An even chance for every sitting in the scatter chart, never more than so many kept.
        if ($row['se'] !== null) {
            $this->points->offer((string) $row['attemptid'], ['x' => $row['nitems'], 'y' => $row['se']]);
        }
    }

    /**
     * Everything taken in so far.
     *
     * @return mixed[]
     */
    public function state(): array {
        return ['all' => $this->all, 'strategy' => $this->bystrategy, 'cell' => $this->bycell,
            'itemcounts' => $this->itemcounts, 'sample' => $this->sample->state(), 'points' => $this->points->state(),
            'sampled' => $this->sampled, 'outside' => $this->outside, 'people' => $this->people];
    }

    /**
     * Go on from a state.
     *
     * @param mixed[] $state state(), as it was or read again.
     * @return void
     */
    public function resume(array $state): void {
        $this->all = $state['all'];
        $this->bystrategy = $state['strategy'];
        $this->bycell = $state['cell'];
        $this->itemcounts = $state['itemcounts'];
        $this->sample->resume($state['sample']);
        $this->points->resume($state['points']);
        $this->sampled = $state['sampled'];
        $this->outside = $state['outside'];
        $this->people = $state['people'];
    }

    /**
     * The overview.
     *
     * @return array<mixed>
     */
    public function result(): mixed {
        return ['all' => $this->all, 'strategy' => $this->bystrategy, 'cell' => $this->bycell,
            'itemcounts' => $this->itemcounts, 'points' => $this->points->rows(), 'sample' => $this->sample->rows(),
            'sampled' => $this->sampled, 'people' => $this->people, 'outside' => $this->outside,
            'n' => $this->all->count()];
    }
}

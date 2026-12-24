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
 * How often each item was given, added up sitting by sitting: what the exposure figures are made of. A pass that is read
 * only for what the query itself counts (validity, provenance) adds nothing and uses this one too.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class item_count_pass implements pass_aggregate {
    /** @var int[] Item => how often it was given. */
    protected array $counts = [];

    /** @var int Sittings. */
    protected int $n = 0;

    /**
     * A count of items, or of nothing.
     *
     * @param bool $items Whether the items are counted.
     */
    public function __construct(
        /** @var bool Whether the items are counted. */
        protected bool $items = true
    ) {
    }

    /**
     * Take one sitting's row in.
     *
     * @param mixed[] $row An observation.
     * @return void
     */
    public function add(array $row): void {
        $this->n++;
        foreach ($this->items ? (array) ($row['items'] ?? []) : [] as $item) {
            $key = (string) $item;
            $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
        }
    }

    /**
     * Everything taken in so far.
     *
     * @return mixed[]
     */
    public function state(): array {
        return ['counts' => $this->counts, 'n' => $this->n];
    }

    /**
     * Go on from a state.
     *
     * @param mixed[] $state state(), as it was or read again.
     * @return void
     */
    public function resume(array $state): void {
        ['counts' => $this->counts, 'n' => $this->n] = $state;
    }

    /**
     * The counts and how many sittings they are of.
     *
     * @return array{counts: int[], n: int}
     */
    public function result(): mixed {
        return ['counts' => $this->counts, 'n' => $this->n];
    }
}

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
 * Sweep expansion: turns a factorial sweep spec into concrete runs.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Expands a declarative sweep specification into concrete, seeded runs (E1.2).
 *
 * A sweep spec is a base experiment definition (see {@see experiment_definition})
 * plus swept factors. The expander forms the cartesian product of the factor
 * levels, drops combinations matched by exclusion rules, optionally caps the
 * number of cells deterministically (a coarse fractionation), and expands each
 * surviving cell into R replications. Every replication gets a seed derived
 * deterministically from the master seed and its cell/replication, so the whole
 * sweep is reproducible. Each produced cell is validated as a full experiment
 * definition, and a capacity estimate (attempts and expected duration) is
 * returned to inform scheduling.
 *
 * The class is pure: it performs no database writes. Persisting the produced
 * runs is the job of the registry/provisioning steps (E1.3/E2).
 */
class sweep {
    /**
     * Swept factor name => dotted path into the experiment definition it sets.
     *
     * @var array<string, array{0: string, 1?: string}>
     */
    protected const FACTOR_PATHS = [
        'variant'  => ['pool', 'variant'],
        'stratum'  => ['persons', 'stratum'],
        // Severity is a factor in its own right: the design compares the same
        // stratum at mild, medium and strong, which only works if a sweep can
        // vary it without varying anything else.
        'severity' => ['persons', 'severity'],
        'strategy' => ['strategy'],
        'model'    => ['model'],
    ];

    /**
     * Factors whose level is a block rather than a single value.
     *
     * A budget is a pair: "10 to 15 items" is one experimental condition, and
     * varying the minimum and the maximum independently would produce cells
     * like 40/15 that describe nothing. The same holds for the SE window. Each
     * level is therefore written as a small array and merged into the
     * definition whole.
     *
     * @var array<string, string[]> Factor name => path to the block it fills.
     */
    protected const COMPOSITE_FACTORS = [
        'globalbudget'   => ['budgets', 'global'],
        'subscalebudget' => ['budgets', 'subscale'],
        'se'             => ['budgets', 'se'],
        // The recipe of the pool variant: how strong the disturbance is. The
        // variant itself stays a separate factor, because a study varies the
        // kind of disturbance and its strength independently.
        'recipe'         => ['pool', 'recipe'],
    ];

    /**
     * Every factor name a sweep understands.
     *
     * @return string[]
     */
    public static function factor_names(): array {
        return array_merge(array_keys(self::FACTOR_PATHS), array_keys(self::COMPOSITE_FACTORS));
    }

    /**
     * Whether a factor's levels are blocks rather than single values.
     *
     * @param string $name The factor name.
     * @return bool
     */
    public static function is_composite(string $name): bool {
        return isset(self::COMPOSITE_FACTORS[$name]);
    }

    /**
     * Expand a sweep specification.
     *
     * The spec keys are: base (array, the non-swept experiment definition),
     * factors (map factorname => list of levels), exclude (list of rules, each
     * an assoc array of factorname => level; a combination is dropped when it
     * matches all keys of any rule), replications (int >= 1), seed (int master
     * seed), estimatedsecondsperattempt (int, for the capacity estimate) and
     * maxcells (int|null, deterministic cap on the number of cells).
     *
     * @param array<mixed> $spec The sweep specification.
     * @return array{cells: array<array<mixed>>, runs: array<array<mixed>>, excluded: int, capacity: array<mixed>} The expansion.
     * @throws \invalid_parameter_exception On an unknown or empty factor.
     */
    public static function expand(array $spec): array {
        $factors = $spec['factors'] ?? [];
        foreach ($factors as $name => $levels) {
            if (!isset(self::FACTOR_PATHS[$name]) && !isset(self::COMPOSITE_FACTORS[$name])) {
                throw new \invalid_parameter_exception(
                    get_string('sweep:unknownfactor', 'local_catquizlab', $name)
                );
            }
            if (!is_array($levels) || $levels === []) {
                throw new \invalid_parameter_exception(
                    get_string('sweep:emptyfactor', 'local_catquizlab', $name)
                );
            }
            if (isset(self::COMPOSITE_FACTORS[$name])) {
                foreach ($levels as $level) {
                    if (!is_array($level)) {
                        throw new \invalid_parameter_exception(
                            get_string('sweep:compositelevel', 'local_catquizlab', $name)
                        );
                    }
                }
            }
        }

        $base = $spec['base'] ?? [];
        $replications = max(1, (int) ($spec['replications'] ?? 1));
        $masterseed = (int) ($spec['seed'] ?? 0);
        $secondsperattempt = max(0, (int) ($spec['estimatedsecondsperattempt'] ?? 120));
        $maxcells = isset($spec['maxcells']) ? (int) $spec['maxcells'] : null;

        [$kept, $excluded] = self::select_combinations($factors, $spec['exclude'] ?? [], $maxcells);

        // Build cells and their runs.
        $cells = [];
        $runs = [];
        foreach ($kept as $combo) {
            $cellkey = self::cellkey($combo);
            $definition = self::apply_factors($base, $combo);

            $validation = (new experiment_definition($definition))->validate();

            $cells[] = [
                'cellkey'    => $cellkey,
                'factors'    => $combo,
                'tier'       => $definition['tier'] ?? 'baseline',
                'valid'      => $validation['valid'],
                'errors'     => $validation['errors'],
            ];

            for ($r = 1; $r <= $replications; $r++) {
                $runs[] = [
                    'cellkey'     => $cellkey,
                    'replication' => $r,
                    'seed'        => self::derive_seed($masterseed, $cellkey, $r),
                    'definition'  => $definition,
                ];
            }
        }

        return [
            'cells'    => $cells,
            'runs'     => $runs,
            'excluded' => $excluded,
            'capacity' => self::estimate_capacity($base, $cells, $replications, $secondsperattempt),
        ];
    }

    /**
     * Form the factor product, drop excluded combinations and apply the cell cap.
     *
     * @param array<mixed> $factors Factor name => levels.
     * @param array<mixed> $excluderules Exclusion rules.
     * @param int|null $maxcells Optional deterministic cap on the number of cells.
     * @return array<mixed> A pair: the kept combinations (sorted by cell key) and the excluded count.
     */
    protected static function select_combinations(array $factors, array $excluderules, ?int $maxcells): array {
        $factornames = array_keys($factors);
        sort($factornames);
        $combinations = self::product($factors, $factornames);

        $excluded = 0;
        $kept = [];
        foreach ($combinations as $combo) {
            if (self::is_excluded($combo, $excluderules)) {
                $excluded++;
                continue;
            }
            $kept[] = $combo;
        }

        usort($kept, static function (array $a, array $b): int {
            return strcmp(self::cellkey($a), self::cellkey($b));
        });

        if ($maxcells !== null && $maxcells >= 0 && count($kept) > $maxcells) {
            $kept = array_slice($kept, 0, $maxcells);
        }

        return [$kept, $excluded];
    }

    /**
     * Cartesian product of factor levels.
     *
     * @param array<mixed> $factors Factor name => levels.
     * @param string[] $factornames Factor names in the desired iteration order.
     * @return array<mixed> List of combinations (factorname => level).
     */
    protected static function product(array $factors, array $factornames): array {
        $result = [[]];
        foreach ($factornames as $name) {
            $next = [];
            foreach ($result as $partial) {
                foreach ($factors[$name] as $level) {
                    $next[] = $partial + [$name => $level];
                }
            }
            $result = $next;
        }
        return $result;
    }

    /**
     * Whether a combination matches any exclusion rule.
     *
     * A rule matches when every key it specifies equals the combination's value.
     *
     * @param array<mixed> $combo The combination.
     * @param array<mixed> $rules Exclusion rules.
     * @return bool
     */
    protected static function is_excluded(array $combo, array $rules): bool {
        foreach ($rules as $rule) {
            if (!is_array($rule) || $rule === []) {
                continue;
            }
            $matches = true;
            foreach ($rule as $key => $value) {
                if (!array_key_exists($key, $combo) || $combo[$key] !== $value) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return true;
            }
        }
        return false;
    }

    /**
     * Stable, canonical key for a combination (sorted factorname=level pairs).
     *
     * @param array<mixed> $combo The combination.
     * @return string
     */
    protected static function cellkey(array $combo): string {
        foreach ($combo as $name => $level) {
            if (is_array($level)) {
                // A block renders as its values in key order, so two cells that
                // differ only in a budget still have distinguishable keys.
                ksort($level);
                $parts = [];
                foreach ($level as $key => $value) {
                    $parts[] = $key . '-' . (is_scalar($value) ? (string) $value : json_encode($value));
                }
                $combo[$name] = implode('_', $parts);
            }
        }

        $parts = [];
        foreach ($combo as $name => $level) {
            $parts[] = $name . '=' . $level;
        }
        sort($parts);
        return implode(';', $parts);
    }

    /**
     * Merge a combination's factor levels into the base definition.
     *
     * @param array<mixed> $base The base experiment definition.
     * @param array<mixed> $combo The combination.
     * @return array<mixed> The per-cell experiment definition.
     */
    protected static function apply_factors(array $base, array $combo): array {
        $definition = $base;

        foreach ($combo as $name => $level) {
            if (isset(self::COMPOSITE_FACTORS[$name])) {
                [$outer, $inner] = self::COMPOSITE_FACTORS[$name];
                $definition[$outer] = ($definition[$outer] ?? []);
                // Replaced, not merged: a budget level is a complete condition,
                // and keeping leftovers from the base would silently mix two.
                $definition[$outer][$inner] = (array) $level;

                // The base was normalised, so it still carries the schema-1
                // mirrors of the budgets. Left in place they would contradict
                // the level just set, and the validator would reject the cell
                // for a disagreement the sweep itself created. Dropping them
                // lets normalisation rewrite them from the new value.
                if ($outer === 'budgets') {
                    unset(
                        $definition['budgets']['minitems'],
                        $definition['budgets']['maxitems'],
                        $definition['budgets']['setarget'],
                        $definition['budgets']['fromlegacy']
                    );
                }
                continue;
            }

            $path = self::FACTOR_PATHS[$name];
            if (!isset($path[1])) {
                $definition[$path[0]] = $level;
            } else {
                [$outer, $inner] = [$path[0], $path[1]];
                $definition[$outer] = ($definition[$outer] ?? []);
                $definition[$outer][$inner] = $level;
            }
        }

        // A recipe belongs to its variant. Sweeping both means some cells pair
        // a recipe with a variant that does not accept it — an ideal pool takes
        // no shift — so the recipe is dropped where it does not apply rather
        // than making the cell invalid.
        if (isset($combo['recipe'])) {
            $variant = (string) ($definition['pool']['variant'] ?? 'ideal');
            $accepted = pool_mutator::recipe_defaults($variant);
            $definition['pool']['recipe'] = array_intersect_key(
                (array) $definition['pool']['recipe'],
                $accepted
            );
        }

        // Budgets that belong to one strategy rather than to every cell. A
        // sweep is a cartesian product, so a global maximum swept as a factor
        // is applied to every strategy — and "classic with no ceiling,
        // allsubs with eighty, relsubs with forty" cannot be said that way
        // without also producing the six combinations nobody asked for.
        // These are applied after the combination, to the cell that matches.
        $definition = self::apply_strategy_budgets($definition);

        // A cell's own budgets, last (#96): what one concrete run of the sweep
        // is given, over its strategy's budgets and the shared ones.
        $cellbudget = (array) ($definition['budgetsbycell'][self::cellkey($combo)] ?? []);
        $levelfields = ['global' => ['minitems', 'maxitems'], 'subscale' => ['minitems', 'maxitems'], 'se' => ['min', 'max']];
        foreach ($levelfields as $level => $fields) {
            foreach ($fields as $field) {
                if (isset($cellbudget[$level][$field]) && $cellbudget[$level][$field] !== '') {
                    $definition['budgets'][$level][$field] = $cellbudget[$level][$field];
                }
            }
        }
        unset($definition['budgetsbycell']);

        // The classical test plays every item unless given its own maximum —
        // where its maximum is the shared base one. Where the global budget is
        // itself a swept factor, it is the variable under study and applies to
        // every strategy, the classical test included: overriding it would
        // collapse the swept levels into identical cells.
        // Last and unconditional: the classical test plays every item, over
        // any swept, strategy or cell budget.
        $definition = strategy_parameters::fixed_form_default($definition, []);

        // The run's own definition holds exactly what its strategy uses (#101).
        // The per-strategy budgets have been applied above; left in, they would
        // describe the other strategies' limits in this run's manifest.
        unset($definition['budgetsbystrategy']);
        $definition = strategy_parameters::strip($definition, (string) ($definition['strategy'] ?? ''));

        return $definition;
    }

    /**
     * Apply the budgets a definition reserves for one strategy.
     *
     * The block is optional and looks like this:
     *
     *     "budgetsbystrategy": {
     *         "classic": {"global": {"minitems": 20, "maxitems": "unlimited"}},
     *         "allsubs": {"global": {"maxitems": 80}, "subscale": {"maxitems": 5}}
     *     }
     *
     * Only the levels named are replaced; anything not mentioned keeps what the
     * cell already had. The cell's own definition carries the result, so the
     * manifest and the reproducibility package document the values the run
     * actually used rather than the ones it started from.
     *
     * @param array<mixed> $definition The cell, after the factors have been applied.
     * @return array<mixed>
     */
    protected static function apply_strategy_budgets(array $definition): array {
        $bystrategy = (array) ($definition['budgetsbystrategy'] ?? []);
        $strategy = (string) ($definition['strategy'] ?? '');

        if ($bystrategy === [] || $strategy === '' || !isset($bystrategy[$strategy])) {
            return $definition;
        }

        foreach ((array) $bystrategy[$strategy] as $level => $block) {
            if (!in_array($level, ['global', 'subscale', 'se'], true) || !is_array($block)) {
                continue;
            }

            $definition['budgets'][$level] = $block + (array) ($definition['budgets'][$level] ?? []);
        }

        // The schema-1 mirrors would now contradict what was just set.
        unset(
            $definition['budgets']['minitems'],
            $definition['budgets']['maxitems'],
            $definition['budgets']['setarget'],
            $definition['budgets']['fromlegacy']
        );

        return $definition;
    }

    /**
     * Derive a deterministic, reproducible seed for one replication of a cell.
     *
     * @param int $masterseed The sweep master seed.
     * @param string $cellkey The cell key.
     * @param int $replication The 1-based replication index.
     * @return int A non-negative 31-bit seed.
     */
    protected static function derive_seed(int $masterseed, string $cellkey, int $replication): int {
        return (int) (crc32($masterseed . '|' . $cellkey . '|' . $replication) & 0x7fffffff);
    }

    /**
     * Estimate the capacity a sweep needs.
     *
     * Attempts per run equal the number of simulated persons (persons.count in
     * the base). Total attempts = cells x replications x persons. Expected
     * duration multiplies that by the assumed seconds per attempt.
     *
     * @param array<mixed> $base The base definition.
     * @param array<array<mixed>> $cells The produced cells.
     * @param int $replications Replications per cell.
     * @param int $secondsperattempt Assumed seconds per attempt.
     * @return array{cells: int, runs: int, attempts: int, secondsperattempt: int, estimatedseconds: int}
     */
    protected static function estimate_capacity(array $base, array $cells, int $replications, int $secondsperattempt): array {
        $personspercell = max(0, (int) ($base['persons']['count'] ?? 0));
        $cellcount = count($cells);
        $runcount = $cellcount * $replications;
        $attempts = $runcount * $personspercell;

        return [
            'cells'             => $cellcount,
            'runs'              => $runcount,
            'attempts'          => $attempts,
            'secondsperattempt' => $secondsperattempt,
            'estimatedseconds'  => $attempts * $secondsperattempt,
        ];
    }
}

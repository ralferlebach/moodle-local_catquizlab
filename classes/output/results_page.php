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
 * Renders the results tabs.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\output;

use local_catquizlab\local\local_analysis;
use local_catquizlab\local\metrics;
use local_catquizlab\local\reason_catalog;
use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;
use local_catquizlab\local\stream_summary;
use local_catquizlab\local\robustness_analysis;
use local_catquizlab\local\test_flow;
use local_catquizlab\local\run_registry;

/**
 * The results view: filter bar, tab navigation and the tab bodies.
 *
 * Two rules from the specification shape everything here. Global measurement
 * performance and local diagnostic performance are kept apart, because they
 * answer different questions and a reader must not have to guess which one a
 * number belongs to. And every aggregate carries its dispersion and its
 * observation count, because a mean over replications without a spread invites
 * a confidence the data does not support.
 */
class results_page {
    /** @var int The most points a scatter chart draws. */
    public const MAX_POINTS = 2000;

    /** @var array<mixed>|null Exposure already computed from a streamed pass. */
    protected ?array $exposureoverride = null;
    /** @var results_query The data source. */
    protected results_query $query;

    /** @var string The active tab. */
    protected string $tab;

    /** @var array<mixed> The active filter. */
    protected array $filter;

    /**
     * Construct.
     *
     * @param results_query $query The data source.
     * @param string $tab The active tab.
     * @param mixed[] $filter The active filter.
     */
    public function __construct(results_query $query, string $tab, array $filter) {
        $this->query = $query;
        $this->tab = $tab;
        $this->filter = $filter;
    }

    /**
     * The tabs, in order.
     *
     * @return array<string, string> Tab key => label.
     */
    public static function tabs(): array {
        $component = 'local_catquizlab';

        return [
            'overview'    => get_string('tab:overview', $component),
            'global'      => get_string('tab:global', $component),
            'subscales'   => get_string('tab:subscales', $component),
            'deficits'    => get_string('tab:deficits', $component),
            'robustness'  => get_string('tab:robustness', $component),
            'testflow'    => get_string('tab:testflow', $component),
            'rawdata'     => get_string('tab:rawdata', $component),
            'export'      => get_string('tab:export', $component),
        ];
    }

    /**
     * Whether a tab key is known.
     *
     * @param string $tab The tab key.
     * @return bool
     */
    public function tab_exists(string $tab): bool {
        return array_key_exists($tab, self::tabs());
    }

    /**
     * The filter bar.
     *
     * The menus offer only the values the selected runs actually contain, so a
     * filter cannot be set to a combination that yields an empty view.
     *
     * @return string
     */
    public function render_filter_bar(): string {
        global $DB;

        $component = 'local_catquizlab';
        $out = \html_writer::start_tag('form', [
            'method' => 'get',
            'action' => (new \moodle_url('/local/catquizlab/results.php'))->out(false),
            'class'  => 'd-flex flex-wrap align-items-center mb-3 p-3 bg-light border rounded',
            // Back and forward show the selection of the address, not the menu
            // as it was last touched: the browser restored a changed menu over
            // the page it went back to, and the two disagreed (#122).
            'autocomplete' => 'off',
            'data-region' => 'catquizlab-filter-bar',
        ]);
        $out .= \html_writer::empty_tag('input', [
            'type' => 'hidden', 'name' => 'tab', 'value' => $this->tab,
        ]);

        // The experiment is chosen in the shell, on every step, and carried
        // here in the URL. A second selector for the same thing invited the two
        // to disagree — and made "which experiment am I looking at" a question
        // with two answers on one page.
        $out .= \html_writer::empty_tag('input', [
            'type'  => 'hidden',
            'name'  => 'experimentid',
            'value' => (int) ($this->filter['experimentid'] ?? 0),
        ]);
        // The choices made elsewhere on the page stay as they are when a factor
        // changes (#122 AK 5): applying a strategy used to put the validity
        // selection back to its default without a word.
        foreach (['validity', 'validityrule', 'replication'] as $kept) {
            if (!empty($this->filter[$kept])) {
                $out .= \html_writer::empty_tag('input', [
                    'type' => 'hidden', 'name' => $kept, 'value' => (string) $this->filter[$kept],
                ]);
            }
        }

        // The remaining menus describe the experimental coordinates. Every one
        // of them is a factor the design varies, so all of them are filterable.
        // Every value of the experiment, whatever else is selected (#122): the
        // menus used to offer only what the current selection left, so a
        // chosen strategy was the only one left in its own menu. The number
        // beside a value is its runs under the other factors as selected.
        foreach (
            [
            'tier'     => 'form:tier',
            'model'    => 'form:model',
            'strategy' => 'form:strategy',
            'variant'  => 'form:variant',
            'stratum'  => 'form:stratum',
            'severity' => 'form:severity',
            ] as $field => $labelkey
        ) {
            $values = [];
            foreach ($this->query->factor_options($field) as $value => $option) {
                $values[$value] = get_string('filter:optionruns', $component, (object) $option);
            }
            if ($values === []) {
                continue;
            }
            $out .= $this->select(
                $field,
                ['' => get_string('filter:any' . $field, $component)] + $values,
                get_string($labelkey, $component)
            );
        }

        $out .= \html_writer::empty_tag('input', [
            'type'  => 'submit',
            'class' => 'btn btn-primary',
            'value' => get_string('filter:apply', $component),
        ]);
        // Reset clears the factors, not the experiment (#122 AK 5): it used to
        // drop the experiment as well and land on every run of the site.
        $out .= \html_writer::link(
            new \moodle_url('/local/catquizlab/results.php', array_filter([
                'experimentid' => (int) ($this->filter['experimentid'] ?? 0),
                'tab' => $this->tab,
            ])),
            get_string('filter:reset', $component),
            ['class' => 'btn btn-link', 'data-action' => 'catquizlab-filter-reset']
        );
        $out .= \html_writer::div(get_string('filter:runshint', $component), 'w-100 small text-muted');
        $out .= \html_writer::end_tag('form');

        return $out;
    }

    /**
     * Which sittings a tab shows when nobody chose: the valid ones, the raw data all of them.
     *
     * @param string $tab The tab.
     * @return string
     */
    public static function default_validity(string $tab): string {
        return $tab === 'rawdata' ? 'all' : 'valid';
    }

    /**
     * The tab navigation.
     *
     * @return string
     */
    public function render_tabs(): string {
        $items = '';
        // The detection tab has one name whatever is selected (#114): what it
        // shows is said mode by mode inside it.
        // Validity travels between tabs only where somebody chose it (#112, #122): each tab has its own
        // default — aggregated views the valid sittings, the raw data all of them — and a link that carried
        // the current tab's default turned Raw data → Overview into "all" and Overview → Raw data into "valid".
        $params = $this->filter;
        if (($params['validity'] ?? '') === self::default_validity($this->tab)) {
            unset($params['validity']);
        }
        foreach (self::tabs() as $key => $label) {
            $url = new \moodle_url('/local/catquizlab/results.php', $params + ['tab' => $key]);
            $active = $key === $this->tab;
            $items .= \html_writer::tag(
                'li',
                \html_writer::link($url, $label, [
                    'class' => 'nav-link' . ($active ? ' active' : ''),
                    'aria-current' => $active ? 'page' : null,
                ]),
                ['class' => 'nav-item']
            );
        }

        // A list inside a navigation landmark: role="navigation" on the list itself took its list semantics away,
        // and its items were list items of nothing (axe listitem).
        return \html_writer::tag(
            'nav',
            \html_writer::tag('ul', $items, ['class' => 'nav nav-tabs mb-3']),
            ['aria-label' => get_string('results:tabs', 'local_catquizlab'), 'data-region' => 'catquizlab-results-tabs']
        );
    }

    /**
     * Why there is nothing to show: not started, still running, or filtered out.
     *
     * "Nothing matches this filter" and "nothing has been run" look the same
     * from the results view and mean entirely different things. The second has
     * an obvious remedy, and naming it turns a dead end into a next step.
     *
     * @return string
     */
    protected function explain_absence(): string {
        global $DB;

        $component = 'local_catquizlab';
        $mismatch = $this->factor_mismatch();
        if ($mismatch !== '') {
            return $mismatch;
        }

        // Scoped to the experiment when one is filtered for, otherwise across
        // every run: the unfiltered view is exactly where a first-time user
        // lands, and it should not be the one view that cannot say why it is
        // empty.
        $experimentid = (int) ($this->filter['experimentid'] ?? 0);
        if ($experimentid > 0) {
            $rows = $DB->get_records_sql(
                'SELECT status, COUNT(*) AS n FROM {local_catquizlab_run} WHERE experimentid = :id GROUP BY status',
                ['id' => $experimentid]
            );
        } else {
            $rows = $DB->get_records_sql(
                'SELECT status, COUNT(*) AS n FROM {local_catquizlab_run} GROUP BY status'
            );
        }
        if (!$rows) {
            return get_string('results:noobservations', $component);
        }

        $counts = ['total' => 0, 'draft' => 0, 'running' => 0, 'finished' => 0, 'failed' => 0, 'cancelled' => 0];
        foreach ($rows as $row) {
            $n = (int) $row->n;
            $counts['total'] += $n;
            switch ((int) $row->status) {
                case \local_catquizlab\local\registry::STATUS_DRAFT:
                    $counts['draft'] += $n;
                    break;
                case \local_catquizlab\local\registry::STATUS_FINISHED:
                    $counts['finished'] += $n;
                    break;
                case \local_catquizlab\local\registry::STATUS_FAILED:
                    $counts['failed'] += $n;
                    break;
                case \local_catquizlab\local\registry::STATUS_CANCELLED:
                    // Stopped by an operator (#166): not failed.
                    $counts['cancelled'] += $n;
                    break;
                default:
                    $counts['running'] += $n;
            }
        }

        $summary = get_string('results:runsummary', $component, (object) $counts);

        // Every run still a draft was indistinguishable from an unlucky filter,
        // and it is the case with something to do about it.
        if ($counts['draft'] === $counts['total']) {
            return get_string('results:nothingstarted', $component) . ' ' . $summary;
        }

        return get_string('results:noobservations', $component) . ' ' . $summary;
    }

    /**
     * When the chosen factors match no run of the experiment: which ones, and the way back (#122 AK 4).
     *
     * Said as what it is — the combination was not run — rather than as
     * "no results yet", which sent people to wait for runs that would never come.
     *
     * @return string The message with a reset link, or '' when the factors are not the reason.
     */
    protected function factor_mismatch(): string {
        $component = 'local_catquizlab';
        $chosen = [];
        foreach (\local_catquizlab\local\results_query::FACTORS as $factor) {
            $value = (string) ($this->filter[$factor] ?? '');
            if ($value === '') {
                continue;
            }
            $options = $this->query->factor_options($factor);
            // As text (#190 AK02): the filter is taken as given, and an unknown value is named as it is.
            $chosen[] = get_string('form:' . $factor, $component) . ': '
                . s(isset($options[$value]) ? $options[$value]['label'] : $value);
        }
        if ($chosen === [] || $this->query->runs() !== []) {
            return '';
        }
        $reset = new \moodle_url('/local/catquizlab/results.php', array_filter([
            'experimentid' => (int) ($this->filter['experimentid'] ?? 0),
            'tab' => $this->tab,
        ]));

        return \html_writer::span(
            get_string('results:nomatch', $component, implode(', ', $chosen)),
            '',
            ['data-region' => 'catquizlab-nomatch']
        )
            . ' ' . \html_writer::link($reset, get_string('filter:reset', $component));
    }

    /**
     * What is wrong with the population the figures rest on: above them, whatever the view (#117). Of every experiment of
     * the selection in the same few queries.
     *
     * @return string
     */
    protected function population_problems(): string {
        $out = '';
        foreach (\local_catquizlab\local\population_plan::problems($this->experiments()) as $problems) {
            $out .= \html_writer::div(
                get_string('plan:inconsistent', 'local_catquizlab') . \html_writer::alist($problems),
                'alert alert-danger',
                ['data-region' => 'catquizlab-population-problems']
            );
        }

        return $out;
    }

    /**
     * The population of each experiment of the selection in one line: in the folded part, made when it is opened.
     *
     * @return string
     */
    protected function render_population(): string {
        $lines = '';
        foreach ($this->experiments() as $experimentid) {
            $lines .= \html_writer::div(
                s(\local_catquizlab\local\population_plan::describe($experimentid)['text']),
                'small text-muted mb-1',
                ['data-region' => 'catquizlab-population']
            );
        }

        return $lines;
    }

    /**
     * The experiments of the selection's runs.
     *
     * @return int[]
     */
    protected function experiments(): array {
        return array_values(array_unique(array_map(
            static fn($run): int => (int) $run['experimentid'],
            $this->query->runs()
        )));
    }

    /** @var bool Whether the page drawn last stands for figures that are being prepared. */
    public static bool $pending = false;

    /** @var callable|null Called before a page's figures are drawn, for tests; null in production. */
    public static $fault = null;

    /**
     * The figures of a selection as the page shows them: the basis and the tab.
     *
     * Where they are not there and are too many to be computed while a page opens, the page says that they are being
     * prepared; one request computes them for everybody who asks (external\prepare_results). Where the results change
     * while they are read, they are read once more.
     *
     * @param string $tab The tab.
     * @param mixed[] $filter The selection.
     * @param int $experimentid The experiment, or 0.
     * @param bool $compute Compute here, whatever their number.
     * @return string
     */
    public static function view(string $tab, array $filter, int $experimentid, bool $compute = false): string {
        self::$pending = false;
        // The tab is made before the basis that stands above it: its pass over the sittings counts what the basis says of
        // them, and a selection without a snapshot is read once instead of twice (#199 AK02).
        $draw = static function () use ($tab, $filter, $experimentid): string {
            if (self::$fault !== null) {
                (self::$fault)();
            }
            $page = new self(new results_query($filter), $tab, $filter);
            \local_catquizlab\local\resource_guard::phase('tab');
            $content = $page->render_tab();
            \local_catquizlab\local\resource_guard::phase('basis');

            return $page->render_provenance($experimentid) . $content;
        };
        $snapshots = \local_catquizlab\local\result_snapshots::class;
        for ($again = false;; $again = true) {
            try {
                return $compute || $experimentid <= 0 || $snapshots::is_building() ? $draw() : $snapshots::demanding($draw);
            } catch (\local_catquizlab\local\snapshot_pending $e) {
                self::$pending = true;

                return self::render_pending($tab, $filter, $experimentid, $e->sittings);
            } catch (\moodle_exception $e) {
                if ($e->errorcode !== 'snapshot:changed') {
                    throw $e;
                }
                if ($again) {
                    return \html_writer::div(
                        get_string('snapshot:changed', 'local_catquizlab'),
                        'alert alert-warning',
                        ['data-region' => 'catquizlab-changed', 'role' => 'alert']
                    );
                }
                $snapshots::afresh();
            }
        }
    }

    /**
     * What stands in the place of figures that are being prepared: said to be that, never a figure of a part of them.
     *
     * @param string $tab The tab.
     * @param mixed[] $filter The selection.
     * @param int $experimentid The experiment.
     * @param int $sittings How many sittings it has.
     * @return string
     */
    protected static function render_pending(string $tab, array $filter, int $experimentid, int $sittings): string {
        $component = 'local_catquizlab';
        $here = new \moodle_url('/local/catquizlab/results.php', ['tab' => $tab, 'compute' => 1] + $filter);

        return \html_writer::div(
            \html_writer::tag('p', get_string('snapshot:pending', $component, $sittings), ['class' => 'mb-1',
                'data-region' => 'catquizlab-pending-text'])
            . \html_writer::tag('p', \html_writer::link($here, get_string('snapshot:computehere', $component)), ['class' =>
                'small mb-0']),
            'alert alert-info',
            ['data-region' => 'catquizlab-pending', 'role' => 'status', 'aria-live' => 'polite', 'aria-busy' => 'true',
                'data-experimentid' => $experimentid, 'data-tab' => $tab,
                'data-filter' => json_encode(array_map('strval', $filter)), 'data-here' => $here->out(false)]
        );
    }

    /**
     * A statement of what the figures on this page rest on.
     *
     * Compact on top (#130): the problems, a short warning where the design is
     * incomplete or a verdict is missing, the basis in one line and the
     * validity choice; everything needed to reproduce the figures — population,
     * the funnel from plan to valid, abilities, stop rules, completeness and
     * the reproducibility package — under "Analysis basis".
     *
     * @param int $experimentid The experiment, for completeness and the package; 0 for none.
     * @return string
     */
    public function render_provenance(int $experimentid = 0): string {
        $component = 'local_catquizlab';
        // Each part of the basis is a step of its own in the request profile and the fatal-error line (#147, AK3).
        \local_catquizlab\local\resource_guard::step('provenance');
        $provenance = $this->query->provenance();

        // The population first, results or not: a plan the stored people do not
        // match is to be seen before there is anything to read (#117).
        \local_catquizlab\local\resource_guard::step('population');
        $problems = $this->population_problems();
        \local_catquizlab\local\resource_guard::step('funnel');
        $losses = $this->design_losses();
        \local_catquizlab\local\resource_guard::step('warnings');
        $warnings = $this->basis_warnings($experimentid);

        if ($provenance['attempts'] === 0) {
            // Collected, but nothing of it in this view (#112, #115): not
            // "nothing has been played". Forty sittings of which none is valid
            // read as an experiment that had not run — when the reasons, and
            // the way to see them, were one line further down.
            $counts = $this->query->validity_counts();
            if ($counts['total'] > 0) {
                $mode = (string) ($this->filter['validity'] ?? 'valid');
                $rule = (string) ($this->filter['validityrule'] ?? 'uniform');
                // No engine verdict is not "invalid" (#130 AK 2): said apart,
                // with the way to judge by the uniform rule.
                $noverdict = $rule === 'engine' && $mode === 'valid' && $counts['enginevalid'] === 0
                    && $counts['engineunknown'] > 0;
                $message = $noverdict
                    ? \html_writer::div(
                        get_string('results:noverdict', $component, (object) [
                        'total' => $counts['total'], 'unknown' => $counts['engineunknown'],
                        ]) . ' ' . \html_writer::link(
                            $this->with_filter(['validityrule' => 'uniform']),
                            get_string('validity:switch_uniform', $component)
                        ),
                        'alert alert-warning',
                        ['data-region' => 'catquizlab-noverdict', 'data-empty' => 'noverdict']
                    )
                    : \html_writer::div(
                        get_string(
                            ['invalid' => 'results:noneinvalid', 'unknown' => 'results:noneunknown'][$mode] ?? 'results:nonevalid',
                            $component,
                            (object) ['total' => $counts['total']]
                        ),
                        'alert alert-warning',
                        ['data-region' => 'catquizlab-nonevalid',
                            'data-empty' => ['invalid' => 'noinvalid', 'unknown' => 'nounknown'][$mode] ?? 'allexcluded']
                    );

                return $problems . $warnings . $losses . $message . $this->render_coverage()
                    . $this->basis_details($experimentid);
            }
            // The two cases -- "nothing matches this filter" and "nothing has been run" -- look the
            // same from here and mean entirely different things. Saying which
            // one it is turns a dead end into a next step.
            return $problems . $warnings . $losses . \html_writer::div(
                $this->explain_absence(),
                'alert alert-info',
                ['data-region' => 'catquizlab-absence', 'data-empty' => $this->empty_kind()]
            ) . $this->basis_details($experimentid);
        }

        $line = \html_writer::div(
            get_string('results:provenance', $component, (object) [
                'runs'         => $provenance['runs'],
                'attempts'     => $provenance['attempts'],
                'replications' => $provenance['replications'],
                'people'       => $provenance['people'],
                'cells'        => $provenance['cells'],
                'dispersion'   => get_string('dispersion:ci95', $component),
                'computed'     => userdate($provenance['computed'], get_string('strftimedatetimeshort')),
            ]),
            'small text-muted mb-1',
            ['data-region' => 'catquizlab-basis-line']
        );

        return $problems . $warnings . $losses . $line . $this->render_coverage()
            . $this->basis_details($experimentid);
    }

    /**
     * Short warnings above the figures: an incomplete design, a missing verdict (#130 AK 2).
     *
     * @param int $experimentid The experiment, or 0.
     * @return string
     */
    protected function basis_warnings(int $experimentid): string {
        $component = 'local_catquizlab';
        $out = '';
        if ($experimentid > 0) {
            $completeness = \local_catquizlab\local\reproducibility::completeness($experimentid);
            if (!$completeness['complete'] && (int) $completeness['attempts']['planned'] > 0) {
                $out .= \html_writer::div(
                    get_string('basis:incomplete', $component, (object) [
                        'collected' => (int) $completeness['attempts']['collected'],
                        'planned' => (int) $completeness['attempts']['planned'],
                        'failed' => (int) $completeness['attempts']['failed'],
                        'cancelled' => (int) ($completeness['attempts']['cancelled'] ?? 0),
                    ]) . ((int) ($completeness['runs']['notcreated'] ?? 0) > 0 ? ' ' . get_string(
                        'repro:notcreated',
                        $component,
                        (object) ['runs' => (int) $completeness['runs']['notcreated'],
                            'sittings' => (int) $completeness['attempts']['notcreated']]
                    ) : '') . ($completeness['hasunfinished'] ? ' ' . \html_writer::link(
                        $completeness['progressurl'],
                        get_string('repro:openprogress', $component)
                    ) : ''),
                    'alert alert-warning py-2 small mb-1',
                    ['data-region' => 'catquizlab-basis-incomplete', 'role' => 'status']
                );
            }
        }
        // Runs that must share their item pool and do not (#154 AK4): said where the figures are, not only in the
        // package, because every paired comparison below would stand on it.
        if ($experimentid > 0) {
            $identity = \local_catquizlab\local\item_identity::compare($experimentid);
            if (!$identity['ok']) {
                $out .= \html_writer::div(
                    \html_writer::tag('strong', get_string('identity:problems', $component))
                        . \html_writer::alist(array_map('s', $identity['problems']), ['class' => 'mb-0']),
                    'alert alert-danger py-2 small mb-1',
                    ['data-region' => 'catquizlab-basis-identity', 'role' => 'alert']
                );
            }
        }
        $rule = (string) ($this->filter['validityrule'] ?? 'uniform');
        $counts = $this->query->validity_counts();
        // Where the global standard errors come from (#197): said where the figures are whenever any is not the engine's
        // root error recorded as such — corrected from an older stored value, unverified, missing or ambiguous.
        $sesources = (array) ($counts['sesources'] ?? []);
        $notplain = array_diff_key($sesources, array_flip([\local_catquizlab\local\se_source::ENGINE_ROOT,
            \local_catquizlab\local\se_source::VERIFIED_ROOT]));
        if (array_sum($notplain) > 0) {
            $parts = [];
            foreach ($notplain as $status => $count) {
                $parts[] = get_string('sesource:' . $status, $component) . ': ' . (int) $count;
            }
            $out .= \html_writer::div(
                get_string('sesource:notice', $component, (object) ['total' => (int) array_sum($sesources),
                    'rule' => \local_catquizlab\local\se_source::VERSION]) . ' ' . implode(' · ', $parts),
                'alert alert-info py-2 small mb-1',
                ['data-region' => 'catquizlab-basis-sesource', 'role' => 'status']
            );
        }
        if ($rule === 'engine' && $counts['engineunknown'] > 0 && $counts['total'] > 0) {
            $out .= \html_writer::div(
                get_string('basis:verdictmissing', $component, (object) [
                    'unknown' => $counts['engineunknown'], 'total' => $counts['total'],
                ]),
                'alert alert-secondary py-2 small mb-1',
                ['data-region' => 'catquizlab-basis-verdict', 'role' => 'status']
            );
        }

        return $out;
    }

    /**
     * The folded part of the analysis basis: said to be there, made when it is opened (#199 AK03). What must be seen —
     * an inconsistent population, a design the results do not cover, an incomplete experiment — stands above it.
     *
     * @param int $experimentid The experiment, or 0.
     * @return string
     */
    protected function basis_details(int $experimentid): string {
        $component = 'local_catquizlab';
        $full = optional_param('full', 0, PARAM_BOOL);
        $url = $this->with_filter(['tab' => $this->tab, 'full' => 1]);
        $rest = $full ? $this->render_basis($experimentid) : \html_writer::div(
            \html_writer::tag('noscript', \html_writer::link($url, get_string('basis:heading', $component))),
            '',
            ['data-section' => 'resultsbasis', 'data-section-id' => $experimentid, 'aria-live' => 'polite',
                'data-section-filter' => json_encode(['tab' => $this->tab] + array_map('strval', $this->filter))]
        );

        return \html_writer::tag(
            'details',
            \html_writer::tag('summary', get_string('basis:heading', $component), ['class' => 'small'])
                . \html_writer::div($rest, 'mt-2'),
            ['class' => 'mb-3', 'data-region' => 'catquizlab-analysis-basis'] + ($full ? ['open' => 'open'] : [])
        );
    }

    /**
     * What the ground truth of the selection was drawn from.
     *
     * @return string
     */
    protected function render_abilities(): string {
        // What the ground truth was drawn from, named (#105): mean and
        // standard deviation, distribution and range of the selected runs.
        $component = 'local_catquizlab';
        $more = '';
        $abilities = [];
        foreach ($this->query->ability_distributions() as $text => $runs) {
            $abilities[] = s($text) . ' (' . get_string('results:stoprulesruns', $component, $runs) . ')';
        }
        if ($abilities !== []) {
            $more .= \html_writer::div(
                get_string('results:abilities', $component) . ': ' . implode('; ', $abilities),
                'small text-muted mb-1',
                ['data-region' => 'catquizlab-abilities']
            );
        }

        return $more;
    }

    /**
     * The stop rules in force, per strategy.
     *
     * @return string
     */
    protected function render_stop_rules(): string {
        $component = 'local_catquizlab';
        // The stop rules the engine applied, per strategy — only those in
        // force (#101). A result read without them can be read as the effect
        // of a strategy when it was the effect of a limit.
        $items = '';
        foreach ($this->query->stop_rules() as $group) {
            $items .= \html_writer::tag('li', \html_writer::tag('strong', s($group['label'])) . ': '
                . s(implode('; ', $group['rules']))
                . ' (' . get_string('results:stoprulesruns', $component, $group['runs']) . ')', ['data-strategy' => $group['key']]);
        }
        if ($items !== '') {
            return \html_writer::div(
                \html_writer::tag('span', get_string('results:stoprules', $component), [
                    'title' => get_string('results:stoprulesexplain', $component),
                ]) . \html_writer::tag('ul', $items, ['class' => 'mb-0']),
                'small text-muted mb-2',
                ['data-region' => 'catquizlab-stoprules']
            );
        }

        return '';
    }

    /**
     * What the folded analysis basis holds: the ground truth's distribution, the stop rules in force, the completeness
     * and the identity of the item pools.
     *
     * @param int $experimentid The experiment, or 0.
     * @return string
     */
    public function render_basis(int $experimentid): string {
        global $OUTPUT;

        $component = 'local_catquizlab';
        $content = $this->render_population() . $this->analysis_population_table() . $this->render_abilities()
            . $this->render_stop_rules();
        if ($experimentid > 0) {
            $completeness = \local_catquizlab\local\reproducibility::completeness($experimentid);
            $content .= \html_writer::div(
                s(strip_tags($completeness['summary'])),
                'small text-muted mb-2',
                ['data-region' => 'catquizlab-completeness']
            );
            // The item pools (#154): which runs share theirs, and whether they really do.
            $identity = $this->query->snapshot('identity', [], static fn(): array =>
                \local_catquizlab\local\item_identity::compare($experimentid));
            $groups = array_filter($identity['groups'], static fn(array $g): bool => count($g['runs']) > 1);
            $line = get_string('identity:summary', $component, (object) [
                'groups' => count($groups),
                'identical' => count(array_filter($groups, static fn(array $g): bool => $g['identical'])),
            ]);
            if ($identity['legacy'] !== []) {
                $line .= ' ' . get_string('identity:legacy', $component, count($identity['legacy']));
            }
            $content .= \html_writer::div(s($line), 'small text-muted mb-2', ['data-region' => 'catquizlab-identity']);
            if (has_capability('local/catquizlab:export', \context_system::instance())) {
                $content .= $OUTPUT->single_button(
                    new \moodle_url('/local/catquizlab/results.php', [
                        'experimentid' => $experimentid, 'action' => 'package', 'sesskey' => sesskey(),
                    ]),
                    get_string('repro:download', $component),
                    'post'
                );
            }
        }

        return $content;
    }

    /**
     * Which empty state this view is in, where it has no sittings (#130).
     *
     * @return string nomatch, noruns, notstarted, nocollected, allexcluded, noverdict, noinvalid, nounknown or ''
     *     (not empty).
     */
    public function empty_kind(): string {
        if ($this->factor_mismatch() !== '') {
            return 'nomatch';
        }
        if ($this->query->runs() === []) {
            return 'noruns';
        }
        $counts = $this->query->validity_counts();
        if ($counts['total'] === 0) {
            $experimentid = (int) ($this->filter['experimentid'] ?? 0);
            $status = $experimentid > 0 ? \local_catquizlab\local\experiment_status::snapshot($experimentid) : null;

            return $status !== null && in_array($status['phase'], ['planned', 'created', 'preparing', 'ready', 'queued'], true)
                ? 'notstarted' : 'nocollected';
        }
        if ($this->query->provenance()['attempts'] > 0) {
            return '';
        }
        $mode = (string) ($this->filter['validity'] ?? 'valid');
        if ($mode === 'invalid') {
            return 'noinvalid';
        }
        if ($mode === 'unknown') {
            return 'nounknown';
        }
        $rule = (string) ($this->filter['validityrule'] ?? 'uniform');

        return $rule === 'engine' && $counts['enginevalid'] === 0 && $counts['engineunknown'] > 0 ? 'noverdict' : 'allexcluded';
    }

    /**
     * This page with some filter values changed.
     *
     * @param mixed[] $changes Parameter => value.
     * @return \moodle_url
     */
    protected function with_filter(array $changes): \moodle_url {
        return new \moodle_url('/local/catquizlab/results.php', array_merge(
            array_filter($this->filter, static fn($v): bool => is_scalar($v) && (string) $v !== ''),
            ['tab' => $this->tab],
            $changes
        ));
    }

    /** @var string[] The tabs whose figures are made of scale results as well. */
    protected const SCALE_TABS = ['subscales', 'robustness'];

    /**
     * What is missing from the design, by name: above the figures (#112).
     *
     * @return string
     */
    protected function design_losses(): string {
        $population = \local_catquizlab\local\analysis_population::class;
        $funnel = $population::funnel($this->query);
        if ($funnel['scheduled'] === 0 && $funnel['planned'] === 0) {
            return '';
        }
        $losses = $population::design_loss($funnel, $this->scales_of_the_view());

        return $losses === [] ? '' : \html_writer::div(
            \html_writer::tag('strong', get_string('population:lossheading', 'local_catquizlab'))
                . \html_writer::alist(array_map([$population, 'message'], $losses)),
            'alert alert-warning py-2 small mb-1',
            ['data-region' => 'catquizlab-designloss']
        );
    }

    /**
     * The scale results' coverage, where the view is made of them.
     *
     * @return mixed[]|null
     */
    protected function scales_of_the_view(): ?array {
        return in_array($this->tab, self::SCALE_TABS, true) ? $this->query->scale_coverage() : null;
    }

    /**
     * The sittings from the plan to the valid ones, step by step: in the folded part, made when it is opened.
     *
     * @return string
     */
    protected function analysis_population_table(): string {
        $component = 'local_catquizlab';
        $funnel = \local_catquizlab\local\analysis_population::funnel($this->query);
        if ($funnel['scheduled'] === 0 && $funnel['planned'] === 0) {
            return '';
        }
        $scales = $this->scales_of_the_view();
        $percent = static fn(int $n, int $of): string => $of > 0 ? format_float(100 * $n / $of, 1) : '–';
        $share = static fn(string $key, int $n, int $of): string => get_string($key, $component, (object) [
            'valid' => $n, 'of' => $of, 'percent' => $percent($n, $of),
        ]);

        $rows = [
            [get_string('population:planned', $component), $funnel['planned']],
            [get_string('population:scheduled', $component), $funnel['scheduled']],
            [get_string('population:started', $component), $funnel['started']],
            [get_string('population:failed', $component), $funnel['failed']],
            // Closed by an operator (#166): neither a technical failure nor a result.
            [get_string('population:cancelled', $component), (int) ($funnel['cancelled'] ?? 0)],
            [get_string('population:collected', $component), $funnel['collected']],
            // Finished without a trace: not a result, and not hidden (#138).
            [get_string('population:withouttrace', $component), (int) ($funnel['tracepending'] ?? 0)
                + (int) ($funnel['withouttrace'] ?? 0)],
        ];
        // Planned runs whose rows are missing (#186 AK05): in the planned count, said apart where there are any.
        if ((int) ($funnel['notcreated'] ?? 0) > 0) {
            array_splice($rows, 1, 0, [[get_string('population:notcreated', $component), get_string(
                'population:notcreatedvalue',
                $component,
                (object) ['sittings' => (int) $funnel['notcreated'], 'runs' => (int) ($funnel['notcreatedruns'] ?? 0)]
            )]]);
        }
        // Left out for their provenance (#168): said where there are any.
        if ((int) ($funnel['excluded'] ?? 0) > 0) {
            $rows[] = [get_string('population:excluded', $component), (int) $funnel['excluded']];
        }
        // Measured again (#215): one sitting each in every row here; how they ended the first time is said apart.
        $again = \local_catquizlab\local\remeasure::of_sittings((array) $funnel['runids']);
        if ($again !== []) {
            $before = [];
            foreach (array_count_values(array_column($again, 'originalend')) as $code => $n) {
                $before[] = s($code === '' ? get_string('remeasure:noreason', $component) : reason_catalog::label((string) $code))
                    . ': ' . $n;
            }
            $rows[] = [get_string('population:remeasured', $component), count($again) . ' — ' . implode('; ', $before)];
        }
        $rows = [...$rows,
            [get_string('population:valid', $component), $funnel['valid'] . ' — '
                . $share('population:validofstarted', $funnel['valid'], $funnel['started']) . '; '
                . $share('population:validoffinished', $funnel['valid'], $funnel['collected'])],
        ];
        $reasons = [];
        foreach ($funnel['invalidreasons'] as $code => $n) {
            $label = in_array($code, reason_catalog::OUTCOMES, true) ? reason_catalog::label($code)
                : \local_catquizlab\local\engine_validity::label($code);
            $reasons[] = s($label) . ' [' . s($code) . ']: ' . (int) $n;
        }
        $rows[] = [get_string('population:invalid', $component), $funnel['invalid'] . ($reasons === [] ? ''
            : ' — ' . implode('; ', $reasons))];
        // Not judgeable, apart from not valid (AK 7).
        $why = [];
        foreach ((array) ($funnel['unknownreasons'] ?? []) as $code => $n) {
            $label = \local_catquizlab\local\engine_validity::label((string) $code);
            $why[] = s($label) . ' [' . s((string) $code) . ']: ' . (int) $n;
        }
        // The reasons belong to the engine's "no verdict"; under the uniform rule those sittings are still
        // judged, so the state "unknown" can be 0 while the engine had nothing to say about some of them.
        $unknown = (int) ($funnel['unknown'] ?? 0);
        $rows[] = [get_string('population:unknown', $component), $unknown . ($why === [] || $unknown === 0 ? ''
            : ' — ' . implode('; ', $why))];
        $engine = (array) ($funnel['engine'] ?? []);
        if ($engine !== []) {
            $rows[] = [get_string('population:engineverdicts', $component), get_string(
                'population:engineverdictcounts',
                $component,
                (object) [
                    'valid' => (int) $engine['valid'], 'invalid' => (int) $engine['invalid'],
                    'unknown' => (int) $engine['unknown'], 'of' => (int) ($funnel['evaluated'] ?? 0),
                ]
            ) . ($why === [] ? '' : ' — ' . implode('; ', $why))];
        }

        if ($scales !== null) {
            $measured = (int) $scales['measured'];
            $chain = $scales['chain'];
            $of = static fn(int $n): string => $n . ' (' . $percent($n, $measured) . ' %)';
            $rows[] = [get_string('population:scaleswithitems', $component), $measured];
            $rows[] = [get_string('population:scalesfromvalid', $component), $of((int) $chain['fromvalid'])];
            $rows[] = [get_string('population:scalespaired', $component), $of((int) $chain['paired'])];
            $rows[] = [get_string('population:scalesvalid', $component), $of((int) $chain['valid'])];
            $rows[] = [get_string('population:scaleswithse', $component), $of((int) $chain['withse'])];
        } else if ($this->tab !== 'deficits') {
            $rows[] = [get_string('population:scaleswithitems', $component), get_string('population:scalesnone', $component)];
        }

        $filters = [];
        foreach ($funnel['filter'] as $key => $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $filters[] = s($key) . ' = ' . s((string) $value);
            }
        }
        $rows[] = [get_string('population:filters', $component), $filters === []
            ? get_string('population:nofilter', $component) : implode(', ', $filters)];
        $strategies = [];
        foreach ($funnel['strategies'] as $strategy => $counts) {
            $strategies[] = get_string('population:strategyline', $component, (object) ([
                'label' => \local_catquizlab\local\strategy_catalog::has($strategy)
                    ? \local_catquizlab\local\strategy_catalog::label($strategy) : $strategy,
            ] + $counts));
        }
        $rows[] = [get_string('population:strategies', $component), \html_writer::alist(array_map('s', $strategies), [
            'class' => 'mb-0 ps-3',
        ])];
        if ($funnel['pairs']['strategies'] > 1 && $funnel['pairs']['twins'] > 0) {
            $rows[] = ['', get_string('population:twins', $component, (object) ($funnel['pairs'] + [
                'percent' => $percent($funnel['pairs']['complete'], $funnel['pairs']['twins']),
            ]))];
        }
        $rows[] = [get_string('population:runids', $component), implode(', ', $funnel['runids'])];

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm w-auto mb-2';
        $table->data = $rows;

        return \html_writer::tag(
            'details',
            \html_writer::tag('summary', get_string('population:summary', $component, (object) [
                'valid' => $funnel['valid'], 'planned' => $funnel['planned'],
                'percent' => $percent($funnel['valid'], $funnel['planned']),
            ]), ['class' => 'small', 'style' => 'cursor: pointer;'])
            . \html_writer::tag('p', get_string('population:heading', $component), ['class' => 'small text-muted mb-1 mt-2'])
            . \local_catquizlab\output\accessible_table::render($table),
            ['class' => 'mb-2', 'data-region' => 'catquizlab-analysis-population', 'open' => 'open']
        );
    }

    /**
     * The active tab's body.
     *
     * @return string
     */
    public function render_tab(): string {
        switch ($this->tab) {
            case 'global':
                return $this->render_global();
            case 'rawdata':
                return $this->render_rawdata();
            case 'export':
                return $this->render_export();
            case 'testflow':
                return $this->render_testflow();
            case 'robustness':
                return $this->render_robustness();
            case 'subscales':
                return $this->render_subscales();
            case 'deficits':
                return $this->render_detection();
            case 'overview':
                return $this->render_overview();
            default:
                return \html_writer::div(
                    get_string('results:tabpending', 'local_catquizlab'),
                    'alert alert-secondary'
                );
        }
    }

    /**
     * The overview tab: the headline figures and how they differ by strategy.
     *
     * @return string
     */
    protected function render_overview(): string {
        $component = 'local_catquizlab';

        // One streamed pass into per-group summaries: the sittings, their
        // item lists and their rows are never held, whatever the selection's
        // size (#99). The figures are the ones the row-based tables gave.
        \local_catquizlab\local\resource_guard::step('overviewpass');
        $overview = $this->query->overview(self::MAX_POINTS);
        if ($overview['n'] === 0) {
            return $this->render_no_data();
        }
        \local_catquizlab\local\resource_guard::step('overviewrender');

        $all = $overview['all'];
        $exposure = metrics::exposure_from_counts($overview['itemcounts'], $overview['n'], $this->query->pool_size());

        $out = \html_writer::tag('h3', get_string('results:globalgroup', $component), ['class' => 'h5']);
        $out .= $this->render_summary_cards($all, $exposure);

        $chart = new scatter_chart(
            get_string('chart:lengthvsse', $component),
            get_string('axis:testlength', $component),
            get_string('axis:finalse', $component)
        );
        $chart->set_axes(axis_scale::INTEGER, axis_scale::LINEAR, ['yfromzero' => true, 'xlocal' => true]);
        $chart->set_basis($this->plot_basis());
        $this->configure_chart($chart, 'lengthprecision');
        // What the plot leaves out (#118): a short test that ended before the
        // minimum would read as an efficient one.
        $counts = $this->query->validity_counts();
        if ($counts['invalid'] > 0 && ($this->filter['validity'] ?? 'valid') === 'valid') {
            $chart->add_note(get_string('chart:excludedinvalid', 'local_catquizlab', (object) [
                'n' => $counts['invalid'], 'total' => $counts['total'],
                'percent' => format_float(100 * $counts['invalid'] / $counts['total'], 1),
            ]));
        }
        if ((int) ($counts['unknown'] ?? 0) > 0 && ($this->filter['validity'] ?? 'valid') === 'valid') {
            $chart->add_note(get_string('chart:excludedunknown', 'local_catquizlab', (object) [
                'n' => $counts['unknown'], 'total' => $counts['total'],
                'percent' => format_float(100 * $counts['unknown'] / $counts['total'], 1),
            ]));
        }
        $chart->set_points($overview['points'])
            ->set_description(get_string('chart:pointisattempt', $component))
            ->add_note(get_string('chart:densitymarkers', $component));
        $semin = $this->target_se();
        if ($semin !== null) {
            $chart->add_horizontal_line($semin, get_string('chart:setarget', $component, format_float($semin, 2)));
        }

        $out .= \html_writer::tag('h3', get_string('chart:lengthvsse', $component), ['class' => 'h5 mt-4']);
        $out .= $chart->render_with_summary([
            get_string('metric:testlength', $component) => $this->format_stat($all->describe('nitems')),
            get_string('metric:se', $component) => $this->format_stat($all->describe('se')),
        ]);

        $out .= \html_writer::tag('h3', get_string('chart:strategycomparison', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_summary_group_table($overview['strategy'], 'strategy');

        $out .= \html_writer::tag('h3', get_string('results:celltable', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_summary_cell_table($overview['cell']);

        // The simulated people behind the numbers (#109, section 4).
        \local_catquizlab\local\resource_guard::step('people');
        $out .= $this->render_people($overview['people'] ?? null);

        return $out;
    }

    /**
     * The overview's key figures from a streamed summary.
     *
     * @param stream_summary $all The whole selection.
     * @param mixed[] $exposure Exposure statistics.
     * @return string
     */
    protected function render_summary_cards(stream_summary $all, array $exposure): string {
        $component = 'local_catquizlab';
        $cards = [
            ['metric:testlength', $this->format_stat($all->describe('nitems'))],
            ['metric:se', $this->format_stat($all->describe('se'))],
            ['metric:bias', $this->format_stat($all->describe('error'))],
            ['metric:rmse', format_float($all->rmse(), 4)],
            ['metric:correlation', $this->format_number($all->correlation())],
            ['metric:stopsuccess', $this->format_percent($this->query->stop_success())],
            ['metric:concentration', $this->format_number($exposure['concentration']['gini'] ?? null)],
            ['metric:runtime', $this->format_runtime($all->describe('runtimems'))],
        ];

        $out = \html_writer::start_div('row');
        foreach ($cards as [$key, $value]) {
            $out .= \html_writer::div(
                \html_writer::div(
                    \html_writer::tag('div', get_string($key, $component), ['class' => 'small text-muted'])
                    . \html_writer::tag('div', $value, ['class' => 'h5 mb-0'])
                    . \html_writer::tag('div', get_string($key . '_help', $component), ['class' => 'small text-muted mt-1']),
                    'card-body p-3'
                ),
                'col-md-3 mb-3'
            );
        }

        return $out . \html_writer::end_div();
    }

    /**
     * One row per group, from streamed summaries.
     *
     * @param stream_summary[] $groups Group key => summary.
     * @param string $groupby The grouping, for its label.
     * @return string
     */
    protected function render_summary_group_table(array $groups, string $groupby): string {
        $component = 'local_catquizlab';
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        // Runs, sittings and people apart (#127): one run of 250 sittings used
        // to read "250 runs".
        $table->head = [
            get_string('form:' . $groupby, $component),
            get_string('report:runs', $component),
            get_string('report:sittings', $component),
            get_string('report:people', $component),
            get_string('metric:testlength', $component),
            get_string('metric:se', $component),
            get_string('metric:bias', $component),
            get_string('metric:rmse', $component),
            get_string('metric:stopsuccess', $component),
        ];
        foreach ($groups as $key => $summary) {
            $table->data[] = [
                s(run_registry::group_label($groupby, (string) $key)),
                $summary->runs(),
                $summary->count(),
                $summary->people(),
                $this->format_stat($summary->describe('nitems')),
                $this->format_stat($summary->describe('se')),
                $this->format_stat($summary->describe('error')),
                format_float($summary->rmse(), 4),
                // Of all sittings, invalid ones included (#118).
                $this->format_percent($groupby === 'strategy'
                    ? $this->query->stop_success('bystrategy', (string) $key) : $summary->stop_rate()),
            ];
        }

        return \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * One row per experimental cell, from streamed summaries.
     *
     * @param stream_summary[] $cells Cell key => summary.
     * @return string
     */
    protected function render_summary_cell_table(array $cells): string {
        $component = 'local_catquizlab';
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [
            get_string('form:tier', $component),
            get_string('form:strategy', $component),
            get_string('form:model', $component),
            get_string('form:variant', $component),
            get_string('form:stratum', $component),
            get_string('form:severity', $component),
            get_string('report:sittings', $component),
            get_string('metric:testlength', $component),
            get_string('metric:se', $component),
            get_string('metric:bias', $component),
            get_string('metric:rmse', $component),
            get_string('metric:correlation', $component),
            get_string('metric:stopsuccess', $component),
            get_string('metric:runtime', $component),
        ];
        foreach ($cells as $key => $summary) {
            [$tier, $strategy, $model, $variant, $stratum, $severity] = explode('|', (string) $key);
            $table->data[] = [
                s(run_registry::group_label('tier', $tier)),
                s(run_registry::group_label('strategy', $strategy)),
                s(run_registry::group_label('model', $model)),
                s(run_registry::group_label('variant', $variant)),
                s(run_registry::group_label('stratum', $stratum)),
                s(run_registry::group_label('severity', $severity)),
                $summary->count(),
                $this->format_stat($summary->describe('nitems')),
                $this->format_stat($summary->describe('se')),
                $this->format_stat($summary->describe('error')),
                format_float($summary->rmse(), 4),
                $this->format_number($summary->correlation()),
                $this->format_percent($this->query->stop_success('bycell', (string) $key)),
                $this->format_runtime($summary->describe('runtimems')),
            ];
        }

        return \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * What to show when the selection has produced nothing.
     *
     * @return string
     */
    protected function render_no_data(): string {
        global $OUTPUT;

        $component = 'local_catquizlab';
        // A combination that was never run is not "no results yet" (#122 AK 4);
        // the provenance block above every tab already says what it is.
        if ($this->factor_mismatch() !== '') {
            return '';
        }

        // Collected, but none in this view: the basis above already says so,
        // with the reasons and the way to see them. "No results yet — nothing
        // has been collected" under "250 collected, none valid" was the
        // contradiction (#130 AK 1).
        $kind = $this->empty_kind();
        if (!in_array($kind, ['noruns', 'notstarted', 'nocollected'], true)) {
            return '';
        }

        $out = $OUTPUT->notification(
            \html_writer::tag('strong', get_string('results:empty' . $kind, $component))
                . \html_writer::tag('p', get_string('results:empty' . $kind . 'explain', $component), ['class' => 'mb-0']),
            \core\output\notification::NOTIFY_INFO
        );

        // Where the answer to "why is there nothing" actually is.
        $experimentid = (int) ($this->filter['experimentid'] ?? 0);
        $out .= \html_writer::tag('p', \html_writer::link(
            new \moodle_url('/local/catquizlab/runs.php', $experimentid > 0
                ? ['experimentid' => $experimentid]
                : []),
            get_string('results:toprogress', $component)
        ));

        return $out;
    }

    /**
     * The global metrics tab: the full global picture and its cost.
     *
     * @return string
     */
    protected function render_global(): string {
        $component = 'local_catquizlab';
        // One pass, as the overview (#99): the figures from every sitting,
        // streamed; the plots from a random sample of at most MAX_POINTS. It
        // used to hold every sitting — 230 MB for 50,000.
        $overview = $this->query->overview(self::MAX_POINTS);
        if ($overview['n'] === 0) {
            return '';
        }
        $all = $overview['all'];
        $rows = $overview['sample'];

        // Estimate against ground truth. The identity line is what makes bias
        // and spread readable at a glance.
        $recovery = new scatter_chart(
            get_string('chart:estimatevstruth', $component),
            get_string('axis:truetheta', $component),
            get_string('axis:esttheta', $component)
        );
        $recovery->set_axes(axis_scale::SYMMETRIC, axis_scale::SYMMETRIC, ['xatleast' => $this->ability_halfrange()]);
        $recovery->set_basis($this->plot_basis());
        $this->configure_chart($recovery, 'recovery');
        $recovery->set_points(array_map(
            static fn(array $row): array => ['x' => $row['truetheta'], 'y' => $row['esttheta']],
            $rows
        ))->set_description(get_string('chart:pointisattempt', $component))
            ->add_identity_line(get_string('chart:identity', $component));

        // True abilities outside the scale range of their own run (#105,
        // section 5): the engine cannot estimate beyond the range, and those
        // points bend the cloud at its ends for that reason alone.
        $outside = (int) $overview['outside'];
        if ($outside > 0) {
            $recovery->add_note(get_string('chart:outsiderange', $component, (object) [
                'n' => $outside, 'total' => $overview['n'],
            ]));
        }
        if ($overview['sampled'] > count($rows)) {
            $sampletext = get_string('chart:sampled', $component, (object) [
                'shown' => count($rows), 'total' => $overview['sampled'],
            ]);
            $recovery->add_note($sampletext);
        }

        $errors = $all->describe('error');
        $out = \html_writer::tag('h3', get_string('chart:estimatevstruth', $component), ['class' => 'h5']);
        $out .= $recovery->render_with_summary([
            get_string('metric:bias', $component)  => $this->format_stat($errors),
            get_string('metric:rmse', $component)  => format_float($all->rmse(), 4),
            get_string('metric:correlation', $component) => $this->format_number($all->correlation()),
        ]);

        // The error against ground truth: a bias that only appears at the ends
        // of the ability range is invisible in a single mean.
        $errorchart = new scatter_chart(
            get_string('chart:errorvstruth', $component),
            get_string('axis:truetheta', $component),
            get_string('axis:error', $component)
        );
        $errorchart->set_axes(axis_scale::SYMMETRIC, axis_scale::SYMMETRIC, ['xatleast' => $this->ability_halfrange()]);
        $errorchart->set_basis($this->plot_basis());
        $this->configure_chart($errorchart, 'error');
        $errorchart->set_points(array_map(
            static fn(array $row): array => ['x' => $row['truetheta'], 'y' => $row['error']],
            $rows
        ))->set_description(get_string('chart:pointisattempt', $component))
            ->add_horizontal_line(0.0, get_string('chart:zeroline', $component));
        if (isset($sampletext)) {
            $errorchart->add_note($sampletext);
        }

        $out .= \html_writer::tag('h3', get_string('chart:errorvstruth', $component), ['class' => 'h5 mt-4']);
        $out .= $errorchart->render_with_summary([
            get_string('metric:bias', $component) => $this->format_stat($errors),
        ]);

        $out .= \html_writer::tag('h3', get_string('results:exposure', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_exposure();

        $out .= \html_writer::tag('h3', get_string('results:celltable', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_summary_cell_table($overview['cell']);

        return $out;
    }

    /**
     * The raw-data tab: the filtered observations at a chosen level.
     *
     * @return string
     */
    protected function render_rawdata(): string {
        $component = 'local_catquizlab';
        $level = optional_param('level', results_export::LEVEL_ATTEMPT, PARAM_ALPHA);
        if (!array_key_exists($level, results_export::levels())) {
            $level = results_export::LEVEL_ATTEMPT;
        }
        $page = optional_param('rawpage', 0, PARAM_INT);
        $perpage = 100;

        $out = \html_writer::tag('h3', get_string('results:rawgroup', $component), ['class' => 'h5']);
        $out .= \html_writer::tag('p', get_string('results:rawexplain', $component), ['class' => 'text-muted']);
        $out .= $this->render_level_picker($level, 'rawdata');

        // One page read from a stream, the rest counted in passing. The whole
        // dataset used to be built so that a hundred rows could be cut out of
        // it — at the item level, fifty thousand sittings of thirty-five items
        // each, to show a hundred (#99).
        $dataset = results_export::page($this->query, $level, max(0, $page) * $perpage, $perpage);
        $slice = $dataset['rows'];
        $total = $dataset['total'];
        if ($total === 0) {
            return $out . \html_writer::div(
                get_string('results:noobservations', $component),
                'alert alert-info'
            );
        }

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = $dataset['columns'];
        foreach ($slice as $row) {
            $cells = [];
            foreach ($dataset['columns'] as $column) {
                $value = $row[$column] ?? null;
                if ($value === null) {
                    // An empty cell, not a dash: this is the raw layer, and a
                    // dash would be a rendering decision the analyst did not ask for.
                    $cells[] = '';
                } else if (is_bool($value)) {
                    $cells[] = (int) $value;
                } else if (is_float($value)) {
                    $cells[] = format_float($value, 6);
                } else {
                    $cells[] = s((string) $value);
                }
            }
            $table->data[] = $cells;
        }

        $out .= \html_writer::div(
            get_string('results:rawcount', $component, (object) ['shown' => count($slice), 'total' => $total]),
            'small text-muted mb-2'
        );
        $out .= \local_catquizlab\output\accessible_table::render($table);

        $baseurl = new \moodle_url('/local/catquizlab/results.php', $this->filter + [
            'tab' => 'rawdata', 'level' => $level,
        ]);
        $out .= $GLOBALS['OUTPUT']->paging_bar($total, $page, $perpage, $baseurl, 'rawpage');

        return $out;
    }

    /**
     * The export tab: what will be written, and the links to write it.
     *
     * @return string
     */
    protected function render_export(): string {
        $component = 'local_catquizlab';

        $out = \html_writer::tag('h3', get_string('results:exportgroup', $component), ['class' => 'h5']);
        $out .= \html_writer::tag('p', get_string('results:exportexplain', $component), ['class' => 'text-muted']);

        if (!has_capability('local/catquizlab:export', \context_system::instance())) {
            return $out . \html_writer::div(
                get_string('results:exportnopermission', $component),
                'alert alert-info'
            );
        }

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [
            get_string('export:level', $component),
            get_string('export:rowmeaning', $component),
            get_string('export:rows', $component),
            get_string('manage:col_actions', $component),
        ];

        // The sizes, not the contents, and all of them in one pass with the cost of TI@n (#147): building four
        // full datasets to print four numbers is how opening this tab cost as much as four downloads, and counting
        // them one by one still read the selection five times.
        $allcounts = results_export::all_row_counts($this->query);
        foreach (results_export::levels() as $level => $stringkey) {
            $stepcost = $level === results_export::LEVEL_STEP ? $allcounts['cost'] : null;
            $rowcount = $allcounts['counts'][$level];
            $links = \html_writer::link(
                new \moodle_url('/local/catquizlab/results.php', $this->filter + [
                    'tab' => 'export', 'level' => $level, 'action' => 'csv',
                ]),
                get_string('export:csv', $component),
                ['class' => 'btn btn-sm btn-outline-secondary me-2']
            );
            $links .= \html_writer::link(
                new \moodle_url('/local/catquizlab/results.php', $this->filter + [
                    'tab' => 'export', 'level' => $level, 'action' => 'json',
                ]),
                get_string('export:json', $component),
                ['class' => 'btn btn-sm btn-outline-secondary me-2']
            );
            // What a CSV cannot say about itself: its population, filters and losses (#115).
            $links .= \html_writer::link(
                new \moodle_url('/local/catquizlab/results.php', $this->filter + [
                    'tab' => 'export', 'level' => $level, 'action' => 'meta',
                ]),
                get_string('export:metadatadownload', $component),
                ['class' => 'btn btn-sm btn-outline-secondary', 'data-region' => 'catquizlab-export-metadata']
            );

            // The step level: what TI@n would cost, said before it is asked for (#99).
            if ($stepcost !== null) {
                $cost = $stepcost;
                $minutes = format_float($cost['seconds'] / 60, 1);
                if ($cost['seconds'] > results_export::ENGINE_INFO_HARD_LIMIT) {
                    $links .= \html_writer::div(
                        get_string('export:tiatntoolong', $component, $minutes),
                        'small text-muted mt-1',
                        ['data-region' => 'catquizlab-tiatn-cost']
                    );
                } else if ($cost['seconds'] > results_export::ENGINE_INFO_SOFT_LIMIT) {
                    $with = '';
                    foreach (['csv', 'json'] as $format) {
                        $with .= \html_writer::link(new \moodle_url('/local/catquizlab/results.php', $this->filter + [
                            'tab' => 'export', 'level' => $level, 'action' => $format, 'engineinfo' => 1,
                        ]), get_string('export:' . $format, $component), ['class' => 'btn btn-sm btn-outline-secondary me-2']);
                    }
                    $links .= \html_writer::div(
                        get_string('export:tiatnslow', $component, (object) ['minutes' => $minutes, 'links' => $with]),
                        'small text-muted mt-1',
                        ['data-region' => 'catquizlab-tiatn-cost']
                    );
                }
            }

            $table->data[] = [
                get_string($stringkey, $component),
                get_string($stringkey . '_desc', $component),
                match (true) {
                    $rowcount < 0 => get_string('export:sizeunknown', $component),
                    $level === results_export::LEVEL_SUBSCALE => get_string('export:atmost', $component, $rowcount),
                    default => $rowcount,
                },
                $links,
            ];
        }
        $out .= \local_catquizlab\output\accessible_table::render($table);
        $out .= $this->render_research_package();

        // What the file will say about itself, shown before it is written.
        // With the row count of the pass above: counting the rows again was a pass of its own (#147).
        $metadata = results_export::metadata(
            $this->query,
            results_export::LEVEL_ATTEMPT,
            false,
            $allcounts['counts'][results_export::LEVEL_ATTEMPT]
        );
        $out .= \html_writer::tag('h3', get_string('export:metadata', $component), ['class' => 'h5 mt-4']);
        $out .= \html_writer::tag('p', get_string('export:metadataexplain', $component), ['class' => 'text-muted']);
        $out .= \html_writer::tag('p', get_string('export:idsnote', $component), ['class' => 'text-muted small']);
        $out .= \html_writer::tag(
            'pre',
            s((string) json_encode(
                array_diff_key($metadata, ['columns' => true]),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )),
            // In the tab order and named: a scrolling box the keyboard cannot reach is a box half of it never sees.
            ['class' => 'bg-light p-3 small', 'style' => 'max-height:20em;overflow:auto', 'tabindex' => '0',
                'role' => 'region', 'aria-label' => get_string('export:metadata', $component)]
        );

        return $out;
    }

    /**
     * The research data package of the experiment (#156): what it holds and how large it will be, a download where it
     * fits a request, a build in the background, and the packages built before.
     *
     * @return string
     */
    protected function render_research_package(): string {
        global $OUTPUT;

        $component = 'local_catquizlab';
        $experimentid = (int) ($this->filter['experimentid'] ?? 0);
        $out = \html_writer::tag(
            'h3',
            get_string('package:heading', $component),
            ['class' => 'h5 mt-4', 'id' => 'catquizlab-research-package']
        );
        $out .= \html_writer::tag('p', get_string('package:explain', $component), ['class' => 'text-muted']);
        if ($experimentid <= 0) {
            return $out . \html_writer::div(get_string('package:noexperiment', $component), 'alert alert-info');
        }

        $forecast = \local_catquizlab\local\research_package::forecast($this->filter);
        $language = current_language() === 'de' || str_starts_with(current_language(), 'de_') ? 'de' : 'en';
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-package-forecast';
        $table->head = [get_string('package:table', $component), get_string('export:rowmeaning', $component),
            get_string('package:rowsforecast', $component)];
        foreach (\local_catquizlab\local\research_codebook::all_tables() as $name => $meta) {
            // An upper bound is said to be one: steps and subscale estimates are bounded, not counted (#156 AK6).
            $table->data[] = [\html_writer::tag('code', 'data/' . $name . '.csv'), s($meta[$language]),
                ($forecast['exact'][$name] ? '' : get_string('package:atmost', $component) . ' ')
                    . format_float($forecast['tables'][$name] ?? 0, 0, true)];
        }
        $table->data[] = [get_string('package:total', $component), '', get_string('package:atmost', $component) . ' '
            . format_float($forecast['rows'], 0, true)];
        $out .= \local_catquizlab\output\accessible_table::render($table);

        $post = fn(string $action): \moodle_url => new \moodle_url(
            '/local/catquizlab/results.php',
            $this->filter + ['tab' => 'export', 'action' => $action]
        );
        $buttons = '';
        if ($forecast['direct']) {
            $buttons .= $OUTPUT->render(new \core\output\single_button(
                $post('researchpackage'),
                get_string('package:download', $component),
                'post',
                \core\output\single_button::BUTTON_PRIMARY
            ));
        } else {
            $out .= \html_writer::div(
                get_string('package:toolarge', $component),
                'alert alert-warning',
                ['data-region' => 'catquizlab-package-toolarge']
            );
        }
        $buttons .= $OUTPUT->single_button($post('researchpackagelater'), get_string('package:background', $component), 'post');
        $out .= \html_writer::div($buttons, 'd-flex flex-wrap gap-2 mb-2', ['data-region' => 'catquizlab-package-actions']);

        // Each entry says its state in data-state — queued, building, failed or ready — so a reader (and a test) does
        // not have to guess it from the wording: the package may be ready before the page is shown (#169).
        $items = [];
        foreach (\local_catquizlab\task\build_research_package::pending($experimentid) as $pending) {
            $state = $pending['running'] ? 'building' : (!empty($pending['failed']) ? 'failed' : 'queued');
            $string = ['building' => 'package:running', 'failed' => 'package:failed', 'queued' => 'package:waiting'][$state];
            $items[] = \html_writer::tag(
                'li',
                get_string($string, $component, userdate($pending['since'], get_string('strftimedatetimeshort', 'langconfig'))),
                ['data-state' => $state]
            );
        }
        foreach (\local_catquizlab\task\build_research_package::stored($experimentid) as $file) {
            $url = \moodle_url::make_pluginfile_url(
                \context_system::instance()->id,
                'local_catquizlab',
                'export',
                0,
                '/',
                $file->get_filename(),
                true
            );
            $items[] = \html_writer::tag(
                'li',
                \html_writer::link($url, s($file->get_filename())) . ' · ' . display_size($file->get_filesize()) . ' · '
                    . userdate($file->get_timemodified(), get_string('strftimedatetimeshort', 'langconfig')),
                ['data-state' => 'ready', 'data-file' => $file->get_filename()]
            );
        }
        if ($items !== []) {
            $out .= \html_writer::tag('h4', get_string('package:built', $component), ['class' => 'h6']);
            $out .= \html_writer::tag('ul', implode('', $items), ['class' => 'small', 'data-region' => 'catquizlab-package-files']);
        }

        return $out;
    }

    /**
     * A picker for the data level.
     *
     * @param string $level The current level.
     * @param string $tab The tab to return to.
     * @return string
     */
    protected function render_level_picker(string $level, string $tab): string {
        $component = 'local_catquizlab';

        $options = [];
        foreach (results_export::levels() as $key => $stringkey) {
            $options[$key] = get_string($stringkey, $component);
        }

        $out = \html_writer::start_tag('form', [
            'method' => 'get',
            'action' => (new \moodle_url('/local/catquizlab/results.php'))->out(false),
            'class'  => 'd-flex flex-wrap align-items-center mb-3',
        ]);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => $tab]);
        foreach ($this->filter as $name => $value) {
            $out .= \html_writer::empty_tag('input', [
                'type' => 'hidden', 'name' => $name, 'value' => $value,
            ]);
        }
        // A visible label, not just an aria-label: a bare dropdown leaves
        // every sighted reader guessing what it selects.
        $out .= \html_writer::tag('label', get_string('export:level', $component), [
            'for'   => 'catlablevel',
            'class' => 'me-2',
        ]);
        $out .= menu::select($options, 'level', $level, false, [
            'class' => bs::select() . ' me-2',
            'id'    => 'catlablevel',
        ]);
        $out .= \html_writer::empty_tag('input', [
            'type' => 'submit', 'class' => 'btn btn-secondary',
            'value' => get_string('export:showlevel', $component),
        ]);
        $out .= \html_writer::end_tag('form');

        return $out;
    }

    /**
     * The test-flow tab: how single tests ran, and whether their targets were reachable.
     *
     * @return string
     */
    protected function render_testflow(): string {
        global $DB;

        $component = 'local_catquizlab';
        $attemptid = optional_param('attemptid', 0, PARAM_INT);

        $out = \html_writer::tag('h3', get_string('results:flowgroup', $component), ['class' => 'h5']);
        $out .= \html_writer::tag('p', get_string('results:flowexplain', $component), ['class' => 'text-muted']);

        // One pass over the sittings (#99), keeping what each part needs and
        // nothing else: the feasibility as counts, the first few hundred for
        // the pickers, the chosen and the first sitting, the twin families as
        // sitting ids. It used to hold every sitting — 152 MB for 50,000.
        $counts = test_flow::summarise_feasibility([]);
        $targets = [];
        $sample = [];
        $selected = null;
        $first = null;
        $families = [];
        $runids = [];
        foreach ($this->query->each_observation() as $observation) {
            // The row is enough: the verdict reads its SE, its stop and its length. It used to read the whole
            // trace and the profile of every sitting first, one query each, for nothing (#147).
            $verdict = test_flow::feasibility(
                $observation,
                $this->cat_parameters($observation['runid'])
            );
            $key = $verdict['verdict'] ?? 'unknown';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $counts['n']++;
            if ($verdict['setarget'] !== null && $verdict['required'] !== null) {
                $targets[(string) $verdict['setarget']] = $verdict['required'];
            }
            if (count($sample) < 300) {
                $sample[] = $observation;
            }
            $first = $first ?? $observation;
            if ($attemptid > 0 && (int) $observation['attemptid'] === $attemptid) {
                $selected = $observation;
            }
            if ((string) $observation['twinid'] !== '') {
                $families[(string) $observation['twinid']][] = (int) $observation['attemptid'];
            }
            $runids[(int) $observation['runid']] = true;
        }
        if ($first === null) {
            return $out . \html_writer::div(
                get_string('results:noobservations', $component),
                'alert alert-info'
            );
        }
        $families = array_filter($families, static fn(array $members): bool => count($members) > 1);

        // Feasibility first: it is the context in which a stop-rule failure has
        // to be read, so it belongs above the individual flows.
        $out .= \html_writer::tag('h3', get_string('results:feasibility', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_feasibility($counts, $targets);

        // One attempt in detail. Without a choice the first one stands in, so
        // the tab is never empty when data exist.
        $selected = $selected ?? $first;

        $out .= \html_writer::tag('h3', get_string('results:singleflow', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_attempt_picker($sample, (int) $selected['attemptid']);
        $out .= $this->render_single_flow($selected);
        $out .= $this->render_comparison($sample, $families, array_keys($runids));

        return $out;
    }

    /**
     * The feasibility summary across the filtered attempts.
     *
     * @param mixed[] $counts Verdict => count, and n, as test_flow::summarise_feasibility() counts.
     * @param mixed[] $targets SE target => the number of items it requires.
     * @return string
     */
    protected function render_feasibility(array $counts, array $targets): string {
        $component = 'local_catquizlab';
        $n = max(1, (int) $counts['n']);

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm w-auto';
        $table->head = [
            get_string('flow:verdict', $component),
            get_string('report:sittings', $component),
            get_string('flow:share', $component),
        ];
        foreach (['reached', 'stoppedearly', 'budgetexhausted', 'missed', 'unknown'] as $key) {
            $table->data[] = [
                get_string('flow:' . $key, $component),
                (int) $counts[$key],
                format_float(100 * $counts[$key] / $n, 1) . '&nbsp;%',
            ];
        }

        // The arithmetic behind the verdict, stated rather than implied.
        $explain = '';
        foreach ($targets as $se => $required) {
            $explain .= \html_writer::tag('li', get_string('flow:targetmath', $component, (object) [
                'se'       => format_float((float) $se, 2),
                'required' => format_float((float) $required, 2),
            ]));
        }

        return \local_catquizlab\output\accessible_table::render($table)
            . ($explain === '' ? '' : \html_writer::tag('ul', $explain, ['class' => 'small text-muted']));
    }

    /**
     * A picker for the attempt shown in detail.
     *
     * @param mixed[] $observations The filtered observations.
     * @param int $selected The currently selected attempt.
     * @return string
     */
    protected function render_attempt_picker(array $observations, int $selected): string {
        $component = 'local_catquizlab';

        $options = [];
        foreach (array_slice($observations, 0, 200) as $observation) {
            $options[(int) $observation['attemptid']] = get_string('flow:attemptlabel', $component, (object) [
                'id'       => $observation['attemptid'],
                'twin'     => $observation['twinid'] !== '' ? $observation['twinid'] : '—',
                'strategy' => run_registry::group_label('strategy', $observation['strategy']),
                'items'    => $observation['nitems'],
            ]);
        }

        $out = \html_writer::start_tag('form', [
            'method' => 'get',
            'action' => (new \moodle_url('/local/catquizlab/results.php'))->out(false),
            'class'  => 'd-flex flex-wrap align-items-center mb-3',
        ]);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'testflow']);
        foreach ($this->filter as $name => $value) {
            $out .= \html_writer::empty_tag('input', [
                'type' => 'hidden', 'name' => $name, 'value' => $value,
            ]);
        }
        $out .= \html_writer::tag('label', get_string('flow:pickattempt', $component), [
            'for'   => 'catlabattempt',
            'class' => 'me-2',
        ]);
        $out .= menu::select($options, 'attemptid', (string) $selected, false, [
            'class' => bs::select() . ' me-2',
            'id'    => 'catlabattempt',
        ]);
        $out .= \html_writer::empty_tag('input', [
            'type' => 'submit', 'class' => 'btn btn-secondary',
            'value' => get_string('flow:showsitting', $component),
        ]);
        $out .= \html_writer::end_tag('form');

        return $out;
    }

    /**
     * The course of one attempt.
     *
     * @param mixed[] $observation The attempt.
     * @return string
     */
    /** @var string[] Every plot type on the results pages, for keeping their axis settings. */
    public const PLOT_TYPES = ['lengthprecision', 'recovery', 'error', 'singletest', 'strength', 'localdeviation',
        'exposure', 'comparison', 'localerroritems', 'localseitems',
        'moderelevantallsubs', 'moderelevantclassic', 'modedeficitallsubs', 'modedeficitclassic',
        'modestrengthallsubs', 'modestrengthclassic'];

    /**
     * A plot's axes and export, from its settings (#108).
     *
     * @param scatter_chart $chart The plot.
     * @param string $type Its type, one of PLOT_TYPES.
     * @return void
     */
    protected function configure_chart(scatter_chart $chart, string $type): void {
        $request = optional_param_array('ax_' . $type, [], PARAM_RAW);

        // Saving: as a named profile, or as the shared scale.
        if ((!empty($request['savename']) || !empty($request['saveshared'])) && confirm_sesskey()) {
            if (!empty($request['savename'])) {
                \local_catquizlab\local\axis_profiles::save((string) $request['savename'], $request);
            }
            if ((bool) ($request['saveshared'] ?? false)) {
                \local_catquizlab\local\axis_profiles::save(\local_catquizlab\local\axis_profiles::SHARED_NAME, $request);
            }
            if (
                !empty($request['savename']) && !empty($request['saveexperiment'])
                && has_capability('local/catquizlab:edit', \context_system::instance())
            ) {
                \local_catquizlab\local\axis_profiles::save_for_experiment(
                    (int) ($this->filter['experimentid'] ?? 0),
                    (string) $request['savename'],
                    $request
                );
            }
        }

        $experimentid = (int) ($this->filter['experimentid'] ?? 0);
        $resolved = \local_catquizlab\local\axis_profiles::resolve($request, $experimentid);
        $settings = $resolved['settings'];
        if (!empty($settings['sym'])) {
            $chart->force_symmetric();
        }
        if (!empty($settings['robust'])) {
            $chart->set_robust();
        }
        if ($settings['mode'] !== \local_catquizlab\local\axis_profiles::AUTO) {
            $chart->set_fixed_bounds([
                'xmin' => $settings['xmin'], 'xmax' => $settings['xmax'],
                'ymin' => $settings['ymin'], 'ymax' => $settings['ymax'],
            ]);
            $chart->set_tick_spacing($settings['xtick'], $settings['ytick']);
        }
        $chart->set_profile($resolved['profile'] !== '' ? $resolved['profile']
            : ($settings['mode'] === \local_catquizlab\local\axis_profiles::SHARED ? 'shared' : ''));

        $context = 'exp' . (int) ($this->filter['experimentid'] ?? 0)
            . (!empty($this->filter['runid']) ? '-run' . (int) $this->filter['runid'] : '');
        $chart->set_export($type, $context, $this->filter);
        $chart->set_controls($this->axis_controls($type, $settings, $resolved['profile']));
    }

    /**
     * The axis settings form beneath a plot.
     *
     * @param string $type The plot type.
     * @param mixed[] $settings The settings in force.
     * @param string $profile The profile loaded, if any.
     * @return string
     */
    protected function axis_controls(string $type, array $settings, string $profile): string {
        $component = 'local_catquizlab';
        $name = static fn(string $field): string => 'ax_' . $type . '[' . $field . ']';
        $id = static fn(string $field): string => 'ax_' . $type . '_' . $field;

        $hidden = \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => $this->tab]);
        $hidden .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        foreach ($this->filter as $key => $value) {
            $hidden .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $key, 'value' => $value]);
        }
        // The other plots keep their settings.
        foreach (self::PLOT_TYPES as $other) {
            if ($other === $type) {
                continue;
            }
            foreach (optional_param_array('ax_' . $other, [], PARAM_RAW) as $field => $value) {
                if (in_array($field, \local_catquizlab\local\axis_profiles::FIELDS, true) || $field === 'profile') {
                    $hidden .= \html_writer::empty_tag('input', [
                        'type' => 'hidden', 'name' => 'ax_' . $other . '[' . $field . ']', 'value' => (string) $value,
                    ]);
                }
            }
        }
        foreach (['tmetric' => 'cmp_metric', 'tgroup' => 'cmp_group', 'tscale' => 'cmp_scale', 'ttwin' => 'cmp_twin'] as $param) {
            $value = optional_param($param, '', PARAM_RAW);
            if ($value !== '') {
                $hidden .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $param, 'value' => $value]);
            }
        }

        $control = static fn(string $label, string $field, string $html): string => \html_writer::div(
            \html_writer::tag('label', $label, ['for' => $id($field), 'class' => 'me-1 small']) . $html,
            'me-3 mb-2'
        );
        $number = static fn(string $field): string => \html_writer::empty_tag('input', [
            'type' => 'text', 'size' => 4, 'class' => 'form-control form-control-sm', 'name' => $name($field),
            'id' => $id($field), 'value' => $settings[$field] === null ? '' : format_float((float) $settings[$field], 2),
        ]);

        $profiles = [];
        $available = \local_catquizlab\local\axis_profiles::all((int) ($this->filter['experimentid'] ?? 0));
        foreach (array_keys($available) as $profilename) {
            $profiles[$profilename] = \local_catquizlab\local\axis_profiles::label((string) $profilename);
        }
        $fields = \html_writer::start_div('d-flex flex-wrap align-items-end');
        $fields .= $control(get_string('axes:mode', $component), 'mode', menu::select([
            'auto' => get_string('axes:auto', $component),
            'shared' => get_string('axes:shared', $component),
            'manual' => get_string('axes:manual', $component),
        ], $name('mode'), $settings['mode'], false, ['id' => $id('mode'), 'class' => bs::select(true)]));
        $fields .= $control(
            get_string('axes:symmetric', $component),
            'sym',
            \html_writer::checkbox($name('sym'), '1', !empty($settings['sym']), '', ['id' => $id('sym')])
        );
        $fields .= $control(
            get_string('axes:robust', $component),
            'robust',
            \html_writer::checkbox($name('robust'), '1', !empty($settings['robust']), '', ['id' => $id('robust')])
        );
        foreach (['xmin', 'xmax', 'ymin', 'ymax', 'xtick', 'ytick'] as $field) {
            $fields .= $control(get_string('axes:' . $field, $component), $field, $number($field));
        }
        $fields .= $control(get_string('axes:profile', $component), 'profile', menu::select(
            $profiles,
            $name('profile'),
            $profile,
            ['' => '—'],
            ['id' => $id('profile'), 'class' => bs::select(true)]
        ));
        $fields .= $control(get_string('axes:savename', $component), 'savename', \html_writer::empty_tag('input', [
            'type' => 'text', 'size' => 14, 'class' => 'form-control form-control-sm', 'name' => $name('savename'),
            'id' => $id('savename'),
        ]));
        if (!empty($this->filter['experimentid'])) {
            $fields .= $control(
                get_string('axes:saveexperiment', $component),
                'saveexperiment',
                \html_writer::checkbox($name('saveexperiment'), '1', false, '', ['id' => $id('saveexperiment')])
            );
        }
        $fields .= $control(
            get_string('axes:saveshared', $component),
            'saveshared',
            \html_writer::checkbox($name('saveshared'), '1', false, '', ['id' => $id('saveshared')])
        );
        $fields .= \html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-sm btn-secondary mb-2',
            'value' => get_string('axes:apply', $component)]);
        $fields .= \html_writer::end_div();

        // Posted (#149): the form saves profiles with the session key, which a GET form put into the URL.
        $form = \html_writer::tag('form', $hidden . $fields, [
            'method' => 'post', 'action' => (new \moodle_url('/local/catquizlab/results.php'))->out(false),
            'data-region' => 'catquizlab-axis-form', 'data-plot' => $type,
        ]);

        $summary = \html_writer::tag('summary', get_string('axes:heading', $component), ['class' => 'small']);
        return \html_writer::tag('details', $summary
            . $form, ['class' => 'mb-3']);
    }

    /** @var string|null The data basis of this page's plots, once built. */
    protected ?string $plotbasis = null;

    /**
     * Several related traces in one plot (#109).
     *
     * A twin family — the same simulated person in several runs, under
     * different strategies — or sittings picked one by one; coloured by twin
     * family, strategy, run or replication; by ability, standard error, test
     * information or scales estimated, globally or for one subscale.
     *
     * @param mixed[][] $sample The first few hundred observations, for picking tests.
     * @param mixed[] $families Twin families with more than one test: twin id => sitting ids.
     * @param int[] $runids The runs of the selection.
     * @return string
     */
    protected function render_comparison(array $sample, array $families, array $runids): string {
        global $DB;
        $component = 'local_catquizlab';

        $metric = optional_param('cmp_metric', 'ability', PARAM_ALPHA);
        $metric = in_array($metric, \local_catquizlab\local\test_flow::METRICS, true) ? $metric : 'ability';
        $group = optional_param('cmp_group', 'strategy', PARAM_ALPHA);
        $group = in_array($group, ['twin', 'strategy', 'run', 'replication'], true) ? $group : 'strategy';
        $scaleid = optional_param('cmp_scale', 0, PARAM_INT);
        $twin = optional_param('cmp_twin', '', PARAM_ALPHANUMEXT);
        $picked = optional_param_array('cmp_attempts', [], PARAM_INT);
        $fixed = [];
        foreach (['xmin', 'xmax', 'ymin', 'ymax'] as $key) {
            $raw = optional_param('cmp_' . $key, '', PARAM_RAW_TRIMMED);
            $fixed[$key] = $raw === '' ? null : unformat_float($raw);
        }
        $layout = optional_param('cmp_layout', 'overlay', PARAM_ALPHA) === 'multiples' ? 'multiples' : 'overlay';

        // A saved comparison (#109): metric, colouring, subscale, layout and
        // axes, loaded by name — or the present one saved under a name.
        $template = optional_param('cmp_template', '', PARAM_TEXT);
        $templates = \local_catquizlab\local\compare_templates::mine();
        if ($template !== '' && isset($templates[$template])) {
            $saved = $templates[$template];
            $known = in_array($saved['metric'] ?? '', \local_catquizlab\local\test_flow::METRICS, true);
            $metric = $known ? $saved['metric'] : $metric;
            $group = in_array($saved['group'] ?? '', ['twin', 'strategy', 'run', 'replication'], true) ? $saved['group'] : $group;
            $scaleid = (int) ($saved['scale'] ?? $scaleid);
            $layout = ($saved['layout'] ?? '') === 'multiples' ? 'multiples' : 'overlay';
            foreach (['xmin', 'xmax', 'ymin', 'ymax'] as $key) {
                $fixed[$key] = isset($saved[$key]) && is_numeric($saved[$key]) ? (float) $saved[$key] : null;
            }
        }
        $savename = trim(optional_param('cmp_savetemplate', '', PARAM_TEXT));
        if ($savename !== '' && confirm_sesskey()) {
            \local_catquizlab\local\compare_templates::save($savename, [
                'metric' => $metric, 'group' => $group, 'scale' => $scaleid, 'layout' => $layout,
            ] + $fixed);
            $template = $savename;
        }

        // Twin families with more than one sitting, as sitting ids: the tests
        // compared are fetched as themselves, not found among all of them.
        ksort($families);

        if ($picked !== []) {
            $selected = $this->query->observations_of($picked);
        } else {
            if ($twin === '' || !isset($families[$twin])) {
                $twin = (string) (array_key_first($families) ?? '');
            }
            $selected = $twin === '' ? [] : $this->query->observations_of($families[$twin]);
        }

        $out = \html_writer::tag('h3', get_string('compare:heading', $component), ['class' => 'h5 mt-4']);
        $out .= \html_writer::tag('p', get_string('compare:explain', $component), ['class' => 'text-muted small']);
        $out .= $this->render_comparison_form(
            $sample,
            $families,
            $runids,
            $twin,
            $picked,
            $group,
            $metric,
            $scaleid,
            $fixed,
            $layout,
            $template
        );
        if ($selected === []) {
            return $out . \html_writer::div(get_string('compare:none', $component), 'alert alert-info');
        }

        $labels = [
            'ability' => get_string('axis:esttheta', $component),
            'se' => get_string('flow:se', $component),
            'ti' => get_string('flow:ti', $component),
            'tiatn' => get_string('flow:tiatn', $component),
            'tiremainingmin' => get_string('flow:tiremainingmin', $component),
            'tiremaining' => get_string('flow:tiremaining', $component),
            'scales' => get_string('flow:scalesestimated', $component),
            'activescales' => get_string('flow:activescalesmetric', $component),
        ];
        $chart = new scatter_chart(
            get_string('compare:heading', $component),
            get_string('axis:step', $component),
            $labels[$metric]
        );
        $chart->set_axes(
            axis_scale::INTEGER,
            $metric === 'ability' ? axis_scale::SYMMETRIC
                : (in_array($metric, ['scales', 'activescales'], true) ? axis_scale::INTEGER : axis_scale::LINEAR),
            ['yatleast' => $metric === 'ability' ? $this->ability_halfrange() : 0, 'yfromzero' => $metric !== 'ability']
        );
        $chart->set_basis($this->plot_basis());
        $chart->set_fixed_bounds($fixed);
        $this->configure_chart($chart, 'comparison');

        $rows = [];
        $notes = [];
        $traces = [];
        // Remaining TI at its least and most (#109): equal wherever every item
        // left may still be played — not a fault, and said so.
        if (in_array($metric, ['tiremaining', 'tiremainingmin'], true)) {
            $notes[] = get_string('compare:remainingnote', $component);
        }
        if ($metric === 'activescales' && $scaleid > 0) {
            $notes[] = get_string('compare:scaleactivenote', $component);
        }
        results_query::read_limits(array_values(array_unique(array_map(
            static fn(array $o): int => (int) $o['runid'],
            $selected
        ))));
        foreach ($selected as $observation) {
            // Step by step: the whole trace.
            $detail = $observation + results_query::detail($observation, true);
            $strategy = (string) $observation['strategy'];
            if ($scaleid > 0 && !\local_catquizlab\local\strategy_catalog::uses_subscales($strategy)) {
                $notes[] = get_string('compare:notapplicable', $component, (object) [
                    'attempt' => (int) $observation['attemptid'],
                    'strategy' => \local_catquizlab\local\strategy_catalog::display_label($strategy),
                ]);
                continue;
            }
            $trace = (array) ($detail['trace'] ?? []);
            $flow = \local_catquizlab\local\test_flow::steps($detail);
            if (in_array($metric, ['tiatn', 'tiremaining', 'tiremainingmin'], true) && $scaleid === 0) {
                $flow = \local_catquizlab\local\test_flow::with_engine_information(
                    $flow,
                    $trace,
                    (int) $observation['runid'],
                    $this->run_maxitems((int) $observation['runid'])
                );
            }
            $subtree = $scaleid > 0 ? results_query::scale_subtree((int) $observation['runid'], $scaleid) : [];
            $series = \local_catquizlab\local\test_flow::series(
                $flow,
                $trace,
                $metric,
                $scaleid,
                $subtree,
                (int) $observation['runid'],
                results_query::run_subscale_maxitems((int) $observation['runid'])
            );
            $groupvalue = [
                'twin' => (string) $observation['twinid'],
                'strategy' => \local_catquizlab\local\strategy_catalog::display_label($strategy) . ' (' . $strategy . ')',
                'run' => get_string('flow:runidvalue', $component, (int) $observation['runid']),
                'replication' => get_string('compare:replication', $component, (int) ($observation['replication'] ?? 0)),
            ][$group];
            $label = get_string('compare:tracelabel', $component, (object) [
                'attempt' => (int) $observation['attemptid'],
                'strategy' => \local_catquizlab\local\strategy_catalog::display_label($strategy),
                'run' => (int) $observation['runid'],
            ]);
            $chart->add_series($label, $groupvalue, $series['points']);
            $traces[] = ['label' => $label, 'group' => $groupvalue, 'points' => $series['points']];
            if ($scaleid > 0) {
                // The scale's state step by step where the engine recorded it
                // (#109); where it did not, its state at the end, and that said.
                $states = \local_catquizlab\local\scale_states::class;
                $laststep = $flow['steps'] === [] ? 0 : (int) end($flow['steps'])['step'];
                $status = $series['course'] !== null
                    ? get_string('compare:scalecourse', $component, (object) [
                        'attempt' => (int) $observation['attemptid'],
                        'course' => $series['course'] === [] ? get_string('scalestate:never', $component)
                            : $states::describe($series['course'], $laststep),
                    ])
                    : get_string('compare:scalestatus', $component, (object) [
                        'attempt' => (int) $observation['attemptid'],
                        'status' => $series['status'] !== '' ? $states::label($series['status'])
                            : get_string('flow:na', $component),
                    ]);
                $unconfirmed = in_array($metric, ['se', 'ti'], true) && !$series['consistent'];
                $notes[] = $status . ($unconfirmed ? ' ' . get_string('compare:scaleunconfirmed', $component) : '');
            } else if ($metric === 'activescales' && ($flow['scalestates'] ?? null) === null) {
                $notes[] = get_string('compare:activenotrecorded', $component, (int) $observation['attemptid']);
            }
            foreach ($series['points'] as $point) {
                $rows[] = [
                    'attemptid' => (int) $observation['attemptid'],
                    'twinid' => (string) $observation['twinid'],
                    'runid' => (int) $observation['runid'],
                    'strategy' => $strategy,
                    'replication' => (int) ($observation['replication'] ?? 0),
                    'metric' => $metric,
                    'scaleid' => $scaleid,
                    'step' => $point['x'],
                    'value' => $point['y'],
                ];
            }
        }

        // The comparison exports what #109 asks for: sitting, twin family,
        // run, strategy, replication, metric, scale — not only x and y.
        $chart->set_export('comparison-' . $metric . ($scaleid ? '-scale' . $scaleid : ''), 'exp'
            . (int) ($this->filter['experimentid'] ?? 0), $this->filter, $rows);
        if ($layout === 'multiples' && count($traces) > 1) {
            // Small multiples: one plot per test, every one on the axes the
            // overlay of all of them would have — identical scaling by
            // construction, so that the plots can be compared by eye.
            $axes = $chart->last_settings()['axis'] ?? [];
            $grid = '';
            foreach ($traces as $trace) {
                $small = new scatter_chart($trace['label'], get_string('axis:step', $component), $labels[$metric]);
                $small->set_axes(
                    axis_scale::INTEGER,
                    $metric === 'ability'
                        ? axis_scale::SYMMETRIC
                        : (in_array($metric, ['scales', 'activescales'], true) ? axis_scale::INTEGER : axis_scale::LINEAR)
                );
                $small->set_fixed_bounds([
                    'xmin' => $axes['x']['min'] ?? null, 'xmax' => $axes['x']['max'] ?? null,
                    'ymin' => $axes['y']['min'] ?? null, 'ymax' => $axes['y']['max'] ?? null,
                ]);
                $small->set_tick_spacing($axes['x']['tick_spacing'] ?? null, $axes['y']['tick_spacing'] ?? null);
                $small->add_series($trace['label'], $trace['group'], $trace['points']);
                $small->set_export(
                    'comparison-' . $metric . '-multiple',
                    'exp' . (int) ($this->filter['experimentid'] ?? 0),
                    $this->filter
                );
                $grid .= \html_writer::div(
                    \html_writer::tag('div', s($trace['label']), ['class' => 'small fw-bold']) . $small->render(),
                    'p-1',
                    ['style' => 'flex: 0 0 50%; max-width: 50%;', 'data-region' => 'catquizlab-multiple']
                );
            }
            $out .= \html_writer::div($grid, 'd-flex flex-wrap', ['data-region' => 'catquizlab-comparison']);
        } else {
            $out .= \html_writer::div($chart->render(), '', ['data-region' => 'catquizlab-comparison']);
        }
        foreach ($notes as $note) {
            $out .= \html_writer::div(s($note), 'small text-muted');
        }

        return $out;
    }

    /**
     * The form choosing what to compare.
     *
     * @param mixed[][] $observations The first few hundred observations, for picking tests.
     * @param mixed[] $families Twin families with several sittings, as sitting ids.
     * @param int[] $runids The runs of the selection.
     * @param string $twin The chosen family.
     * @param int[] $picked Sittings picked one by one.
     * @param string $group Grouping.
     * @param string $metric Metric.
     * @param int $scaleid Selected subscale, 0 for global.
     * @param mixed[] $fixed Hand-set axis ranges.
     * @param string $layout Overlay or small multiples.
     * @param string $template The template loaded, if any.
     * @return string
     */
    protected function render_comparison_form(
        array $observations,
        array $families,
        array $runids,
        string $twin,
        array $picked,
        string $group,
        string $metric,
        int $scaleid,
        array $fixed,
        string $layout = 'overlay',
        string $template = ''
    ): string {
        global $DB;
        $component = 'local_catquizlab';

        // Posted (#149): the form saves templates with the session key, which a GET form put into the URL.
        $out = \html_writer::start_tag('form', [
            'method' => 'post', 'action' => (new \moodle_url('/local/catquizlab/results.php'))->out(false),
            'class' => 'mb-3', 'data-region' => 'catquizlab-compare-form',
        ]);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'testflow']);
        foreach ($this->filter as $name => $value) {
            $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        // Every label bound to its control: for screen readers, and for tests
        // that find a field by what it is called.
        $field = static fn(string $id, string $label, string $control): string =>
            \html_writer::div(
                \html_writer::tag('label', $label, ['class' => 'me-2', 'for' => $id]) . $control,
                'me-3 mb-2'
            );

        $familyoptions = [];
        foreach ($families as $id => $members) {
            $familyoptions[$id] = get_string('compare:family', $component, (object) ['id' => $id, 'n' => count($members)]);
        }
        $attemptoptions = [];
        $scaleids = [];
        foreach (array_slice($observations, 0, 300) as $observation) {
            $attemptoptions[(int) $observation['attemptid']] = get_string('compare:tracelabel', $component, (object) [
                'attempt' => (int) $observation['attemptid'],
                'strategy' => \local_catquizlab\local\strategy_catalog::display_label((string) $observation['strategy']),
                'run' => (int) $observation['runid'],
            ]) . ((string) $observation['twinid'] !== '' ? ' · ' . $observation['twinid'] : '');
        }
        foreach (
            $DB->get_records_select(
                'local_catquizlab_scalemap',
                'parentcatscaleid <> 0 AND runid IN (' . implode(',', array_map(
                    'intval',
                    $runids
                ) ?: [0]) . ')',
                null,
                'catscaleid ASC',
                'id, catscaleid'
            ) as $row
        ) {
            $scaleids[(int) $row->catscaleid] = true;
        }
        $scaleoptions = [0 => get_string('compare:global', $component)];
        if ($scaleids !== [] && $DB->get_manager()->table_exists('local_catquiz_catscales')) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($scaleids));
            foreach ($DB->get_records_select('local_catquiz_catscales', 'id ' . $in, $params, 'name ASC', 'id, name') as $scale) {
                $scaleoptions[(int) $scale->id] = $scale->name;
            }
        }

        $out .= \html_writer::start_div('d-flex flex-wrap align-items-end');
        $out .= $field(
            'cmp_twin',
            get_string('compare:twinfamily', $component),
            menu::select(
                $familyoptions,
                'cmp_twin',
                $twin,
                ['' => get_string('compare:nofamily', $component)],
                ['class' => bs::select(), 'id' => 'cmp_twin']
            )
        );
        $out .= $field(
            'cmp_attempts',
            get_string('compare:orattempts', $component),
            menu::select(
                $attemptoptions,
                'cmp_attempts[]',
                $picked,
                false,
                ['class' => bs::select(), 'multiple' => 'multiple', 'size' => 4, 'id' => 'cmp_attempts']
            )
        );
        $out .= $field('cmp_group', get_string('compare:group', $component), menu::select([
            'twin' => get_string('compare:bytwin', $component), 'strategy' => get_string('form:strategy', $component),
            'run' => get_string('flow:runid', $component), 'replication' => get_string('compare:byreplication', $component),
        ], 'cmp_group', $group, false, ['class' => bs::select(), 'id' => 'cmp_group']));
        $out .= $field('cmp_metric', get_string('compare:metric', $component), menu::select([
            'ability' => get_string('axis:esttheta', $component), 'se' => get_string('flow:se', $component),
            'ti' => get_string('flow:ti', $component), 'tiatn' => get_string('flow:tiatn', $component),
            'tiremainingmin' => get_string('flow:tiremainingmin', $component),
            'tiremaining' => get_string('flow:tiremaining', $component),
            'scales' => get_string('flow:scalesestimated', $component),
            'activescales' => get_string('flow:activescalesmetric', $component),
        ], 'cmp_metric', $metric, false, ['class' => bs::select(), 'id' => 'cmp_metric']));
        $out .= $field(
            'cmp_scale',
            get_string('compare:selectedscale', $component),
            menu::select(
                $scaleoptions,
                'cmp_scale',
                (string) $scaleid,
                false,
                ['class' => bs::select(), 'id' => 'cmp_scale']
            )
        );
        foreach (['xmin', 'xmax', 'ymin', 'ymax'] as $key) {
            $out .= $field('cmp_' . $key, get_string('compare:' . $key, $component), \html_writer::empty_tag('input', [
                'type' => 'text', 'name' => 'cmp_' . $key, 'id' => 'cmp_' . $key, 'size' => 4, 'class' => 'form-control',
                'value' => $fixed[$key] === null ? '' : format_float((float) $fixed[$key], 2),
            ]));
        }
        $out .= $field('cmp_layout', get_string('compare:layout', $component), menu::select([
            'overlay' => get_string('compare:overlay', $component),
            'multiples' => get_string('compare:multiples', $component),
        ], 'cmp_layout', $layout, false, ['class' => bs::select(), 'id' => 'cmp_layout']));
        $templatenames = array_keys(\local_catquizlab\local\compare_templates::mine());
        $out .= $field('cmp_template', get_string('compare:template', $component), menu::select(
            array_combine($templatenames, $templatenames) ?: [],
            'cmp_template',
            $template,
            ['' => '—'],
            ['class' => bs::select(), 'id' => 'cmp_template']
        ));
        $out .= $field('cmp_savetemplate', get_string('compare:savetemplate', $component), \html_writer::empty_tag('input', [
            'type' => 'text', 'name' => 'cmp_savetemplate', 'id' => 'cmp_savetemplate', 'size' => 12, 'class' => 'form-control',
        ]));
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $out .= \html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-secondary mb-2',
            'value' => get_string('compare:show', $component)]);
        $out .= \html_writer::end_div() . \html_writer::end_tag('form');

        return $out;
    }

    /**
     * The simulated people of the selection: how their abilities are distributed (#109, section 4).
     *
     * Read as a stream, each person once — twins in other runs share their
     * ability and are the same simulated person. From the overview's own pass where it has read them (#147).
     *
     * @param mixed[]|null $values Person key => true ability, as {@see results_query::overview()} gives them.
     * @return string
     */
    protected function render_people(?array $values = null): string {
        $component = 'local_catquizlab';
        if ($values === null) {
            $values = [];
            foreach ($this->query->each_observation() as $observation) {
                $key = (string) $observation['twinid'] !== '' ? 'twin:' . $observation['twinid']
                    : 'person:' . $observation['personid'];
                $values[$key] = (float) $observation['truetheta'];
            }
        }
        $out = \html_writer::tag('h3', get_string('people:heading', $component), ['class' => 'h5 mt-4']);
        if ($values === []) {
            return $out . \html_writer::div(get_string('chart:nodata', $component), 'alert alert-info');
        }
        $values = array_values($values);
        $n = count($values);
        $mean = array_sum($values) / $n;
        $sd = $n > 1 ? sqrt(array_sum(array_map(static fn(float $v): float => ($v - $mean) ** 2, $values)) / ($n - 1)) : 0.0;
        $half = $this->ability_halfrange();

        $out .= \html_writer::tag('p', get_string('people:explain', $component, (object) [
            'n' => $n,
            'mean' => format_float($mean, 3), 'sd' => format_float($sd, 3),
            'min' => format_float(min($values), 3), 'max' => format_float(max($values), 3),
            'distributions' => implode('; ', array_keys($this->query->ability_distributions())),
        ]), ['class' => 'small', 'data-region' => 'catquizlab-people-stats']);

        $chart = new histogram_chart(get_string('people:heading', $component), get_string('axis:truetheta', $component), $values);
        if ($half > 0) {
            $chart->set_marks([-$half, $half]);
        }
        $svg = $chart->render();
        $csv = "truetheta\n" . implode("\n", array_map(static fn(float $v): string => (string) round($v, 5), $values)) . "\n";
        $peoplename = 'catquizlab-people-exp' . (int) ($this->filter['experimentid'] ?? 0) . '-' . date('Ymd-His');
        $links = scatter_chart::download_menu([
            \html_writer::link(
                'data:image/svg+xml;base64,' . base64_encode($svg),
                get_string('chart:downloadsvg', $component),
                ['download' => $peoplename . '.svg', 'data-download' => 'svg']
            ),
            \html_writer::tag('button', get_string('chart:downloadpng', $component), [
                'type' => 'button', 'data-download' => 'png', 'data-filename' => $peoplename . '.png',
            ]),
            scatter_chart::pdf_control(scatter_chart::keep_for_pdf($svg, $peoplename)),
            \html_writer::link(
                'data:text/csv;charset=utf-8;base64,' . base64_encode($csv),
                get_string('chart:downloadcsv', $component),
                ['download' => $peoplename . '.csv', 'data-download' => 'csv']
            ),
        ]);
        return $out . \html_writer::div($svg, '', ['data-region' => 'catquizlab-people'])
            . \html_writer::div(s($this->plot_basis()), 'small text-muted mt-1') . $links
            . $this->render_deviations();
    }

    /**
     * How the simulated local deviations are distributed (#109, section 4).
     *
     * Δ = true subscale ability − true global ability, the same quantity the
     * local-deviation plot compares; each person once, read from the persons
     * of the selected runs.
     *
     * @return string
     */
    protected function render_deviations(): string {
        $component = 'local_catquizlab';

        if ($this->query->runs() === []) {
            return '';
        }
        ['people' => $people, 'deltas' => $deltas] = $this->query->local_deviations();

        $out = \html_writer::tag('h4', get_string('people:deviations', $component), ['class' => 'h6 mt-3']);
        if ($deltas === []) {
            return $out . \html_writer::div(get_string('chart:nodata', $component), 'alert alert-info');
        }
        $n = count($deltas);
        $mean = array_sum($deltas) / $n;
        $sd = $n > 1 ? sqrt(array_sum(array_map(static fn(float $d): float => ($d - $mean) ** 2, $deltas)) / ($n - 1)) : 0.0;
        $out .= \html_writer::tag('p', get_string('people:deviationstats', $component, (object) [
            'n' => $n, 'people' => $people, 'mean' => format_float($mean, 3), 'sd' => format_float($sd, 3),
            'min' => format_float(min($deltas), 3), 'max' => format_float(max($deltas), 3),
        ]), ['class' => 'small', 'data-region' => 'catquizlab-deviation-stats']);
        if (max($deltas) - min($deltas) < 1e-9) {
            return $out . \html_writer::div(get_string('people:novariation', $component), 'alert alert-info');
        }
        $chart = new histogram_chart(
            get_string('people:deviations', $component),
            get_string('axis:truedelta', $component),
            $deltas
        );

        return $out . \html_writer::div($chart->render(), '', ['data-region' => 'catquizlab-deviations']);
    }

    /**
     * What every plot on this page is based on (#105, section 9).
     *
     * Experiment, runs, strategies, models, sittings, the simulated abilities
     * (distribution, mean, SD, range), the filter, and the stop rules in force
     * — the effective item budget and SE rule per strategy.
     *
     * @return string
     */
    protected function plot_basis(): string {
        if ($this->plotbasis !== null) {
            return $this->plotbasis;
        }
        $component = 'local_catquizlab';
        $runs = $this->query->runs();
        $unique = static fn(string $key): string => implode(', ', array_unique(array_filter(array_map(
            static fn(array $run): string => (string) ($run[$key] ?? ''),
            $runs
        ))));
        $filter = [];
        foreach ($this->query->get_filter() as $key => $value) {
            if ($value !== '' && $value !== null && $value !== [] && $key !== 'experimentid') {
                $filter[] = $key . ' = ' . (is_array($value) ? implode('/', $value) : $value);
            }
        }
        $rules = [];
        foreach ($this->query->stop_rules() as $group) {
            $rules[] = $group['label'] . ': ' . implode('; ', $group['rules']);
        }

        $this->plotbasis = get_string('chart:basis', $component, (object) [
            'experiment' => $unique('experiment'),
            'runs'       => count($runs),
            'strategies' => $unique('strategylabel'),
            'models'     => $unique('model'),
            // The sittings the figures stand on: the selection after the validity filter, as the
            // provenance line counts them (#115, #127) — not every collected sitting, which a plot of the
            // valid ones would otherwise claim (250 collected, none valid, "250 sittings").
            'attempts'   => (int) ($this->query->provenance(true)['attempts'] ?? 0),
            'abilities'  => implode('; ', array_keys($this->query->ability_distributions())),
            'filter'     => $filter === [] ? get_string('chart:nofilter', $component) : implode(', ', $filter),
            'rules'      => implode(' | ', $rules),
        ]);

        return $this->plotbasis;
    }

    /**
     * A run's effective maximum number of questions, -1 for none.
     *
     * @param int $runid The run.
     * @return int
     */
    protected function run_maxitems(int $runid): int {
        return results_query::run_maxitems($runid);
    }

    /**
     * Which sittings the figures are made of, and which were left out and why (#118).
     *
     * @return string
     */
    protected function render_coverage(): string {
        \local_catquizlab\local\resource_guard::step('coverage');
        $component = 'local_catquizlab';
        $counts = $this->query->validity_counts();
        if ($counts['total'] === 0) {
            return '';
        }
        $percent = static fn(int $n): string => format_float(100 * $n / $counts['total'], 1);
        $parts = [get_string('validity:coverage', $component, (object) [
            'valid' => $counts['valid'], 'total' => $counts['total'], 'percent' => $percent($counts['valid']),
        ])];
        // Why the others are not valid — a sitting may fail several rules, and
        // each is counted (#112): an end before the minimum, and the engine's
        // definitions of SE, items and response pattern.
        foreach ($counts['invalidreasons'] as $code => $n) {
            $label = in_array($code, reason_catalog::OUTCOMES, true) ? reason_catalog::label($code)
                : \local_catquizlab\local\engine_validity::label($code);
            $parts[] = get_string('validity:excluded', $component, (object) [
                'reason' => $label, 'n' => $n, 'total' => $counts['total'], 'percent' => $percent($n),
            ]);
        }
        // Not judgeable is neither valid nor invalid (AK 7): its own count, and why.
        if ((int) ($counts['unknown'] ?? 0) > 0) {
            $why = [];
            foreach ((array) ($counts['unknownreasons'] ?? []) as $code => $n) {
                $why[] = \local_catquizlab\local\engine_validity::label((string) $code) . ': ' . (int) $n;
            }
            $parts[] = get_string('validity:unknownpart', $component, (object) [
                'n' => (int) $counts['unknown'], 'total' => $counts['total'], 'percent' => $percent((int) $counts['unknown']),
                'reasons' => $why === [] ? '—' : implode(', ', $why),
            ]);
        }
        // Which rule decides, and the other beside it.
        $rule = (string) ($this->filter['validityrule'] ?? 'uniform');
        $parts[] = get_string('validity:rule_' . $rule, $component);
        $parts[] = get_string('validity:compare', $component, (object) [
            'uniform' => $counts['uniformvalid'], 'engine' => $counts['enginevalid'], 'total' => $counts['total'],
            'unknown' => $counts['engineunknown'],
        ]);
        $mode = (string) ($this->filter['validity'] ?? 'valid');
        $parts[] = get_string('validity:shown_' . $mode, $component);
        $parts[] = $this->validity_switches();

        return \html_writer::div(
            implode(' · ', $parts),
            'small mb-1' . ($counts['invalid'] > 0 ? ' text-warning' : ' text-muted'),
            ['data-region' => 'catquizlab-coverage']
        );
    }

    /**
     * Links to show valid, invalid or all sittings, and to judge by either rule.
     *
     * @return string
     */
    protected function validity_switches(): string {
        global $PAGE;

        $component = 'local_catquizlab';
        $base = $PAGE->has_set_url() ? $PAGE->url
            : new \moodle_url('/local/catquizlab/results.php', array_filter($this->filter, 'is_scalar'));
        $links = [];
        $switches = ['validity' => ['valid', 'invalid', 'unknown', 'all'], 'validityrule' => ['uniform', 'engine']];
        foreach ($switches as $param => $values) {
            $current = (string) ($this->filter[$param] ?? $values[0]);
            foreach ($values as $value) {
                $label = get_string('validity:switch_' . $value, $component);
                $links[] = $value === $current
                    ? \html_writer::tag('strong', $label)
                    : \html_writer::link(new \moodle_url($base, [$param => $value]), $label);
            }
            $links[] = '|';
        }
        array_pop($links);

        return \html_writer::span(implode(' ', $links), 'catquizlab-validity-switches');
    }

    /**
     * Which scale results the local figures are made of, of all with an answered item, and why not the rest (#112).
     *
     * @return string
     */
    protected function render_scale_coverage(): string {
        $component = 'local_catquizlab';
        $c = $this->query->scale_coverage();
        if ((int) $c['measured'] === 0) {
            // Nothing measured — which is not nothing to say where the item
            // counts could not be determined (#113).
            return $this->render_scale_exposure($c);
        }
        $percent = static fn(int $n): string => format_float(100 * $n / $c['measured'], 1);
        $parts = [get_string('validity:scalecoverage', $component, (object) [
            'included' => $c['included'], 'measured' => $c['measured'], 'percent' => $percent((int) $c['included']),
        ])];
        $excluded = ['frominvalid' => (int) $c['frominvalid'], 'unestimated' => (int) $c['unestimated']];
        foreach ($excluded + $c['reasons'] as $code => $n) {
            if ($n > 0) {
                $parts[] = get_string('validity:excluded', $component, (object) [
                    'reason' => \local_catquizlab\local\engine_validity::label($code), 'n' => $n,
                    'total' => $c['measured'], 'percent' => $percent((int) $n),
                ]);
            }
        }
        $parts[] = get_string('validity:compare', $component, (object) [
            'uniform' => $c['uniformvalid'], 'engine' => $c['enginevalid'], 'total' => $c['measured'],
            'unknown' => $c['engineunknown'],
        ]);

        return \html_writer::div(implode(' · ', $parts), 'small mb-2 text-warning', ['data-region' => 'catquizlab-scalecoverage'])
            . $this->render_scale_exposure($c);
    }

    /**
     * Where the item counts per scale are from, and what could not be counted (#113).
     *
     * @param mixed[] $c The scale coverage.
     * @return string
     */
    protected function render_scale_exposure(array $c): string {
        $component = 'local_catquizlab';
        $exposure = \local_catquizlab\local\scale_exposure::class;
        if ((int) ($c['sittings'] ?? 0) === 0) {
            return '';
        }
        $sources = [];
        foreach ([$exposure::SOURCE_STEPS, $exposure::SOURCE_ENGINE, $exposure::SOURCE_UNKNOWN] as $source) {
            if ((int) ($c['sources'][$source] ?? 0) > 0) {
                $sources[] = get_string('exposure:sourcepart', $component, (object) [
                    'source' => $exposure::label($source), 'n' => (int) $c['sources'][$source],
                ]);
            }
        }
        $parts = [get_string('exposure:sources', $component, implode('; ', $sources))];
        if ((int) $c['unknownitems'] > 0) {
            $parts[] = get_string('exposure:unknownitems', $component, (int) $c['unknownitems']);
        }
        if ((int) ($c['unknownreference'] ?? 0) > 0) {
            $parts[] = get_string('exposure:unknownreference', $component, (int) $c['unknownreference']);
        }
        if ((int) $c['withoutitems'] > 0) {
            $parts[] = get_string('exposure:withoutitems', $component, (int) $c['withoutitems']);
        }
        foreach ($c['diagnosis'] as $code => $n) {
            $parts[] = get_string('exposure:diagnosis', $component, (object) ['n' => (int) $n, 'what' => $exposure::label($code)]);
        }
        // Worth a warning only where something could not be counted or does not agree.
        $quiet = (int) $c['unknownitems'] === 0 && (int) ($c['unknownreference'] ?? 0) === 0
            && array_diff_key($c['diagnosis'], [$exposure::ENGINE_LOWER => 1]) === [];

        return \html_writer::div(
            implode(' · ', $parts),
            'small mb-2 ' . ($quiet ? 'text-muted' : 'text-warning'),
            ['data-region' => 'catquizlab-exposure']
        );
    }

    /**
     * The spread of the local deviation per strategy, all collected scale results beside the valid ones (#112).
     *
     * What the validity filter changes, to be seen: the correlation and the
     * error before and after — and whether the estimates still vary less than
     * the truth once only valid results are left. Described, never explained.
     *
     * @return string
     */
    protected function render_spread(): string {
        $component = 'local_catquizlab';
        $spread = $this->query->scale_coverage()['spread'] ?? [];
        if ($spread === []) {
            return '';
        }
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-spread';
        $table->head = [
            get_string('form:strategy', $component),
            get_string('spread:col_set', $component),
            'n',
            get_string('spread:col_sdtrue', $component),
            get_string('spread:col_sdest', $component),
            get_string('spread:col_ratio', $component),
            get_string('metric:localcorrelation', $component),
            get_string('metric:localrmse', $component),
            get_string('metric:localbias', $component),
        ];
        foreach ($spread as $strategy => $sets) {
            foreach (['all', 'valid'] as $set) {
                $s = $sets[$set];
                $table->data[] = [
                    s(run_registry::group_label('strategy', (string) $strategy)),
                    get_string('spread:set_' . $set, $component),
                    $s['n'],
                    $this->format_number($s['sdtrue']),
                    $this->format_number($s['sdest']),
                    $this->format_number($s['ratio']),
                    $this->format_number($s['correlation']),
                    $this->format_number($s['rmse']),
                    $this->format_number($s['bias']),
                ];
            }
        }

        return \html_writer::tag('h3', get_string('spread:heading', $component), ['class' => 'h5 mt-4'])
            . \html_writer::tag('p', get_string('spread:explain', $component), ['class' => 'text-muted small'])
            . \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * At most MAX_POINTS rows to draw, the same ones on every reading (#147): all of them where there are no more.
     *
     * @param iterable $rows Index => row, as {@see \local_catquizlab\local\subscale_store::rows()} gives them.
     *     (Shape: iterable<mixed>.)
     * @param string $salt Which plot the sample is for.
     * @return array<array<mixed>> The rows, in the order of the selection.
     */
    protected function sample_rows(iterable $rows, string $salt): array {
        $sample = new \local_catquizlab\local\stable_sample(self::MAX_POINTS, $salt);
        foreach ($rows as $index => $row) {
            $sample->offer((string) $index, ['index' => (int) $index] + $row);
        }
        $kept = $sample->rows();
        usort($kept, static fn(array $a, array $b): int => $a['index'] <=> $b['index']);

        return $kept;
    }

    /**
     * Say on a plot that it shows a sample, where it does.
     *
     * @param scatter_chart $chart The plot.
     * @param int $shown Points drawn.
     * @param int $total Points there are.
     * @return void
     */
    protected function note_sample(scatter_chart $chart, int $shown, int $total): void {
        if ($shown < $total) {
            $chart->add_note(get_string('chart:sampledscales', 'local_catquizlab', (object) [
                'shown' => $shown, 'total' => $total,
            ]));
        }
    }

    /**
     * The local error and the local standard error against the items administered on the scale (#113).
     *
     * The same scale results as every other figure of this tab: the valid ones
     * unless the switch above asks for others. A result whose item count is
     * not known has no place on the x axis — it is counted beneath, not drawn
     * at zero.
     *
     * @param \local_catquizlab\local\subscale_store $store Subscale observations of the selection, packed.
     * @return string
     */
    protected function render_item_plots(\local_catquizlab\local\subscale_store $store): string {
        $component = 'local_catquizlab';
        // Counted over all, drawn from a sample of at most MAX_POINTS each (#147).
        $known = 0;
        $knownwithse = 0;
        foreach ($store->rows() as $row) {
            $known += $row['items'] !== null ? 1 : 0;
            $knownwithse += $row['items'] !== null && $row['localse'] !== null ? 1 : 0;
        }
        if ($known === 0) {
            return '';
        }
        $unknown = count($store) - $known;
        $knownrows = (static function () use ($store): \Generator {
            foreach ($store->rows() as $index => $row) {
                // No point without the sitting's global reference (#197 AK03): its error is not known.
                if ($row['items'] !== null && $row['error'] !== null) {
                    yield $index => $row;
                }
            }
        })();
        $sample = $this->sample_rows($knownrows, 'subscaleitems');
        $mode = (string) ($this->filter['validity'] ?? \local_catquizlab\local\result_validity::VALID);
        $selection = get_string('chart:itemsshown_' . $mode, $component);
        $na = get_string('flow:na', $component);
        $label = static fn(array $row): string => get_string('chart:itemspoint', $component, (object) [
            'person' => (int) $row['personid'],
            'subscale' => (string) $row['subscale'],
            'items' => (int) $row['items'],
            'error' => format_float((float) $row['error'], 3),
            'se' => $row['localse'] === null ? $na : format_float((float) $row['localse'], 3),
        ]);

        $error = new scatter_chart(
            get_string('chart:erroritems', $component),
            get_string('axis:itemsonscale', $component),
            get_string('axis:localerror', $component)
        );
        $error->set_axes(axis_scale::INTEGER, axis_scale::SYMMETRIC, ['xfromzero' => true, 'xlocal' => true]);
        $error->set_basis($this->plot_basis());
        $this->configure_chart($error, 'localerroritems');
        $error->set_points(array_map(
            static fn(array $row): array => ['x' => (int) $row['items'], 'y' => $row['error'], 'label' => $label($row)],
            $sample
        ))->set_description(get_string('chart:pointissubscale', $component))
            ->add_horizontal_line(0.0, get_string('chart:zeroline', $component))
            ->add_note($selection)
            ->add_note(get_string('chart:densitymarkers', $component));
        if ($unknown > 0) {
            $error->add_note(get_string('chart:itemsunknown', $component, $unknown));
        }
        $this->note_sample($error, count($sample), $known);
        $out = \html_writer::div($error->render(), '', ['data-region' => 'catquizlab-erroritems']);

        if ($knownwithse === 0) {
            return $out;
        }
        $withserows = (static function () use ($store): \Generator {
            foreach ($store->rows() as $index => $row) {
                if ($row['items'] !== null && $row['localse'] !== null) {
                    yield $index => $row;
                }
            }
        })();
        $withse = $this->sample_rows($withserows, 'subscaleitemsse');
        $se = new scatter_chart(
            get_string('chart:seitems', $component),
            get_string('axis:itemsonscale', $component),
            get_string('axis:localse', $component)
        );
        $se->set_axes(axis_scale::INTEGER, axis_scale::LINEAR, ['xfromzero' => true, 'yfromzero' => true, 'xlocal' => true]);
        $se->set_basis($this->plot_basis());
        $this->configure_chart($se, 'localseitems');
        $se->set_points(array_map(
            static fn(array $row): array => ['x' => (int) $row['items'], 'y' => $row['localse'], 'label' => $label($row)],
            $withse
        ))->set_description(get_string('chart:pointissubscale', $component))
            ->add_note($selection)
            ->add_note(get_string('chart:densitymarkers', $component));
        if ($unknown > 0) {
            $se->add_note(get_string('chart:itemsunknown', $component, $unknown));
        }
        if ($known > $knownwithse) {
            $se->add_note(get_string('chart:itemsnose', $component, $known - $knownwithse));
        }
        $this->note_sample($se, count($withse), $knownwithse);

        return $out . \html_writer::div($se->render(), '', ['data-region' => 'catquizlab-seitems']);
    }

    /**
     * The local recovery by how many items the scale was given (#113).
     *
     * @param iterable $rows Subscale observations. (Shape: iterable<mixed>.)
     * @return string
     */
    protected function render_item_classes(iterable $rows): string {
        $component = 'local_catquizlab';
        $classes = local_analysis::by_item_class($rows);
        if ($classes === []) {
            return '';
        }
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-itemclasses';
        $table->head = [
            get_string('exposure:classcol', $component),
            'n',
            get_string('metric:localbias', $component),
            get_string('metric:localrmse', $component),
            get_string('metric:localcorrelation', $component),
            get_string('metric:localse', $component),
            get_string('metric:within1se', $component),
            get_string('metric:within2se', $component),
        ];
        foreach ($classes as $class) {
            $table->data[] = [
                s($class['label']),
                $class['n'],
                $this->format_number($class['bias']),
                $this->format_number($class['rmse']),
                $this->format_number($class['correlation']),
                $this->format_number($class['meanse']),
                $this->format_share($class['within1se']),
                $this->format_share($class['within2se']),
            ];
        }

        return \html_writer::tag('h3', get_string('exposure:classheading', $component), ['class' => 'h5 mt-4'])
            . \html_writer::tag('p', get_string('exposure:classexplain', $component), ['class' => 'text-muted small'])
            . \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * A percentage, or a dash where there is none.
     *
     * @param float|null $value Percent.
     * @return string
     */
    protected function format_percent(?float $value): string {
        return $value === null ? '–' : format_float($value, 1) . '&nbsp;%';
    }

    /**
     * Half the ability range of the selected runs, for symmetric ability axes.
     *
     * The configured bounds are part of the picture (#102): an axis that
     * stops short of them hides where the engine could not go.
     *
     * @return float
     */
    protected function ability_halfrange(): float {
        return $this->design()['half'];
    }

    /**
     * What the axes and target lines take from the selected runs' designs: read once, for all runs together (#199 AK02:
     * two reads a run before).
     *
     * @return array{half: float, setargets: float[], cat: array<int, mixed[]>} Half the ability range; the SE
     *     targets, each once; each run's effective CAT parameters.
     */
    protected function design(): array {
        global $DB;

        if ($this->design !== null) {
            return $this->design;
        }
        $this->design = ['half' => 0.0, 'setargets' => [], 'cat' => []];
        $configs = [];
        foreach (array_chunk(array_map('intval', array_keys($this->query->runs())), 100) as $chunk) {
            $records = $DB->get_records_list('local_catquizlab_run', 'id', $chunk, 'id ASC', 'id, experimentid, manifestjson');
            foreach ($records as $record) {
                $d = \local_catquizlab\local\ability_distribution::of(
                    \local_catquizlab\local\run_registry::definition_for($record, $configs)
                );
                $this->design['half'] = max($this->design['half'], abs($d['min']), abs($d['max']));
                $manifest = json_decode((string) $record->manifestjson, true) ?: [];
                $cat = (array) ($manifest['config']['cat'] ?? []);
                $this->design['cat'][(int) $record->id] = $cat;
                $value = $cat['se']['min'] ?? null;
                if (is_numeric($value)) {
                    $this->design['setargets'][(string) $value] = (float) $value;
                }
            }
        }

        return $this->design;
    }

    /** @var array{half: float, setargets: float[], cat: array<int, mixed[]>}|null design(), once read. */
    protected ?array $design = null;

    /**
     * The head of a single test's view: who, what, how it ended.
     *
     * @param mixed[] $observation The observation.
     * @param mixed[] $flow What test_flow::steps() returned.
     * @return string
     */
    protected function render_single_head(array $observation, array $flow): string {
        $component = 'local_catquizlab';
        $na = get_string('flow:na', $component);

        // How the sitting ended, and every execution on the way (#106): a
        // test that finished for a reason the design intended, or one that
        // failed for a technical one — never the one taken for the other.
        $history = \local_catquizlab\local\attempt_history::of_attempt((int) $observation['attemptid']);
        $end = null;
        $retries = 0;
        foreach ($history as $entry) {
            if ($entry['outcome'] === \local_catquizlab\local\attempt_history::FAILED) {
                $retries++;
            }
            // What the history notes with a code of its own, a cleanup for instance, is no end.
            $note = in_array($entry['outcome'], \local_catquizlab\local\attempt_history::NOTES, true);
            if ($entry['reasoncode'] !== '' && !$note) {
                $end = $entry;
            }
        }
        $endtext = $na;
        if ($end !== null) {
            $finished = in_array($end['reasoncode'], \local_catquizlab\local\reason_catalog::OUTCOMES, true);
            $key = $finished ? 'flow:finishedbecause' : 'flow:failedbecause';
            $endtext = get_string($key, $component, s($end['reasonlabel']))
                . ' ' . \html_writer::tag('code', s($end['reasoncode']), ['data-reason' => $end['reasoncode']]);
        }
        $final = (array) ($flow['final'] ?? []);
        $scales = (array) ($flow['scales'] ?? []);
        $rows = [
            [get_string('flow:attemptid', $component), (int) $observation['attemptid']],
            [
                get_string('flow:twin', $component),
                s((string) ($observation['twinid'] ?? '')) . ' / ' . (int) $observation['personid'],
            ],
            [get_string('flow:runid', $component), (int) $observation['runid']],
            [get_string('form:strategy', $component),
                s(\local_catquizlab\local\strategy_catalog::display_label((string) $observation['strategy']))],
            [get_string('form:model', $component), s((string) $observation['model'])],
            [get_string('flow:length', $component), (int) ($observation['nitems'] ?? count($flow['steps']))],
            [
                get_string('axis:esttheta', $component),
                isset($observation['esttheta']) ? format_float((float) $observation['esttheta'], 3) : $na,
            ],
            [get_string('flow:finalse', $component), isset($final['se']) ? format_float((float) $final['se'], 3) : $na],
            [get_string('flow:finalti', $component), isset($final['ti']) ? format_float((float) $final['ti'], 3) : $na],
            [get_string('flow:finaltiatn', $component), isset($final['tiatn']) ? format_float((float) $final['tiatn'], 3) : $na],
            [get_string('flow:endreason', $component), $endtext],
            [get_string('flow:activeatend', $component), isset($scales['active']) ? count((array) $scales['active']) : $na],
            [get_string('flow:retries', $component), $retries],
        ];
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm w-auto';
        $table->attributes['data-region'] = 'catquizlab-flow-head';
        $table->data = $rows;

        $lines = '';
        foreach ($history as $entry) {
            $lines .= \html_writer::tag('li', get_string('attempt:historyline', $component, (object) [
                'try' => $entry['tryno'], 'outcome' => s($entry['outcomelabel']), 'when' => $entry['when'],
            ]) . ($entry['reasoncode'] !== '' ? ' · ' . s($entry['reasonlabel']) . ' (' . s($entry['reasoncode']) . ')' : ''));
        }

        $historylist = $lines !== ''
            ? \html_writer::tag('ul', $lines, ['class' => 'small mb-3', 'data-region' => 'catquizlab-flow-history'])
            : '';

        return \local_catquizlab\output\accessible_table::render($table) . $historylist;
    }

    /**
     * One test's flow, step by step.
     *
     * @param mixed[] $observation The observation.
     * @return string
     */
    protected function render_single_flow(array $observation): string {
        $component = 'local_catquizlab';
        // Step by step: the whole trace.
        $detail = $observation + results_query::detail($observation, true);
        $flow = test_flow::with_engine_information(
            test_flow::steps($detail),
            (array) ($detail['trace'] ?? []),
            (int) $observation['runid'],
            $this->run_maxitems((int) $observation['runid'])
        );

        if ($flow['source'] === test_flow::SOURCE_NONE) {
            return \html_writer::div(get_string('flow:nosteps', $component), 'alert alert-info');
        }

        $out = '';
        if ($flow['source'] === test_flow::SOURCE_DEBUG) {
            // Saying which source is in use matters: the thin one has no
            // ability path, and a reader should not take its absence for a
            // test that never moved.
            $out .= \html_writer::div(get_string('flow:thinsource', $component), 'alert alert-warning');
        }

        $abilities = [];
        foreach ($flow['steps'] as $step) {
            if ($step['ability'] !== null) {
                $abilities[] = ['x' => $step['step'], 'y' => $step['ability']];
            }
        }

        if ($abilities !== []) {
            // A trajectory (#105, section 8): the estimate after each item,
            // joined in order, with estimate ± SE where the standard error per
            // step is known (#106), and the simulated truth as a line.
            $band = [];
            foreach ($flow['steps'] as $step) {
                if ($step['ability'] !== null && $step['se'] !== null) {
                    $band[] = [
                        'x' => $step['step'],
                        'lo' => $step['ability'] - $step['se'],
                        'hi' => $step['ability'] + $step['se'],
                    ];
                }
            }
            $chart = new scatter_chart(
                get_string('chart:abilitypath', $component),
                get_string('axis:step', $component),
                get_string('axis:esttheta', $component)
            );
            $chart->set_axes(axis_scale::INTEGER, axis_scale::SYMMETRIC, ['yatleast' => $this->ability_halfrange()]);
            $chart->set_basis($this->plot_basis());
            $this->configure_chart($chart, 'singletest');
            $chart->set_points($abilities)
                ->set_connected()
                ->set_description(get_string('chart:pointisstep', $component))
                ->add_horizontal_line((float) $observation['truetheta'], get_string('chart:trueability', $component));
            if (count($band) >= 2) {
                $chart->add_band($band, get_string('chart:seband', $component));
            }
            $out .= \html_writer::tag('p', get_string('chart:abilitypathexplain', $component), ['class' => 'small text-muted']);
            $out .= $chart->render();
        }

        $out = $this->render_single_head($observation, $flow) . $out;

        // Per step: the estimate, its standard error and the test information
        // at it (#106). "N/A" where a value is not known — never left out.
        // Which scales were active, locked or dropped after a step is known
        // where the engine recorded their changes (trace mode,
        // local_catquiz#133); where it did not, only at the end.
        $na = get_string('flow:na', $component);
        $recorded = is_array($flow['scalestates'] ?? null);
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-flow-steps';
        $table->head = [
            get_string('flow:step', $component),
            get_string('flow:question', $component),
            get_string('results:subscale', $component),
            get_string('flow:response', $component),
            get_string('axis:esttheta', $component),
            get_string('flow:se', $component),
            get_string('flow:ti', $component),
            get_string('flow:tiatn', $component),
            get_string('flow:tiremainingmin', $component),
            get_string('flow:tiremaining', $component),
            get_string('flow:scalesestimated', $component),
        ];
        if ($recorded) {
            $table->head[] = get_string('flow:activeafter', $component);
            $table->head[] = get_string('flow:lockedafter', $component);
            $table->head[] = get_string('flow:droppedafter', $component);
        } else {
            $table->head[] = get_string('flow:droppedlocked', $component);
        }
        // Dropped and locked scales the engine records at the end only: N/A
        // on every step but the last, where its values are known (#106).
        $laststep = $flow['steps'] === [] ? 0 : (int) end($flow['steps'])['step'];
        $atend = get_string('flow:droppedlockedatend', $component, (object) [
            'dropped' => count((array) ($flow['scales']['dropped'] ?? [])),
            'locked'  => count((array) ($flow['scales']['locked'] ?? [])),
        ]);
        foreach ($flow['steps'] as $step) {
            $row = [
                $step['step'],
                $step['questionid'] > 0 ? $step['questionid'] : '—',
                $step['scaleid'] > 0 ? $step['scaleid'] : '—',
                $step['fraction'] === null ? '—' : format_float($step['fraction'], 2),
                $step['ability'] === null ? '—' : format_float($step['ability'], 3),
                $step['se'] === null ? $na : format_float($step['se'], 3),
                $step['ti'] === null ? $na : format_float($step['ti'], 3),
                $step['tiatn'] === null ? $na : format_float($step['tiatn'], 3),
                ($step['tiremainingmin'] ?? null) === null ? $na : format_float($step['tiremainingmin'], 3),
                $step['tiremaining'] === null ? $na : format_float($step['tiremaining'], 3),
                $step['scalesestimated'] === null ? $na : (string) $step['scalesestimated'],
            ];
            if ($recorded) {
                $row[] = (int) $step['activescales'];
                $row[] = (int) $step['lockedscales'];
                $row[] = (int) $step['droppedscales'];
            } else {
                $row[] = (int) $step['step'] === $laststep && !empty($flow['scales']) ? $atend : $na;
            }
            $table->data[] = $row;
        }
        $out .= \local_catquizlab\output\accessible_table::render($table);
        $out .= \html_writer::div(
            (bool) ($flow['final']['consistent'] ?? false)
                ? get_string('flow:tiexplained', $component)
                : get_string('flow:tiunavailable', $component),
            'small text-muted mb-3'
        );

        // The scale lifecycle only exists in the richer source.
        if (!empty($flow['scales']['active']) || !empty($flow['scales']['dropped'])) {
            $scales = new \html_table();
            $scales->attributes['class'] = 'generaltable table-sm w-auto';
            $scales->head = [get_string('chart:quantity', $component), get_string('preview:value', $component)];
            $scales->data = [
                [get_string('flow:activescales', $component), count((array) ($flow['scales']['active'] ?? []))],
                [get_string('flow:droppedscales', $component), count((array) ($flow['scales']['dropped'] ?? []))],
                [get_string('flow:lockedscales', $component), count((array) ($flow['scales']['locked'] ?? []))],
            ];
            $out .= \html_writer::tag('h3', get_string('flow:scalelifecycle', $component), ['class' => 'h5 mt-4']);
            $out .= \local_catquizlab\output\accessible_table::render($scales);
        }

        // Every scale's state from step to step (#106) — or that it is not on record.
        if ($recorded) {
            $states = \local_catquizlab\local\scale_states::class;
            $scaleids = [];
            foreach ($flow['scalestates'] as $bystep) {
                $scaleids += array_fill_keys(array_keys($bystep), true);
            }
            ksort($scaleids);
            $course = new \html_table();
            $course->attributes['class'] = 'generaltable table-sm w-auto';
            $course->attributes['data-region'] = 'catquizlab-scale-course';
            $course->head = [get_string('results:subscale', $component), get_string('flow:scalecoursecol', $component)];
            foreach (array_map('intval', array_keys($scaleids)) as $id) {
                $course->data[] = [$id, s($states::describe($states::course($flow['scalestates'], $id), $laststep))];
            }
            $out .= \html_writer::tag('h3', get_string('flow:scalecourse', $component), ['class' => 'h5 mt-4'])
                . \html_writer::tag('p', get_string('flow:scalecourseexplain', $component), ['class' => 'text-muted small'])
                . \local_catquizlab\output\accessible_table::render($course);
        } else if (!empty($flow['scales']['active']) || !empty($flow['scales']['dropped'])) {
            $out .= \html_writer::div(
                get_string('flow:scalestatesnotrecorded', $component),
                'small text-muted mb-3',
                ['data-region' => 'catquizlab-scale-course-missing']
            );
        }

        return $out;
    }

    /**
     * The effective CAT parameters recorded in a run's manifest.
     *
     * @param int $runid The run.
     * @return array<mixed>
     */
    protected function cat_parameters(int $runid): array {
        return $this->design()['cat'][$runid] ?? [];
    }

    /**
     * The robustness tab: how far each disturbed pool moves the outcomes.
     *
     * @return string
     */
    protected function render_robustness(): string {
        $component = 'local_catquizlab';

        $out = \html_writer::tag('h3', get_string('results:robustnessgroup', $component), ['class' => 'h5']);
        $out .= \html_writer::tag('p', get_string('results:robustnessexplain', $component), ['class' => 'text-muted']);

        $cells = robustness_analysis::cells_of($this->query);
        if ($cells === null) {
            return $out . \html_writer::div(
                get_string('results:noobservations', $component),
                'alert alert-info'
            );
        }
        $variants = robustness_analysis::variants($cells);

        if ($variants === []) {
            return $out . \html_writer::div(
                get_string('results:novariants', $component),
                'alert alert-info'
            );
        }

        $unreferenced = array_filter(
            $cells,
            static fn(array $cell): bool => !$cell['isreference'] && $cell['reference'] === null
        );
        if ($unreferenced !== []) {
            // Naming the gap beats quietly leaving rows blank: the reader needs
            // to know a comparison was impossible, not merely absent.
            $out .= \html_writer::div(
                get_string('results:noreference', $component, count($unreferenced)),
                'alert alert-warning'
            );
        }

        $out .= \html_writer::tag('h3', get_string('results:globaldeltas', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_delta_table($cells, robustness_analysis::global_metrics());

        $out .= \html_writer::tag('h3', get_string('results:localdeltas', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_delta_table($cells, robustness_analysis::local_metrics());

        // The course of an outcome over the size of the disturbance, one
        // variant at a time: the strengths of different variants are measured
        // on different scales and do not belong on one axis.
        foreach ($variants as $variant) {
            $series = robustness_analysis::by_strength($cells, $variant);
            if (count($series) < 2) {
                continue;
            }
            $out .= \html_writer::tag(
                'h3',
                get_string('results:strengthcourse', $component, get_string('variant:' . $variant, $component)),
                ['class' => 'h5 mt-4']
            );
            $out .= $this->render_strength_course($series, $variant);
        }

        return $out;
    }

    /**
     * A table of deltas against the ideal pool.
     *
     * @param mixed[] $cells Rows from {@see robustness_analysis::cells()}.
     * @param mixed[] $metrics Metric key => language string key.
     * @return string
     */
    protected function render_delta_table(array $cells, array $metrics): string {
        $component = 'local_catquizlab';

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $head = [
            get_string('form:variant', $component),
            get_string('results:strength', $component),
            get_string('form:strategy', $component),
            get_string('form:stratum', $component),
            'n',
        ];
        // The local figures are made of valid scale results (#112): how many.
        $local = array_key_exists('localrmse', $metrics);
        if ($local) {
            $head[] = get_string('validity:col_scales', $component);
        }
        foreach ($metrics as $key => $stringkey) {
            $head[] = get_string($stringkey, $component);
        }
        $table->head = $head;

        foreach ($cells as $cell) {
            if ($cell['isreference'] || $cell['reference'] === null) {
                continue;
            }
            $row = [
                s(run_registry::group_label('variant', $cell['variant'])),
                $this->format_strength($cell['variant'], $cell['strength']),
                s(run_registry::group_label('strategy', $cell['strategy'])),
                s(run_registry::group_label('stratum', $cell['stratum'])),
                $cell['n'],
            ];
            if ($local) {
                $row[] = (int) ($cell['outcomes']['localn'] ?? 0);
            }
            foreach (array_keys($metrics) as $metric) {
                $row[] = $this->format_delta($metric, $cell['deltas'][$metric] ?? null);
            }
            $table->data[] = $row;
        }

        if (empty($table->data)) {
            return \html_writer::div(get_string('results:nodeltas', $component), 'alert alert-info');
        }

        return \local_catquizlab\output\accessible_table::render($table)
            . \html_writer::tag('p', get_string('results:deltalegend', $component), ['class' => 'small text-muted']);
    }

    /**
     * The course of the outcomes over the strength of one variant.
     *
     * @param mixed[] $series Cells of one variant, ascending by strength.
     * @param string $variant The variant.
     * @return string
     */
    protected function render_strength_course(array $series, string $variant): string {
        $component = 'local_catquizlab';

        $chart = new scatter_chart(
            get_string('results:strengthcourse', $component, get_string('variant:' . $variant, $component)),
            get_string('axis:strength' . (run_registry::strength_unit($variant) ?: 'share'), $component),
            get_string('axis:deltarmse', $component)
        );
        $chart->set_axes(axis_scale::LINEAR, axis_scale::LINEAR);
        $chart->set_basis($this->plot_basis());
        $this->configure_chart($chart, 'strength');
        $points = [];
        foreach ($series as $cell) {
            if (($cell['deltas']['rmse'] ?? null) !== null) {
                $points[] = ['x' => $cell['strength'], 'y' => $cell['deltas']['rmse']];
            }
        }
        $chart->set_points($points)
            ->set_description(get_string('chart:pointiscell', $component))
            ->add_horizontal_line(0.0, get_string('chart:idealreferenceline', $component));

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm w-auto';
        $table->head = [
            get_string('results:strength', $component),
            'n',
            get_string('metric:rmse', $component),
            get_string('metric:testlength', $component),
            get_string('metric:top3', $component),
        ];
        foreach ($series as $cell) {
            $table->data[] = [
                $this->format_strength($variant, $cell['strength']),
                $cell['n'],
                $this->format_delta('rmse', $cell['deltas']['rmse'] ?? null),
                $this->format_delta('nitems', $cell['deltas']['nitems'] ?? null),
                $this->format_delta('top3', $cell['deltas']['top3'] ?? null),
            ];
        }

        return $chart->render() . \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * Format a delta with its direction stated in words as well as in colour.
     *
     * @param string $metric The metric key.
     * @param mixed $value The delta.
     * @return string
     */
    protected function format_delta(string $metric, $value): string {
        if ($value === null) {
            return '—';
        }
        $value = (float) $value;
        $formatted = ($value > 0 ? '+' : '') . format_float($value, 4);

        $direction = robustness_analysis::direction($metric);
        if ($direction === 0 || abs($value) < 0.000001) {
            return $formatted;
        }

        // Colour alone would fail anyone who cannot distinguish it, so the
        // verdict is also spelled out for a screen reader.
        $better = ($direction > 0 && $value > 0) || ($direction < 0 && $value < 0);
        $class = $better ? 'text-success' : 'text-danger';
        $label = $better
            ? get_string('delta:better', 'local_catquizlab')
            : get_string('delta:worse', 'local_catquizlab');

        return \html_writer::tag('span', $formatted, ['class' => $class])
            . \html_writer::tag('span', ' (' . $label . ')', ['class' => 'visually-hidden']);
    }

    /**
     * Format a disturbance strength in the unit of its variant.
     *
     * @param string $variant The variant.
     * @param mixed $strength The strength.
     * @return string
     */
    protected function format_strength(string $variant, $strength): string {
        if ($strength === null) {
            return '—';
        }
        $unit = run_registry::strength_unit($variant);
        if ($unit === 'share') {
            return format_float(100 * (float) $strength, 1) . '&nbsp;%';
        }
        if ($unit === 'factor') {
            return '×' . format_float((float) $strength, 2);
        }

        return format_float((float) $strength, 2) . '&nbsp;' . get_string('unit:logits', 'local_catquizlab');
    }

    /**
     * The subscales tab: how well local deviations were recovered.
     *
     * @return string
     */
    protected function render_subscales(): string {
        $component = 'local_catquizlab';
        // Packed, read once (#147): a hundred and eighty thousand subscale results as arrays were more than a request's
        // memory. The figures are computed from all of them, the plots drawn from a sample of at most MAX_POINTS.
        $store = $this->query->subscale_store();

        // The heading and the explanation come first even with nothing to show:
        // a tab that says only "no data" leaves the reader guessing what it
        // would have contained.
        $out = \html_writer::tag('h3', get_string('results:localgroup', $component), ['class' => 'h5']);
        $out .= \html_writer::tag('p', get_string('results:localexplain', $component), ['class' => 'text-muted']);
        $out .= $this->render_scale_coverage();

        if (count($store) === 0) {
            return $out . \html_writer::div(
                get_string('results:nosubscaledata', $component),
                'alert alert-info'
            ) . $this->render_spread();
        }

        $summary = local_analysis::summarise($store->rows());
        // No point without the sitting's global reference (#197 AK03): its deviation is not known.
        $sample = $this->sample_rows((static function () use ($store): \Generator {
            foreach ($store->rows() as $index => $row) {
                if ($row['estdelta'] !== null) {
                    yield $index => $row;
                }
            }
        })(), 'subscales');

        // The primary local plot: the true deviation against the estimated one.
        // Absolute abilities would blame the local diagnostics for a global
        // offset that every subscale shares.
        $chart = new scatter_chart(
            get_string('chart:deltarecovery', $component),
            get_string('axis:truedelta', $component),
            get_string('axis:estdelta', $component)
        );
        $chart->set_axes(axis_scale::SYMMETRIC, axis_scale::SYMMETRIC);
        $chart->set_basis($this->plot_basis());
        $this->configure_chart($chart, 'localdeviation');
        $chart->set_points(array_map(
            static fn(array $row): array => [
                'x' => $row['truedelta'],
                'y' => $row['estdelta'],
                'label' => get_string('chart:deltapoint', $component, (object) [
                    'person' => (int) $row['personid'],
                    'subscale' => (string) $row['subscale'],
                    'truedelta' => format_float((float) $row['truedelta'], 3),
                    'estdelta' => format_float((float) $row['estdelta'], 3),
                ]),
            ],
            $sample
        ))->set_description(get_string('chart:pointissubscale', $component))
            ->add_identity_line(get_string('chart:identity', $component));
        $this->note_sample($chart, count($sample), count($store));

        // Only where the true deviation varies (#105, section 7). In the
        // conforming stratum it is 0 by design — no category or subscale
        // variation — and every point sat on the vertical line x = 0: data
        // read correctly, a comparison with nothing to compare.
        $least = null;
        $most = null;
        foreach ($store->rows() as $row) {
            $least = $least === null ? (float) $row['truedelta'] : min($least, (float) $row['truedelta']);
            $most = $most === null ? (float) $row['truedelta'] : max($most, (float) $row['truedelta']);
        }
        $spread = $least === null ? 0.0 : $most - $least;
        if ($spread < 1e-6) {
            $out .= \html_writer::div(
                get_string('chart:novariation', $component),
                'alert alert-info',
                ['data-region' => 'catquizlab-novariation']
            );
            $chart = null;
        }

        $out .= $chart === null ? '' : $chart->render_with_summary([
            get_string('metric:localbias', $component) => $this->format_number($summary['bias']),
            get_string('metric:localrmse', $component) => $this->format_number($summary['rmse']),
            get_string('metric:localcorrelation', $component) => $this->format_number($summary['correlation']),
            get_string('metric:localse', $component) => $this->format_number($summary['meanse']),
            get_string('metric:within1se', $component) => $this->format_share($summary['within1se']),
            get_string('metric:within2se', $component) => $this->format_share($summary['within2se']),
        ]);

        if ($summary['within1se'] === null) {
            // Saying so is better than showing a dash the reader has to guess at.
            $out .= \html_writer::div(get_string('results:nolocalse', $component), 'alert alert-warning');
        }

        $out .= \html_writer::tag('h3', get_string('results:errorbysubscale', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_local_table(local_analysis::group($store->rows(), 'category'), 'category');

        $out .= \html_writer::tag('h3', get_string('results:subscaletable', $component), ['class' => 'h5 mt-4']);
        $out .= $this->render_local_table(local_analysis::group($store->rows(), 'key'), 'key');
        $out .= $this->render_item_classes($store->rows());
        $out .= $this->render_item_plots($store);
        $out .= $this->render_spread();

        return $out;
    }

    /**
     * Where the CLASSIC baseline of the selected experiment comes from, when another campaign's is assigned (#198 AK05):
     * the source, when, how many reference sittings, how many out — and that this experiment is one contrast of its own.
     *
     * @return string
     */
    protected function render_classic_reference(): string {
        global $DB;

        $component = 'local_catquizlab';
        $filter = $this->query->get_filter();
        $targetid = (int) ($filter['experimentid'] ?? 0);
        $reference = \local_catquizlab\local\classic_reference::status(
            $targetid,
            (string) ($filter['validityrule'] ?? \local_catquizlab\local\engine_validity::RULE_UNIFORM)
        );
        if ($reference === null) {
            return '';
        }
        $row = $reference['assignment'];
        $source = (int) $row->sourceexperimentid;
        $a = (object) ['source' => format_string((string) $DB->get_field(
            'local_catquizlab_experiment',
            'name',
            ['id' => $source]
        )) . ' (#' . $source . ')', 'time' => userdate((int) $row->timecreated),
            'sittings' => $reference['sittings'], 'excluded' => $reference['excluded']];
        $link = \html_writer::link(
            new \moodle_url('/local/catquizlab/classicref.php', ['experimentid' => $targetid]),
            get_string('classicref:manage', $component)
        );
        if (!$reference['current']) {
            return \html_writer::div(
                get_string('classicref:suspended', $component) . ' ' . $link,
                'alert alert-warning',
                ['data-region' => 'catquizlab-classicref']
            );
        }

        return \html_writer::div(
            get_string('classicref:inuse', $component, $a) . ' '
            . get_string('classicref:contrast', $component) . ' ' . $link,
            'alert alert-info small',
            ['data-region' => 'catquizlab-classicref']
        );
    }

    /**
     * Mode-specific detection (#114): each targeted mode for what it is after, beside the baselines.
     *
     * @return string
     */
    protected function render_detection(): string {
        $component = 'local_catquizlab';
        $modes = \local_catquizlab\local\mode_detection::class;

        $out = \html_writer::tag('h3', get_string('mode:heading', $component), ['class' => 'h5'])
            . \html_writer::tag('p', get_string('mode:explain', $component), ['class' => 'text-muted'])
            . $this->render_classic_reference();
        $unassigned = $modes::unassigned($this->query);
        if ($unassigned !== []) {
            $out .= \html_writer::div(get_string('mode:unassigned', $component, implode(', ', array_map(
                static fn(string $strategy): string => \local_catquizlab\local\strategy_catalog::label($strategy),
                $unassigned
            ))), 'small text-muted mb-2', ['data-region' => 'catquizlab-mode-unassigned']);
        }

        $analysis = $modes::analysis_of($this->query);
        if ($analysis['targets'] === []) {
            return $out . \html_writer::div(
                get_string('mode:notargets', $component),
                'alert alert-info',
                ['data-region' => 'catquizlab-mode-none']
            );
        }
        $threshold = format_float($analysis['threshold'], 2);

        // A. Every mode's figures side by side — never one figure over modes.
        $out .= \html_writer::tag('h3', get_string('mode:summaryheading', $component), ['class' => 'h5 mt-3']);
        $out .= \html_writer::tag('p', get_string('mode:summarynote', $component), ['class' => 'text-muted small']);
        $out .= $this->render_mode_summary($analysis);
        // A targeted mode that was not run in this selection is said, like a missing baseline (#114) — not
        // silently left out, which reads as "this experiment has no such mode" when the filter took it away.
        foreach (\local_catquizlab\local\mode_detection::TARGETS as $target) {
            if (!isset($analysis['targets'][$target])) {
                $out .= \html_writer::div(
                    get_string('mode:notavailable', $component, get_string('mode:' . $target, $component)),
                    'small text-muted mb-1',
                    ['data-region' => 'catquizlab-mode-missing-' . $target]
                );
            }
        }

        foreach ($analysis['targets'] as $target => $entry) {
            $name = get_string('mode:' . $target, $component);
            $own = $entry['own'];
            $out .= \html_writer::start_div('mt-4', ['data-region' => 'catquizlab-mode-' . $target]);
            $out .= \html_writer::tag('h3', $name, ['class' => 'h5']);
            $out .= \html_writer::tag(
                'p',
                get_string('mode:definition_' . $target, $component, $threshold),
                ['class' => 'small', 'data-region' => 'catquizlab-mode-definition']
            );
            $out .= \html_writer::div(implode(' · ', array_filter([
                $this->mode_share('mode:validsittings', $own['counts']['valid'], $own['counts']['sittings'], 'valid', 'all'),
                // For the relevant scales the engine decides which they are (#114):
                // the scales whose result it reports are the relevant ones.
                $this->mode_share(
                    $target === \local_catquizlab\local\mode_detection::RELEVANT ? 'mode:included_relevant' : 'mode:included',
                    $own['counts']['included'],
                    $own['counts']['withitems'],
                    'included',
                    'withitems'
                ),
                // Only where the mode's true targets are defined.
                $own['truetargets'] === null ? '' : $this->mode_share(
                    'mode:targetscovered',
                    (int) $own['targetscovered'],
                    (int) $own['truetargets'],
                    'covered',
                    'targets'
                ),
            ])), 'small mb-2', ['data-region' => 'catquizlab-mode-coverage']);

            $out .= \html_writer::tag('h4', get_string('mode:detailheading', $component), ['class' => 'h6 mt-3']);
            $rows = [[$name . ' — ' . get_string('mode:row_truth', $component), $own]];

            $plots = '';
            foreach ($entry['baselines'] as $baseline => $comparison) {
                $basename = get_string('mode:' . $baseline, $component);
                if (empty($comparison['available'])) {
                    $plots .= \html_writer::div(
                        get_string('mode:notavailable', $component, get_string('mode:baselineof', $component, $basename)),
                        'small text-muted mb-1',
                        ['data-region' => 'catquizlab-mode-notavailable']
                    );
                    continue;
                }
                $plots .= \html_writer::tag('h4', get_string('mode:comparisonheading', $component, (object) [
                    'mode' => $name, 'baseline' => $basename,
                ]), ['class' => 'h6 mt-3']);
                if (!$comparison['paired']) {
                    // Other people: said before any figure of theirs is read.
                    $plots .= \html_writer::div(
                        get_string('mode:unpaired', $component, $basename),
                        'alert alert-warning',
                        ['data-region' => 'catquizlab-mode-unpaired']
                    );
                    $rows[] = [$basename . ' — ' . get_string('mode:row_unpaired', $component), $comparison['unpaired']];
                    continue;
                }
                $paired = get_string('mode:row_paired', $component);
                $common = get_string('mode:row_common', $component);
                $rows[] = [$name . ' — ' . $paired . ' (' . $basename . ')', $comparison['mode']];
                $rows[] = [$basename . ' — ' . $paired, $comparison['baseline']];
                $rows[] = [$name . ' — ' . $common . ' (' . $basename . ')', $comparison['common']['mode']];
                $rows[] = [$basename . ' — ' . $common, $comparison['common']['baseline']];
                $plots .= $this->render_mode_comparison($target, $baseline, $comparison);
            }
            $out .= $this->render_mode_detail($rows) . $plots;
            $out .= \html_writer::end_div();
        }

        return $out;
    }

    /**
     * "n / N (p %)" in a sentence of the mode-specific detection.
     *
     * @param string $key The string.
     * @param int $n The share.
     * @param int $of The whole.
     * @param string $nname The string's name of the share.
     * @param string $ofname The string's name of the whole.
     * @return string
     */
    protected function mode_share(string $key, int $n, int $of, string $nname, string $ofname): string {
        return get_string($key, 'local_catquizlab', (object) [
            $nname => $n, $ofname => $of, 'percent' => $of > 0 ? format_float(100 * $n / $of, 1) : '–',
        ]);
    }

    /**
     * "n / N (p %)" as a cell.
     *
     * @param int|null $n The share.
     * @param int|null $of The whole.
     * @return string
     */
    protected function format_fraction(?int $n, ?int $of): string {
        if ($n === null || $of === null) {
            return '—';
        }

        return $n . ' / ' . $of . ($of > 0 ? ' (' . format_float(100 * $n / $of, 1) . '&nbsp;%)' : '');
    }

    /**
     * The summary of the mode-specific detection: one block of rows per targeted mode.
     *
     * @param mixed[] $analysis From mode_detection::analyse().
     * @return string
     */
    protected function render_mode_summary(array $analysis): string {
        $component = 'local_catquizlab';
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-mode-summary';
        $table->head = [
            get_string('mode:col_target', $component),
            get_string('mode:col_compared', $component),
            get_string('mode:col_baseline', $component),
            get_string('mode:col_pairs', $component),
            get_string('mode:col_sittings', $component),
            get_string('mode:col_scales', $component),
            get_string('mode:col_coverage', $component),
            get_string('mode:col_correlation', $component),
            get_string('mode:col_rmse', $component),
            get_string('mode:col_recall', $component),
            get_string('mode:col_precision', $component),
        ];
        $line = function (string $target, string $compared, string $baseline, string $pairs, array $e, string $scales): array {
            return [
                $target, $compared, $baseline, $pairs,
                $e['sittings'] ?? '—',
                $scales,
                isset($e['truetargets']) ? $this->format_fraction((int) $e['targetscovered'], (int) $e['truetargets']) : '—',
                $this->format_number($e['correlation'] ?? null),
                $this->format_number($e['rmse'] ?? null),
                $this->format_share($e['recall'] ?? null),
                $this->format_share($e['precision'] ?? null),
            ];
        };
        foreach ($analysis['targets'] as $target => $entry) {
            $name = get_string('mode:' . $target, $component);
            $own = $entry['own'];
            $table->data[] = $line(
                $name,
                $name,
                get_string('mode:row_truth', $component),
                '—',
                $own,
                $this->format_fraction((int) $own['counts']['included'], (int) $own['counts']['withitems'])
            );
            foreach ($entry['baselines'] as $baseline => $comparison) {
                $basename = get_string('mode:' . $baseline, $component);
                if (empty($comparison['available'])) {
                    $row = new \html_table_row([$name, '—', $basename,
                        get_string('mode:notavailable', $component, $basename)]);
                    $row->cells[3] = new \html_table_cell(get_string('mode:notavailable', $component, $basename));
                    $row->cells[3]->colspan = 8;
                    $row->attributes['class'] = 'text-muted';
                    $table->data[] = $row;
                    continue;
                }
                if (!$comparison['paired']) {
                    $table->data[] = $line(
                        $name,
                        $basename,
                        $basename,
                        get_string('mode:row_unpaired', $component),
                        $comparison['unpaired'],
                        $this->format_fraction(
                            (int) $comparison['unpaired']['scales'],
                            (int) ($comparison['unpaired']['withitems'] ?? 0)
                        )
                    );
                    continue;
                }
                $pairs = $this->format_fraction((int) $comparison['pairs'], (int) $comparison['pairable']);
                $table->data[] = $line(
                    $name,
                    $name,
                    $basename,
                    $pairs,
                    $comparison['mode'],
                    $this->format_fraction((int) $comparison['mode']['scales'], (int) ($comparison['pairwithitems'] ?? 0))
                );
                $table->data[] = $line(
                    $name,
                    $basename,
                    $basename,
                    $pairs,
                    $comparison['baseline'],
                    $this->format_fraction(
                        (int) $comparison['baseline']['scales'],
                        (int) ($comparison['baseline']['withitems'] ?? 0)
                    )
                );
            }
        }

        return \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * Recovery, detection and ranking of a mode and of each side of its comparisons.
     *
     * @param mixed[] $rows Each: label, and mode_detection::evaluate()'s figures.
     * @return string
     */
    protected function render_mode_detail(array $rows): string {
        $component = 'local_catquizlab';
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-mode-detail';
        $table->caption = get_string('unit:scaleresults', $component);
        $table->attributes['data-unit'] = 'scaleresult';
        $table->head = [
            '',
            get_string('mode:col_sittings', $component),
            get_string('mode:col_scales', $component),
            get_string('mode:col_bias', $component),
            get_string('mode:col_rmse', $component),
            get_string('mode:col_mae', $component),
            get_string('mode:col_correlation', $component),
            get_string('mode:col_targetrmse', $component),
            get_string('mode:col_recall', $component),
            get_string('mode:col_precision', $component),
            get_string('mode:col_f1', $component),
            get_string('mode:col_spearman', $component),
            get_string('mode:col_topk', $component, 1),
            get_string('mode:col_topk', $component, 3),
            get_string('mode:col_ndcg', $component, 3),
        ];
        foreach ($rows as [$label, $e]) {
            $table->data[] = [
                s($label),
                $e['sittings'],
                // The n of N beside every metric of the row (#114): the scale results it stands on.
                isset($e['withitems']) && (int) $e['withitems'] > 0
                    ? $this->format_fraction((int) $e['scales'], (int) $e['withitems']) : $e['scales'],
                $this->format_number($e['bias']),
                $this->format_number($e['rmse']),
                $this->format_number($e['mae']),
                $this->format_number($e['correlation']),
                $this->format_number($e['targetrmse']) . ($e['targetn'] > 0 ? ' (n = ' . $e['targetn'] . ')' : ''),
                // The counts behind each share: found of all true targets, right of all detected.
                $e['truetargets'] === null ? '—'
                    : $this->format_share($e['recall']) . ' (' . $e['tp'] . ' / ' . $e['truetargets'] . ')',
                $e['truetargets'] === null ? '—'
                    : $this->format_share($e['precision']) . ' (' . $e['tp'] . ' / ' . ($e['tp'] + $e['fp']) . ')',
                $this->format_number($e['f1']),
                $this->format_number($e['spearman']) . ' (n = ' . $e['ranked'] . ')',
                $this->format_share($e['topk'][1]['agreement'] ?? null),
                $this->format_share($e['topk'][3]['agreement'] ?? null),
                $this->format_number($e['topk'][3]['ndcg'] ?? null),
            ];
        }

        return \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * A targeted mode against a baseline, person by person: the plot and what it is made of.
     *
     * @param string $target The mode.
     * @param string $baseline The baseline.
     * @param mixed[] $comparison From mode_detection::compare(), paired.
     * @return string
     */
    protected function render_mode_comparison(string $target, string $baseline, array $comparison): string {
        $component = 'local_catquizlab';
        $names = (object) [
            'mode' => get_string('mode:' . $target, $component),
            'baseline' => get_string('mode:' . $baseline, $component),
        ];
        $out = \html_writer::div(implode(' · ', array_filter([
            $this->mode_share('mode:validpairs', $comparison['pairs'], $comparison['pairable'], 'pairs', 'pairable'),
            $this->mode_share(
                'mode:included',
                $comparison['commonscales'],
                (int) $comparison['pairwithitems'],
                'included',
                'withitems'
            ),
            $comparison['ambiguous'] > 0 ? get_string('mode:ambiguous', $component, $comparison['ambiguous']) : '',
            !empty($comparison['excluded']) ? get_string('mode:excluded', $component, count($comparison['excluded'])) : '',
        ])), 'small mb-2', ['data-region' => 'catquizlab-mode-pairs']);
        if ($comparison['points'] === []) {
            return $out . \html_writer::div(get_string('mode:nocommon', $component), 'alert alert-info');
        }

        $chart = new scatter_chart(
            get_string('mode:plottitle', $component, $names),
            get_string('mode:plotx', $component, $names->baseline),
            get_string('mode:plotx', $component, $names->mode)
        );
        // Signed errors, one point per twin and common subscale (#144): both axes symmetric around 0, the same
        // range on each, the identity the diagonal. Equal points share a density marker (#143).
        $chart->set_axes(axis_scale::SYMMETRIC, axis_scale::SYMMETRIC);
        $chart->set_basis($this->plot_basis());
        $this->configure_chart($chart, 'mode' . $target . $baseline);
        // Each point names what it is (#144 AK6): the twin, the subscale, both signed errors with the mode they
        // belong to and the sitting they come from. Every point of this plot is a pair of valid sittings.
        $chart->set_points(array_map(static fn(array $point): array => [
            'x' => $point['x'], 'y' => $point['y'],
            'label' => get_string('mode:plotlabel', $component, (object) [
                'twin' => ($point['twinid'] ?? '') !== '' ? $point['twinid'] : '?', 'scale' => $point['scale'],
                'baseline' => $names->baseline, 'mode' => $names->mode,
                'x' => scatter_chart::readable((float) $point['x']), 'y' => scatter_chart::readable((float) $point['y']),
                'baseattempt' => $point['twin'], 'modeattempt' => $point['attemptid'],
            ]),
        ], $comparison['points']))
            ->set_description(get_string('mode:plotpoint', $component))
            // The reading aid is a note beneath the plot, not the label of the diagonal: as a label it was wider
            // than the drawing and lost its beginning (0.7.50).
            ->add_zero_axes()
            ->add_identity_line(get_string('chart:identity', $component))
            ->add_note(get_string('mode:plotbelow', $component))
            ->add_note(get_string('mode:plotn', $component, (object) [
                'n' => count($comparison['points']), 'pairs' => $comparison['pairs'],
            ]))
            ->add_note(get_string('mode:meandifference', $component, (object) [
                'mean' => format_float((float) $comparison['meandifference'], 4),
                'n' => count($comparison['personpoints'] ?? []),
                'scales' => $comparison['commonscales'],
            ]))
            ->add_note(get_string('chart:densitymarkers', $component));

        return $out . \html_writer::div($chart->render(), '', ['data-region' => 'catquizlab-mode-plot']);
    }

    /**
     * A table of local recovery per group.
     *
     * @param mixed[] $groups Rows from {@see local_analysis::group()}.
     * @param string $level 'category' or 'key', naming the first column.
     * @return string
     */
    protected function render_local_table(array $groups, string $level): string {
        $component = 'local_catquizlab';

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        // What one n is, and that the units are not independent (#115).
        $table->caption = get_string('unit:scaleresults', $component);
        $table->captionhide = false;
        $table->attributes['data-unit'] = 'scaleresult';
        $table->head = [
            $level === 'category'
                ? get_string('form:domains', $component)
                : get_string('results:subscale', $component),
            'n',
            get_string('metric:localbias', $component),
            get_string('metric:localrmse', $component),
            get_string('metric:localcorrelation', $component),
            get_string('metric:localse', $component),
            get_string('metric:within1se', $component),
            get_string('metric:within2se', $component),
        ];

        foreach ($groups as $group) {
            $table->data[] = [
                s((string) $group['group']),
                $group['n'],
                $this->format_number($group['bias']),
                $this->format_number($group['rmse']),
                $this->format_number($group['correlation']),
                $this->format_number($group['meanse']),
                $this->format_share($group['within1se']),
                $this->format_share($group['within2se']),
            ];
        }

        return \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * Format a share as a percentage, or an em dash when it is unavailable.
     *
     * @param mixed $value The share in [0, 1].
     * @return string
     */
    protected function format_share($value): string {
        return $value === null ? '—' : format_float(100 * (float) $value, 1) . '&nbsp;%';
    }

    /**
     * The KPI cards of the overview.
     *
     * @param mixed[] $rows Observations.
     * @return string
     */
    protected function render_kpi_cards(array $rows): string {
        $component = 'local_catquizlab';
        $recovery = metrics::ability_recovery($rows);
        $exposure = $this->exposureoverride ?? $this->query->exposure();
        $stopped = 0;
        foreach ($rows as $row) {
            if ($row['stopreached']) {
                $stopped++;
            }
        }

        $cards = [
            [
                'label' => get_string('metric:testlength', $component),
                'value' => $this->format_stat(results_query::summarise($rows, 'nitems')),
                'hint'  => get_string('metric:testlength_help', $component),
            ],
            [
                'label' => get_string('metric:se', $component),
                'value' => $this->format_stat(results_query::summarise($rows, 'se')),
                'hint'  => get_string('metric:se_help', $component),
            ],
            [
                'label' => get_string('metric:bias', $component),
                'value' => $this->format_stat(results_query::summarise($rows, 'error')),
                'hint'  => get_string('metric:bias_help', $component),
            ],
            [
                'label' => get_string('metric:rmse', $component),
                'value' => format_float($this->rmse($rows), 4),
                'hint'  => get_string('metric:rmse_help', $component),
            ],
            [
                'label' => get_string('metric:correlation', $component),
                'value' => $this->format_number($recovery['correlation']),
                'hint'  => get_string('metric:correlation_help', $component),
            ],
            [
                'label' => get_string('metric:stopsuccess', $component),
                'value' => count($rows) > 0
                    ? format_float(100 * $stopped / count($rows), 1) . '&nbsp;%'
                    : '—',
                'hint'  => get_string('metric:stopsuccess_help', $component),
            ],
            [
                'label' => get_string('metric:concentration', $component),
                'value' => $this->format_number($exposure['concentration']['gini'] ?? null),
                'hint'  => get_string('metric:concentration_help', $component),
            ],
            [
                'label' => get_string('metric:runtime', $component),
                'value' => $this->format_runtime(results_query::summarise($rows, 'runtimems')),
                'hint'  => get_string('metric:runtime_help', $component),
            ],
        ];

        $out = \html_writer::start_div('row');
        foreach ($cards as $card) {
            $out .= \html_writer::div(
                \html_writer::div(
                    \html_writer::tag('div', $card['label'], ['class' => 'small text-muted'])
                    . \html_writer::tag('div', $card['value'], ['class' => 'h5 mb-0'])
                    . \html_writer::tag('div', $card['hint'], ['class' => 'small text-muted mt-1']),
                    'card-body p-3'
                ),
                'col-md-3 mb-3',
                []
            );
        }
        $out .= \html_writer::end_div();

        return str_replace('col-md-3 mb-3', 'col-md-3 mb-3', $out);
    }

    /**
     * A per-group table of the primary global metrics.
     *
     * @param mixed[] $rows Observations.
     * @param string $groupby The grouping coordinate.
     * @return string
     */
    protected function render_group_table(array $rows, string $groupby): string {
        $component = 'local_catquizlab';
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row[$groupby]][] = $row;
        }

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [
            get_string('form:' . $groupby, $component),
            get_string('report:runs', $component),
            get_string('report:sittings', $component),
            get_string('report:people', $component),
            get_string('metric:testlength', $component),
            get_string('metric:se', $component),
            get_string('metric:bias', $component),
            get_string('metric:rmse', $component),
            get_string('metric:stopsuccess', $component),
        ];

        foreach ($groups as $key => $members) {
            $stopped = 0;
            $runs = [];
            $people = [];
            foreach ($members as $member) {
                if ($member['stopreached']) {
                    $stopped++;
                }
                $runs[(int) ($member['runid'] ?? 0)] = true;
                $people[results_query::unit_key($member)] = true;
            }
            $table->data[] = [
                s(run_registry::group_label($groupby, $key)),
                count($runs),
                count($members),
                count($people),
                $this->format_stat(results_query::summarise($members, 'nitems')),
                $this->format_stat(results_query::summarise($members, 'se')),
                $this->format_stat(results_query::summarise($members, 'error')),
                format_float($this->rmse($members), 4),
                format_float(100 * $stopped / max(1, count($members)), 1) . '&nbsp;%',
            ];
        }

        return \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * The cell table: one row per experimental cell.
     *
     * @param mixed[] $rows Observations.
     * @return string
     */
    protected function render_cell_table(array $rows): string {
        $component = 'local_catquizlab';

        $cells = [];
        foreach ($rows as $row) {
            $key = implode('|', [
                $row['tier'], $row['strategy'], $row['model'],
                $row['variant'], $row['stratum'], $row['severity'],
            ]);
            $cells[$key][] = $row;
        }

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [
            get_string('form:tier', $component),
            get_string('form:strategy', $component),
            get_string('form:model', $component),
            get_string('form:variant', $component),
            get_string('form:stratum', $component),
            get_string('form:severity', $component),
            get_string('report:sittings', $component),
            get_string('metric:testlength', $component),
            get_string('metric:se', $component),
            get_string('metric:bias', $component),
            get_string('metric:rmse', $component),
            get_string('metric:correlation', $component),
            get_string('metric:stopsuccess', $component),
            get_string('metric:runtime', $component),
        ];

        foreach ($cells as $key => $members) {
            [$tier, $strategy, $model, $variant, $stratum, $severity] = explode('|', $key);
            $stopped = 0;
            foreach ($members as $member) {
                if ($member['stopreached']) {
                    $stopped++;
                }
            }
            $table->data[] = [
                s(run_registry::group_label('tier', $tier)),
                s(run_registry::group_label('strategy', $strategy)),
                s(run_registry::group_label('model', $model)),
                s(run_registry::group_label('variant', $variant)),
                s(run_registry::group_label('stratum', $stratum)),
                s(run_registry::group_label('severity', $severity)),
                count($members),
                $this->format_stat(results_query::summarise($members, 'nitems')),
                $this->format_stat(results_query::summarise($members, 'se')),
                $this->format_stat(results_query::summarise($members, 'error')),
                format_float($this->rmse($members), 4),
                $this->format_number(metrics::ability_recovery($members)['correlation']),
                format_float(100 * $stopped / max(1, count($members)), 1) . '&nbsp;%',
                $this->format_runtime(results_query::summarise($members, 'runtimems')),
            ];
        }

        return \local_catquizlab\output\accessible_table::render($table);
    }

    /**
     * The exposure block: concentration figures and the sorted exposure curve.
     *
     * @return string
     */
    protected function render_exposure(): string {
        $component = 'local_catquizlab';
        $exposure = $this->query->exposure();
        $concentration = $exposure['concentration'];

        if (($concentration['n'] ?? 0) === 0) {
            return \html_writer::div(get_string('chart:nodata', $component), 'alert alert-info');
        }

        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm w-auto';
        $table->head = [
            get_string('chart:quantity', $component),
            get_string('preview:value', $component),
        ];
        $table->data = [
            [get_string('metric:concentration', $component), $this->format_number($concentration['gini'])],
            [get_string('metric:hhi', $component), $this->format_number($concentration['hhi'])],
            [get_string('metric:maxexposure', $component), $this->format_number($concentration['max'])],
            [get_string('metric:meanexposure', $component), $this->format_number($concentration['mean'])],
            [get_string('metric:aboveshare', $component), $this->format_number($concentration['above'])],
            [get_string('metric:itemsused', $component), $exposure['itemsused']],
            [get_string('metric:itemsunused', $component), $exposure['unused'] ?? '—'],
        ];

        // The sorted exposure curve: a flat line is even use, a hockey stick is
        // a pool where a few items carry the test.
        $rates = array_values($exposure['rates']);
        rsort($rates);
        $poolsize = $this->query->pool_size();
        if ($poolsize !== null && $poolsize > count($rates)) {
            $rates = array_pad($rates, $poolsize, 0.0);
        }
        $points = [];
        foreach ($rates as $index => $rate) {
            $points[] = ['x' => $index + 1, 'y' => $rate];
        }

        $chart = new scatter_chart(
            get_string('chart:exposurecurve', $component),
            get_string('axis:itemrank', $component),
            get_string('axis:exposurerate', $component)
        );
        $chart->set_axes(axis_scale::INTEGER, axis_scale::LINEAR, ['yfromzero' => true]);
        $chart->set_basis($this->plot_basis());
        $this->configure_chart($chart, 'exposure');
        $chart->set_points($points)
            ->set_description(get_string('chart:pointisitem', $component));

        // Where these numbers come from (#136 AK 3): the sittings' own steps — not the engine's usage counts, which it
        // caches for up to ten minutes and which are therefore never shown here as if they were current.
        return \local_catquizlab\output\accessible_table::render($table)
            . \html_writer::div(
                get_string('exposure:source', $component),
                'small text-muted mb-2',
                ['data-region' => 'catquizlab-exposure-source']
            )
            . $chart->render();
    }

    /**
     * The SE target the filtered runs were configured with, when they agree on one.
     *
     * @return float|null
     */
    protected function target_se(): ?float {
        $targets = $this->design()['setargets'];

        // Drawing one target line when the runs used several would misrepresent
        // all but one of them.
        return count($targets) === 1 ? reset($targets) : null;
    }

    /**
     * The root mean squared error of a set of observations.
     *
     * @param mixed[] $rows Observations.
     * @return float
     */
    protected function rmse(array $rows): float {
        $sum = 0.0;
        $n = 0;
        foreach ($rows as $row) {
            $sum += $row['error'] ** 2;
            $n++;
        }

        return $n > 0 ? sqrt($sum / $n) : 0.0;
    }

    /**
     * Format a statistic as mean with its 95% interval.
     *
     * @param mixed[] $stat A block from {@see results_query::describe_values()}.
     * @return string
     */
    protected function format_stat(array $stat): string {
        if (($stat['mean'] ?? null) === null) {
            return '—';
        }
        $mean = format_float($stat['mean'], 3);
        if (($stat['ci95lo'] ?? null) === null) {
            // With a single person there is no interval, and showing one would
            // suggest a precision that is not there: "CI n/a", said (#127 req. 5).
            return $mean . ' <span class="text-muted small" data-region="catquizlab-ci-na" title="'
                . s(get_string('dispersion:na', 'local_catquizlab')) . '">[' . get_string('dispersion:nashort', 'local_catquizlab')
                . ']</span>';
        }

        return $mean . ' <span class="text-muted small">['
            . format_float($stat['ci95lo'], 3) . '; ' . format_float($stat['ci95hi'], 3) . ']</span>';
    }

    /**
     * Format a runtime statistic as a span of time.
     *
     * An attempt that took four seconds reads as seconds; one that took an hour
     * and a half reads as an hour and a half rather than as 5400 s. The reader
     * is asking how long it took, not counting.
     *
     * @param mixed[] $stat A block from {@see results_query::describe_values()}.
     * @return string
     */
    protected function format_runtime(array $stat): string {
        if ($stat['mean'] === null || $stat['mean'] <= 0) {
            return '—';
        }

        return \local_catquizlab\local\duration::human($stat['mean'] / 1000);
    }

    /**
     * Format a number, or an em dash when it is not available.
     *
     * @param mixed $value The value.
     * @param int $decimals Decimal places.
     * @return string
     */
    protected function format_number($value, int $decimals = 4): string {
        return $value === null ? '—' : format_float((float) $value, $decimals);
    }

    /**
     * A labelled select element for the filter bar.
     *
     * @param string $name The field name.
     * @param mixed[] $options The options.
     * @param string $label The accessible label.
     * @return string
     */
    protected function select(string $name, array $options, string $label): string {
        $current = $this->filter[$name] ?? '';

        return \html_writer::div(
            \html_writer::tag('label', $label, [
                'for' => 'catlabfilter_' . $name,
                'class' => 'small text-muted d-block mb-0',
            ])
            . menu::select($options, $name, $current, false, [
                'class' => bs::select(true),
                'id'    => 'catlabfilter_' . $name,
            ]),
            'me-3 mb-2'
        );
    }
}

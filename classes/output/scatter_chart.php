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
 * A scatterplot rendered as inline SVG.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\output;

/**
 * Draws a scatterplot with labelled axes and reference lines.
 *
 * Moodle's chart API covers bars, lines and pies but not scatter, and the
 * results specification asks for several: estimate against ground truth with an
 * identity line, error against ground truth with a zero line, standard error
 * against test length with the SE targets. Those are the plots where a reader
 * sees bias and spread directly, so they are worth drawing rather than
 * approximating with a bar chart.
 *
 * The output is static inline SVG. It needs no JavaScript, prints, and survives
 * being copied into a document. Every plot carries a title, a description and an
 * accompanying summary table; the visual and the table come from the same
 * values.
 *
 * The point markers are what a screen reader meets of the drawing (#143 AK7, #144 AK6/AK9): each one an image
 * with the description its tooltip shows — how many points, where exactly, whose. Axes, ticks, reference lines and
 * traces are hidden from assistive technology; the title, the description and the axis labels name what they show.
 * The markers of a plot are one stop in the tab order; with amd/src/plot_points.js the arrow keys go from marker
 * to marker, in the order of x and then y, and the marker's description is shown beneath the plot.
 */
class scatter_chart {
    /** @var int Plot width in user units. */
    protected const WIDTH = 640;

    /** @var int Plot height in user units. */
    protected const HEIGHT = 380;

    /** @var int Left margin, leaving room for the y axis labels. */
    protected const MARGIN_LEFT = 62;

    /** @var int Bottom margin, leaving room for the x axis labels. */
    protected const MARGIN_BOTTOM = 52;

    /** @var int Top margin. */
    protected const MARGIN_TOP = 18;

    /** @var int Right margin. */
    protected const MARGIN_RIGHT = 18;

    /** @var float Estimated width of a character, in em, for keeping labels inside the drawing. */
    protected const LABEL_EM = 0.6;

    /** @var int Space kept free at the left and right edge of the drawing, for labels. */
    protected const LABEL_PAD = 4;

    /** @var array{x: float, y: float, label: string}[] The points. */
    protected array $points = [];

    /** @var array<mixed> The reference lines. */
    protected array $references = [];

    /** @var string The x axis label, including its unit. */
    protected string $xlabel = '';

    /** @var string The y axis label, including its unit. */
    protected string $ylabel = '';

    /** @var string The accessible title. */
    protected string $title = '';

    /** @var string The accessible description: what one point is. */
    protected string $description = '';

    /** @var string How the x axis is scaled: one of axis_scale's modes. */
    protected string $xmode = axis_scale::LINEAR;

    /** @var string How the y axis is scaled. */
    protected string $ymode = axis_scale::LINEAR;

    /** @var array<mixed> Axis options: xatleast, yatleast, xfromzero, yfromzero, xlocal, ylocal. */
    protected array $axisoptions = [];

    /** @var array<array<mixed>> Several traces in one plot: label, group, points (#109). */
    protected array $series = [];

    /** @var array<mixed>|null Fixed axis ranges: xmin, xmax, ymin, ymax, any of them. */
    protected ?array $fixed = null;

    /** @var bool Whether the keyboard module for the markers has been asked for on this page. */
    protected static bool $keyboard = false;

    /** @var string[] Colours by group, distinguishable in print as on screen. */
    protected const PALETTE = ['#1b9e77', '#d95f02', '#7570b3', '#e7298a', '#66a61e', '#e6ab02', '#a6761d', '#666666'];

    /**
     * Add one trace, drawn as a joined line (#109).
     *
     * Traces of the same group share a colour and one legend entry.
     *
     * @param string $label What the trace is (sitting, strategy, run …).
     * @param string $group What colours and names it in the legend.
     * @param mixed[][] $points Its points in order; points without a value are skipped.
     * @return self
     */
    public function add_series(string $label, string $group, array $points): self {
        $clean = [];
        foreach ($points as $point) {
            if (isset($point['x'], $point['y']) && is_numeric($point['x']) && is_numeric($point['y'])) {
                $clean[] = ['x' => (float) $point['x'], 'y' => (float) $point['y']];
            }
        }
        $this->series[] = ['label' => $label, 'group' => $group, 'points' => $clean];

        return $this;
    }

    /**
     * Fix the axis ranges by hand; unset ones follow the data.
     *
     * @param mixed[] $fixed xmin, xmax, ymin, ymax — numbers or null.
     * @return self
     */
    public function set_fixed_bounds(array $fixed): self {
        $this->fixed = array_filter($fixed, static fn($v): bool => $v !== null && $v !== '' && is_numeric($v));

        return $this;
    }

    /** @var string The kind of plot, for export file names and metadata (#108). */
    protected string $plottype = '';

    /** @var string Experiment or run context for the file name. */
    protected string $context = '';

    /** @var array<mixed> The selected filters, for the metadata. */
    protected array $filters = [];

    /** @var string The axis profile applied, if any. */
    protected string $profile = '';

    /** @var array<mixed> Hand-set tick spacing: x, y. */
    protected array $spacing = [];

    /** @var array<array<mixed>> The data behind the plot, for the CSV export. */
    protected array $exportrows = [];

    /** @var array<mixed> The settings of the last drawing, for its metadata and JSON. */
    protected array $settings = [];

    /**
     * Name the plot for its export (#108).
     *
     * @param string $type The plot type, such as "recovery".
     * @param string $context The experiment or run context, such as "exp12".
     * @param mixed[] $filters The filters in force.
     * @param mixed[][] $rows The data behind the plot, for the CSV.
     * @return self
     */
    public function set_export(string $type, string $context, array $filters, array $rows = []): self {
        $this->plottype = $type;
        $this->context = $context;
        $this->filters = $filters;
        $this->exportrows = $rows;

        return $this;
    }

    /** @var string[] Notes beneath the plot. */
    protected array $notes = [];

    /**
     * A note beneath the plot, such as how many values lie outside the scale range.
     *
     * @param string $note The note.
     * @return self
     */
    public function add_note(string $note): self {
        $this->notes[] = $note;

        return $this;
    }

    /** @var bool Whether y spans only the 1st to 99th percentile (#105, section 6). */
    protected bool $robust = false;

    /** @var int Points outside the displayed range in the last drawing. */
    protected int $hidden = 0;

    /** @var array<array<mixed>> Points given with a value that is not a finite number (NaN, ±INF): said and exported, not drawn. */
    protected array $nonfinite = [];

    /** @var float Radius of the marker of a single point, in SVG units. */
    public const BASE_RADIUS = 2.5;

    /** @var string The documented size function of a marker standing for n identical points (#143). */
    public const SIZE_FUNCTION = 'r = 2.5 * sqrt(1 + ln(n)); area proportional to 1 + ln(n)';

    /**
     * The radius of a marker for n points on the same coordinates: its area grows with 1 + ln n.
     *
     * One point keeps the radius it always had; 625 identical points are a marker 2.8 times as wide, not 25 —
     * readable as "many" without covering the plot.
     *
     * @param int $n Points the marker stands for.
     * @return float
     */
    public static function marker_radius(int $n): float {
        return round(self::BASE_RADIUS * sqrt(1 + log(max(1, $n))), 2);
    }

    /**
     * Points grouped by their exact coordinates.
     *
     * Exact means the stored values, bit for bit, not a rounding of them and not the pixels (#143): 625.0 and
     * 625.0000000004 are two markers, and two sittings 0.001 apart in their standard error remain two markers. The
     * only identification is −0 with +0, which are the same number. Tolerance binning is deliberately not offered
     * here; a plot that wanted it would need its own, separately labelled option.
     *
     * The result does not depend on the order of the input: markers are sorted by x, then y, and a marker's label
     * is the first of its members' labels in byte order, with every member's label kept in 'labels' (sorted), so
     * the provenance of a marker is complete and the same however the rows arrived.
     *
     * @param mixed[][] $points Points with x, y and label.
     * @return list<array{x: float, y: float, n: int, label: string, labels: list<string>}> Each with x, y, n, label and
     *     labels.
     */
    public static function clusters(array $points): array {
        $out = [];
        foreach ($points as $point) {
            // Adding +0.0 turns −0.0 into +0.0 (IEEE 754); every other value is unchanged.
            $x = (float) $point['x'] + 0.0;
            $y = (float) $point['y'] + 0.0;
            $key = pack('E', $x) . pack('E', $y);
            if (!isset($out[$key])) {
                $out[$key] = ['x' => $x, 'y' => $y, 'n' => 0, 'label' => '', 'labels' => []];
            }
            $out[$key]['n']++;
            $out[$key]['labels'][] = (string) ($point['label'] ?? '');
        }
        foreach ($out as &$cluster) {
            sort($cluster['labels'], SORT_STRING);
            $cluster['label'] = $cluster['labels'][0];
        }
        unset($cluster);
        $out = array_values($out);
        usort($out, static fn(array $a, array $b): int => [$a['x'], $a['y']] <=> [$b['x'], $b['y']]);

        return $out;
    }

    /**
     * A number for a marker's description: as it is up to four decimals, otherwise rounded and marked "≈" (#143 AK4).
     *
     * Exact values stay exact (625, 0.3, −0.25); a value that four decimals cannot hold is not passed off as one
     * that they can — 625.0000000004 reads "≈625", not "625". The exact value is in the marker's data-x/data-y and
     * in the CSV.
     *
     * @param float $value The value.
     * @return string
     */
    public static function readable(float $value): string {
        $rounded = round($value, 4);
        $text = rtrim(rtrim(number_format($rounded, 4, '.', ''), '0'), '.');
        if ($text === '-0') {
            $text = '0';
        }

        return ($rounded == $value ? '' : '≈') . $text;
    }

    /**
     * What a marker says, in its tooltip and to a screen reader: how many points, where, whose.
     *
     * @param mixed[] $cluster From clusters(). (Shape: array{x: float, y: float, n: int, label: string, labels: list<string>}.)
     * @return string
     */
    public static function marker_text(array $cluster): string {
        $n = (int) $cluster['n'];
        $at = ['n' => $n, 'x' => self::readable((float) $cluster['x']), 'y' => self::readable((float) $cluster['y'])];
        if ($n <= 1) {
            $label = (string) $cluster['label'];
            return get_string(
                $label === '' ? 'chart:pointonly' : 'chart:pointlabel',
                'local_catquizlab',
                (object) ($at + ['label' => $label])
            );
        }
        // One label when all members share it; otherwise every member's, in order, each once with how often it
        // stands there (#143, #144): a tooltip naming one person or subscale and counting the rest kept the
        // others from a reader who cannot see the export.
        // The members' labels, as clusters() gives them.
        /** @var list<string> $labels */
        $labels = $cluster['labels'];
        $counted = array_count_values($labels);
        $others = count($counted) - 1;
        $named = [];
        foreach ($counted as $member => $times) {
            $named[] = $member . ($times > 1 ? ' ×' . $times : '');
        }

        return get_string(
            $others > 0 ? 'chart:clusterlabelmixed' : 'chart:clusterlabel',
            'local_catquizlab',
            (object) ($at + ['label' => $cluster['label'], 'others' => $others, 'labels' => implode('; ', $named)])
        );
    }

    /**
     * A number as it is stored: the shortest text that reads back as the same float.
     *
     * PHP's string conversion rounds to 14 significant digits, so 625.0000000004 would be written as 625 — the
     * marker's data attributes would then claim a value it does not have (#143).
     *
     * @param float $value The value.
     * @return string
     */
    public static function exact(float $value): string {
        for ($digits = 15; $digits < 17; $digits++) {
            $text = sprintf('%.' . $digits . 'G', $value);
            if ((float) $text === $value) {
                return $text;
            }
        }

        return sprintf('%.17G', $value);
    }

    /**
     * A robust y range: the 1st to the 99th percentile, so that a few outliers
     * do not flatten the rest. Points outside it are not drawn but counted,
     * and the count is said beneath the plot.
     *
     * @param bool $robust Whether to.
     * @return self
     */
    public function set_robust(bool $robust = true): self {
        $this->robust = $robust;

        return $this;
    }

    /**
     * Keep a drawing for its PDF export, under a key (#108, #147).
     *
     * The PDF endpoint renders only drawings this plugin made for this session, never SVG sent by a browser. They
     * used to be kept in the session itself, the last 24: a page of large plots put megabytes into the session, which
     * every following request of that user loaded and wrote back — and a tab with more plots than that lost the PDFs
     * of its first ones. They are kept in an application cache now, under a key bound to the session, for a day.
     *
     * @param string $drawing The SVG.
     * @param string $name The file name.
     * @return string The key.
     */
    public static function keep_for_pdf(string $drawing, string $name): string {
        global $SESSION;

        $key = substr(sha1($drawing), 0, 16);
        \cache::make('local_catquizlab', 'plotdrawings')->set(self::pdf_cache_key($key), ['svg' => $drawing, 'name' => $name]);
        // What earlier versions kept in the session goes with the first drawing kept the new way.
        unset($SESSION->local_catquizlab_plots);

        return $key;
    }

    /**
     * A drawing kept for its PDF in this session, or null.
     *
     * @param string $key The key {@see keep_for_pdf()} returned.
     * @return array<mixed>|null svg and name.
     */
    public static function kept_for_pdf(string $key): ?array {
        $kept = \cache::make('local_catquizlab', 'plotdrawings')->get(self::pdf_cache_key($key));

        return is_array($kept) && isset($kept['svg']) ? $kept : null;
    }

    /**
     * The cache key of a drawing: only the session that drew it finds it.
     *
     * @param string $key The drawing's key.
     * @return string
     */
    protected static function pdf_cache_key(string $key): string {
        return hash('sha256', session_id() . '|' . $key);
    }

    /**
     * The settings of the last drawing: plot type, axes with their ranges and ticks.
     *
     * @return array<mixed>
     */
    public function last_settings(): array {
        if ($this->settings === []) {
            $this->drawing();
        }

        return $this->settings;
    }

    /** @var string Controls shown beneath the plot (its axis settings). */
    protected string $controls = '';

    /**
     * Controls to show beneath the plot.
     *
     * @param string $html The controls.
     * @return self
     */
    public function set_controls(string $html): self {
        $this->controls = $html;

        return $this;
    }

    /**
     * Force the axes symmetric around 0 (#108): y always, x unless it counts.
     *
     * @return self
     */
    public function force_symmetric(): self {
        if ($this->xmode !== axis_scale::INTEGER) {
            $this->xmode = axis_scale::SYMMETRIC;
        }
        $this->ymode = axis_scale::SYMMETRIC;

        return $this;
    }

    /**
     * Tick spacing set by hand; null leaves an axis to its rules.
     *
     * @param float|null $x Spacing on x.
     * @param float|null $y Spacing on y.
     * @return self
     */
    public function set_tick_spacing(?float $x, ?float $y): self {
        $this->spacing = array_filter(['x' => $x, 'y' => $y], static fn($v): bool => $v !== null && $v > 0);

        return $this;
    }

    /**
     * Record which axis profile was applied, for the metadata.
     *
     * @param string $profile The profile's name.
     * @return self
     */
    public function set_profile(string $profile): self {
        $this->profile = $profile;

        return $this;
    }

    /**
     * The export file name: plot type, context, timestamp.
     *
     * @return string
     */
    protected function filename(): string {
        return clean_filename(implode('-', array_filter([
            'catquizlab', $this->plottype, $this->context, date('Ymd-His'),
        ])));
    }

    /**
     * The spacing of a tick sequence.
     *
     * @param float[] $ticks The ticks.
     * @return float|null
     */
    protected static function spacing(array $ticks): ?float {
        return count($ticks) > 1 ? round($ticks[1] - $ticks[0], 6) : null;
    }

    /** @var string What the plot is based on, shown beneath it (#105, section 9). */
    protected string $basis = '';

    /**
     * Say what the plot is based on: experiment, runs, strategy, model, n, range, filter.
     *
     * @param string $basis The text.
     * @return self
     */
    public function set_basis(string $basis): self {
        $this->basis = $basis;

        return $this;
    }

    /** @var bool Whether the points form a sequence to be joined by a line. */
    protected bool $connected = false;

    /** @var array<array<mixed>> An uncertainty band: x, lower and upper y per point. */
    protected array $band = [];

    /** @var string What the band shows, for its legend. */
    protected string $bandlabel = '';

    /**
     * Join the points by a line, in the order given: a trajectory, not a cloud.
     *
     * @param bool $connected Whether to.
     * @return self
     */
    public function set_connected(bool $connected = true): self {
        $this->connected = $connected;

        return $this;
    }

    /**
     * Shade a band around the points, such as estimate ± standard error.
     *
     * @param mixed[][] $band Per point: x, lo, hi.
     * @param string $label What it shows.
     * @return self
     */
    public function add_band(array $band, string $label): self {
        $this->band = array_values(array_filter($band, static fn(array $b): bool =>
            isset($b['x'], $b['lo'], $b['hi']) && is_numeric($b['lo']) && is_numeric($b['hi'])));
        $this->bandlabel = $label;

        return $this;
    }

    /**
     * How the axes are scaled (#105).
     *
     * Logit quantities (ability, error, deviation) symmetric around 0; counts
     * (test length, step) as integers; anything else linear with round ticks.
     *
     * @param string $x Mode of the x axis.
     * @param string $y Mode of the y axis.
     * @param mixed[] $options xatleast / yatleast: a half-range a symmetric axis
     *     covers at least; xfromzero / yfromzero: include 0; xlocal / ylocal:
     *     centre an integer axis on values that lie close together (#143).
     *     Points are never moved: identical ones share a density marker.
     * @return self
     */
    public function set_axes(string $x, string $y, array $options = []): self {
        $this->xmode = $x;
        $this->ymode = $y;
        $this->axisoptions = $options;

        return $this;
    }

    /**
     * Construct a plot.
     *
     * @param string $title The plot title.
     * @param string $xlabel The x axis label including its unit.
     * @param string $ylabel The y axis label including its unit.
     */
    public function __construct(string $title, string $xlabel, string $ylabel) {
        $this->title = $title;
        $this->xlabel = $xlabel;
        $this->ylabel = $ylabel;
    }

    /**
     * Add the points.
     *
     * @param mixed[] $points Each with numeric 'x' and 'y'.
     * @return self
     */
    public function set_points(array $points): self {
        $this->points = [];
        $this->nonfinite = [];
        foreach ($points as $point) {
            if (isset($point['x'], $point['y']) && is_numeric($point['x']) && is_numeric($point['y'])) {
                // Not a number or infinite: nowhere to draw it, so it is counted and said, not drawn at an edge.
                if (!is_finite((float) $point['x']) || !is_finite((float) $point['y'])) {
                    $this->nonfinite[] = ['x' => (float) $point['x'], 'y' => (float) $point['y'],
                        'label' => (string) ($point['label'] ?? '')];
                    continue;
                }
                $this->points[] = [
                    'x' => (float) $point['x'],
                    'y' => (float) $point['y'],
                    // What the point is, as a tooltip (#105): person, scale, values.
                    'label' => (string) ($point['label'] ?? ''),
                ];
            }
        }

        return $this;
    }

    /**
     * State what a single point represents, so an aggregated point is not read
     * as an individual observation.
     *
     * @param string $description The description.
     * @return self
     */
    public function set_description(string $description): self {
        $this->description = $description;

        return $this;
    }

    /**
     * Add the identity line y = x.
     *
     * @param string $label The line label.
     * @return self
     */
    public function add_identity_line(string $label): self {
        $this->references[] = ['kind' => 'identity', 'label' => $label];

        return $this;
    }

    /**
     * Add the zero axes x = 0 and y = 0, where 0 is in range: for signed values, where the sign is the reading (#144).
     *
     * @return self
     */
    public function add_zero_axes(): self {
        $this->references[] = ['kind' => 'zero', 'label' => ''];

        return $this;
    }

    /**
     * Add a horizontal reference line.
     *
     * @param float $y The y value.
     * @param string $label The line label.
     * @return self
     */
    public function add_horizontal_line(float $y, string $label): self {
        $this->references[] = ['kind' => 'horizontal', 'value' => $y, 'label' => $label];

        return $this;
    }

    /**
     * Render the plot as inline SVG.
     *
     * @return string The SVG markup, or an empty-state notice when there is nothing to plot.
     */
    public function render(): string {
        $svg = $this->drawing();
        if (strpos($svg, '<svg') === false) {
            return $svg;
        }
        if (strpos($svg, 'data-region="point"') !== false) {
            // The markers from the keyboard (#143 AK7): one tab stop, the arrow keys within; what the focused marker
            // stands for is shown beneath the drawing for those who see it (a screen reader says it already).
            $svg = \html_writer::div(
                $svg
                . \html_writer::div('', 'small fw-bold mt-1', [
                    'data-region' => 'catquizlab-point-readout', 'aria-hidden' => 'true', 'hidden' => 'hidden',
                ])
                . \html_writer::div(get_string('chart:pointkeys', 'local_catquizlab'), 'small text-muted mt-1', [
                    'data-region' => 'catquizlab-point-keys',
                ]),
                '',
                ['data-region' => 'catquizlab-chart-points']
            );
            self::keyboard();
        }
        if ($this->hidden > 0) {
            $svg .= \html_writer::div(get_string('chart:hiddenpoints', 'local_catquizlab', (object) [
                'hidden' => $this->hidden,
                'total' => count($this->points),
                'why' => get_string($this->robust ? 'chart:robustrange' : 'chart:manualrange', 'local_catquizlab'),
            ]), 'small text-muted mt-1', ['data-region' => 'catquizlab-hidden-points']);
        }
        if ($this->nonfinite !== []) {
            $svg .= \html_writer::div(
                get_string('chart:nonfinitepoints', 'local_catquizlab', count($this->nonfinite)),
                'small text-muted mt-1',
                ['data-region' => 'catquizlab-nonfinite-points']
            );
        }
        if ($this->notes !== []) {
            foreach ($this->notes as $note) {
                $svg .= \html_writer::div(s($note), 'small text-muted mt-1', ['data-region' => 'catquizlab-plot-note']);
            }
        }
        if ($this->basis !== '') {
            $svg .= \html_writer::div(s($this->basis), 'small text-muted mt-1', ['data-region' => 'catquizlab-plot-basis']);
        }
        // Every plot exportable from where it is shown (#108).
        if ($this->plottype !== '') {
            $rows = $this->exportrows;
            if ($rows === []) {
                // Without rows of its own, a plot exports what it draws.
                foreach (array_merge($this->points, $this->nonfinite) as $point) {
                    $rows[] = ['series' => '', 'x' => $point['x'], 'y' => $point['y'], 'label' => $point['label'] ?? ''];
                }
                foreach ($this->series as $trace) {
                    foreach ($trace['points'] as $point) {
                        $rows[] = ['series' => $trace['label'], 'x' => $point['x'], 'y' => $point['y'], 'label' => $trace['group']];
                    }
                }
            }
            $svg .= $this->download_links($this->filename(), $rows);
        }
        $svg .= $this->controls;

        return $svg;
    }

    /**
     * Asks once per page for the module that moves between markers with the arrow keys.
     *
     * @return void
     */
    protected static function keyboard(): void {
        // Early in a script there may be no page yet: read, not assumed.
        $page = $GLOBALS['PAGE'] ?? null;
        if (self::$keyboard || (defined('CLI_SCRIPT') && CLI_SCRIPT) || !$page instanceof \moodle_page) {
            return;
        }
        try {
            $page->requires->js_call_amd('local_catquizlab/plot_points', 'init');
            self::$keyboard = true;
        } catch (\Throwable $e) {
            // A page past its header can no longer take a module; the markers still take the focus and say what
            // they are, only the arrow keys do not move between them.
            debugging('Plot keyboard module not loaded: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * The SVG alone: a file of its own, with its settings as metadata (#108).
     *
     * Text as text, points and lines as vector elements — nothing rasterised.
     *
     * @return string
     */
    protected function drawing(): string {
        $seriespoints = [];
        foreach ($this->series as $trace) {
            $seriespoints = array_merge($seriespoints, $trace['points']);
        }
        if ($this->points === [] && $seriespoints === []) {
            return \html_writer::div(
                get_string('chart:nodata', 'local_catquizlab'),
                'alert alert-info'
            );
        }

        $bounds = $this->bounds();
        $this->hidden = 0;
        $visible = [];
        foreach ($this->points as $point) {
            // Outside the displayed range — a robust or a hand-set one — a
            // point is not drawn at the edge, where it would read as a value
            // there, but counted and named beneath the plot.
            if (
                $point['y'] < $bounds['ymin'] - 1e-9 || $point['y'] > $bounds['ymax'] + 1e-9
                || $point['x'] < $bounds['xmin'] - 1e-9 || $point['x'] > $bounds['xmax'] + 1e-9
            ) {
                $this->hidden++;
                continue;
            }
            $visible[] = $point;
        }
        $clusters = self::clusters($visible);
        $plotwidth = self::WIDTH - self::MARGIN_LEFT - self::MARGIN_RIGHT;
        $plotheight = self::HEIGHT - self::MARGIN_TOP - self::MARGIN_BOTTOM;
        // With an identity line the plotting area is square: the same range on
        // both axes only makes y = x a 45° line if a unit is as long on one
        // axis as on the other (AXIS-003). 560 × 310 had it at about 29°.
        if ($this->has_identity()) {
            $plotwidth = $plotheight;
        }

        $sx = static function (float $x) use ($bounds, $plotwidth): float {
            $span = $bounds['xmax'] - $bounds['xmin'];
            $t = $span > 0 ? ($x - $bounds['xmin']) / $span : 0.5;
            return self::MARGIN_LEFT + $t * $plotwidth;
        };
        $sy = static function (float $y) use ($bounds, $plotheight): float {
            $span = $bounds['ymax'] - $bounds['ymin'];
            $t = $span > 0 ? ($y - $bounds['ymin']) / $span : 0.5;
            return self::MARGIN_TOP + (1 - $t) * $plotheight;
        };

        $titleid = 'catlabtitle' . uniqid();
        $descid = 'catlabdesc' . uniqid();

        $this->settings = [
            'plot_type'   => $this->plottype,
            'title'       => $this->title,
            'data_source' => $this->basis,
            'filters'     => $this->filters,
            'axis'        => [
                'x' => ['label' => $this->xlabel, 'mode' => $this->has_identity() ? 'shared' : $this->xmode,
                    'min' => $bounds['xmin'], 'max' => $bounds['xmax'], 'ticks' => $bounds['xticks'],
                    'tick_spacing' => self::spacing($bounds['xticks'])],
                'y' => ['label' => $this->ylabel, 'mode' => $this->has_identity() ? 'shared' : $this->ymode,
                    'min' => $bounds['ymin'], 'max' => $bounds['ymax'], 'ticks' => $bounds['yticks'],
                    'tick_spacing' => self::spacing($bounds['yticks'])],
                'manual' => $this->fixed === null || $this->fixed === [] ? null : $this->fixed,
                'robust' => $this->robust,
                'profile' => $this->profile,
            ],
            // What the markers stand for, so the figure can be checked against its data (#143).
            'markers'     => [
                'points'  => count($visible),
                'markers' => count($clusters),
                'largest' => $clusters === [] ? 0 : max(array_column($clusters, 'n')),
                'hidden'  => $this->hidden,
                'size'    => self::SIZE_FUNCTION,
            ],
            'exported' => date('c'),
        ];
        $metadata = '<metadata>' . s((string) json_encode($this->settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            . '</metadata>';
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . self::WIDTH . ' ' . self::HEIGHT . '" '
            . 'class="local-catquizlab-chart" '
            // A group, not an image (#143 AK7): an image hides its parts, and the markers are what a screen reader
            // has to reach. Without markers there is nothing inside to reach, and the drawing stays one image.
            . ($clusters !== [] ? 'role="group" aria-roledescription="'
                . s(get_string('chart:roledescription', 'local_catquizlab')) . '" ' : 'role="img" ')
            . 'aria-labelledby="' . $titleid . ' ' . $descid . '" '
            . 'style="max-width:100%;height:auto;">' . $metadata;
        $svg .= '<title id="' . $titleid . '">' . s($this->title) . '</title>';
        $svg .= '<desc id="' . $descid . '">' . s($this->description) . '</desc>';

        // What only the eye needs — axes, ticks, reference lines, traces, legend — is hidden from assistive
        // technology; it would be read as a run of loose numbers. The title, the description and the axis labels
        // say what it shows.
        $svg .= '<g aria-hidden="true">';

        // Axes.
        $svg .= $this->line(
            self::MARGIN_LEFT,
            self::MARGIN_TOP + $plotheight,
            self::MARGIN_LEFT + $plotwidth,
            self::MARGIN_TOP + $plotheight,
            '#666',
            1
        );
        $svg .= $this->line(
            self::MARGIN_LEFT,
            self::MARGIN_TOP,
            self::MARGIN_LEFT,
            self::MARGIN_TOP + $plotheight,
            '#666',
            1
        );

        // Ticks with their values, so a reader can put numbers on the points.
        foreach ($bounds['xticks'] as $value) {
            $x = $sx($value);
            $svg .= $this->line($x, self::MARGIN_TOP + $plotheight, $x, self::MARGIN_TOP + $plotheight + 5, '#666', 1);
            $svg .= $this->text($x, self::MARGIN_TOP + $plotheight + 18, self::format($value), 'middle');
        }
        foreach ($bounds['yticks'] as $value) {
            $y = $sy($value);
            $svg .= $this->line(self::MARGIN_LEFT - 5, $y, self::MARGIN_LEFT, $y, '#666', 1);
            $svg .= $this->text(self::MARGIN_LEFT - 9, $y + 4, self::format($value), 'end');
        }

        // Reference lines, drawn under the points.
        foreach ($this->references as $reference) {
            if ($reference['kind'] === 'zero') {
                // Thin and grey: a frame of reference for the sign, beneath the identity line and the points.
                if ($bounds['xmin'] < 0 && $bounds['xmax'] > 0) {
                    $svg .= str_replace('/>', ' data-region="zero-axis-x"/>', $this->line(
                        $sx(0.0),
                        self::MARGIN_TOP,
                        $sx(0.0),
                        self::MARGIN_TOP + $plotheight,
                        '#888',
                        1
                    ));
                }
                if ($bounds['ymin'] < 0 && $bounds['ymax'] > 0) {
                    $svg .= str_replace('/>', ' data-region="zero-axis-y"/>', $this->line(
                        self::MARGIN_LEFT,
                        $sy(0.0),
                        self::MARGIN_LEFT + $plotwidth,
                        $sy(0.0),
                        '#888',
                        1
                    ));
                }
            } else if ($reference['kind'] === 'identity') {
                $lo = max($bounds['xmin'], $bounds['ymin']);
                $hi = min($bounds['xmax'], $bounds['ymax']);
                $svg .= str_replace(
                    '/>',
                    ' data-region="identity-line"/>',
                    $this->line($sx($lo), $sy($lo), $sx($hi), $sy($hi), '#c0392b', 1.5, '6,4')
                );
                $svg .= $this->text(
                    $sx($hi) - 4,
                    $sy($hi) - 6,
                    $reference['label'],
                    'end',
                    '#c0392b'
                );
            } else {
                $y = $sy((float) $reference['value']);
                $svg .= $this->line(self::MARGIN_LEFT, $y, self::MARGIN_LEFT + $plotwidth, $y, '#2980b9', 1.5, '6,4');
                $svg .= $this->text(self::MARGIN_LEFT + $plotwidth - 4, $y - 6, $reference['label'], 'end', '#2980b9');
            }
        }

        // Points. Semi-transparent, because overplotting is the norm with a
        // few hundred replications and solid dots would hide the density.
        // Several traces (#109): one colour per group, joined in order, and a
        // legend naming each group once.
        $groups = [];
        foreach ($this->series as $trace) {
            if (!isset($groups[$trace['group']])) {
                $groups[$trace['group']] = self::PALETTE[count($groups) % count(self::PALETTE)];
            }
            $colour = $groups[$trace['group']];
            $coords = [];
            foreach ($trace['points'] as $point) {
                $coords[] = round($sx($point['x']), 2) . ',' . round($sy($point['y']), 2);
            }
            if (count($coords) >= 2) {
                $svg .= '<polyline points="' . implode(' ', $coords) . '" fill="none" stroke="' . $colour
                    . '" stroke-width="1.6" stroke-opacity="0.85" data-region="series"><title>' . s($trace['label'])
                    . '</title></polyline>';
            }
            foreach ($trace['points'] as $point) {
                $svg .= '<circle cx="' . round($sx($point['x']), 2) . '" cy="' . round($sy($point['y']), 2)
                    . '" r="2.5" fill="' . $colour . '"><title>' . s($trace['label']) . '</title></circle>';
            }
        }
        $row = 0;
        foreach ($groups as $group => $colour) {
            $ly = self::MARGIN_TOP + 12 + 16 * $row++;
            $svg .= '<rect x="' . (self::MARGIN_LEFT + 10) . '" y="' . ($ly - 8) . '" width="12" height="3"'
                . ' fill="' . $colour . '"/>';
            $svg .= $this->text(self::MARGIN_LEFT + 27, $ly - 3, (string) $group, 'start', $colour);
        }

        // The band first, then the line, then the points on top.
        if (count($this->band) >= 2) {
            $upper = [];
            $lower = [];
            foreach ($this->band as $b) {
                $upper[] = round($sx((float) $b['x']), 2) . ',' . round($sy((float) $b['hi']), 2);
                $lower[] = round($sx((float) $b['x']), 2) . ',' . round($sy((float) $b['lo']), 2);
            }
            $svg .= '<polygon points="' . implode(' ', array_merge($upper, array_reverse($lower)))
                . '" fill="#2c7fb8" fill-opacity="0.15" stroke="none" data-region="band"><title>'
                . s($this->bandlabel) . '</title></polygon>';
        }
        if ($this->connected && count($this->points) >= 2) {
            $coords = [];
            foreach ($this->points as $point) {
                $coords[] = round($sx($point['x']), 2) . ',' . round($sy($point['y']), 2);
            }
            $svg .= '<polyline points="' . implode(' ', $coords) . '" fill="none" stroke="#2c3e50" stroke-width="1.5"'
                . ' stroke-opacity="0.8" data-region="trajectory"/>';
        }

        $svg .= '</g>';

        // Points are drawn where they are (#143): no sideways spread. Points on exactly the same coordinates
        // become one marker whose area grows with the logarithm of their number, labelled with that number, so a
        // test length of 625 stays 625 and two hundred equal sittings do not read as one.
        // Every marker says how many points it stands for, where exactly and whose (#143 AK4) — as its tooltip and, as
        // an image of its own, to a screen reader. The first marker is the plot's stop in the tab order (#143 AK7).
        foreach ($clusters as $index => $cluster) {
            $n = (int) $cluster['n'];
            $text = s(self::marker_text($cluster));
            $svg .= '<circle cx="' . round($sx($cluster['x']), 2) . '" cy="' . round($sy($cluster['y']), 2)
                . '" r="' . self::marker_radius($n) . '" fill="#2c3e50" fill-opacity="' . ($n > 1 ? '0.6' : '0.45') . '"'
                . ' role="img" tabindex="' . ($index === 0 ? '0' : '-1') . '" aria-label="' . $text . '"'
                . ' data-x="' . self::exact($cluster['x']) . '" data-y="' . self::exact($cluster['y']) . '"'
                . ' data-count="' . $n . '" data-region="point"><title>' . $text . '</title></circle>';
        }

        // Axis labels.
        $svg .= $this->text(
            self::MARGIN_LEFT + $plotwidth / 2,
            self::HEIGHT - 8,
            $this->xlabel,
            'middle'
        );
        $svg .= '<text x="14" y="' . (self::MARGIN_TOP + $plotheight / 2) . '" text-anchor="middle" '
            . 'font-size="12" fill="#333" transform="rotate(-90 14 '
            . (self::MARGIN_TOP + $plotheight / 2) . ')">' . s($this->ylabel) . '</text>';

        $svg .= '</svg>';

        return $svg;
    }

    /**
     * The plot as a downloadable SVG and its data as CSV (#109, #108).
     *
     * @param string $basename File name without extension.
     * @param mixed[][] $rows The data behind the plot, one array per row.
     * @return string Links, or '' when there is nothing drawn.
     */
    public function download_links(string $basename, array $rows): string {
        $drawing = $this->drawing();
        if (strpos($drawing, '<svg') === false) {
            return '';
        }
        $drawing = substr($drawing, (int) strpos($drawing, '<svg'));
        $end = strpos($drawing, '</svg>');
        if ($end === false) {
            return '';
        }
        $drawing = substr($drawing, 0, $end + 6);
        $csv = '';
        if ($rows !== []) {
            $handle = fopen('php://temp', 'r+');
            if ($handle === false) {
                throw new \coding_exception('No temporary stream for the chart data.');
            }
            \local_catquizlab\local\spreadsheet_csv::row($handle, array_keys(reset($rows)));
            foreach ($rows as $row) {
                // Numbers as stored, not rounded to 14 digits: the CSV and the markers' data-x/data-y agree (#143).
                $cells = array_map(
                    static fn(mixed $cell): mixed => is_float($cell) ? self::exact($cell) : $cell,
                    array_values($row)
                );
                \local_catquizlab\local\spreadsheet_csv::row($handle, $cells);
            }
            rewind($handle);
            $csv = (string) stream_get_contents($handle);
            fclose($handle);
        }
        $name = clean_filename($basename);
        $key = self::keep_for_pdf($drawing, $name);
        $items = [\html_writer::link(
            'data:image/svg+xml;base64,' . base64_encode($drawing),
            get_string('chart:downloadsvg', 'local_catquizlab'),
            ['download' => $name . '.svg', 'data-download' => 'svg']
        )];
        // PNG in the browser, from the SVG; PDF on the server, as vectors (#108).
        $items[] = \html_writer::tag('button', get_string('chart:downloadpng', 'local_catquizlab'), [
            'type' => 'button', 'data-download' => 'png', 'data-filename' => $name . '.png',
        ]);
        $items[] = self::pdf_control($key);
        if ($csv !== '') {
            $items[] = \html_writer::link(
                'data:text/csv;charset=utf-8;base64,' . base64_encode($csv),
                get_string('chart:downloadcsv', 'local_catquizlab'),
                ['download' => $name . '.csv', 'data-download' => 'csv']
            );
        }
        // The settings beside the drawing (#108): plot-settings.json — apart
        // from the downloads of the figure itself (#130).
        $settings = \html_writer::link(
            'data:application/json;base64,' . base64_encode((string) json_encode(
                $this->settings,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )),
            get_string('chart:downloadsettings', 'local_catquizlab'),
            ['download' => $name . '-plot-settings.json', 'class' => 'btn btn-sm btn-link', 'data-download' => 'json']
        );

        return self::download_menu($items, $settings);
    }

    /**
     * The PDF download of a kept plot: a small form posting the plot's key and the session key (#149).
     *
     * A link carried both in its URL, and so into the browser's history, the access log and the referrer of the next
     * page. Looks like the other entries of the download menu.
     *
     * @param string $key The key from {@see keep_for_pdf()}.
     * @return string
     */
    public static function pdf_control(string $key): string {
        return \html_writer::tag(
            'form',
            \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'key', 'value' => $key])
                . \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
                . \html_writer::tag('button', get_string('chart:downloadpdf', 'local_catquizlab'), [
                    'type' => 'submit', 'class' => 'btn btn-sm btn-link text-start p-1', 'data-download' => 'pdf',
                ]),
            ['method' => 'post', 'action' => (new \moodle_url('/local/catquizlab/plotpdf.php'))->out(false),
                'class' => 'd-inline m-0']
        );
    }

    /**
     * Downloads of a figure under one "Download ▾" (#130): a menu that needs no script and works by keyboard.
     *
     * @param string[] $items The links and buttons, each with its data-download.
     * @param string $aside What stands beside the menu (the plot settings), or ''.
     * @return string
     */
    public static function download_menu(array $items, string $aside = ''): string {
        $component = 'local_catquizlab';
        $list = '';
        foreach ($items as $item) {
            // Every entry looks the same, link or button.
            $item = (string) preg_replace('/^<(a|button) /', '<$1 class="btn btn-sm btn-link text-start p-1" ', $item, 1);
            $list .= \html_writer::tag('li', $item, ['class' => 'list-unstyled']);
        }
        $menu = \html_writer::tag(
            'details',
            \html_writer::tag('summary', get_string('chart:downloadmenu', $component), [
                'class' => 'btn btn-sm btn-outline-secondary',
            ]) . \html_writer::tag('ul', $list, [
                'class' => 'border rounded bg-white p-1 mt-1 mb-0',
                'aria-label' => get_string('chart:downloadmenu', $component),
            ]),
            ['class' => 'd-inline-block me-2 align-top', 'data-region' => 'catquizlab-download']
        );

        return \html_writer::div($menu . $aside, 'mb-3', ['data-region' => 'catquizlab-plot-export']);
    }

    /**
     * The plot with its accessible summary table underneath.
     *
     * @param mixed[] $summary Label => value pairs describing the plotted data.
     * @return string
     */
    public function render_with_summary(array $summary): string {
        $out = $this->render();

        if ($summary !== []) {
            $table = new \html_table();
            $table->attributes['class'] = 'generaltable table-sm w-auto mt-2';
            $table->head = [
                get_string('chart:quantity', 'local_catquizlab'),
                get_string('preview:value', 'local_catquizlab'),
            ];
            foreach ($summary as $label => $value) {
                $table->data[] = [$label, $value];
            }
            $out .= \local_catquizlab\output\accessible_table::render($table);
        }

        return $out;
    }

    /**
     * Whether the chart has an identity line.
     *
     * @return bool
     */
    protected function has_identity(): bool {
        foreach ($this->references as $reference) {
            if ($reference['kind'] === 'identity') {
                return true;
            }
        }

        return false;
    }

    /**
     * The ranges and ticks of both axes (#105).
     *
     * @return array{xmin: float, xmax: float, ymin: float, ymax: float, xticks: float[], yticks: float[]}
     */
    protected function bounds(): array {
        $all = $this->points;
        foreach ($this->series as $trace) {
            $all = array_merge($all, $trace['points']);
        }
        $xs = array_map('floatval', array_column($all, 'x'));
        $ys = array_map('floatval', array_column($all, 'y'));
        foreach ($this->references as $reference) {
            if ($reference['kind'] === 'horizontal') {
                $ys[] = (float) $reference['value'];
            }
        }
        foreach ($this->band as $b) {
            $ys[] = (float) $b['lo'];
            $ys[] = (float) $b['hi'];
        }

        // A comparison plot: one symmetric range for both axes, so that the
        // identity line is the diagonal (AXIS-003).
        if ($this->has_identity()) {
            $atleast = max((float) ($this->axisoptions['xatleast'] ?? 0), (float) ($this->axisoptions['yatleast'] ?? 0));
            $axis = axis_scale::symmetric(array_merge($xs, $ys), $atleast);
            // A hand-set range or spacing applies to both axes at once: the
            // identity line stays the diagonal (#108).
            if ($this->fixed !== null && $this->fixed !== []) {
                $lo = min((float) ($this->fixed['xmin'] ?? $axis['min']), (float) ($this->fixed['ymin'] ?? $axis['min']));
                $hi = max((float) ($this->fixed['xmax'] ?? $axis['max']), (float) ($this->fixed['ymax'] ?? $axis['max']));
                $axis = axis_scale::linear([$lo, $hi]);
            }
            $step = $this->spacing['x'] ?? $this->spacing['y'] ?? null;
            if ($step !== null && ($axis['max'] - $axis['min']) / $step <= 60) {
                $lo = floor($axis['min'] / $step + 1e-9) * $step;
                $hi = ceil($axis['max'] / $step - 1e-9) * $step;
                $ticks = [];
                for ($t = $lo; $t <= $hi + $step / 2; $t += $step) {
                    $ticks[] = round($t, 6) == 0.0 ? 0.0 : round($t, 6);
                }
                $axis = ['min' => $lo, 'max' => $hi, 'ticks' => $ticks];
            }
            return ['xmin' => $axis['min'], 'xmax' => $axis['max'], 'ymin' => $axis['min'], 'ymax' => $axis['max'],
                'xticks' => $axis['ticks'], 'yticks' => $axis['ticks']];
        }

        if ($this->robust && count($ys) >= 20) {
            $sorted = $ys;
            sort($sorted);
            $lo = $sorted[(int) floor(0.01 * (count($sorted) - 1))];
            $hi = $sorted[(int) ceil(0.99 * (count($sorted) - 1))];
            $ys = array_values(array_filter($ys, static fn(float $v): bool => $v >= $lo && $v <= $hi));
        }
        $x = $this->axis($this->xmode, $xs, 'x');
        $y = $this->axis($this->ymode, $ys, 'y');

        // Ranges set by hand (#109): the same scale across compared plots.
        if ($this->fixed !== null && $this->fixed !== []) {
            $fx = axis_scale::linear([(float) ($this->fixed['xmin'] ?? $x['min']), (float) ($this->fixed['xmax'] ?? $x['max'])]);
            $fy = axis_scale::linear([(float) ($this->fixed['ymin'] ?? $y['min']), (float) ($this->fixed['ymax'] ?? $y['max'])]);
            $x = isset($this->fixed['xmin']) || isset($this->fixed['xmax']) ? $fx : $x;
            $y = isset($this->fixed['ymin']) || isset($this->fixed['ymax']) ? $fy : $y;
        }

        // Tick spacing set by hand (#108), applied after any hand-set range —
        // which recomputes ticks of its own: ticks at multiples of it, the range
        // widened to the next multiple so the first and last tick are on it.
        foreach (['x' => &$x, 'y' => &$y] as $which => &$axis) {
            if (isset($this->spacing[$which])) {
                $step = (float) $this->spacing[$which];
                $lo = floor($axis['min'] / $step + 1e-9) * $step;
                $hi = ceil($axis['max'] / $step - 1e-9) * $step;
                if (($hi - $lo) / $step <= 60) {
                    $ticks = [];
                    for ($t = $lo; $t <= $hi + $step / 2; $t += $step) {
                        $ticks[] = round($t, 6) == 0.0 ? 0.0 : round($t, 6);
                    }
                    $axis = ['min' => $lo, 'max' => $hi, 'ticks' => $ticks];
                }
            }
        }
        unset($axis);

        return ['xmin' => $x['min'], 'xmax' => $x['max'], 'ymin' => $y['min'], 'ymax' => $y['max'],
            'xticks' => $x['ticks'], 'yticks' => $y['ticks']];
    }

    /**
     * One axis by its mode.
     *
     * @param string $mode One of axis_scale's modes.
     * @param float[] $values The values on this axis.
     * @param string $which 'x' or 'y', for the options.
     * @return array{min: float, max: float, ticks: float[]}
     */
    protected function axis(string $mode, array $values, string $which): array {
        $fromzero = !empty($this->axisoptions[$which . 'fromzero']);
        switch ($mode) {
            case axis_scale::SYMMETRIC:
                return axis_scale::symmetric($values, (float) ($this->axisoptions[$which . 'atleast'] ?? 0));
            case axis_scale::INTEGER:
                // A count all of whose values lie close together (every sitting 625 questions): centred on them,
                // 624 625 626, not 0 to 700 with everything squeezed against the right edge (#143). Only where
                // the plot asks for it, and only where no hand-set range applies.
                if (!empty($this->axisoptions[$which . 'local']) && $values !== []) {
                    $local = axis_scale::local_integer($values);
                    if ($local !== null) {
                        return $local;
                    }
                }
                return axis_scale::integer($values, $fromzero);
            default:
                return axis_scale::linear($values, $fromzero);
        }
    }

    /**
     * An SVG line.
     *
     * @param float $x1 Start x.
     * @param float $y1 Start y.
     * @param float $x2 End x.
     * @param float $y2 End y.
     * @param string $colour Stroke colour.
     * @param float $width Stroke width.
     * @param string $dash Optional dash pattern.
     * @return string
     */
    protected function line(
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        string $colour,
        float $width,
        string $dash = ''
    ): string {
        return '<line x1="' . round($x1, 2) . '" y1="' . round($y1, 2)
            . '" x2="' . round($x2, 2) . '" y2="' . round($y2, 2)
            . '" stroke="' . $colour . '" stroke-width="' . $width . '"'
            . ($dash !== '' ? ' stroke-dasharray="' . $dash . '"' : '') . '/>';
    }

    /**
     * An SVG text label.
     *
     * @param float $x The x position.
     * @param float $y The y position.
     * @param string $content The label.
     * @param string $anchor The text anchor.
     * @param string $colour The fill colour.
     * @return string
     */
    protected function text(float $x, float $y, string $content, string $anchor, string $colour = '#333'): string {
        // A label never runs out of the drawing (0.7.50): an SVG clips whatever lies outside its viewBox, so a long
        // label anchored at its end near the middle lost its beginning — it read as a centred heading cut off on the
        // left. The width is estimated (no font metrics on the server, about 0.6 em a character); a label that would
        // leave the drawing is moved back inside, one wider than the drawing is shortened, its full text kept as a
        // tooltip.
        $chars = \core_text::strlen($content);
        $width = $chars * self::LABEL_EM * 11;
        $room = self::WIDTH - 2 * self::LABEL_PAD;
        $tooltip = '';
        if ($width > $room) {
            $keep = max(1, (int) floor($room / (self::LABEL_EM * 11)) - 1);
            $tooltip = '<title>' . s($content) . '</title>';
            $content = rtrim(\core_text::substr($content, 0, $keep)) . '…';
            $width = (\core_text::strlen($content)) * self::LABEL_EM * 11;
        }
        $left = ['start' => $x, 'middle' => $x - $width / 2, 'end' => $x - $width][$anchor] ?? $x;
        if ($left < self::LABEL_PAD) {
            $x += self::LABEL_PAD - $left;
        } else if ($left + $width > self::WIDTH - self::LABEL_PAD) {
            $x -= $left + $width - (self::WIDTH - self::LABEL_PAD);
        }

        return '<text x="' . round($x, 2) . '" y="' . round($y, 2) . '" text-anchor="' . $anchor
            . '" font-size="11" fill="' . $colour . '">' . $tooltip . s($content) . '</text>';
    }

    /**
     * Format a tick value compactly.
     *
     * @param float $value The value.
     * @return string
     */
    protected static function format(float $value): string {
        if (abs($value) >= 100) {
            return (string) round($value);
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}

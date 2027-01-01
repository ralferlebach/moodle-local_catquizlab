# Accessibility: what is checked, with what, and what is open (#208)

This is a list of the checks, not a certification of WCAG conformance.

## Paths checked

| Path | Pages | Test |
|---|---|---|
| Library, editor, progress, every results tab, logs, operations, comparison | `index.php`, `experiment.php`, `runs.php`, `results.php`, `logs.php`, `operations.php`, `compare.php` | `a11y.spec.js` |
| Import, building blocks, batch start, CLASSIC references, the editor with an error | `import.php`, `presets.php`, `batch.php`, `classicref.php`, `experiment.php` | `a11y_paths.spec.js` |
| Every question before something irreversible: deleting an experiment or a run, resuming, continuing, starting again | `experiment.php`, `runs.php` | `a11y_paths.spec.js` |
| One experiment, one sitting, the diagnosis of the site, of a run and of a sitting, measuring again, deleting log entries | `runs.php`, `diagnosis.php`, `remeasure.php`, `logcleanup.php` | `a11y_paths.spec.js`, `object_levels.spec.js` |
| Report, setup, settings with a refused value, a part that is loaded only when it is opened | `report.php`, `index.php`, `results.php` | `a11y_paths.spec.js` |

`a11y_paths.spec.js` checks on each path:

1. axe, WCAG 2.1 A and AA: no serious or critical finding, at 1280 and at 320 pixels.
2. Keyboard: Tab reaches every control, each has a name, the focus can be seen.
3. 320 × 640 pixels (1280 at 400 % zoom, and a phone as well): nothing sticks out of the page.
4. From right to left, with Moodle's mirrored style sheet, at both widths.
5. Errors: the field names its message with `aria-describedby`.
6. Colours: nothing fades from one colour into another (see below).

## Contrast at every moment

Bootstrap fades buttons when they are pointed at, focused or enabled. In between, text and ground have almost the same colour for a
moment: the worst pictures measured 1.84:1, 1.24:1 and 3.83:1 instead of the 4.5:1 needed, although the first and the last one are
right. On the plugin's pages these transitions are therefore switched off. The colours themselves are Moodle's. The test measures the
contrast during the change, not only before and after it.

## Exception

Tables and charts may scroll sideways within a box of their own, because they need two dimensions (WCAG 1.4.10). The box can be
reached with the keyboard and has a name. All tables come from `accessible_table::render()`; `tests/scrolling_boxes_test.php`
allows no other way.

## The place on coming back

Whoever leaves a page and comes back finds the element they were at in the same place in the window, with selection and focus. This
holds also while more arrives above it, for up to 8 seconds. As soon as somebody scrolls, types, clicks or moves the focus
themselves, the page no longer steps in. Checked in `object_levels.spec.js` (more rows and a late part 300 pixels high above the
place; less than 150 pixels of difference are allowed) and in `worker/test/amd.test.js`.

## Screen reader

`tests/screenreader/orca/` runs Orca, the screen reader for Linux, with Chromium and real keys. After every Tab, what is said has
to contain the control's name and kind. Beyond that: the refused setting says why, the question before a deletion is read out, the
scrolling box says what it holds, and a part loaded later is reached and announced.

```
MOODLE_URL=… MOODLE_ADMIN_PASSWORD=… ORCA_REPORT=orca.json \
    tests/screenreader/orca/listen.sh node tests/screenreader/orca/paths.js
```

It is a tool of the development environment, not a required CI job. NVDA and VoiceOver still run on request only
(`docs/dev/screenreader-ci.md`).

## Open

- Automatic checks do not find everything: whether a text is clear or an order makes sense is for a person to judge.
- Orca was run with Chromium, not with Firefox. NVDA and VoiceOver have not read the paths of this page.
- Right to left, the direction of the page is checked, not a translation: the texts exist in German and English.
- When something arrives later than 8 seconds after the last part, the page no longer holds the place. Then only the browser's own
  adjustment is left.
- What Moodle itself shows around the page is not covered by these tests.

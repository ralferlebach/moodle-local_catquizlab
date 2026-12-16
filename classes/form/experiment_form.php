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
 * The experiment editor form.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\form;

use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\lognormal;
use local_catquizlab\local\model_catalog;
use local_catquizlab\local\pool_mutator;
use local_catquizlab\local\preset_library;
use local_catquizlab\local\budget_feasibility;
use local_catquizlab\local\decimal;
use local_catquizlab\local\strategy_catalog;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Edits an experiment definition.
 *
 * The form is a view onto {@see experiment_definition} and nothing more. It
 * offers the fields the definition has, converts them to and from the
 * definition array, and leaves every judgement about what is valid to the
 * definition itself — the same check the CLI and the API run. A form that did
 * its own validation would eventually disagree with them, and then a sweep
 * started from the UI would not be the sweep the CLI would have started.
 *
 * Labels are the publication ones, taken from the catalogues, with the internal
 * key shown beside them so a run remains debuggable.
 */
class experiment_form extends \moodleform {
    /**
     * Make the whole form read-only, for an experiment that has runs.
     *
     * An experiment with runs documents what those runs did, and saving was
     * refused — but only after somebody had edited it, believing the runs
     * would follow (#104). Frozen, the form cannot be mistaken for one that
     * changes anything, and the page offers the copy that can.
     *
     * @return void
     */
    public function freeze_for_runs(): void {
        $this->_form->hardFreezeAllVisibleExcept([]);
        if ($this->_form->elementExists('buttonar')) {
            $this->_form->removeElement('buttonar');
        }
    }

    /**
     * Build the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $component = 'local_catquizlab';

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        // Basics.
        $mform->addElement('header', 'basics', get_string('form:basics', $component));
        $mform->setExpanded('basics', true);

        $mform->addElement('text', 'name', get_string('form:name', $component), ['size' => 60]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');

        $mform->addElement('textarea', 'description', get_string('form:description', $component), [
            'rows' => 3, 'cols' => 60,
        ]);
        $mform->setType('description', PARAM_TEXT);
        $mform->addHelpButton('description', 'form:description', $component);

        $mform->addElement('text', 'experimentkey', get_string('form:experimentkey', $component), ['size' => 40]);
        $mform->setType('experimentkey', PARAM_ALPHANUMEXT);
        $mform->addHelpButton('experimentkey', 'form:experimentkey', $component);

        $mform->addElement('text', 'version', get_string('form:version', $component), ['size' => 12]);
        $mform->setType('version', PARAM_TEXT);
        $mform->setDefault('version', '1.0.0');
        $mform->addHelpButton('version', 'form:version', $component);

        $mform->addElement('text', 'tags', get_string('form:tags', $component), ['size' => 40]);
        $mform->setType('tags', PARAM_TEXT);
        $mform->addHelpButton('tags', 'form:tags', $component);

        $mform->addElement('advcheckbox', 'enabled', get_string('form:enabled', $component));
        $mform->setDefault('enabled', 1);
        $mform->addHelpButton('enabled', 'form:enabled', $component);

        $mform->addElement('select', 'tier', get_string('form:tier', $component), self::tier_menu());
        $mform->addHelpButton('tier', 'form:tier', $component);

        $mform->addElement('text', 'seed', get_string('form:seed', $component), ['size' => 12]);
        $mform->setType('seed', PARAM_INT);
        $mform->setDefault('seed', 42);
        $mform->addHelpButton('seed', 'form:seed', $component);

        $mform->addElement('text', 'replications', get_string('form:replications', $component), ['size' => 8]);
        $mform->setType('replications', PARAM_INT);
        $mform->setDefault('replications', 1);

        // Model.
        $mform->addElement('header', 'modelheader', get_string('form:model', $component));
        $mform->setExpanded('modelheader', true);

        $mform->addElement('select', 'model', get_string('form:model', $component), self::model_menu());
        $mform->setDefault('model', '2pl');
        $mform->addHelpButton('model', 'form:model', $component);

        $mform->addElement('select', 'discriminationdist', get_string('form:discriminationdist', $component), [
            'constant'  => get_string('dist:constant', $component),
            'lognormal' => get_string('dist:lognormal', $component),
            'uniform'   => get_string('dist:uniform', $component),
        ]);
        // Log-normal rather than constant: a model called 2PL should describe
        // a 2PL by default, and a Rasch parametrisation should be something an
        // author chooses rather than something they fail to notice.
        $mform->setDefault('discriminationdist', 'lognormal');
        $mform->addHelpButton('discriminationdist', 'form:discriminationdist', $component);
        $mform->hideIf('discriminationdist', 'model', 'eq', '1pl');

        $mform->addElement('advcheckbox', 'allowdegenerate', get_string('form:allowdegenerate', $component));
        $mform->addHelpButton('allowdegenerate', 'form:allowdegenerate', $component);
        $mform->hideIf('allowdegenerate', 'discriminationdist', 'noteq', 'constant');
        $mform->hideIf('allowdegenerate', 'model', 'eq', '1pl');

        $mform->addElement('text', 'discriminationa', get_string('form:paramone', $component), ['size' => 10]);
        $mform->setType('discriminationa', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('discriminationa', 1.0);
        $mform->hideIf('discriminationa', 'model', 'eq', '1pl');
        // Log-normal has its own three inputs below (#159).
        $mform->hideIf('discriminationa', 'discriminationdist', 'eq', 'lognormal');

        $mform->addElement('text', 'discriminationb', get_string('form:paramtwo', $component), ['size' => 10]);
        $mform->setType('discriminationb', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('discriminationb', 0.3);
        $mform->hideIf('discriminationb', 'discriminationdist', 'eq', 'constant');
        $mform->hideIf('discriminationb', 'discriminationdist', 'eq', 'lognormal');

        // Log-normal discrimination as three coupled inputs (#159): μlog and σlog are what is stored, E(a) is
        // derived; any two given, the editor computes the third (amd/src/lognormal.js), the server does the same.
        foreach (lognormal::FIELDS as $role => $field) {
            $mform->addElement(
                'text',
                $field,
                get_string('lognormal:' . $role, $component),
                ['size' => 12, 'inputmode' => 'decimal', 'data-lognormal' => $role]
            );
            $mform->setType($field, PARAM_RAW_TRIMMED);
            $mform->addHelpButton($field, 'lognormal:' . $role, $component);
            $mform->hideIf($field, 'discriminationdist', 'noteq', 'lognormal');
            $mform->hideIf($field, 'model', 'eq', '1pl');
        }
        $mform->setDefault('lognormalmu', self::localised(lognormal::DEFAULT_MU));
        $mform->setDefault('lognormalsigma', self::localised(lognormal::DEFAULT_SIGMA));
        $mform->setDefault('lognormalmean', self::localised(round((float) lognormal::expected(
            lognormal::DEFAULT_MU,
            lognormal::DEFAULT_SIGMA
        ), 6)));
        // Which two the author typed last: those two decide, the third follows.
        $mform->addElement('hidden', 'lognormalsource', 'mu,sigma');
        $mform->setType('lognormalsource', PARAM_TEXT);
        $mform->addElement(
            'static',
            'lognormalplot',
            get_string('lognormal:plot', $component),
            '<div data-region="catquizlab-lognormal" class="catquizlab-lognormal">'
            . '<svg data-region="catquizlab-lognormal-svg" role="img" viewBox="0 0 480 220" width="100%" '
            . 'style="max-width: 480px;" aria-labelledby="catquizlab-lognormal-text"></svg>'
            . '<p id="catquizlab-lognormal-text" class="small text-muted mb-0" data-region="catquizlab-lognormal-text" '
            . 'aria-live="polite"></p></div>'
        );
        $mform->hideIf('lognormalplot', 'discriminationdist', 'noteq', 'lognormal');
        $mform->hideIf('lognormalplot', 'model', 'eq', '1pl');

        $mform->addElement('text', 'guessingmin', get_string('form:guessingmin', $component), ['size' => 10]);
        $mform->setType('guessingmin', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('guessingmin', 0.1);
        $mform->hideIf('guessingmin', 'model', 'noteq', '3pl');

        $mform->addElement('text', 'guessingmax', get_string('form:guessingmax', $component), ['size' => 10]);
        $mform->setType('guessingmax', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('guessingmax', 0.25);
        $mform->hideIf('guessingmax', 'model', 'noteq', '3pl');

        $mform->addElement('text', 'categories', get_string('form:categories', $component), ['size' => 6]);
        $mform->setType('categories', PARAM_INT);
        $mform->setDefault('categories', 4);
        $mform->addHelpButton('categories', 'form:categories', $component);

        // Item pool.
        $mform->addElement('header', 'poolheader', get_string('form:pool', $component));

        $poolpresets = preset_library::menu(preset_library::KIND_POOL);
        if ($poolpresets !== []) {
            $mform->addElement(
                'select',
                'poolpreset',
                get_string('form:poolpreset', $component),
                [0 => get_string('form:nopreset', $component)] + $poolpresets
            );
            $mform->setType('poolpreset', PARAM_INT);
            $mform->addHelpButton('poolpreset', 'form:poolpreset', $component);
        }

        $mform->addElement('text', 'poolcategories', get_string('form:domains', $component), ['size' => 6]);
        $mform->setType('poolcategories', PARAM_INT);
        $mform->setDefault('poolcategories', 10);

        $mform->addElement('text', 'poolsubcategories', get_string('form:subscales', $component), ['size' => 6]);
        $mform->setType('poolsubcategories', PARAM_INT);
        $mform->setDefault('poolsubcategories', 10);

        $mform->addElement('text', 'poolitems', get_string('form:itemspersubscale', $component), ['size' => 6]);
        $mform->setType('poolitems', PARAM_INT);
        $mform->setDefault('poolitems', 25);

        $mform->addElement('select', 'variant', get_string('form:variant', $component), self::variant_menu());
        $mform->setDefault('variant', 'ideal');
        $mform->addHelpButton('variant', 'form:variant', $component);

        // Variant parameters appear only for the variant they belong to, so the
        // form never asks for a shift on a pool that is not shifted.
        $mform->addElement('text', 'recipeshift', get_string('form:shift', $component), ['size' => 8]);
        $mform->setType('recipeshift', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('recipeshift', pool_mutator::DEFAULT_SHIFT);
        $mform->hideIf('recipeshift', 'variant', 'noteq', 'shifted');

        $mform->addElement('text', 'recipefactor', get_string('form:stretch', $component), ['size' => 8]);
        $mform->setType('recipefactor', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('recipefactor', pool_mutator::DEFAULT_STRETCH);
        $mform->hideIf('recipefactor', 'variant', 'noteq', 'stretched');

        $mform->addElement('text', 'recipefraction', get_string('form:fraction', $component), ['size' => 8]);
        $mform->setType('recipefraction', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('recipefraction', 0.1);
        $mform->addHelpButton('recipefraction', 'form:fraction', $component);

        $mform->addElement('text', 'recipesd', get_string('form:errorsd', $component), ['size' => 8]);
        $mform->setType('recipesd', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('recipesd', 0.5);
        $mform->hideIf('recipesd', 'variant', 'noteq', 'calibrationerror');

        $mform->addElement('text', 'recipegapmin', get_string('form:gapmin', $component), ['size' => 8]);
        $mform->setType('recipegapmin', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('recipegapmin', -0.5);
        $mform->hideIf('recipegapmin', 'variant', 'noteq', 'gappy');

        $mform->addElement('text', 'recipegapmax', get_string('form:gapmax', $component), ['size' => 8]);
        $mform->setType('recipegapmax', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('recipegapmax', 0.5);
        $mform->hideIf('recipegapmax', 'variant', 'noteq', 'gappy');

        // Persons.
        $mform->addElement('header', 'personsheader', get_string('form:persons', $component));

        $personpresets = preset_library::menu(preset_library::KIND_PERSONS);
        if ($personpresets !== []) {
            $mform->addElement(
                'select',
                'personspreset',
                get_string('form:personspreset', $component),
                [0 => get_string('form:nopreset', $component)] + $personpresets
            );
            $mform->setType('personspreset', PARAM_INT);
            $mform->addHelpButton('personspreset', 'form:personspreset', $component);
        }

        $mform->addElement('select', 'stratum', get_string('form:stratum', $component), self::stratum_menu());
        $mform->setDefault('stratum', 'conforming');
        $mform->addHelpButton('stratum', 'form:stratum', $component);

        $mform->addElement('select', 'severity', get_string('form:severity', $component), self::severity_menu());
        $mform->setDefault('severity', 'none');
        $mform->hideIf('severity', 'stratum', 'eq', 'conforming');

        $mform->addElement('text', 'personcount', get_string('form:personcount', $component), ['size' => 8]);
        $mform->setType('personcount', PARAM_INT);
        // A new experiment: 1000 DigiTwins per replication (#192 AK03); a stored, copied or imported one keeps its own.
        $mform->setDefault('personcount', self::DEFAULT_PERSONS);
        $mform->addHelpButton('personcount', 'form:personcount', $component);

        // The simulated abilities: distribution, parameters and range, named
        // explicitly (#102, #105) — "N(0, 2)" left open whether 2 was a
        // variance or a standard deviation. The range is also the range of
        // every provisioned CAT scale.
        $recommended = \local_catquizlab\local\ability_distribution::RECOMMENDED;
        $mform->addElement('select', 'abilitydistribution', get_string('form:abilitydistribution', $component), [
            'truncated_normal' => get_string('distribution:truncated_normal', $component),
            'normal'           => get_string('distribution:normal', $component),
            'uniform'          => get_string('distribution:uniform', $component),
        ]);
        $mform->setDefault('abilitydistribution', $recommended['distribution']);
        $mform->addHelpButton('abilitydistribution', 'form:abilitydistribution', $component);
        $mform->addElement('text', 'abilitymean', get_string('form:abilitymean', $component), ['size' => 6]);
        $mform->setType('abilitymean', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('abilitymean', $recommended['mean']);
        $mform->addElement('text', 'abilitysd', get_string('form:abilitysd', $component), ['size' => 6]);
        $mform->setType('abilitysd', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('abilitysd', $recommended['sd']);
        $mform->hideIf('abilitysd', 'abilitydistribution', 'eq', 'uniform');
        $mform->addElement('text', 'abilitymin', get_string('form:abilitymin', $component), ['size' => 6]);
        $mform->setType('abilitymin', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('abilitymin', $recommended['min']);
        $mform->addElement('text', 'abilitymax', get_string('form:abilitymax', $component), ['size' => 6]);
        $mform->setType('abilitymax', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('abilitymax', $recommended['max']);
        $mform->addHelpButton('abilitymin', 'form:abilitymin', $component);

        // Local deviations (#102): the SD of each category around the global
        // ability and of each subscale around its category. Empty follows
        // the stratum and the severity; a number sets it outright.
        foreach (['catsd', 'subsd'] as $field) {
            $mform->addElement('text', $field, get_string('form:' . $field, $component), ['size' => 6]);
            $mform->setType($field, PARAM_RAW_TRIMMED);
            $mform->addHelpButton($field, 'form:' . $field, $component);
        }
        // What mild, medium and strong multiply the stratum's deviation by.
        foreach (['mild' => 0.5, 'medium' => 1.0, 'strong' => 2.0] as $level => $default) {
            $mform->addElement('text', 'severity' . $level, get_string(
                'form:severityfactor',
                $component,
                get_string('severity:' . $level, $component)
            ), ['size' => 5]);
            $mform->setType('severity' . $level, PARAM_LOCALISEDFLOAT);
            $mform->setDefault('severity' . $level, $default);
        }
        $mform->addHelpButton('severitymild', 'form:severityfactor', $component);

        $mform->addElement('advcheckbox', 'twins', get_string('form:twins', $component));
        $mform->setDefault('twins', 1);
        $mform->addHelpButton('twins', 'form:twins', $component);

        // Strategy and budgets.
        $mform->addElement('header', 'catheader', get_string('form:cat', $component));
        $mform->setExpanded('catheader', true);

        $mform->addElement('select', 'strategy', get_string('form:strategy', $component), self::strategy_menu());
        $mform->setDefault('strategy', 'fastest');
        $mform->addHelpButton('strategy', 'form:strategy', $component);
        // Said where the choice is when the sweep's strategies replace it.
        $mform->addElement('static', 'na_strategy', '', \html_writer::span(
            '',
            'text-muted',
            ['data-catquizlab-na' => 'strategy', 'hidden' => 'hidden', 'id' => 'catquizlab-na-strategy']
        ));

        $mform->addElement('text', 'globalmin', get_string('form:globalmin', $component), ['size' => 8]);
        $mform->setType('globalmin', PARAM_INT);
        $mform->setDefault('globalmin', 20);

        $mform->addElement('text', 'globalmax', get_string('form:globalmax', $component), ['size' => 8]);
        $mform->setType('globalmax', PARAM_INT);
        $mform->setDefault('globalmax', 25);
        // Classic only: it plays every item, the question budget is not its (#104).
        $mform->addElement('static', 'na_globalmax', '', \html_writer::span(
            get_string('form:allitems', $component),
            'text-muted',
            ['data-catquizlab-na' => 'globalmax', 'hidden' => 'hidden']
        ));

        $mform->addElement('text', 'subscalemin', get_string('form:subscalemin', $component), ['size' => 8]);
        $mform->setType('subscalemin', PARAM_INT);
        $mform->setDefault('subscalemin', 3);

        $mform->addElement('text', 'subscalemax', get_string('form:subscalemax', $component), ['size' => 8]);
        $mform->setType('subscalemax', PARAM_INT);
        $mform->setDefault('subscalemax', 5);
        // Said in words where it does not apply (#101), not just greyed out.
        $mform->addElement('static', 'na_subscalemax', '', \html_writer::span(
            get_string('form:na_subscale', $component),
            'text-muted',
            ['data-catquizlab-na' => 'subscalemax', 'hidden' => 'hidden']
        ));
        // What the budgets cannot do with this pool, as they are typed.
        $mform->addElement('static', 'feasibility', '', \html_writer::div(
            '',
            'alert alert-danger mb-0',
            ['data-catquizlab-feasibility' => '1', 'role' => 'alert', 'hidden' => 'hidden']
        ));

        // Budgets that belong to one strategy. Left empty, a strategy uses the
        // budgets above; filled, it overrides only what is filled. This is how
        // "classic without a ceiling, allsubs at eighty" is said without a
        // sweep multiplying every budget across every strategy.
        $mform->addElement('header', 'perstrategy', get_string('form:perstrategy', $component));
        $mform->setExpanded('perstrategy', false);
        $mform->addElement('static', 'perstrategyhelp', '', get_string('form:perstrategyhelp', $component));

        foreach (strategy_catalog::keys() as $key) {
            if (!strategy_catalog::runnable($key)) {
                continue;
            }

            // Every field says what it is: "per sitting" and "per subscale",
            // each from – to. A row of four unlabelled boxes asked the reader
            // to remember an order given in a paragraph above.
            $group = [];
            $group[] = $mform->createElement(
                'static',
                'perstrategy_' . $key . '_testlabel',
                '',
                \html_writer::span(get_string('form:persitting', $component), 'mr-1 text-muted')
            );
            foreach (['globalmin', 'globalmax', 'subscalemin', 'subscalemax'] as $field) {
                if ($field === 'subscalemin') {
                    $group[] = $mform->createElement(
                        'static',
                        'perstrategy_' . $key . '_sublabel',
                        '',
                        \html_writer::span(get_string('form:persubscale', $component), 'ml-3 mr-1 text-muted')
                    );
                }
                $name = 'perstrategy_' . $key . '_' . $field;
                $attributes = [
                    'size' => 5,
                    'aria-label' => strategy_catalog::label($key) . ': ' . get_string('form:' . $field, $component),
                    'title' => get_string('form:' . $field, $component),
                    'data-catquizlab-perstrategy' => $key,
                    'data-catquizlab-field' => $field,
                ];
                // A strategy without subscales has no subscale budget to set,
                // and the field says so rather than sitting there empty (#101).
                if (str_starts_with($field, 'subscale') && !strategy_catalog::uses_subscales($key)) {
                    $attributes['disabled'] = 'disabled';
                    $attributes['placeholder'] = get_string('form:na_short', $component);
                    $attributes['title'] = get_string('form:na_forstrategy', $component, strategy_catalog::label($key));
                }
                // The classical test plays every item of the scale: there is
                // no number of questions to set for it.
                if (str_starts_with($field, 'global') && !strategy_catalog::uses($key, 'globalmax')) {
                    $attributes['disabled'] = 'disabled';
                    $attributes['placeholder'] = get_string('form:allitems_short', $component);
                    $attributes['title'] = get_string('form:allitems', $component);
                }
                $group[] = $mform->createElement('text', $name, '', $attributes);
                // Text, not integer: a maximum may be the word "unlimited".
                $mform->setType($name, PARAM_ALPHANUMEXT);
                if (str_ends_with($field, 'min')) {
                    $group[] = $mform->createElement('static', $name . '_dash', '', '–');
                }
            }

            $mform->addGroup($group, 'perstrategygroup_' . $key, strategy_catalog::label($key), ' ', false);
            $mform->addHelpButton('perstrategygroup_' . $key, 'form:perstrategy', $component);
        }

        // Which fields apply follows what is chosen, as it is chosen. A field
        // that applies to none of the strategies in play is hidden and
        // disabled, with a sentence where it was; a strategy's own row is shown
        // only while that strategy is in play; the classical test's row has no
        // question budget to set. The strategies in play are the sweep's where
        // it has any — they replace the one chosen above — that one otherwise.
        // And the budgets are checked against the pool as they are typed, by
        // the same rules the server applies on submit (budget_feasibility).
        global $PAGE;
        $strings = get_string_manager();
        $config = budget_feasibility::client_rules() + [
            // How a problem names its cell and where the value came from, as the server writes it (#191 AK03).
            'incell' => $strings->get_string('feasibility:incell', $component, null),
            'withsource' => $strings->get_string('feasibility:withsource', $component, null),
            'from' => array_combine(
                ['cell', 'strategy', 'level', 'shared'],
                array_map(
                    static fn(string $k): string => get_string('feasibility:from_' . $k, 'local_catquizlab'),
                    ['cell', 'strategy', 'level', 'shared']
                )
            ),
            'levelglobal' => $strings->get_string('feasibility:level_global', $component, null),
            'levelsubscale' => $strings->get_string('feasibility:level_subscale', $component, null),
            'na' => get_string('form:na_short', $component),
            'allitems' => get_string('form:allitems_short', $component),
            'replaced' => get_string('form:strategyreplaced', $component),
        ];
        $PAGE->requires->js_amd_inline('require([], function() {
            var cfg = ' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
            ' . self::form_script() . '
        });');

        // Pilot questions: an option of their own, not a strategy (#103). The
        // engine mixes not-yet-calibrated questions into the sitting at the
        // given share; a strategy that cannot include them ignores this.
        $mform->addElement('advcheckbox', 'pilotinclude', get_string('form:pilotinclude', $component));
        $mform->addHelpButton('pilotinclude', 'form:pilotinclude', $component);
        $mform->addElement('text', 'pilotratio', get_string('form:pilotratio', $component), ['size' => 5]);
        $mform->setType('pilotratio', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('pilotratio', 20);
        $mform->hideIf('pilotratio', 'pilotinclude', 'notchecked');
        // Said in words where it does not apply (#101), not just greyed out.
        $mform->addElement('static', 'na_pilot', '', \html_writer::span(
            get_string('form:na_pilot', $component),
            'text-muted',
            ['data-catquizlab-na' => 'pilot', 'hidden' => 'hidden']
        ));

        $mform->addElement('text', 'semin', get_string('form:semin', $component), ['size' => 8]);
        $mform->setType('semin', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('semin', 0.35);
        $mform->addHelpButton('semin', 'form:semin', $component);

        $mform->addElement('text', 'semax', get_string('form:semax', $component), ['size' => 8]);
        $mform->setType('semax', PARAM_LOCALISEDFLOAT);
        $mform->setDefault('semax', 0.75);
        // Said in words where it does not apply (#101), not just greyed out.
        $mform->addElement('static', 'na_standarderror', '', \html_writer::span(
            get_string('form:na_standarderror', $component),
            'text-muted',
            ['data-catquizlab-na' => 'standarderror', 'hidden' => 'hidden']
        ));

        // Sweep.
        // Budgets of single cells (#96): for an experiment already saved, one
        // row per concrete cell of its sweep, empty fields following the
        // strategy's budgets, a number setting it for that cell alone.
        $this->add_cell_budgets($mform);

        $mform->addElement('header', 'sweepheader', get_string('form:sweep', $component));

        /** @var \MoodleQuickForm_select $strategies */
        $strategies = $mform->addElement(
            'select',
            'sweepstrategies',
            get_string('form:sweepstrategies', $component),
            self::strategy_menu()
        );
        $strategies->setMultiple(true);
        $mform->addHelpButton('sweepstrategies', 'form:sweepstrategies', $component);

        /** @var \MoodleQuickForm_select $variants */
        $variants = $mform->addElement(
            'select',
            'sweepvariants',
            get_string('form:sweepvariants', $component),
            self::variant_menu()
        );
        $variants->setMultiple(true);

        /** @var \MoodleQuickForm_select $strata */
        $strata = $mform->addElement(
            'select',
            'sweepstrata',
            get_string('form:sweepstrata', $component),
            self::stratum_menu()
        );
        $strata->setMultiple(true);

        /** @var \MoodleQuickForm_select $severities */
        $severities = $mform->addElement(
            'select',
            'sweepseverities',
            get_string('form:sweepseverities', $component),
            self::severity_menu()
        );
        $severities->setMultiple(true);

        /** @var \MoodleQuickForm_select $models */
        $models = $mform->addElement(
            'select',
            'sweepmodels',
            get_string('form:sweepmodels', $component),
            self::model_menu()
        );
        $models->setMultiple(true);

        // Further factors, optional and folded (#126): empty means "not
        // varied", and four empty textareas in the normal view explained
        // nothing. Each is a list of levels; in the browser a small editor
        // (one row per level, add and remove) writes the same lines the
        // server reads, and every line it cannot read is refused with its
        // number — here and on the server alike.
        $mform->addElement('header', 'sweepmore', get_string('levels:heading', $component));
        $mform->setExpanded('sweepmore', false);
        $mform->addElement('static', 'sweepmoreintro', '', \html_writer::span(
            get_string('levels:intro', $component),
            'text-muted'
        ));
        // Budgets and SE windows are pairs: "10 to 15 items" is one condition,
        // and varying the ends independently would produce cells like 40/15.
        // Each line is therefore one level.
        $patterns = [
            'items' => '/^(\s*\d+\s*\/\s*\d+\s*(\r?\n|$))*\s*$/',
            'se' => '/^(\s*\d+([.,]\d+)?\s*\/\s*\d+([.,]\d+)?\s*(\r?\n|$))*\s*$/',
            'strength' => '/^(\s*(((fraction|shift|factor|sd)\s*=\s*-?)?\d+([.,]\d+)?)\s*(\r?\n|$))*\s*$/',
        ];
        foreach (self::LEVEL_FIELDS as $field => $kind) {
            $mform->addElement('textarea', $field, get_string('form:' . $field, $component), [
                'rows' => 3, 'cols' => 30,
                'placeholder' => get_string('levels:placeholder_' . $kind, $component),
                'data-catquizlab-levels' => $kind,
                'aria-describedby' => 'id_' . $field . '_state',
            ]);
            $mform->setType($field, PARAM_TEXT);
            $mform->addHelpButton($field, 'form:' . $field, $component);
            // The format checked in the browser before sending, and again on the server.
            $mform->addRule($field, get_string('levels:format_' . $kind, $component), 'regex', $patterns[$kind], 'client');
            $mform->addElement('static', $field . '_state', '', \html_writer::span(
                get_string('levels:notvaried_' . $field, $component),
                'text-muted small',
                ['id' => 'id_' . $field . '_state', 'data-catquizlab-levels-state' => $field]
            ));
        }
        // A varied factor makes its single value above ineffective: hidden,
        // and said where the levels are (#126 AK 4).
        foreach (['globalmin', 'globalmax', 'na_globalmax'] as $base) {
            $mform->hideIf($base, 'sweepglobalbudgets', 'neq', '');
        }
        foreach (['subscalemin', 'subscalemax'] as $base) {
            $mform->hideIf($base, 'sweepsubscalebudgets', 'neq', '');
        }
        foreach (['semin', 'semax'] as $base) {
            $mform->hideIf($base, 'sweepse', 'neq', '');
        }
        $PAGE->requires->js_call_amd('local_catquizlab/levels', 'init', []);
        // The three log-normal inputs and their density sketch (#159).
        $PAGE->requires->js_call_amd('local_catquizlab/lognormal', 'init', [get_string('decsep', 'langconfig')]);
        $PAGE->requires->strings_for_js(['lognormal:errorfinite', 'lognormal:errorsigma', 'lognormal:errormean',
            'lognormal:errorbelow', 'lognormal:errortwo', 'lognormal:constant', 'lognormal:meanline', 'lognormal:xaxis',
            'lognormal:yaxis', 'lognormal:summary', 'lognormal:xaxislog', 'lognormal:yaxislog', 'lognormal:logaxisnote',
            'lognormal:fromnote'], 'local_catquizlab');
        $PAGE->requires->strings_for_js([
            'levels:add', 'levels:remove', 'levels:min', 'levels:max', 'levels:value', 'levels:key',
            'levels:notvaried', 'levels:varied', 'levels:sharepercent', 'levels:notanumbershort', 'levels:shareshort',
            'levels:itempairshort', 'levels:sepairshort', 'levels:minmaxshort', 'levels:sepositiveshort',
            'levels:itemspositiveshort', 'levels:unknownkeyshort', 'levels:duplicateshort', 'levels:removeshort',
            'levels:key_shift', 'levels:key_factor', 'levels:key_sd', 'levels:key_fraction',
        ], $component);

        // One primary action (#126): with the right to run, saving and creating the
        // sweep's runs is that action; saving alone stays beside it. The preview
        // computes from what is in the form, without saving it.
        $cansweep = !empty($this->_customdata['cansweep']);
        // Registered before the button is made: only then does it skip the
        // browser's checks, which would otherwise refuse to send for a preview.
        $mform->registerNoSubmitButton('previewbutton');
        $buttons = [];
        if ($cansweep) {
            $buttons[] = $mform->createElement(
                'submit',
                'saveandsweep',
                get_string('form:saveandsweep', $component),
                null,
                true
            );
        }
        $buttons[] = $mform->createElement('submit', 'submitbutton', get_string('form:save', $component), null, !$cansweep);
        $buttons[] = $mform->createElement('submit', 'previewbutton', get_string('form:previewnow', $component), null, false);
        $buttons[] = $mform->createElement('cancel');
        $mform->addGroup($buttons, 'buttonar', '', [' '], false);
        $mform->closeHeaderBefore('buttonar');
    }

    /**
     * The submission, its decimals made unambiguous first (#192): a point or a comma, whichever language is set, is given
     * the language's mark before Moodle reads the field as a localised float — "0.1" on a German site and "0,1" on an
     * English one are 0.1, not an error and not 0. Anything ambiguous is left as typed and refused by its field's check.
     *
     * @param string $method post or get.
     * @return void
     */
    public function _process_submission($method) { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
        $decsep = get_string('decsep', 'langconfig');
        $normalise = static function (array &$values) use ($decsep): void {
            foreach (self::LOCALISED_FLOATS as $field) {
                if (isset($values[$field]) && is_string($values[$field])) {
                    $values[$field] = \local_catquizlab\local\decimal::to_locale($values[$field], $decsep);
                }
            }
        };
        if (!empty($this->_ajaxformdata)) {
            $normalise($this->_ajaxformdata);
        } else if ($method == 'post') {
            $normalise($_POST);
        } else {
            $normalise($_GET);
        }
        parent::_process_submission($method);
    }

    /**
     * Open the varied-factors section where it holds levels (#126).
     *
     * @return void
     */
    public function definition_after_data() {
        parent::definition_after_data();
        $mform = $this->_form;
        foreach (array_keys(self::LEVEL_FIELDS) as $field) {
            if ($mform->elementExists($field) && trim((string) $mform->getElementValue($field)) !== '') {
                $mform->setExpanded('sweepmore', true);
                return;
            }
        }
    }

    /**
     * Server-side validation, delegated to the experiment definition.
     *
     * @param mixed[] $data The submitted data.
     * @param mixed[] $files The submitted files.
     * @return array<mixed> Field name => error message.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        // A number that could not be read is false, not zero. Storing it as
        // zero — which the old float type did for "0,3" on a German site — made
        // a standard-error floor of 0 and a discrimination of 0 out of typing
        // mistakes, and the experiment ran with them without a word.
        // The base strategy is always the author's (#191 AK01): missing or unknown is an error, never "fastest".
        if (!isset($data['strategy']) || !strategy_catalog::has((string) $data['strategy'])) {
            $errors['strategy'] = get_string('form:strategymissing', 'local_catquizlab');
        }
        foreach (self::LOCALISED_FLOATS as $field) {
            if (array_key_exists($field, $data) && $data[$field] === false) {
                $errors[$field] = get_string('form:notanumber', 'local_catquizlab');
            }
        }
        // The local deviations are free text (empty follows the stratum); typed, they must be numbers (#192).
        foreach (['catsd', 'subsd'] as $field) {
            if (\local_catquizlab\local\decimal::parse($data[$field] ?? '') === false) {
                $errors[$field] = get_string('form:notanumber', 'local_catquizlab');
            }
        }
        // Log-normal: the two inputs that decide must be numbers and must have a solution (#159 AK07).
        if (
            ($data['discriminationdist'] ?? '') === 'lognormal' && ($data['model'] ?? '') !== '1pl'
                && array_key_exists('lognormalmu', $data)
        ) {
            $solved = self::lognormal_solved($data);
            if (!$solved['ok']) {
                $field = $solved['field'] ?? 'lognormalsigma';
                $errors[$field] = get_string($solved['error'], 'local_catquizlab');
            }
        }
        // A cell's own budgets (re-audit 16.12.2026, #192 AK01): item budgets as digits (or unlimited for a maximum),
        // SE bounds as decimals in either mark — read by decimal::parse(), which refuses what is no number, also a
        // value below the float range ("1e-999", which PHP's is_numeric() takes and (float) makes 0). Said on the cell's
        // row, never stored as typed.
        foreach ((array) $data as $name => $cellkey) {
            if (!preg_match('/^(cb_[0-9a-f]{10}_)key$/', (string) $name, $m)) {
                continue;
            }
            foreach (self::CELL_FIELDS as $field => [$level, $key]) {
                $raw = trim((string) ($data[$m[1] . $field] ?? ''));
                if (
                    $raw === '' || ($key === 'maxitems' && (experiment_definition::is_unlimited($raw)
                    || \core_text::strtolower($raw) === \core_text::strtolower(get_string('budget:unlimited', 'local_catquizlab'))))
                ) {
                    continue;
                }
                $ok = $level === 'se' ? is_float(decimal::parse($raw)) : (bool) preg_match('/^[0-9]+$/', $raw);
                if (!$ok) {
                    $errors[$m[1] . 'group'] = get_string('form:notanumber', 'local_catquizlab');
                }
            }
        }
        // Every level of the varied factors read, or refused with its line (#126).
        foreach (self::LEVEL_FIELDS as $field => $kind) {
            $parsed = self::parse_levels((string) ($data[$field] ?? ''), $kind);
            if ($parsed['errors'] !== []) {
                $errors[$field] = implode(' ', $parsed['errors']);
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        // A budget a strategy cannot use, caught while it is being typed. The
        // readiness check catches it too, but only once the run is being
        // provisioned: by then a course, two and a half thousand questions and
        // a thousand accounts exist for a run that was never going to start.
        foreach (self::impossible_budgets((array) $data) as $field => $message) {
            $errors[$field] = $message;
        }
        if ($errors !== []) {
            return $errors;
        }

        $definition = self::to_definition((array) $data);
        $result = (new experiment_definition($definition))->validate();

        // Map each message back onto the field it belongs to, so the author
        // sees the problem where they can fix it rather than in a list at the
        // top of a long form.
        foreach ($result['errors'] as $message) {
            $field = self::field_for($message);
            $errors[$field] = isset($errors[$field]) ? $errors[$field] . ' ' . $message : $message;
        }

        return $errors;
    }

    /**
     * Guess which form field a validation message belongs to.
     *
     * @param string $message The validation message.
     * @return string A form field name; 'name' is the catch-all.
     */
    protected static function field_for(string $message): string {
        $map = [
            'budgets.global.minitems'   => 'globalmin',
            'budgets.global.maxitems'   => 'globalmax',
            'budgets.subscale.minitems' => 'subscalemin',
            'budgets.subscale.maxitems' => 'subscalemax',
            'budgets.se'                => 'semin',
            'budgets.global'            => 'globalmin',
            'budgets.subscale'          => 'subscalemin',
            'modelparams.discrimination' => 'discriminationa',
            'modelparams.guessing'      => 'guessingmin',
            'modelparams.categories'    => 'categories',
            'pool.recipe'               => 'recipefraction',
            'pool.scales'               => 'poolcategories',
            'pool.variant'              => 'variant',
            'persons.severity'          => 'severity',
            'persons.stratum'           => 'stratum',
            'persons.count'             => 'personcount',
            'strategy'                  => 'strategy',
            'model'                     => 'model',
            'replications'              => 'replications',
            'seed'                      => 'seed',
        ];

        foreach ($map as $needle => $field) {
            if (strpos($message, $needle) !== false) {
                return $field;
            }
        }

        return 'name';
    }

    /**
     * Convert submitted form data into an experiment definition.
     *
     * @param mixed[] $data The submitted data.
     * @return array<mixed> The definition, ready for validation or saving.
     */
    public static function to_definition(array $data): array {
        $model = (string) ($data['model'] ?? '2pl');
        $variant = (string) ($data['variant'] ?? 'ideal');

        $definition = [
            'schema'        => experiment_definition::SCHEMA,
            'schemaversion' => experiment_definition::SCHEMAVERSION,
            'name'          => (string) ($data['name'] ?? ''),
            'description'   => (string) ($data['description'] ?? ''),
            'experimentkey' => (string) ($data['experimentkey'] ?? ''),
            'version'       => (string) ($data['version'] ?? '1.0.0'),
            'tags'          => self::split_tags((string) ($data['tags'] ?? '')),
            'enabled'       => !empty($data['enabled']),
            'tier'          => (string) ($data['tier'] ?? 'baseline'),
            'model'         => $model,
            'modelparams'   => self::model_params($data, $model),
            'strategy'      => (string) ($data['strategy'] ?? 'fastest'),
            'replications'  => (int) ($data['replications'] ?? 1),
            'seed'          => (int) ($data['seed'] ?? 42),
            'pool'          => [
                'variant'          => $variant,
                'recipe'           => self::recipe($data, $variant),
                'scales'           => [
                    'categories'       => (int) ($data['poolcategories'] ?? 10),
                    'subcategories'    => (int) ($data['poolsubcategories'] ?? 10),
                    'itemspersubscale' => (int) ($data['poolitems'] ?? 25),
                ],
                'questiontemplate' => [
                    'type'   => 'multichoice',
                    'blanks' => ['stem' => get_string('naming:stem', 'local_catquizlab')],
                ],
                'itemnaming'       => ['pattern' => 'Q-{category}-{subscale}-{index:03d}'],
            ],
            'persons'       => [
                'stratum'  => (string) ($data['stratum'] ?? 'conforming'),
                'severity' => (string) ($data['severity'] ?? 'none'),
                'count'    => (int) ($data['personcount'] ?? self::DEFAULT_PERSONS),
                'distribution' => (string) ($data['abilitydistribution']
                    ?? \local_catquizlab\local\ability_distribution::RECOMMENDED['distribution']),
                'abilitymean'  => (float) unformat_float((string) ($data['abilitymean'] ?? 0)),
                'abilitysd'    => (float) unformat_float((string) ($data['abilitysd'] ?? 1)),
                'abilityrange' => [
                    'min' => (float) unformat_float((string) ($data['abilitymin'] ?? -3)),
                    'max' => (float) unformat_float((string) ($data['abilitymax'] ?? 3)),
                ],
                'variation'    => array_filter([
                    'category' => is_float($catsd = \local_catquizlab\local\decimal::parse($data['catsd'] ?? '')) ? $catsd : null,
                    'subscale' => is_float($subsd = \local_catquizlab\local\decimal::parse($data['subsd'] ?? '')) ? $subsd : null,
                ], static fn($v): bool => $v !== null),
                'severityscale' => [
                    'mild'   => (float) unformat_float((string) ($data['severitymild'] ?? 0.5)),
                    'medium' => (float) unformat_float((string) ($data['severitymedium'] ?? 1.0)),
                    'strong' => (float) unformat_float((string) ($data['severitystrong'] ?? 2.0)),
                ],
                'twins'    => ['enabled' => !empty($data['twins'])],
                'naming'   => ['pattern' => 'P-{stratum}-{index:04d}'],
            ],
            'budgetsbystrategy' => self::per_strategy_budgets($data),
            'budgetsbycell' => self::per_cell_budgets($data),
            'pilot'         => [
                'include' => !empty($data['pilotinclude']),
                'ratio'   => (float) unformat_float((string) ($data['pilotratio'] ?? 0)),
            ],
            'budgets'       => [
                'global'   => [
                    'minitems' => (int) ($data['globalmin'] ?? 20),
                    'maxitems' => (int) ($data['globalmax'] ?? 25),
                ],
                'subscale' => [
                    'minitems' => (int) ($data['subscalemin'] ?? 3),
                    'maxitems' => (int) ($data['subscalemax'] ?? 5),
                ],
                'se'       => [
                    'min' => (float) ($data['semin'] ?? 0.35),
                    'max' => (float) ($data['semax'] ?? 0.75),
                ],
            ],
            'courses'       => [['shortname' => 'catlab-' . time(), 'reference' => null]],
            'tests'         => [['name' => get_string('naming:testdefault', 'local_catquizlab'), 'reference' => null]],
        ];

        // A conforming stratum has no deviation to scale, so a severity would
        // only be misleading.
        if ($definition['persons']['stratum'] === 'conforming') {
            $definition['persons']['severity'] = 'none';
        }

        $factors = array_filter([
            'strategy'       => array_values((array) ($data['sweepstrategies'] ?? [])),
            'variant'        => array_values((array) ($data['sweepvariants'] ?? [])),
            'stratum'        => array_values((array) ($data['sweepstrata'] ?? [])),
            'severity'       => array_values((array) ($data['sweepseverities'] ?? [])),
            'model'          => array_values((array) ($data['sweepmodels'] ?? [])),
            'globalbudget'   => self::parse_pairs((string) ($data['sweepglobalbudgets'] ?? ''), 'items'),
            'subscalebudget' => self::parse_pairs((string) ($data['sweepsubscalebudgets'] ?? ''), 'items'),
            'se'             => self::parse_pairs((string) ($data['sweepse'] ?? ''), 'se'),
            'recipe'         => self::parse_strengths((string) ($data['sweepstrengths'] ?? '')),
        ]);
        if ($factors !== []) {
            $definition['sweep'] = ['factors' => $factors];
        }

        // A cited block is recorded by id and fingerprint, so the manifest can
        // later show that two experiments really shared a blueprint. The form
        // values still win, because the author saw and could change them.
        foreach (['poolpreset' => 'pool', 'personspreset' => 'persons'] as $field => $kind) {
            $presetid = (int) ($data[$field] ?? 0);
            if ($presetid <= 0) {
                continue;
            }
            $preset = preset_library::get($presetid);
            if ($preset === null) {
                continue;
            }
            $definition[$field] = $presetid;
            $definition[$field . 'fingerprint'] = $preset['fingerprint'];
        }

        return $definition;
    }

    /**
     * Budgets that the chosen strategies cannot satisfy with the chosen pool.
     *
     * The arithmetic is budget_feasibility's — the same the browser applies
     * while the form is filled in — for every cell this experiment will run,
     * with the budgets that cell is actually given (#191 AK03): shared, swept
     * level, the strategy's own, the cell's own, then the strategy's
     * neutralisation, as sweep::apply_factors() resolves them. Each problem is
     * reported on the field that set the effective value, a swept level or a
     * cell's own budget with the cell named. The pool's shape is the pool's:
     * domains × subscales per domain. It used to be read from the model's
     * response categories and a field that does not exist, the product was
     * zero, and the check never ran.
     *
     * @param mixed[] $data The submitted form data.
     * @return array<string, string> Field name => message.
     */
    protected static function impossible_budgets(array $data): array {
        $cells = self::effective_cells($data);
        if ($cells === null) {
            return self::impossible_budgets_by_strategy($data);
        }
        $leaves = max(0, (int) ($data['poolcategories'] ?? 0)) * max(0, (int) ($data['poolsubcategories'] ?? 0));
        $items = max(0, (int) ($data['poolitems'] ?? 0));
        $overrides = self::per_strategy_budgets($data);
        $cellbudgets = self::per_cell_budgets($data);
        $sweepfield = [
            'global' => ['globalbudget', 'sweepglobalbudgets'],
            'subscale' => ['subscalebudget', 'sweepsubscalebudgets'],
        ];
        // Every cell named as the browser names it (re-audit 16.12.2026, #191 AK03): its strategy and swept budget
        // levels, and for a cell of the saved sweep (it has a row of its own) its other factors too. Named whenever the
        // experiment has more than one such cell, whichever field the value came from.
        $saved = self::saved_cells($data);
        $labels = [];
        foreach ($cells as $cellkey => $cell) {
            $labels[$cellkey] = self::budget_cell_label(
                (array) $cell['factors'],
                (string) ($cell['definition']['strategy'] ?? ''),
                isset($saved[$cellkey])
            );
        }
        $many = count(array_unique($labels)) > 1;
        $errors = [];

        foreach ($cells as $cellkey => $cell) {
            $definition = $cell['definition'];
            $strategy = (string) ($definition['strategy'] ?? '');
            $budgets = [];
            foreach (['globalmin', 'globalmax', 'subscalemin', 'subscalemax'] as $name) {
                [$level, $key] = self::CELL_FIELDS[$name];
                $budgets[$name] = $definition['budgets'][$level][$key] ?? null;
            }
            foreach (budget_feasibility::check($strategy, $budgets, $leaves, $items) as $problem) {
                // Reported on the field itself by the definition's own validation, with its level.
                if ($problem['code'] === 'minabovemax') {
                    continue;
                }
                [$level, $key] = self::CELL_FIELDS[$problem['field']];
                // Where the effective value came from, in the order the run resolves it (sweep::apply_factors):
                // the cell's own budget over the strategy's, over the swept level, over the shared field (#191 AK03).
                if (isset($cellbudgets[$cellkey][$level][$key])) {
                    $field = self::cell_prefix($cellkey) . 'group';
                    $source = 'cell';
                } else if (isset($overrides[$strategy][$level][$key])) {
                    $field = 'perstrategygroup_' . $strategy;
                    $source = 'strategy';
                } else if (isset($sweepfield[$level]) && array_key_exists($sweepfield[$level][0], $cell['factors'])) {
                    $field = $sweepfield[$level][1];
                    $source = 'level';
                } else {
                    $field = $problem['field'];
                    $source = 'shared';
                }
                $message = get_string('feasibility:withsource', 'local_catquizlab', (object) [
                    'message' => budget_feasibility::message($problem),
                    'source' => get_string('feasibility:from_' . $source, 'local_catquizlab'),
                ]);
                if ($many) {
                    $message = get_string('feasibility:incell', 'local_catquizlab', (object) [
                        'cell' => $labels[$cellkey],
                        'message' => $message,
                    ]);
                }
                // Equal texts are one problem of one named cell; another cell's is another text.
                $errors[$field][$message] = $message;
            }
        }

        return array_map(static fn(array $messages): string => implode(' ', $messages), $errors);
    }

    /**
     * A budget cell's name, the same in the browser (form_script(), data-label) and on the server (re-audit 16.12.2026,
     * #191 AK03): the strategy, the swept global and subscale budget levels, and — for a cell of the saved sweep — its
     * other factors.
     *
     * @param mixed[] $factors The cell's factors (sweep::expand()).
     * @param string $strategy The cell's strategy.
     * @param bool $saved Whether the cell has a row of its own in the form.
     * @return string
     */
    public static function budget_cell_label(array $factors, string $strategy, bool $saved): string {
        $component = 'local_catquizlab';
        $parts = [\local_catquizlab\local\strategy_catalog::has($strategy)
            ? \local_catquizlab\local\strategy_catalog::label($strategy) : $strategy];
        foreach (['globalbudget' => 'global', 'subscalebudget' => 'subscale'] as $factor => $level) {
            $pair = $factors[$factor] ?? null;
            if (is_array($pair)) {
                $parts[] = get_string('feasibility:level_' . $level, $component, (object) [
                    'min' => self::level_end($pair['minitems'] ?? ''),
                    'max' => self::level_end($pair['maxitems'] ?? ''),
                ]);
            }
        }
        if ($saved) {
            $rest = array_diff_key($factors, ['strategy' => true, 'globalbudget' => true, 'subscalebudget' => true]);
            if ($rest !== []) {
                $parts[] = experiment_service::factor_text($rest);
            }
        }

        return implode(', ', $parts);
    }

    /**
     * One end of a swept budget level as the browser writes it: a whole number as digits, anything else as it is.
     *
     * @param mixed $value The end.
     * @return string
     */
    protected static function level_end(mixed $value): string {
        $text = trim((string) $value);

        return preg_match('/^[0-9]+$/', $text) ? (string) (int) $text : $text;
    }

    /**
     * The cells of the saved sweep the form has a row for.
     *
     * @param mixed[] $data The submitted form data.
     * @return array<string, true> Cell key => true.
     */
    protected static function saved_cells(array $data): array {
        $cells = [];
        foreach ($data as $name => $cellkey) {
            if (preg_match('/^cb_[0-9a-f]{10}_key$/', (string) $name)) {
                $cells[(string) $cellkey] = true;
            }
        }

        return $cells;
    }

    /**
     * Every cell the experiment would run, each with the definition its runs are given (#191 AK03).
     *
     * The same resolution as the saved runs: the submitted form as a definition, normalised, expanded by the sweep —
     * shared budgets, then the swept level, the strategy's own budgets, the cell's own, and the strategy's neutralisation
     * (the classical test plays every item, a strategy without subscales has no subscale budget).
     *
     * @param mixed[] $data The submitted form data.
     * @return array<string, array<string, mixed>>|null Cell key => factors, definition; null when the form cannot be
     *     read as a definition yet (its own validation then says why).
     */
    protected static function effective_cells(array $data): ?array {
        try {
            $normalised = (new experiment_definition(self::to_definition($data)))->get_normalised();
            $expansion = \local_catquizlab\local\sweep::expand(experiment_service::sweep_spec($normalised));
        } catch (\Throwable $e) {
            return null;
        }
        $factors = [];
        foreach ((array) ($expansion['cells'] ?? []) as $cell) {
            $factors[(string) $cell['cellkey']] = (array) ($cell['factors'] ?? []);
        }
        $cells = [];
        foreach ((array) ($expansion['runs'] ?? []) as $run) {
            $cellkey = (string) $run['cellkey'];
            if (!isset($cells[$cellkey])) {
                $cells[$cellkey] = ['factors' => $factors[$cellkey] ?? [], 'definition' => (array) $run['definition']];
            }
        }

        return $cells === [] ? null : $cells;
    }

    /**
     * Budgets the chosen strategies cannot satisfy, per strategy, when the form cannot be expanded into its cells.
     *
     * @param mixed[] $data The submitted form data.
     * @return array<string, string> Field name => message.
     */
    protected static function impossible_budgets_by_strategy(array $data): array {
        $leaves = max(0, (int) ($data['poolcategories'] ?? 0)) * max(0, (int) ($data['poolsubcategories'] ?? 0));
        $items = max(0, (int) ($data['poolitems'] ?? 0));
        $overrides = self::per_strategy_budgets($data);
        $errors = [];

        foreach (self::strategies_in_play($data) as $key) {
            $own = (array) ($overrides[$key] ?? []);
            $budgets = [
                'globalmin' => $own['global']['minitems'] ?? ($data['globalmin'] ?? null),
                'globalmax' => $own['global']['maxitems'] ?? ($data['globalmax'] ?? null),
                'subscalemin' => $own['subscale']['minitems'] ?? ($data['subscalemin'] ?? null),
                'subscalemax' => $own['subscale']['maxitems'] ?? ($data['subscalemax'] ?? null),
            ];
            foreach (budget_feasibility::check($key, $budgets, $leaves, $items) as $problem) {
                // A minimum above the maximum the definition's own validation
                // reports on the field, with the level it is in; said twice it
                // would only hide that message behind this one.
                if ($problem['code'] === 'minabovemax') {
                    continue;
                }
                // On the field somebody can change: the strategy's own row where
                // it set this budget itself, the shared field otherwise.
                [$level, $target] = [
                    'globalmin' => ['global', 'minitems'], 'globalmax' => ['global', 'maxitems'],
                    'subscalemin' => ['subscale', 'minitems'], 'subscalemax' => ['subscale', 'maxitems'],
                ][$problem['field']];
                $field = isset($own[$level][$target]) ? 'perstrategygroup_' . $key : $problem['field'];
                $message = budget_feasibility::message($problem);
                $errors[$field] = isset($errors[$field]) ? $errors[$field] . ' ' . $message : $message;
            }
        }

        return $errors;
    }

    /**
     * The browser's half of the form logic; cfg is defined before it.
     *
     * @return string
     */
    protected static function form_script(): string {
        return <<<'JS'
var byid = function(id) { return document.getElementById(id); };
var row = function(id) {
    var el = byid(id);
    return el ? (el.closest('.fitem') || el.closest('.form-group') || el) : null;
};
var style = document.createElement('style');
style.textContent = '.catquizlab-hidden{display:none!important}';
document.head.appendChild(style);
var show = function(node, visible) {
    if (node) { node.classList.toggle('catquizlab-hidden', !visible); }
};
var num = function(value) {
    var v = String(value === undefined || value === null ? '' : value).trim();
    return /^[0-9]+$/.test(v) ? parseInt(v, 10) : null;
};
var inplay = function() {
    var sweep = byid('id_sweepstrategies');
    var keys = [];
    if (sweep) {
        Array.prototype.forEach.call(sweep.options, function(o) {
            if (o.selected && cfg.strategies[o.value]) { keys.push(o.value); }
        });
    }
    var main = byid('id_strategy');
    return {keys: keys.length ? keys : (main && cfg.strategies[main.value] ? [main.value] : []), swept: keys.length > 0};
};
var uses = function(keys, what) {
    return keys.some(function(k) { return cfg.strategies[k][what]; });
};
var fill = function(template, a) {
    return template.replace(/\{\$a->([a-z]+)\}/g, function(m, k) { return a[k] !== undefined ? a[k] : m; });
};
var check = function(key, b, leaves, items) {
    var s = cfg.strategies[key];
    var out = [];
    if (!s || !s.global) { return out; }
    // Each problem with the budget it names (budget_feasibility::check(): the field to change).
    var fields = {minabovemax: 'globalmin', floorabovemaximum: 'globalmax', floorabovepool: 'subscalemin',
        ceilingbelowminimum: 'subscalemax', poolbelowminimum: 'globalmin'};
    var add = function(code, a) {
        a.strategy = s.label;
        out.push({field: fields[code], text: fill(cfg.messages[code], a)});
    };
    var smin = s.subscale ? b.subscalemin : null;
    var smax = s.subscale ? b.subscalemax : null;
    if (b.globalmin !== null && b.globalmax !== null && b.globalmax > 0 && b.globalmin > b.globalmax) {
        add('minabovemax', {minimum: b.globalmin, maximum: b.globalmax});
    }
    if (leaves > 0 && s.floor && smin !== null && smin > 0) {
        if (b.globalmax !== null && b.globalmax > 0 && smin * leaves > b.globalmax) {
            add('floorabovemaximum', {leaves: leaves, submin: smin, floor: smin * leaves, maximum: b.globalmax});
        }
        if (items > 0 && smin > items) { add('floorabovepool', {submin: smin, items: items}); }
    }
    if (leaves > 0 && smax !== null && smax > 0 && b.globalmin !== null && smax * leaves < b.globalmin) {
        add('ceilingbelowminimum', {leaves: leaves, submax: smax, ceiling: smax * leaves, minimum: b.globalmin});
    }
    if (leaves > 0 && items > 0 && b.globalmin !== null && leaves * items < b.globalmin) {
        add('poolbelowminimum', {pool: leaves * items, minimum: b.globalmin});
    }
    return out;
};
var shared = {
    global: ['id_globalmin', 'id_globalmax'],
    subscale: ['id_subscalemin', 'id_subscalemax'],
    se: ['id_semin', 'id_semax'],
    pilot: ['id_pilotinclude']
};
var notes = {global: 'globalmax', subscale: 'subscalemax', se: 'standarderror', pilot: 'pilot'};
var update = function() {
    var play = inplay();
    var keys = play.keys;

    // The choice above, replaced by the sweep's strategies for the runs (#191): kept as the experiment's base strategy,
    // and therefore not disabled — a disabled select is not sent, and the base strategy silently became "fastest".
    var main = byid('id_strategy');
    if (main) {
        main.disabled = false;
        if (play.swept) { main.setAttribute('aria-describedby', 'catquizlab-na-strategy'); }
        else { main.removeAttribute('aria-describedby'); }
    }
    document.querySelectorAll('[data-catquizlab-na="strategy"]').forEach(function(note) {
        note.textContent = play.swept ? fill(cfg.replaced, {strategies: keys.map(function(k) {
            return cfg.strategies[k].label;
        }).join(', ')}) : '';
        note.hidden = !play.swept;
        show(note.closest('.fitem') || note.parentNode, play.swept);
    });

    // Shared fields: hidden and disabled where no strategy in play uses them.
    Object.keys(shared).forEach(function(what) {
        var applies = uses(keys, what);
        shared[what].forEach(function(id) {
            var el = byid(id);
            if (el) { el.disabled = !applies; }
            show(row(id), applies);
        });
        if (what === 'pilot') {
            var ratio = byid('id_pilotratio');
            if (ratio) { ratio.disabled = !applies; }
            show(row('id_pilotratio'), applies);
        }
        document.querySelectorAll('[data-catquizlab-na="' + notes[what] + '"]').forEach(function(note) {
            note.hidden = applies;
            show(note.closest('.fitem') || note.parentNode, !applies);
        });
    });

    // A strategy's own row: only while it is in play, only what it uses.
    Object.keys(cfg.strategies).forEach(function(key) {
        show(row('fgroup_id_perstrategygroup_' + key) || byid('fgroup_id_perstrategygroup_' + key),
            keys.indexOf(key) !== -1);
    });
    document.querySelectorAll('[data-catquizlab-perstrategy]').forEach(function(el) {
        var key = el.getAttribute('data-catquizlab-perstrategy');
        var field = el.getAttribute('data-catquizlab-field');
        var s = cfg.strategies[key] || {};
        var level = field.indexOf('subscale') === 0 ? 'subscale' : 'global';
        var applies = keys.indexOf(key) !== -1 && !!s[level];
        el.disabled = !applies;
        if (!s[level]) {
            el.value = '';
            el.placeholder = level === 'global' ? cfg.allitems : cfg.na;
            return;
        }
        var base = byid('id_' + field);
        el.placeholder = base && !base.disabled ? base.value : '';
    });

    // What the budgets cannot do with this pool.
    var leaves = (num(byid('id_poolcategories') && byid('id_poolcategories').value) || 0)
        * (num(byid('id_poolsubcategories') && byid('id_poolsubcategories').value) || 0);
    var items = num(byid('id_poolitems') && byid('id_poolitems').value) || 0;
    // The swept levels, as the run resolves them (#191 AK03): the strategy's own budget over the swept level over the
    // shared field. A line that cannot be read is left to the server, which names it.
    var levelsof = function(id) {
        var el = byid(id);
        var out = [];
        (el && !el.disabled ? String(el.value) : '').split(/\r?\n/).forEach(function(line) {
            var m = line.trim().match(/^([^/]*)\/(.*)$/);
            if (m) {
                out.push({min: m[1].trim(), max: m[2].trim()});
            }
        });
        return out.length ? out : [null];
    };
    var glevels = levelsof('id_sweepglobalbudgets');
    var slevels = levelsof('id_sweepsubscalebudgets');
    // The saved cells with their own budgets (#96), found by strategy and swept levels (re-audit 11.12.2026, #191): a
    // cell's own budget over the strategy's, over the swept level, over the shared field — as sweep::apply_factors()
    // resolves it on the server. A combination without a saved cell has no own budgets.
    var levelkey = function(level) {
        return level ? (num(level.min) === null ? String(level.min).trim() : num(level.min)) + '/'
            + (num(level.max) === null ? String(level.max).trim() : num(level.max)) : '';
    };
    var cells = Array.prototype.map.call(document.querySelectorAll('[data-catquizlab-cell]'), function(el) {
        return {prefix: el.getAttribute('data-catquizlab-cell'), strategy: el.getAttribute('data-strategy'),
            global: el.getAttribute('data-global') || '', subscale: el.getAttribute('data-subscale') || '',
            label: el.getAttribute('data-label') || ''};
    });
    // A cell's name as the server writes it (experiment_form::budget_cell_label()): the strategy, the swept levels.
    var label = function(key, gl, sl) {
        var parts = [cfg.strategies[key].label];
        [[gl, cfg.levelglobal], [sl, cfg.levelsubscale]].forEach(function(pair) {
            var level = pair[0];
            if (level) {
                var end = function(v) { return num(v) === null ? String(v).trim() : String(num(v)); };
                parts.push(fill(pair[1], {min: end(level.min), max: end(level.max)}));
            }
        });
        return parts.join(', ');
    };
    var found = [];
    keys.forEach(function(key) {
        glevels.forEach(function(gl) {
            slevels.forEach(function(sl) {
                var matching = cells.filter(function(c) {
                    return c.strategy === key && c.global === levelkey(gl) && c.subscale === levelkey(sl);
                });
                (matching.length ? matching : [null]).forEach(function(cell) {
                    var b = {};
                    var from = {};
                    ['globalmin', 'globalmax', 'subscalemin', 'subscalemax'].forEach(function(field) {
                        var mine = cell ? byid('id_' + cell.prefix + field) : null;
                        var own = byid('id_perstrategy_' + key + '_' + field);
                        var base = byid('id_' + field);
                        var level = field.indexOf('global') === 0 ? gl : sl;
                        var value;
                        if (mine && !mine.disabled && String(mine.value).trim() !== '') {
                            value = mine.value;
                            from[field] = 'cell';
                        } else if (own && !own.disabled && String(own.value).trim() !== '') {
                            value = own.value;
                            from[field] = 'strategy';
                        } else if (level) {
                            value = level[field.slice(-3)];
                            from[field] = 'level';
                        } else {
                            value = base && !base.disabled ? base.value : '';
                            from[field] = 'shared';
                        }
                        b[field] = num(value);
                    });
                    found.push({label: cell && cell.label ? cell.label : label(key, gl, sl), cell: cell,
                        problems: check(key, b, leaves, items).map(function(p) {
                            return fill(cfg.withsource, {message: p.text, source: cfg.from[from[p.field]]});
                        })});
                });
            });
        });
    });
    // Named whenever more than one cell is in play (#191 AK03): one problem of one cell once, another cell's apart —
    // equal texts of different cells are not merged into one that names none.
    var names = [];
    found.forEach(function(f) {
        if (names.indexOf(f.label) < 0) { names.push(f.label); }
    });
    var problems = [];
    found.forEach(function(f) {
        f.problems.forEach(function(text) {
            var named = names.length > 1 ? fill(cfg.incell, {cell: f.label, message: text}) : text;
            if (problems.indexOf(named) < 0) { problems.push(named); }
        });
        // The cell's own row says that it is the one (its fields marked invalid while it has a problem).
        if (f.cell) {
            var group = byid('fgroup_id_' + f.cell.prefix + 'group');
            ['globalmin', 'globalmax', 'subscalemin', 'subscalemax'].forEach(function(field) {
                var input = byid('id_' + f.cell.prefix + field);
                if (input) {
                    if (f.problems.length) { input.setAttribute('aria-invalid', 'true'); }
                    else { input.removeAttribute('aria-invalid'); }
                }
            });
            if (group) { group.setAttribute('data-catquizlab-cellproblems', String(f.problems.length)); }
        }
    });
    document.querySelectorAll('[data-catquizlab-feasibility]').forEach(function(box) {
        box.innerHTML = '';
        problems.forEach(function(text) {
            var p = document.createElement('p');
            p.className = 'mb-1';
            p.textContent = text;
            box.appendChild(p);
        });
        box.hidden = problems.length === 0;
        show(box.closest('.fitem') || box.parentNode, problems.length > 0);
    });
};
document.addEventListener('change', update);
document.addEventListener('input', update);
update();
JS;
    }

    /**
     * Every strategy this experiment would run.
     *
     * @param mixed[] $data The submitted form data.
     * @return string[]
     */
    protected static function strategies_in_play(array $data): array {
        // The strategies of the sweep where it has any — they replace the one
        // chosen above, as the sweep's help says — that one otherwise. Both
        // used to count: a classical test chosen above and four other
        // strategies in the sweep was checked as five strategies.
        $keys = array_map('strval', array_values(array_filter(
            (array) ($data['sweepstrategies'] ?? []),
            static fn($v): bool => (string) $v !== ''
        )));
        if ($keys === [] && !empty($data['strategy'])) {
            $keys[] = (string) $data['strategy'];
        }

        return array_values(array_unique(array_filter($keys, static function (string $key): bool {
            return strategy_catalog::has($key);
        })));
    }

    /** @var array<string, array{0: string, 1: string}> A cell's budget fields, with their level and key in the definition. */
    protected const CELL_FIELDS = [
        'globalmin' => ['global', 'minitems'], 'globalmax' => ['global', 'maxitems'],
        'subscalemin' => ['subscale', 'minitems'], 'subscalemax' => ['subscale', 'maxitems'],
        'semin' => ['se', 'min'], 'semax' => ['se', 'max'],
    ];

    /**
     * The form field prefix of one cell: a short hash of its key.
     *
     * @param string $cellkey The sweep cell key.
     * @return string
     */
    public static function cell_prefix(string $cellkey): string {
        return 'cb_' . substr(sha1($cellkey), 0, 10) . '_';
    }

    /**
     * One row of fields per cell of the saved experiment's sweep (#96).
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_cell_budgets(\MoodleQuickForm $mform): void {
        $component = 'local_catquizlab';
        $existing = $this->_customdata['existing'] ?? null;
        if (!$existing instanceof \stdClass || empty($existing->configjson)) {
            return;
        }
        try {
            $definition = \local_catquizlab\local\experiment_definition::from_json((string) $existing->configjson)
                ->get_normalised();
            $expansion = \local_catquizlab\local\sweep::expand(
                \local_catquizlab\local\experiment_service::sweep_spec($definition)
            );
        } catch (\Throwable $e) {
            return;
        }
        $cells = [];
        foreach ((array) ($expansion['runs'] ?? []) as $run) {
            $cells[(string) $run['cellkey']] = (array) $run['definition'];
        }
        if (count($cells) < 1 || count($cells) > 60) {
            return;
        }
        $factors = [];
        foreach ((array) ($expansion['cells'] ?? []) as $cell) {
            $factors[(string) $cell['cellkey']] = (array) ($cell['factors'] ?? []);
        }

        $mform->addElement('header', 'cellbudgets', get_string('form:cellbudgets', $component));
        $mform->addElement('static', 'cellbudgetsexplain', '', get_string('form:cellbudgets_help', $component));
        $na = get_string('form:na_short', $component);
        foreach ($cells as $cellkey => $applied) {
            $prefix = self::cell_prefix($cellkey);
            $strategy = (string) ($applied['strategy'] ?? '');
            // What the browser needs to apply this cell's own budgets as the server does (re-audit 11.12.2026, #191):
            // the cell's strategy and its swept budget levels, by which it finds the cell among the combinations.
            $level = static function (mixed $pair): string {
                return is_array($pair) ? ((string) ($pair['minitems'] ?? '') . '/' . (string) ($pair['maxitems'] ?? '')) : '';
            };
            $mform->addElement('hidden', $prefix . 'key', $cellkey, ['data-catquizlab-cell' => $prefix,
                'data-strategy' => $strategy, 'data-global' => $level($factors[$cellkey]['globalbudget'] ?? null),
                'data-subscale' => $level($factors[$cellkey]['subscalebudget'] ?? null),
                // Its name in a problem, as the server names it (#191 AK03).
                'data-label' => self::budget_cell_label($factors[$cellkey] ?? [], $strategy, true)]);
            $mform->setType($prefix . 'key', PARAM_RAW);
            $group = [];
            foreach (self::CELL_FIELDS as $field => [$level, $key]) {
                $applies = ($level === 'global' && \local_catquizlab\local\strategy_catalog::uses($strategy, 'globalmax'))
                    || ($level === 'subscale' && \local_catquizlab\local\strategy_catalog::uses_subscales($strategy))
                    || ($level === 'se' && \local_catquizlab\local\strategy_catalog::uses_standard_error($strategy));
                $current = $applied['budgets'][$level][$key] ?? null;
                $attributes = ['size' => 5, 'title' => get_string('form:cell_' . $field, $component),
                    'placeholder' => $applies
                        ? ($current === null ? '' : (\local_catquizlab\local\experiment_definition::is_unlimited($current)
                            ? get_string('budget:unlimited', $component)
                            // In the person's language (#192): an SE bound 0.35 reads 0,35 in German, as typed there.
                            : (is_numeric($current) ? \local_catquizlab\local\decimal::localise(0 + $current)
                                : (string) $current)))
                        : ($level === 'global' ? get_string('form:allitems_short', $component) : $na)];
                if (!$applies) {
                    $attributes['disabled'] = 'disabled';
                }
                $group[] = $mform->createElement(
                    'text',
                    $prefix . $field,
                    get_string('form:cell_' . $field, $component),
                    $attributes
                );
            }
            $mform->addGroup(
                $group,
                $prefix . 'group',
                s(\local_catquizlab\local\experiment_service::factor_text($factors[$cellkey] ?? [])),
                ' ',
                false
            );
            foreach (array_keys(self::CELL_FIELDS) as $field) {
                $mform->setType($prefix . $field, PARAM_RAW_TRIMMED);
            }
        }
    }

    /**
     * The per-cell budgets from the submitted data (#96).
     *
     * @param mixed[] $data Submitted data.
     * @return array<mixed> cellkey => budgets
     */
    protected static function per_cell_budgets(array $data): array {
        $budgets = [];
        foreach ($data as $name => $cellkey) {
            if (!preg_match('/^(cb_[0-9a-f]{10}_)key$/', (string) $name, $m)) {
                continue;
            }
            foreach (self::CELL_FIELDS as $field => [$level, $key]) {
                $raw = trim((string) ($data[$m[1] . $field] ?? ''));
                if ($raw === '') {
                    continue;
                }
                $budgets[(string) $cellkey][$level][$key] = \local_catquizlab\local\experiment_definition::is_unlimited($raw)
                    || \core_text::strtolower($raw) === \core_text::strtolower(get_string('budget:unlimited', 'local_catquizlab'))
                    ? \local_catquizlab\local\experiment_definition::UNLIMITED
                    : (is_float(decimal::parse($raw)) ? decimal::parse($raw) : $raw);
            }
        }

        return $budgets;
    }

    /**
     * The form fields of the per-cell budgets of a definition.
     *
     * @param mixed[] $normalised The definition.
     * @return array<mixed>
     */
    protected static function per_cell_fields(array $normalised): array {
        $fields = [];
        foreach ((array) ($normalised['budgetsbycell'] ?? []) as $cellkey => $levels) {
            $prefix = self::cell_prefix((string) $cellkey);
            foreach (self::CELL_FIELDS as $field => [$level, $key]) {
                if (isset($levels[$level][$key])) {
                    $value = $levels[$level][$key];
                    $fields[$prefix . $field] = \local_catquizlab\local\experiment_definition::is_unlimited($value)
                        ? get_string('budget:unlimited', 'local_catquizlab')
                        : self::localised((float) $value);
                }
            }
        }

        return $fields;
    }

    /**
     * The per-strategy budget block, from the form's fields.
     *
     * Only what somebody filled in: an empty field means "use the budgets
     * above", and a strategy with four empty fields does not appear at all.
     *
     * @param mixed[] $data The submitted form data.
     * @return array<string, array<mixed>>
     */
    protected static function per_strategy_budgets(array $data): array {
        $bystrategy = [];

        foreach (strategy_catalog::keys() as $key) {
            $levels = [];

            $levelfields = [
                'global'   => ['minitems' => 'globalmin', 'maxitems' => 'globalmax'],
                'subscale' => ['minitems' => 'subscalemin', 'maxitems' => 'subscalemax'],
            ];
            foreach ($levelfields as $level => $fields) {
                // No subscale budget for a strategy without subscales, whatever
                // was sent: the field is disabled in the browser, and a request
                // that fills it anyway describes nothing the engine would use.
                if ($level === 'subscale' && !strategy_catalog::uses_subscales($key)) {
                    continue;
                }
                if ($level === 'global' && !strategy_catalog::uses($key, 'globalmax')) {
                    continue;
                }
                foreach ($fields as $target => $field) {
                    $value = trim((string) ($data['perstrategy_' . $key . '_' . $field] ?? ''));
                    if ($value === '') {
                        continue;
                    }

                    $levels[$level][$target] = experiment_definition::is_unlimited($value)
                        ? experiment_definition::UNLIMITED
                        : (int) $value;
                }
            }

            if ($levels !== []) {
                $bystrategy[$key] = $levels;
            }
        }

        return $bystrategy;
    }

    /**
     * The per-strategy budget fields, from a stored definition.
     *
     * @param mixed[] $normalised The stored definition.
     * @return array<string, string>
     */
    protected static function per_strategy_fields(array $normalised): array {
        $fields = [];

        foreach ((array) ($normalised['budgetsbystrategy'] ?? []) as $key => $levels) {
            $levelfields = [
                'global'   => ['minitems' => 'globalmin', 'maxitems' => 'globalmax'],
                'subscale' => ['minitems' => 'subscalemin', 'maxitems' => 'subscalemax'],
            ];
            foreach ($levelfields as $level => $map) {
                foreach ($map as $source => $field) {
                    if (isset($levels[$level][$source])) {
                        $fields['perstrategy_' . $key . '_' . $field] = (string) $levels[$level][$source];
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * A float, written the way the person's language writes it.
     *
     * @param float $value The number.
     * @return string
     */
    protected static function localised(float $value): string {
        return format_float($value, -1, true, true);
    }

    /**
     * Convert a stored definition back into form data.
     *
     * @param mixed[] $definition The stored definition.
     * @param int $id The experiment id, or 0 for a new one.
     * @return array<mixed> Form data.
     */
    public static function to_form_data(array $definition, int $id = 0): array {
        $normalised = (new experiment_definition($definition))->get_normalised();
        $params = (array) ($normalised['modelparams'] ?? []);
        $discrimination = (array) ($params['discrimination'] ?? []);
        $guessing = (array) ($params['guessing'] ?? []);
        $recipe = (array) ($normalised['pool']['recipe'] ?? []);
        $factors = (array) ($normalised['sweep']['factors'] ?? []);

        return [
            'id'                 => $id,
            'name'               => (string) ($normalised['name'] ?? ''),
            'description'        => (string) ($normalised['description'] ?? ''),
            'experimentkey'      => (string) ($normalised['experimentkey'] ?? ''),
            'version'            => (string) ($normalised['version'] ?? '1.0.0'),
            'tags'               => implode(', ', (array) ($normalised['tags'] ?? [])),
            'enabled'            => !empty($normalised['enabled']) ? 1 : 0,
            'tier'               => (string) ($normalised['tier'] ?? 'baseline'),
            'seed'               => (int) ($normalised['seed'] ?? 42),
            'replications'       => (int) ($normalised['replications'] ?? 1),
            'model'              => (string) ($normalised['model'] ?? '2pl'),
            'discriminationdist' => (string) ($discrimination['dist'] ?? 'constant'),
            'allowdegenerate'    => !empty($params['allowdegenerate']) ? 1 : 0,
            'discriminationa'    => self::localised((float) ($discrimination['value']
                ?? $discrimination['meanlog'] ?? $discrimination['min'] ?? 1.0)),
            'discriminationb'    => self::localised((float) ($discrimination['sdlog'] ?? $discrimination['max'] ?? 0.3)),
            // The stored μlog and σlog, and the E(a) they make (#159 AK17).
            'lognormalmu'        => self::localised((float) ($discrimination['meanlog'] ?? lognormal::DEFAULT_MU)),
            'lognormalsigma'     => self::localised((float) ($discrimination['sdlog'] ?? lognormal::DEFAULT_SIGMA)),
            'lognormalmean'      => self::localised(round((float) lognormal::expected(
                (float) ($discrimination['meanlog'] ?? lognormal::DEFAULT_MU),
                (float) ($discrimination['sdlog'] ?? lognormal::DEFAULT_SIGMA)
            ), 6)),
            'lognormalsource'    => 'mu,sigma',
            'guessingmin'        => self::localised((float) ($guessing['min'] ?? $guessing['value'] ?? 0.1)),
            'guessingmax'        => self::localised((float) ($guessing['max'] ?? 0.25)),
            'categories'         => (int) ($params['categories'] ?? 4),
            'poolcategories'     => (int) ($normalised['pool']['scales']['categories'] ?? 10),
            'poolsubcategories'  => (int) ($normalised['pool']['scales']['subcategories'] ?? 10),
            'poolitems'          => (int) ($normalised['pool']['scales']['itemspersubscale'] ?? 25),
            'variant'            => (string) ($normalised['pool']['variant'] ?? 'ideal'),
            'recipeshift'        => self::localised((float) ($recipe['shift'] ?? pool_mutator::DEFAULT_SHIFT)),
            'recipefactor'       => self::localised((float) ($recipe['factor'] ?? pool_mutator::DEFAULT_STRETCH)),
            'recipefraction'     => self::localised((float) ($recipe['fraction'] ?? 0.1)),
            'recipesd'           => self::localised((float) ($recipe['sd'] ?? 0.5)),
            'recipegapmin'       => self::localised((float) ($recipe['gapmin'] ?? -0.5)),
            'recipegapmax'       => self::localised((float) ($recipe['gapmax'] ?? 0.5)),
            'stratum'            => (string) ($normalised['persons']['stratum'] ?? 'conforming'),
            'severity'           => (string) ($normalised['persons']['severity'] ?? 'none'),
            'personcount'        => (int) ($normalised['persons']['count'] ?? 50),
            // What the experiment really does — for one saved before these
            // fields existed, the unbounded N(μ = 0, σ = 2) within ±3.
            'abilitydistribution' => \local_catquizlab\local\ability_distribution::of($normalised)['distribution'],
            'abilitymean'        => self::localised(\local_catquizlab\local\ability_distribution::of($normalised)['mean']),
            'abilitysd'          => self::localised(\local_catquizlab\local\ability_distribution::of($normalised)['sd']),
            'abilitymin'         => self::localised(\local_catquizlab\local\ability_distribution::of($normalised)['min']),
            'abilitymax'         => self::localised(\local_catquizlab\local\ability_distribution::of($normalised)['max']),
            'catsd'              => isset($normalised['persons']['variation']['category'])
                ? self::localised((float) $normalised['persons']['variation']['category']) : '',
            'subsd'              => isset($normalised['persons']['variation']['subscale'])
                ? self::localised((float) $normalised['persons']['variation']['subscale']) : '',
            'severitymild'       => self::localised((float) ($normalised['persons']['severityscale']['mild'] ?? 0.5)),
            'severitymedium'     => self::localised((float) ($normalised['persons']['severityscale']['medium'] ?? 1.0)),
            'severitystrong'     => self::localised((float) ($normalised['persons']['severityscale']['strong'] ?? 2.0)),
            'twins'              => !empty($normalised['persons']['twins']['enabled']) ? 1 : 0,
            'strategy'           => (string) ($normalised['strategy'] ?? 'fastest'),
            'globalmin'          => (int) ($normalised['budgets']['global']['minitems'] ?? 20),
            'globalmax'          => (int) ($normalised['budgets']['global']['maxitems'] ?? 25),
            'subscalemin'        => (int) ($normalised['budgets']['subscale']['minitems'] ?? 3),
            'subscalemax'        => (int) ($normalised['budgets']['subscale']['maxitems'] ?? 5),
            'semin'              => self::localised((float) ($normalised['budgets']['se']['min'] ?? 0.35)),
            'semax'              => self::localised((float) ($normalised['budgets']['se']['max'] ?? 0.75)),
            'sweepstrategies'    => (array) ($factors['strategy'] ?? []),
            'sweepvariants'      => (array) ($factors['variant'] ?? []),
            'sweepstrata'        => (array) ($factors['stratum'] ?? []),
            'sweepseverities'    => (array) ($factors['severity'] ?? []),
            'sweepmodels'        => (array) ($factors['model'] ?? []),
            'sweepglobalbudgets' => self::render_pairs(
                (array) ($factors['globalbudget'] ?? []),
                ['minitems', 'maxitems']
            ),
            'sweepsubscalebudgets' => self::render_pairs(
                (array) ($factors['subscalebudget'] ?? []),
                ['minitems', 'maxitems']
            ),
            'sweepse'            => self::render_pairs((array) ($factors['se'] ?? []), ['min', 'max']),
            'sweepstrengths'     => implode("\n", array_map(
                static function (array $level): string {
                    $key = array_key_first($level);
                    if ($key === null) {
                        return '';
                    }

                    // In the person's language (#192); the key stays as it is.
                    return $key === 'fraction'
                        ? \local_catquizlab\local\decimal::localise(round(100 * (float) $level[$key], 4))
                        : $key . '=' . \local_catquizlab\local\decimal::localise($level[$key]);
                },
                (array) ($factors['recipe'] ?? [])
            )),
            'poolpreset'         => (int) ($normalised['poolpreset'] ?? 0),
            'personspreset'      => (int) ($normalised['personspreset'] ?? 0),
            'pilotinclude'       => !empty($normalised['pilot']['include']) ? 1 : 0,
            'pilotratio'         => self::localised((float) ($normalised['pilot']['ratio'] ?? 20)),
        ] + self::per_strategy_fields($normalised) + self::per_cell_fields($normalised);
    }

    /** @var string[] The keys a disturbance strength may name (#126). */
    public const STRENGTH_KEYS = ['fraction', 'shift', 'factor', 'sd'];

    /** @var array<string, string> The sweep fields with levels, and the kind of their levels (#126). */
    /** @var int DigiTwins per replication of a new experiment (#192 AK03). */
    public const DEFAULT_PERSONS = 1000;

    /** @var string[] The fields read as localised floats (PARAM_LOCALISEDFLOAT), each checked as a number (#192). */
    public const LOCALISED_FLOATS = [
        'discriminationa', 'discriminationb', 'guessingmin', 'guessingmax',
        'recipeshift', 'recipefactor', 'recipefraction', 'recipesd', 'recipegapmin', 'recipegapmax', 'semin', 'semax',
        'abilitymean', 'abilitysd', 'abilitymin', 'abilitymax', 'severitymild', 'severitymedium', 'severitystrong',
        'pilotratio',
    ];

    /** @var array<string, string> Sweep level fields and the kind of value each level holds. */
    public const LEVEL_FIELDS = [
        'sweepglobalbudgets' => 'items',
        'sweepsubscalebudgets' => 'items',
        'sweepse' => 'se',
        'sweepstrengths' => 'strength',
    ];

    /**
     * Read the levels of a sweep field, and say what is wrong with any line (#126).
     *
     * Empty means "not varied". A non-empty line that cannot be read is an
     * error with its line number — never dropped without a word, which is
     * what the old parsers did: "40-15" vanished and the experiment ran
     * without the level somebody had typed.
     *
     * @param string $value The raw field value, one level per line.
     * @param string $kind items (min/max integers), se (min/max decimals) or strength.
     * @return array{levels: array<array<mixed>>, errors: string[]}
     */
    public static function parse_levels(string $value, string $kind): array {
        $component = 'local_catquizlab';
        $levels = [];
        $errors = [];
        $seen = [];
        foreach (preg_split('/\r?\n/', $value) ?: [] as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $a = (object) ['line' => $index + 1, 'text' => $line];
            $level = null;
            if ($kind === 'strength') {
                $at = strpos($line, '=');
                if ($at !== false) {
                    $key = trim(substr($line, 0, $at));
                    $raw = trim(substr($line, $at + 1));
                    $raw = str_replace(',', '.', $raw);
                    if (!in_array($key, self::STRENGTH_KEYS, true)) {
                        $errors[] = get_string('levels:unknownkey', $component, (object) ((array) $a + [
                            'keys' => implode(', ', self::STRENGTH_KEYS),
                        ]));
                        continue;
                    }
                    if (!is_numeric($raw)) {
                        $errors[] = get_string('levels:notanumber', $component, $a);
                        continue;
                    }
                    $level = [$key => (float) $raw];
                } else {
                    $raw = str_replace(',', '.', $line);
                    if (!is_numeric($raw) || (float) $raw <= 0 || (float) $raw > 100) {
                        $errors[] = get_string('levels:share', $component, $a);
                        continue;
                    }
                    // A percentage is written as a percentage and stored as a share.
                    $number = (float) $raw;
                    $level = ['fraction' => $number > 1.0 ? $number / 100.0 : $number];
                }
            } else {
                $parts = array_map('trim', explode('/', str_replace(',', '.', $line)));
                $integers = $kind === 'items';
                $valid = count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])
                    && (!$integers || (ctype_digit($parts[0]) && ctype_digit($parts[1])));
                if (!$valid) {
                    $errors[] = get_string($integers ? 'levels:itempair' : 'levels:sepair', $component, $a);
                    continue;
                }
                [$min, $max] = $integers ? [(int) $parts[0], (int) $parts[1]] : [(float) $parts[0], (float) $parts[1]];
                if ($min > $max) {
                    $errors[] = get_string('levels:minmax', $component, $a);
                    continue;
                }
                if (!$integers && $min <= 0) {
                    $errors[] = get_string('levels:sepositive', $component, $a);
                    continue;
                }
                if ($integers && $max < 1) {
                    $errors[] = get_string('levels:itemspositive', $component, $a);
                    continue;
                }
                $level = $integers ? ['minitems' => $min, 'maxitems' => $max] : ['min' => $min, 'max' => $max];
            }
            $key = json_encode($level);
            if (isset($seen[$key])) {
                $errors[] = get_string('levels:duplicate', $component, $a);
                continue;
            }
            $seen[$key] = true;
            $levels[] = $level;
        }

        return ['levels' => $levels, 'errors' => $errors];
    }

    /**
     * Parse one level per line, each written as "min/max".
     *
     * @param string $value The raw field value.
     * @param string $kind 'items' for integer item budgets, 'se' for the SE window.
     * @return array<array<mixed>> One block per readable line; validation() refuses the others.
     */
    public static function parse_pairs(string $value, string $kind): array {
        return self::parse_levels($value, $kind === 'se' ? 'se' : 'items')['levels'];
    }

    /**
     * Parse one disturbance strength per line.
     *
     * A bare number is read as the affected share for the error and depletion
     * variants; "shift=1.0" or "factor=1.25" name the key explicitly for the
     * variants that measure their strength differently. The recipe is filtered
     * against the variant of each cell during expansion, so a level that does
     * not apply is dropped rather than making the cell invalid.
     *
     * @param string $value The raw field value.
     * @return array<array<mixed>> One recipe block per readable line; validation() refuses the others.
     */
    public static function parse_strengths(string $value): array {
        return self::parse_levels($value, 'strength')['levels'];
    }

    /**
     * Render parsed levels back into the textarea format.
     *
     * @param mixed[] $levels The levels from the definition.
     * @param string[] $keys The two keys to join with a slash.
     * @return string
     */
    protected static function render_pairs(array $levels, array $keys): string {
        $lines = [];
        foreach ($levels as $level) {
            if (isset($level[$keys[0]], $level[$keys[1]])) {
                // In the person's language (#192): "0,3/0,6" on a German site; integers stay integers.
                $lines[] = \local_catquizlab\local\decimal::localise($level[$keys[0]]) . '/'
                    . \local_catquizlab\local\decimal::localise($level[$keys[1]]);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Split a comma-separated tag field into a list.
     *
     * @param string $value The raw field value.
     * @return string[] Trimmed, non-empty tags.
     */
    protected static function split_tags(string $value): array {
        $tags = array_map('trim', explode(',', $value));

        return array_values(array_filter($tags, static fn(string $tag): bool => $tag !== ''));
    }

    /**
     * The log-normal parameters from the two inputs the author set last (#159).
     *
     * @param mixed[] $data The submitted data.
     * @return array<mixed> lognormal::solve(), with field: the input an error belongs to.
     */
    protected static function lognormal_solved(array $data): array {
        $source = array_values(array_intersect(
            explode(',', (string) ($data['lognormalsource'] ?? 'mu,sigma')),
            array_keys(lognormal::FIELDS)
        ));
        if (count($source) !== 2) {
            $source = ['mu', 'sigma'];
        }
        $given = [];
        foreach ($source as $role) {
            $raw = trim((string) ($data[lognormal::FIELDS[$role]] ?? ''));
            $value = \local_catquizlab\local\decimal::parse($raw);
            if ($value === false || $value === null) {
                return ['ok' => false, 'error' => 'form:notanumber', 'field' => lognormal::FIELDS[$role]];
            }
            $given[$role] = (float) $value;
        }
        $solved = lognormal::solve($given);
        $computed = array_values(array_diff(array_keys(lognormal::FIELDS), $source))[0];
        $solved['field'] = $solved['error'] === 'lognormal:errorsigma' ? 'lognormalsigma'
            : ($solved['error'] === 'lognormal:errormean' ? 'lognormalmean' : lognormal::FIELDS[$computed]);

        return $solved;
    }

    /**
     * Assemble the model parameter block from the form fields.
     *
     * @param mixed[] $data The submitted data.
     * @param string $model The public model key.
     * @return array<mixed>
     */
    protected static function model_params(array $data, string $model): array {
        $params = [];
        $key = model_catalog::normalise($model) ?? $model;

        if (model_catalog::has($key) && model_catalog::needs_discrimination($key)) {
            $dist = (string) ($data['discriminationdist'] ?? 'constant');
            $a = (float) ($data['discriminationa'] ?? 1.0);
            $b = (float) ($data['discriminationb'] ?? 0.3);

            if ($dist === 'lognormal') {
                // The two inputs the author set decide; only μlog and σlog are stored (#159 AK16).
                $solved = self::lognormal_solved($data);
                $params['discrimination'] = ['dist' => 'lognormal',
                    'meanlog' => $solved['ok'] ? $solved['mu'] : $a, 'sdlog' => $solved['ok'] ? $solved['sigma'] : $b];
            } else if ($dist === 'uniform') {
                $params['discrimination'] = ['dist' => 'uniform', 'min' => $a, 'max' => $b];
            } else {
                $params['discrimination'] = ['dist' => 'constant', 'value' => $a];
                // The degenerate flag is only set when the author ticked the
                // box that says so. Setting it here automatically, as this used
                // to, defeated the check it exists for: a run labelled 2PL
                // would quietly be a Rasch run, and the validator would have
                // said so had the form not answered the question on the
                // author's behalf.
                if (!empty($data['allowdegenerate'])) {
                    $params['allowdegenerate'] = true;
                }
            }
        }

        if (model_catalog::has($key) && model_catalog::needs_guessing($key)) {
            $params['guessing'] = [
                'dist' => 'uniform',
                'min'  => (float) ($data['guessingmin'] ?? 0.1),
                'max'  => (float) ($data['guessingmax'] ?? 0.25),
            ];
        }

        if (model_catalog::has($key) && model_catalog::is_polytomous($key)) {
            $params['categories'] = (int) ($data['categories'] ?? 4);
        }

        return $params;
    }

    /**
     * Assemble the variant recipe from the form fields.
     *
     * @param mixed[] $data The submitted data.
     * @param string $variant The pool variant.
     * @return array<mixed>
     */
    protected static function recipe(array $data, string $variant): array {
        switch ($variant) {
            case 'shifted':
                return ['shift' => (float) ($data['recipeshift'] ?? pool_mutator::DEFAULT_SHIFT)];
            case 'stretched':
                return ['factor' => (float) ($data['recipefactor'] ?? pool_mutator::DEFAULT_STRETCH)];
            case 'gappy':
                return [
                    'gapmin' => (float) ($data['recipegapmin'] ?? -0.5),
                    'gapmax' => (float) ($data['recipegapmax'] ?? 0.5),
                    'mode'   => pool_mutator::GAP_MODE_FIXEDN,
                ];
            case 'depleted':
            case 'taggingerror':
                return ['fraction' => (float) ($data['recipefraction'] ?? 0.1)];
            case 'calibrationerror':
                return [
                    'fraction' => (float) ($data['recipefraction'] ?? 0.1),
                    'sd'       => (float) ($data['recipesd'] ?? 0.5),
                ];
            default:
                return [];
        }
    }

    /**
     * The editor sections, with a one-line summary of what each currently holds.
     *
     * The mockup shows the summary next to the collapsed section, so an author
     * can see the whole design without opening eight panels one after another.
     *
     * @param mixed[] $definition The normalised definition being edited.
     * @return array<array<mixed>> One entry per section: number, anchor, title, summary.
     */
    public static function sections(array $definition): array {
        $component = 'local_catquizlab';
        $model = (string) ($definition['model'] ?? '2pl');
        $strategy = (string) ($definition['strategy'] ?? 'fastest');
        $variant = (string) ($definition['pool']['variant'] ?? 'ideal');
        $scales = (array) ($definition['pool']['scales'] ?? []);
        $persons = (array) ($definition['persons'] ?? []);
        $budgets = (array) ($definition['budgets'] ?? []);
        $factors = (array) ($definition['sweep']['factors'] ?? []);

        $items = (int) ($scales['categories'] ?? 0)
            * (int) ($scales['subcategories'] ?? 0)
            * (int) ($scales['itemspersubscale'] ?? 0);

        return [
            [
                'number'  => 1,
                'anchor'  => 'id_basics',
                'title'   => get_string('form:basics', $component),
                'summary' => (string) ($definition['name'] ?? ''),
            ],
            [
                'number'  => 2,
                'anchor'  => 'id_modelheader',
                'title'   => get_string('form:model', $component),
                'summary' => get_string('editor:modelsummary', $component, (object) [
                    'model' => model_catalog::has($model) ? model_catalog::label($model) : $model,
                    'engine' => model_catalog::has($model) ? model_catalog::engine_key($model) : '—',
                ]),
            ],
            [
                'number'  => 3,
                'anchor'  => 'id_poolheader',
                'title'   => get_string('form:pool', $component),
                'summary' => get_string('editor:poolsummary', $component, (object) [
                    'variant' => get_string('variant:' . $variant, $component),
                    'items'   => $items,
                ]),
            ],
            [
                'number'  => 4,
                'anchor'  => 'id_personsheader',
                'title'   => get_string('form:persons', $component),
                'summary' => get_string('editor:personsummary', $component, (object) [
                    'stratum' => get_string('stratum:' . ($persons['stratum'] ?? 'conforming'), $component),
                    'count'   => (int) ($persons['count'] ?? 0),
                ]),
            ],
            [
                'number'  => 5,
                'anchor'  => 'id_catheader',
                'title'   => get_string('form:cat', $component),
                'summary' => get_string('editor:catsummary', $component, (object) [
                    'strategy' => strategy_catalog::has($strategy)
                        ? strategy_catalog::label($strategy)
                        : $strategy,
                    'min'      => (int) ($budgets['global']['minitems'] ?? 0),
                    'max'      => (int) ($budgets['global']['maxitems'] ?? 0),
                    'semin'    => format_float((float) ($budgets['se']['min'] ?? 0), 2),
                    'semax'    => format_float((float) ($budgets['se']['max'] ?? 0), 2),
                ]),
            ],
            [
                'number'  => 6,
                'anchor'  => 'id_sweepheader',
                'title'   => get_string('form:sweep', $component),
                'summary' => get_string('editor:sweepsummary', $component, (object) [
                    'factors'      => $factors === []
                        ? get_string('editor:nofactors', $component)
                        : implode(', ', array_keys($factors)),
                    'replications' => (int) ($definition['replications'] ?? 1),
                ]),
            ],
        ];
    }

    /**
     * Strategy options, labelled for publication with the internal key shown.
     *
     * @return array<string, string>
     */
    public static function strategy_menu(): array {
        // Only what the installed engine can play — for the strategy and for
        // the sweep alike. 0.6.94 filtered the catalogue's menu and missed
        // this one, which both selects use: "balanced" and "pilot" stayed on
        // offer and validation then refused them.
        $menu = [];
        foreach (strategy_catalog::keys() as $key) {
            if (strategy_catalog::runnable($key)) {
                $menu[$key] = strategy_catalog::label($key) . ' (' . $key . ')';
            }
        }
        return $menu;
    }

    /**
     * Model options, labelled with the engine key they resolve to.
     *
     * @return array<string, string>
     */
    public static function model_menu(): array {
        $menu = [];
        foreach (model_catalog::keys() as $key) {
            $menu[$key] = model_catalog::label($key) . ' — ' . model_catalog::engine_key($key);
        }
        return $menu;
    }

    /**
     * Pool-variant options.
     *
     * @return array<string, string>
     */
    public static function variant_menu(): array {
        $menu = [];
        foreach (experiment_definition::VARIANTS as $variant) {
            $menu[$variant] = get_string('variant:' . $variant, 'local_catquizlab');
        }
        return $menu;
    }

    /**
     * Person-stratum options.
     *
     * @return array<string, string>
     */
    public static function stratum_menu(): array {
        $menu = [];
        foreach (experiment_definition::STRATA as $stratum) {
            $menu[$stratum] = get_string('stratum:' . $stratum, 'local_catquizlab');
        }
        return $menu;
    }

    /**
     * Severity options.
     *
     * @return array<string, string>
     */
    public static function severity_menu(): array {
        $menu = [];
        foreach (experiment_definition::SEVERITIES as $severity) {
            $menu[$severity] = get_string('severity:' . $severity, 'local_catquizlab');
        }
        return $menu;
    }

    /**
     * Tier options.
     *
     * @return array<string, string>
     */
    public static function tier_menu(): array {
        $menu = [];
        foreach (experiment_definition::TIERS as $tier) {
            $menu[$tier] = get_string('tier:' . $tier, 'local_catquizlab');
        }
        return $menu;
    }
}

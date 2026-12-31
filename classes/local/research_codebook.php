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
 * The data dictionary of the research data package (#156 AK2, AK7): every table, its key and joins, every column
 * with its type, unit and meaning, in English and German.
 *
 * Types: integer, number (decimal point, NaN/Inf written as such), string, boolean (0/1), timestamp (Unix seconds,
 * UTC), json (a JSON value in one cell), list (values separated by ";"). An empty cell is a missing value (NA): never
 * a zero. Kept in code, not in language strings, because it is part of the package's schema and versioned with it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class research_codebook {
    /**
     * The tables, in the order the package writes them.
     *
     * @return array<string, array{key: string[], joins: array<string, string>, en: string, de: string}>
     */
    public static function tables(): array {
        return [
            'experiments' => ['key' => ['experimentid'], 'joins' => [],
                'en' => 'The experiment: its current name, the hash of its design, its definition as stored.',
                'de' => 'Das Experiment: aktueller Name, Hash seines Designs, Definition wie gespeichert.'],
            'runs' => ['key' => ['runid'], 'joins' => ['experimentid' => 'experiments.experimentid'],
                'en' => 'One row per run of the selection (a sweep cell × replication) with its design coordinates, seeds, '
                    . 'RNG schema and pool fingerprint.',
                'de' => 'Eine Zeile je Lauf der Auswahl (Sweep-Zelle × Replikation) mit Designkoordinaten, Seeds, '
                    . 'RNG-Schema und Pool-Fingerprint.'],
            'items' => ['key' => ['runid', 'questionid'], 'joins' => ['runid' => 'runs.runid'],
                'en' => 'Every generated item of every run: true parameters and placement beside what the engine was told, '
                    . 'and the canonical key that is the same in every run of a replication.',
                'de' => 'Jedes erzeugte Item jedes Laufs: wahre Parameter und Platzierung neben dem, was der Engine gesagt '
                    . 'wurde, und der kanonische Schlüssel, der in jedem Lauf einer Replikation gleich ist.'],
            'twins' => ['key' => ['runid', 'personid'], 'joins' => ['runid' => 'runs.runid'],
                'en' => 'Every simulated person (digital twin) of every run, with or without a sitting.',
                'de' => 'Jede simulierte Person (digitaler Twin) jedes Laufs, mit oder ohne Testbearbeitung.'],
            'truth_profiles' => ['key' => ['runid', 'personid', 'level', 'categoryindex', 'subscaleindex'],
                'joins' => ['runid, personid' => 'twins.runid, twins.personid'],
                'en' => 'The true ability profile of every twin in long form: one global row, one per category, one per '
                    . 'subscale.',
                'de' => 'Das wahre Fähigkeitsprofil jedes Twins im Langformat: eine globale Zeile, eine je Kategorie, eine je '
                    . 'Subskala.'],
            'twin_item_responses' => ['key' => ['runid', 'personid', 'itemkey'],
                'joins' => ['runid, personid' => 'twins.runid, twins.personid', 'runid, questionid' =>
                    'items.runid, items.questionid'],
                'en' => 'POTENTIAL responses: the answer every twin would give to every item of its run\'s pool, computed '
                    . 'by the function that answers in a sitting. Not interactions: most were never administered. Only '
                    . 'runs under RNG schema 2; for others the table has no rows. Never mix with steps without saying so.',
                'de' => 'POTENZIELLE Antworten: die Antwort, die jeder Twin auf jedes Item des Pools seines Laufs gäbe, '
                    . 'berechnet mit der Funktion, die in einer Testbearbeitung antwortet. Keine Interaktionen: die '
                    . 'meisten wurden nie gestellt. Nur Läufe unter RNG-Schema 2; für andere hat die Tabelle keine Zeilen. '
                    . 'Nie ungekennzeichnet mit steps mischen.'],
            'attempts' => ['key' => ['attemptid'], 'joins' => ['runid' => 'runs.runid', 'runid, personid' =>
                'twins.runid, twins.personid'],
                'en' => 'Every sitting with a trace, valid, invalid or unknown: final estimate, error, length, how it '
                    . 'ended and whether it may go into the figures. Retries of a sitting are one row.',
                'de' => 'Jede Testbearbeitung mit Trace, gültig, ungültig oder unbekannt: finale Schätzung, Fehler, Länge, '
                    . 'wie sie endete und ob sie in die Kennzahlen darf. Wiederholungen einer Testbearbeitung sind eine '
                    . 'Zeile.'],
            'validity' => ['key' => ['attemptid'], 'joins' => ['attemptid' => 'attempts.attemptid'],
                'en' => 'The validity verdicts of every sitting, apart: the rule in force, the statistical rules, the '
                    . 'engine\'s own verdict, how it ended.',
                'de' => 'Die Gültigkeitsurteile jeder Testbearbeitung, getrennt: geltende Regel, statistische Regeln, '
                    . 'Urteil der Engine, wie sie endete.'],
            'analysis_population' => ['key' => ['attemptid'], 'joins' => ['attemptid' => 'attempts.attemptid'],
                'en' => 'Which sittings the results page counted under the filter the package was taken with, and why '
                    . 'the others not.',
                'de' => 'Welche Testbearbeitungen die Ergebnisseite unter dem Filter zählte, mit dem das Paket erstellt '
                    . 'wurde, und warum die übrigen nicht.'],
            'steps' => ['key' => ['attemptid', 'step'], 'joins' => ['attemptid' => 'attempts.attemptid',
                'runid, questionid' => 'items.runid, items.questionid'],
                'en' => 'The ADMINISTERED responses: every question a sitting was really given, in order, with the score '
                    . 'the engine recorded and the estimate after it.',
                'de' => 'Die GESTELLTEN Antworten: jede Frage, die eine Testbearbeitung wirklich bekam, in Reihenfolge, '
                    . 'mit der von der Engine aufgezeichneten Bewertung und der Schätzung danach.'],
            'estimated_profiles' => ['key' => ['attemptid', 'category', 'subscale'],
                'joins' => ['attemptid' => 'attempts.attemptid'],
                'en' => 'The estimated ability per subscale of every sitting, with its local standard error and whether '
                    . 'that scale result may go into the figures.',
                'de' => 'Die geschätzte Fähigkeit je Subskala jeder Testbearbeitung, mit lokalem Standardfehler und ob '
                    . 'dieses Skalenergebnis in die Kennzahlen darf.'],
            'scale_maps' => ['key' => ['runid', 'catscaleid'], 'joins' => ['runid' => 'runs.runid',
                'runid, catscaleid' => 'items.runid, items.assignedcatscaleid'],
                'en' => 'Which engine scale is which scale of the design, per run: joins an administered item to its '
                    . 'subscale, also where the engine gave that subscale no estimate.',
                'de' => 'Welche Engine-Skala welche Skala des Designs ist, je Lauf: verbindet ein gestelltes Item mit '
                    . 'seiner Subskala, auch wo die Engine für die Subskala keine Schätzung gab.'],
            'remeasurements' => ['key' => ['attemptid', 'number'], 'joins' => ['attemptid' => 'attempts.attemptid',
                'runid, personid' => 'twins.runid, twins.personid'],
                'en' => 'Sittings without a result that were measured again from the first question, one row per new '
                    . 'measurement: how the one before ended, when and why it was approved, what came of it. The one before is '
                    . 'in no other table. Empty where nothing was measured again.',
                'de' => 'Testbearbeitungen ohne Ergebnis, die ab der ersten Frage neu gemessen wurden, eine Zeile je '
                    . 'Nachmessung: wie die vorige endete, wann und warum sie freigegeben wurde, was daraus wurde. Die vorige '
                    . 'steht in keiner anderen Tabelle. Leer, wo nichts neu gemessen wurde.'],
            // The CLASSIC reference from another campaign (#198), when one is assigned (else the tables are empty).
            'classic_reference' => ['key' => ['assignmentid'], 'joins' => ['targetexperimentid' =>
                'experiments.experimentid'],
                'en' => 'The CLASSIC reference of another experiment assigned to this one: which source, when, and the '
                    . 'fingerprint of what its compatibility was checked on. Empty without an assignment.',
                'de' => 'Die diesem Experiment zugeordnete CLASSIC-Referenz eines anderen Experiments: welche Quelle, '
                    . 'wann, und der Fingerprint dessen, worauf die Kompatibilität geprüft wurde. Leer ohne Zuordnung.'],
            'classic_reference_pairs' => ['key' => ['assignmentid', 'pairstatus', 'targetattemptid', 'twinid', 'pairreason'],
                'joins' => ['assignmentid' => 'classic_reference.assignmentid', 'targetattemptid' => 'attempts.attemptid',
                    'referenceattemptid' => 'reference_attempts.attemptid'],
                'en' => 'The pair list: every targeted-mode sitting of this experiment with the CLASSIC sitting of the '
                    . 'reference it is compared with, or why it is not; then every sitting, twin or cell of the source '
                    . 'that is out, with why. One contrast per target experiment: the same reference sitting may appear '
                    . 'in the pair list of another experiment, never twice in one figure.',
                'de' => 'Die Paarliste: jede Testbearbeitung eines zielgerichteten Modus dieses Experiments mit der '
                    . 'CLASSIC-Testbearbeitung der Referenz, mit der sie verglichen wird, oder warum nicht; danach jede '
                    . 'Testbearbeitung, jeder Zwilling und jede Zelle der Quelle, die ausgeschlossen ist, mit Grund. Ein '
                    . 'Kontrast je Zielexperiment: dieselbe Referenzbearbeitung kann in der Paarliste eines anderen '
                    . 'Experiments stehen, nie zweimal in einer Kennzahl.'],
        ];
    }

    /**
     * The tables and, for a CLASSIC reference of another campaign (#198), their reference_ counterparts: the same
     * columns, restricted to the reference sittings the pair list names and to their runs; empty without one.
     *
     * @return array<string, array{key: string[], joins: array<string, string>, en: string, de: string}>
     */
    public static function all_tables(): array {
        $out = self::tables();
        foreach (research_package::REFERENCE_TABLES as $table) {
            $meta = $out[$table];
            $out['reference_' . $table] = ['key' => $meta['key'], 'joins' => ['runid' => 'reference_runs.runid'],
                'en' => 'As ' . $table . ', for the CLASSIC reference sittings of another experiment that '
                    . 'classic_reference_pairs names (read from that experiment, not copied there).',
                'de' => 'Wie ' . $table . ', für die CLASSIC-Referenzbearbeitungen eines anderen Experiments, die '
                    . 'classic_reference_pairs nennt (aus jenem Experiment gelesen, dort nicht kopiert).'];
        }

        return $out;
    }

    /**
     * Every column of every table: type, unit and meaning.
     *
     * @return array<string, array{type: string, unit: string, en: string, de: string}>
     */
    public static function columns(): array {
        $c = static fn(string $type, string $en, string $de, string $unit = ''): array =>
            ['type' => $type, 'unit' => $unit, 'en' => $en, 'de' => $de];
        $theta = 'logit';

        return [
            // Keys.
            'experimentid' => $c('integer', 'Experiment id.', 'Experiment-ID.'),
            'runid' => $c('integer', 'Run id.', 'Lauf-ID.'),
            'assignmentid' => $c('integer', 'The CLASSIC reference assignment (#198).', 'Die Zuordnung der '
                . 'CLASSIC-Referenz (#198).'),
            'compathash' => $c('string', 'SHA-256 of the identities the compatibility was checked on (runs, pools, scale '
                . 'maps, profiles, seeds, engine).', 'SHA-256 der Identitäten, auf die die Kompatibilität geprüft wurde '
                . '(Läufe, Pools, Skalenkarten, Profile, Seeds, Engine).'),
            'assignmentstatus' => $c('string', 'active, or revoked (the row stays, with who and why).', 'active oder '
                . 'revoked (die Zeile bleibt, mit wer und warum).'),
            'pairstatus' => $c('string', 'paired; excluded (a target sitting without a valid pair, see pairreason); '
                . 'reference-excluded (a sitting, twin or cell of the source that is out).', 'paired; excluded (eine '
                . 'Zielbearbeitung ohne gültiges Paar, siehe pairreason); reference-excluded (eine Bearbeitung, ein '
                . 'Zwilling oder eine Zelle der Quelle, die ausgeschlossen ist).'),
            'pairreason' => $c('string', 'Why there is no pair (a code: no-reference-for-twin, target-invalid, '
                . 'twin-profile-differs, score-differs-from-oracle:ITEM, common-item-score-differs:ITEM, '
                . 'no-collected-sitting, cell: …); empty for a pair.', 'Warum es kein Paar gibt (ein Code: '
                . 'no-reference-for-twin, target-invalid, twin-profile-differs, score-differs-from-oracle:ITEM, '
                . 'common-item-score-differs:ITEM, no-collected-sitting, cell: …); leer bei einem Paar.'),
            'targetengine' => $c('string', 'The engine the target run was played under: the versions of local_catquiz, '
                . 'mod_adaptivequiz and adaptivequizcatmodel_catquiz and the git commit; - for an engine installed without git, '
                . '? for what is not proven', 'Die Engine, unter der der Ziellauf gespielt wurde: Versionen von local_catquiz, '
                . 'mod_adaptivequiz und adaptivequizcatmodel_catquiz und der Git-Commit; - bei Installation ohne Git, ? für '
                . 'nicht Belegtes'),
            'targetengineproof' => $c('string', 'What proves it: history (recorded by every execution), upgrade-log (Moodle\'s '
                . 'upgrade log over the time played), or both', 'Was es belegt: history (von jeder Ausführung aufgezeichnet), '
                . 'upgrade-log (Moodles Upgrade-Protokoll über die Spielzeit) oder beides'),
            'referenceengine' => $c('string', 'The same of the reference run', 'Dasselbe für den Referenzlauf'),
            'referenceengineproof' => $c('string', 'What proves it', 'Was es belegt'),
            'targetexperimentid' => $c('integer', 'The experiment compared with the reference.', 'Das Experiment, das '
                . 'mit der Referenz verglichen wird.'),
            'sourceexperimentid' => $c('integer', 'The experiment whose CLASSIC sittings are the reference.', 'Das '
                . 'Experiment, dessen CLASSIC-Bearbeitungen die Referenz sind.'),
            'contrast' => $c(
                'string',
                'The targeted mode compared with the reference (deficit, strength, relevant).',
                'Der zielgerichtete Modus, der mit der Referenz verglichen wird (deficit, strength, relevant).'
            ),
            'targetrunid' => $c('integer', 'The run of the target sitting.', 'Der Lauf der Zielbearbeitung.'),
            'targetattemptid' => $c('integer', 'The target sitting.', 'Die Zielbearbeitung.'),
            'referenceexperimentid' => $c('integer', 'The experiment of the reference sitting.', 'Das Experiment der '
                . 'Referenzbearbeitung.'),
            'referencerunid' => $c('integer', 'The run of the reference sitting.', 'Der Lauf der Referenzbearbeitung.'),
            'referenceattemptid' => $c('integer', 'The reference sitting (a CLASSIC sitting of the source); empty where '
                . 'there is none.', 'Die Referenzbearbeitung (eine CLASSIC-Bearbeitung der Quelle); leer, wo es keine '
                . 'gibt.'),
            'timecreated' => $c(
                'timestamp',
                'When it was made (Unix time).',
                'Wann es angelegt wurde (Unix-Zeit).',
                's'
            ),
            'personid' => $c(
                'integer',
                'Person row of the run: the twin as the run materialised it.',
                'Personenzeile des Laufs: der Twin, wie der Lauf ihn angelegt hat.'
            ),
            'twinid' => $c(
                'string',
                'Canonical twin: the same simulated person in every run of a replication.',
                'Kanonischer Twin: dieselbe simulierte Person in jedem Lauf einer Replikation.'
            ),
            'attemptid' => $c(
                'integer',
                'Sitting id (the lab\'s attempt row).',
                'ID der Testbearbeitung (Versuchszeile des Labors).'
            ),
            'questionid' => $c(
                'integer',
                'Moodle question id: different in every run.',
                'Moodle-Frage-ID: in jedem Lauf eine andere.'
            ),
            'itemkey' => $c('string', 'Canonical item key r<replication>-<model>-c<category>-s<subscale>-i<index>: the same item '
                . 'in every run of a replication. Empty for runs before 0.7.61.', 'Kanonischer Itemschlüssel '
                . 'r<Replikation>-<Modell>-c<Kategorie>-s<Subskala>-i<Index>: dasselbe Item in jedem Lauf einer Replikation. '
                . 'Leer für Läufe vor 0.7.61.'),
            'replication' => $c('integer', 'Replication number.', 'Nummer der Replikation.'),
            'step' => $c(
                'integer',
                'Position of the question in the sitting, from 1.',
                'Position der Frage in der Testbearbeitung, ab 1.'
            ),
            // Experiments.
            'name' => $c('string', 'Current name (a rename never changes the design).', 'Aktueller Name (eine Umbenennung ändert '
                . 'nie das Design).'),
            'designhash' => $c('string', 'sha256 of the normalised definition without name and description; empty where the '
                . 'definition cannot be read.', 'sha256 der normalisierten Definition ohne Name und Beschreibung; leer, wenn die '
                . 'Definition nicht lesbar ist.'),
            'definitionsha256' => $c(
                'string',
                'sha256 of the stored definition text.',
                'sha256 des gespeicherten Definitionstexts.'
            ),
            'runs' => $c('integer', 'Runs of this experiment in the package.', 'Läufe dieses Experiments im Paket.'),
            // Runs.
            'cellkey' => $c('string', 'Sweep cell: the factor values of the run.', 'Sweep-Zelle: die Faktorwerte des Laufs.'),
            'tier' => $c('string', 'Experiment tier.', 'Stufe des Experiments.'),
            'strategy' => $c('string', 'CAT strategy key.', 'Schlüssel der CAT-Strategie.'),
            'model' => $c('string', 'IRT model key.', 'Schlüssel des IRT-Modells.'),
            'variant' => $c('string', 'Pool variant (ideal, shifted, miscalibrated, …).', 'Poolvariante (ideal, verschoben, '
                . 'fehlkalibriert, …).'),
            'strength' => $c(
                'number',
                'Strength of the pool disturbance, from variant and recipe; empty for the ideal pool.',
                'Stärke der Poolstörung, aus Variante und Rezept; leer beim idealen Pool.'
            ),
            'stratum' => $c('string', 'Person stratum.', 'Personenstratum.'),
            'severity' => $c('string', 'Strength of the persons\' systematic deviance.', 'Stärke der systematischen Abweichung der '
                . 'Personen.'),
            'status' => $c('string', 'Run status at the time of the export.', 'Status des Laufs zum Zeitpunkt des Exports.'),
            'masterseed' => $c('integer', 'Master seed of the experiment.', 'Master-Seed des Experiments.'),
            'seed' => $c('integer', 'Seed of the run.', 'Seed des Laufs.'),
            'rngschema' => $c('integer', 'How answers were drawn: 2 = common random numbers per replication, twin and item '
                . '(since 0.7.61); 1 = per run, person row and question.', 'Wie Antworten gezogen wurden: 2 = gemeinsame '
                . 'Zufallszahlen je Replikation, Twin und Item (seit 0.7.61); 1 = je Lauf, Personenzeile und Frage.'),
            'itemidentityschema' => $c(
                'integer',
                '1 where the run\'s items have keys and fingerprints, 0 before 0.7.61.',
                '1, wenn die Items des Laufs Schlüssel und Fingerprints haben, 0 vor 0.7.61.'
            ),
            'poolfingerprint' => $c('string', 'sha256 over the sorted lines "itemkey fingerprint" of the run\'s pool; equal in '
                . 'every run that must share the pool.', 'sha256 über die sortierten Zeilen „itemkey fingerprint“ des Pools; '
                . 'gleich in jedem Lauf, der den Pool teilen muss.'),
            'poolitems' => $c('integer', 'Items in the run\'s pool.', 'Items im Pool des Laufs.'),
            'manifestsha256' => $c(
                'string',
                'sha256 of the run\'s manifest (its full record in reproducibility.json).',
                'sha256 des Manifests des Laufs (vollständig in reproducibility.json).'
            ),
            'persons' => $c('integer', 'Twins materialised in the run.', 'Im Lauf angelegte Twins.'),
            'sittings' => $c('integer', 'Sitting rows of the run, whatever their state.', 'Zeilen von Testbearbeitungen des Laufs, '
                . 'gleich welcher Zustand.'),
            'sittingswithtrace' => $c('integer', 'Sittings with a trace: the rows of attempts.', 'Testbearbeitungen mit Trace: die '
                . 'Zeilen in attempts.'),
            'sittingsfailed' => $c('integer', 'Sittings failed for good (no trace): a technical end.', 'Endgültig gescheiterte '
                . 'Testbearbeitungen (ohne Trace): ein technisches Ende.'),
            'sittingscancelled' => $c('integer', 'Sittings closed by an operator when the experiment or the run was stopped '
                . '(#166): neither a failure nor a result.', 'Testbearbeitungen, die beim Stoppen des Experiments oder des Laufs '
                . 'von Hand geschlossen wurden (#166): weder Fehlschlag noch Ergebnis.'),
            'setarget' => $c('number', 'Precision target: the standard error at which the engine may stop.', 'Präzisionsziel: '
                . 'der Standardfehler, bei dem die Engine stoppen darf.', $theta),
            'globalminitems' => $c('integer', 'Least questions a sitting must answer.', 'Mindestzahl der Fragen einer '
                . 'Testbearbeitung.'),
            'globalmaxitems' => $c('integer', 'Most questions a sitting may answer.', 'Höchstzahl der Fragen einer '
                . 'Testbearbeitung.'),
            'subscalemaps' => $c(
                'integer',
                'Subscales the run maps to engine scales; 0: no subscale results.',
                'Subskalen, die der Lauf Engine-Skalen zuordnet; 0: keine Subskalenergebnisse.'
            ),
            // Items.
            'itemname' => $c('string', 'Item name in the blueprint.', 'Itemname im Blueprint.'),
            'truedifficulty' => $c('number', 'True difficulty b.', 'Wahre Schwierigkeit b.', $theta),
            'storeddifficulty' => $c('number', 'Difficulty the engine was given (differs from the true one under a calibration '
                . 'error).', 'Schwierigkeit, die der Engine gegeben wurde (weicht bei Kalibrierungsfehler ab).', $theta),
            'discrimination' => $c('number', 'Discrimination a.', 'Trennschärfe a.'),
            'guessing' => $c('number', 'Guessing c.', 'Rateparameter c.'),
            'truecategory' => $c('integer', 'True category index.', 'Wahrer Kategorieindex.'),
            'truesubscale' => $c('integer', 'True subscale index.', 'Wahrer Subskalenindex.'),
            'truecatscaleid' => $c('integer', 'Engine scale of the true placement.', 'Engine-Skala der wahren Platzierung.'),
            'assignedcatscaleid' => $c(
                'integer',
                'Engine scale the item was assigned to (differs under a tagging error).',
                'Engine-Skala, der das Item zugeordnet wurde (weicht bei Zuordnungsfehler ab).'
            ),
            'miscalibrated' => $c('boolean', 'Calibration error injected.', 'Kalibrierungsfehler eingebaut.'),
            'mistagged' => $c('boolean', 'Tagging error injected.', 'Zuordnungsfehler eingebaut.'),
            'poolvariant' => $c('string', 'Pool variant of the run.', 'Poolvariante des Laufs.'),
            'contentfp' => $c(
                'string',
                'sha256 of the item as generated (key, name, model, true parameters, placement).',
                'sha256 des Items wie erzeugt (Schlüssel, Name, Modell, wahre Parameter, Platzierung).'
            ),
            'fingerprint' => $c('string', 'sha256 of the item as realised (content, stored parameters, assigned placement, '
                . 'error flags, name, text, options).', 'sha256 des Items wie realisiert (Inhalt, gespeicherte Parameter, '
                . 'zugewiesene Platzierung, Fehlerflags, Name, Text, Optionen).'),
            // Twins and truth.
            'twinindex' => $c('integer', 'Index of the twin within its replication.', 'Index des Twins in seiner Replikation.'),
            'abilityglobal' => $c('number', 'True global ability.', 'Wahre globale Fähigkeit.', $theta),
            'deviancemagnitude' => $c('number', 'Systematic deviance added to the true ability on the targeted subscales '
                . '(positive = underperformance); empty without deviance.', 'Systematische Abweichung auf den betroffenen '
                . 'Subskalen (positiv = Minderleistung); leer ohne Abweichung.', $theta),
            'deviancesubscales' => $c('list', 'Targeted subscales as category:subscale; empty = all scales when a magnitude is '
                . 'given.', 'Betroffene Subskalen als Kategorie:Subskala; leer = alle Skalen, wenn eine Stärke angegeben ist.'),
            'person' => $c('string', 'Label of the person.', 'Bezeichnung der Person.'),
            'level' => $c('string', 'global, category or subscale.', 'global, category (Kategorie) oder subscale (Subskala).'),
            'categoryindex' => $c('integer', 'Category index; empty on the global row.', 'Kategorieindex; leer in der globalen '
                . 'Zeile.'),
            'subscaleindex' => $c('integer', 'Subscale index; empty on global and category rows.', 'Subskalenindex; leer in '
                . 'globalen und Kategoriezeilen.'),
            'theta' => $c('number', 'True ability at that level.', 'Wahre Fähigkeit auf dieser Ebene.', $theta),
            // Potential and administered responses.
            'rngseed' => $c('integer', 'Seed the answer is drawn from.', 'Seed, aus dem die Antwort gezogen wird.'),
            'uniform' => $c('number', 'The common random number u in [0, 1) from the seed.', 'Die gemeinsame Zufallszahl u in '
                . '[0, 1) aus dem Seed.'),
            'trueability' => $c(
                'number',
                'True ability on the item\'s true subscale, deviance included.',
                'Wahre Fähigkeit auf der '
                . 'wahren Subskala des Items, inklusive Abweichung.',
                $theta
            ),
            'trueprobs' => $c('list', 'True category probabilities P(0);P(1);…. Dichotomous: correct when u < P(1). Polytomous: '
                . 'the smallest k with u < P(0)+…+P(k).', 'Wahre Kategorienwahrscheinlichkeiten P(0);P(1);…. Dichotom: richtig, '
                . 'wenn u < P(1). Polytom: kleinstes k mit u < P(0)+…+P(k).'),
            'responsecategory' => $c('integer', 'Category drawn (dichotomous: 1 correct, 0 wrong).', 'Gezogene Kategorie '
                . '(dichotom: 1 richtig, 0 falsch).'),
            'potentialfraction' => $c('number', 'Score fraction of the drawn category, in [0, 1].', 'Score-Fraction der '
                . 'gezogenen Kategorie, in [0, 1].'),
            'fraction' => $c('number', 'Share of credit the engine counts on the scale\'s answered items, in [0, 1].', 'Anteil '
                . 'der Punkte, den die Engine auf den beantworteten Items der Skala zählt, in [0, 1].'),
            'oraclefraction' => $c('number', 'Score fraction of the drawn category; equals score where the engine recorded what '
                . 'was drawn.', 'Score-Fraction der gezogenen Kategorie; gleich score, wenn die Engine aufzeichnete, was '
                . 'gezogen wurde.'),
            // Attempts.
            'truetheta' => $c('number', 'True ability (attempts: global; estimated_profiles: the subscale\'s).', 'Wahre Fähigkeit '
                . '(attempts: global; estimated_profiles: die der Subskala).', $theta),
            'esttheta' => $c('number', 'Estimated ability (attempts: final global; steps: after the step; estimated_profiles: the '
                . 'subscale\'s).', 'Geschätzte Fähigkeit (attempts: final global; steps: nach dem Schritt; estimated_profiles: '
                . 'die der Subskala).', $theta),
            'error' => $c('number', 'attempts: esttheta − truetheta. estimated_profiles: estdelta − truedelta.', 'attempts: '
                . 'esttheta − truetheta. estimated_profiles: estdelta − truedelta.', $theta),
            'nitems' => $c('integer', 'Questions answered in the sitting.', 'In der Testbearbeitung beantwortete Fragen.'),
            'se' => $c(
                'number',
                'Standard error (attempts: final, the engine\'s of the root scale of the same attempt, see sesource; steps: '
                    . 'after the step, from the test information).',
                'Standardfehler (attempts: final, der der Engine zur Wurzelskala desselben Versuchs, siehe sesource; steps: '
                    . 'nach dem Schritt, aus der Testinformation).',
                $theta
            ),
            'stopreason' => $c('string', 'Stop reason as the engine reported it.', 'Stoppgrund, wie die Engine ihn meldete.'),
            'stopreached' => $c('boolean', 'A stop criterion of the design was reached.', 'Ein Stoppkriterium des Designs wurde '
                . 'erreicht.'),
            'runtimems' => $c('integer', 'Duration of the collected execution.', 'Dauer der gesammelten Ausführung.', 'ms'),
            'endreasoncode' => $c('string', 'Normalised end of the sitting.', 'Normalisiertes Ende der Testbearbeitung.'),
            'endreasonlabel' => $c('string', 'End of the sitting in words.', 'Ende der Testbearbeitung in Worten.'),
            'finalti' => $c('number', 'Test information of the items played, at the end.', 'Testinformation der gespielten Items '
                . 'am Ende.'),
            'activescalesatend' => $c('integer', 'Scales still active at the end.', 'Am Ende noch aktive Skalen.'),
            'abilitydistribution' => $c('string', 'Distribution the true abilities were drawn from.', 'Verteilung, aus der die '
                . 'wahren Fähigkeiten gezogen wurden.'),
            'abilitymean' => $c('number', 'Its mean.', 'Ihr Mittelwert.', $theta),
            'abilitysd' => $c('number', 'Its standard deviation.', 'Ihre Standardabweichung.', $theta),
            'abilitymin' => $c('number', 'Lower end of the scale range.', 'Untere Grenze des Skalenbereichs.', $theta),
            'abilitymax' => $c('number', 'Upper end of the scale range.', 'Obere Grenze des Skalenbereichs.', $theta),
            'finaltiatn' => $c('number', 'TI@n at the end: information of the n most informative pool items at the final '
                . 'estimate, n the test length.', 'TI@n am Ende: Information der n informativsten Poolitems an der finalen '
                . 'Schätzung, n = Testlänge.'),
            'valid' => $c('boolean', 'May go into the figures under the rule in force (estimated_profiles: valid scale result of '
                . 'a valid sitting).', 'Darf unter der geltenden Regel in die Kennzahlen (estimated_profiles: gültiges '
                . 'Skalenergebnis einer gültigen Testbearbeitung).'),
            'validityreason' => $c('string', 'Why not valid; empty where valid.', 'Warum nicht gültig; leer, wenn gültig.'),
            'enginefinished' => $c('boolean', 'The engine finished the sitting.', 'Die Engine hat die Testbearbeitung beendet.'),
            'designstopreached' => $c('boolean', 'It ended as the design planned.', 'Sie endete, wie das Design es vorsah.'),
            'uniformvalid' => $c('boolean', 'Valid by the engine\'s definitions for every strategy.', 'Gültig nach den '
                . 'Definitionen der Engine für jede Strategie.'),
            'enginevalid' => $c('boolean', 'The engine\'s own verdict; empty where it gave none.', 'Das eigene Urteil der Engine; '
                . 'leer, wenn sie keins gab.'),
            'contractviolations' => $c('list', 'Limits of its test the sitting broke, as rule keys.', 'Grenzen ihres Tests, die '
                . 'die Testbearbeitung verletzte, als Regelschlüssel.'),
            'validitystate' => $c('string', 'valid, invalid or unknown under the rule in force (estimated_profiles: of the '
                . 'scale result).', 'valid, invalid oder unknown unter der geltenden Regel (estimated_profiles: des '
                . 'Skalenergebnisses).'),
            'engineverdict' => $c('string', 'The engine\'s verdict in the same three words.', 'Das Urteil der Engine in denselben '
                . 'drei Wörtern.'),
            'engineunknownreason' => $c('string', 'Why the engine gave no verdict.', 'Warum die Engine kein Urteil gab.'),
            'productiveitems' => $c('integer', 'Items the engine counts for its rules (answered, without pilot items).', 'Items, '
                . 'die die Engine für ihre Regeln zählt (beantwortet, ohne Pilotitems).'),
            'engineverdictavailable' => $c('boolean', 'The engine gave a verdict.', 'Die Engine gab ein Urteil.'),
            'statisticalvalid' => $c('boolean', 'The statistical rules alone, apart from how the test ended.', 'Nur die '
                . 'statistischen Regeln, unabhängig vom Testende.'),
            'terminalreasoncode' => $c('string', 'Terminal code from the execution history.', 'Endcode aus der '
                . 'Ausführungshistorie.'),
            'transportevents' => $c('integer', 'Transport failures of executions that were retried.', 'Transportfehler von '
                . 'Ausführungen, die wiederholt wurden.'),
            'recoveredevents' => $c('integer', 'Answer submissions reconciled with the server and continued.', 'Mit dem Server '
                . 'abgeglichene und fortgesetzte Antwortübermittlungen.'),
            'executions' => $c('integer', 'Executions it took.', 'Benötigte Ausführungen.'),
            // Where the global standard error comes from (#197).
            'sestored' => $c('number', 'Global standard error as the sitting stored it, unchanged (before rule 2 possibly a '
                . 'subscale\'s).', 'Globaler Standardfehler, wie die Bearbeitung ihn gespeichert hat, unverändert (vor Regel 2 '
                . 'womöglich der einer Subskala).'),
            'sesource' => $c('string', 'Provenance of se: engine-root, verified-root, corrected-root (stored value replaced by the '
                . 'root scale\'s error of the same attempt), stored-unverified, missing, ambiguous.', 'Herkunft von se: '
                . 'engine-root, verified-root, corrected-root (gespeicherter Wert durch den Fehler der Wurzelskala desselben '
                . 'Versuchs ersetzt), stored-unverified, missing, ambiguous.'),
            'serule' => $c('integer', 'Version of the standard-error rule applied (se_source).', 'Version der angewandten '
                . 'Standardfehler-Regel (se_source).'),
            // Measured again (#215).
            'remeasurements' => $c(
                'integer',
                'New measurements of this sitting from the first question; 0 for nearly all.',
                'Nachmessungen dieser Bearbeitung ab der ersten Frage; bei fast allen 0.'
            ),
            'originalend' => $c('string', 'How its first measurement ended (reason code); empty without a new one.', 'Wie ihre '
                . 'erste Messung endete (Grundcode); leer ohne Nachmessung.'),
            'itemsequence' => $c('string', 'Order of the items against the measurement before: same, prefix (one goes on where '
                . 'the other ended), different.', 'Reihenfolge der Items gegenüber der vorigen Messung: same, prefix (die eine '
                . 'geht weiter, wo die andere endete), different.'),
            'number' => $c('integer', 'Which new measurement of the sitting: 1 for the first.', 'Die wievielte Nachmessung der '
                . 'Bearbeitung: 1 für die erste.'),
            'kind' => $c(
                'string',
                'exhausted (failed for good) or technical (closed by the time limit or an engine error).',
                'exhausted (endgültig fehlgeschlagen) oder technical (durch Zeitlimit oder Engine-Fehler geschlossen).'
            ),
            'previousend' => $c('string', 'How the measurement before ended (reason code).', 'Wie die vorige Messung endete '
                . '(Grundcode).'),
            'state' => $c('string', 'approved (its turn has not come), requeued (measured again) or refused (something had '
                . 'changed; the sitting is as it was).', 'approved (noch nicht an der Reihe), requeued (neu gemessen) oder '
                . 'refused (etwas hatte sich geändert; die Bearbeitung ist unverändert).'),
            'refusal' => $c('string', 'Why it was refused.', 'Warum abgelehnt.'),
            'note' => $c('string', 'Why it was approved, as written.', 'Warum freigegeben, wie eingegeben.'),
            'approvedat' => $c('string', 'When it was approved (ISO 8601).', 'Wann freigegeben (ISO 8601).'),
            'doneat' => $c('string', 'When it was put back or refused (ISO 8601).', 'Wann neu eingereiht oder abgelehnt '
                . '(ISO 8601).'),
            'previousengineattemptid' => $c('integer', 'Engine attempt of the measurement before.', 'Engine-Versuch der vorigen '
                . 'Messung.'),
            'previousexecutionid' => $c('integer', 'Its last execution.', 'Deren letzte Ausführung.'),
            'previousruntimems' => $c('integer', 'Its running time.', 'Deren Laufzeit.', 'ms'),
            'previousitems' => $c('integer', 'Items it had played.', 'Darin gespielte Items.'),
            'followingstatus' => $c('integer', 'Status of the sitting after it: 0 queued, 10 running, 20 collected, 30 '
                . 'validated, 40 failed.', 'Status der Bearbeitung danach: 0 wartet, 10 läuft, 20 eingesammelt, 30 validiert, 40 '
                . 'fehlgeschlagen.'),
            'followingend' => $c('string', 'How the new measurement ended (reason code).', 'Wie die Nachmessung endete '
                . '(Grundcode).'),
            'followingitems' => $c('integer', 'Items it played.', 'Darin gespielte Items.'),
            'commonitems' => $c('integer', 'Items both measurements answered.', 'Von beiden Messungen beantwortete Items.'),
            'sameanswers' => $c('integer', 'Of these, answered alike; must be all.', 'Davon gleich beantwortet; müssen alle '
                . 'sein.'),
            // Steps.
            'subscaleid' => $c('integer', 'Engine scale the question was played on.', 'Engine-Skala, auf der die Frage gespielt '
                . 'wurde.'),
            'score' => $c('number', 'Score fraction the engine recorded; empty where it recorded none.', 'Von der Engine '
                . 'aufgezeichnete Score-Fraction; leer, wenn sie keine aufzeichnete.'),
            'ti_played' => $c('number', 'Test information of the items played so far.', 'Testinformation der bisher gespielten '
                . 'Items.'),
            'ti_at_n' => $c('number', 'TI@n after the step (where computed).', 'TI@n nach dem Schritt (wo berechnet).'),
            'ti_remaining_min' => $c('number', 'Least information the remaining items could add.', 'Geringste Information, die die '
                . 'übrigen Items hinzufügen könnten.'),
            'ti_remaining_max' => $c('number', 'Most information the remaining items could add.', 'Höchste Information, die die '
                . 'übrigen Items hinzufügen könnten.'),
            'scales_estimated' => $c('integer', 'Scales with an estimate after the step.', 'Skalen mit Schätzung nach dem '
                . 'Schritt.'),
            'scales_active' => $c('integer', 'Scales active after the step.', 'Nach dem Schritt aktive Skalen.'),
            'scales_locked' => $c('integer', 'Scales locked after the step.', 'Nach dem Schritt gesperrte Skalen.'),
            'scales_dropped' => $c('integer', 'Scales dropped after the step.', 'Nach dem Schritt verworfene Skalen.'),
            'slot' => $c('integer', 'The question\'s slot in the sitting\'s question usage.', 'Slot der Frage in der '
                . 'Fragennutzung der Testbearbeitung.'),
            'steptime' => $c('timestamp', 'When the answer was stored.', 'Wann die Antwort gespeichert wurde.', 's'),
            'responsestate' => $c(
                'string',
                'Question state after the answer (gradedright, gradedwrong, gradedpartial, …).',
                'Fragezustand nach der Antwort (gradedright, gradedwrong, gradedpartial, …).'
            ),
            'responsesummary' => $c('string', 'The option answered, as Moodle summarises it.', 'Die gewählte Option, wie Moodle '
                . 'sie zusammenfasst.'),
            // Estimated profiles.
            'category' => $c('integer', 'Category index.', 'Kategorieindex.'),
            'catscaleid' => $c('integer', 'Engine scale (local_catquiz_catscales.id) of the run.', 'Engine-Skala '
                . '(local_catquiz_catscales.id) des Laufs.'),
            'parentcatscaleid' => $c('integer', 'The engine scale above it; empty at the top.', 'Die Engine-Skala '
                . 'darüber; leer an der Spitze.'),
            'nodekey' => $c('string', 'The scale\'s place in the design (c1s2: category 1, subscale 2).', 'Platz der '
                . 'Skala im Design (c1s2: Kategorie 1, Subskala 2).'),
            'subscale' => $c('integer', 'Subscale index.', 'Subskalenindex.'),
            'truedelta' => $c('number', 'True subscale ability − true global ability.', 'Wahre Subskalenfähigkeit − wahre globale '
                . 'Fähigkeit.', $theta),
            'estdelta' => $c('number', 'Estimated subscale ability − estimated global ability.', 'Geschätzte '
                . 'Subskalenfähigkeit − geschätzte globale Fähigkeit.', $theta),
            'localse' => $c(
                'number',
                'Standard error of the subscale estimate.',
                'Standardfehler der Subskalenschätzung.',
                $theta
            ),
            'items' => $c('integer', 'Items administered on the subscale; empty where not known, 0 only where certain.', 'Auf '
                . 'der Subskala gestellte Items; leer, wenn unbekannt, 0 nur, wenn sicher.'),
            'referencereason' => $c('string', 'Why estdelta, error and within1se/2se are empty: the sitting\'s global reference '
                . 'is not known (theta_conflict, no_final_theta); empty where it is.', 'Warum estdelta, error und '
                . 'within1se/2se leer sind: die globale Referenz der Sitzung ist unbekannt (theta_conflict, no_final_theta); '
                . 'leer, wenn bekannt.'),
            'within1se' => $c('boolean', '|error| ≤ 1 standard error.', '|error| ≤ 1 Standardfehler.'),
            'within2se' => $c('boolean', '|error| ≤ 2 standard errors.', '|error| ≤ 2 Standardfehler.'),
            'scalevalid' => $c('boolean', 'Scale result valid by the engine\'s definitions.', 'Skalenergebnis gültig nach den '
                . 'Definitionen der Engine.'),
            'scalereasons' => $c('list', 'Why the scale result is not valid (comma-separated).', 'Warum das Skalenergebnis '
                . 'nicht gültig ist (kommagetrennt).'),
            'enginescalevalid' => $c('boolean', 'The engine\'s verdict on the scale; empty where none.', 'Urteil der Engine über '
                . 'die Skala; leer, wenn keins.'),
            'enginescalereasons' => $c('list', 'The engine\'s own reasons against the scale result, word for word '
                . '(comma-separated; e.g. max_questions_exceeded); empty where none.', 'Die eigenen Gründe der Engine gegen '
                . 'das Skalenergebnis, wörtlich (kommagetrennt; z. B. max_questions_exceeded); leer, wenn keine.'),
            'itemssource' => $c('string', 'Where the item count comes from.', 'Woher die Itemzahl stammt.'),
            'itemsreason' => $c('string', 'Why the item count is not known.', 'Warum die Itemzahl unbekannt ist.'),
            'itemclass' => $c('string', 'Diagnostic class of the item count.', 'Diagnostische Klasse der Itemzahl.'),
            'itemsanswered' => $c('integer', 'Items the engine counts on the scale.', 'Items, die die Engine auf der Skala zählt.'),
            // Analysis population.
            'inpopulation' => $c('boolean', 'Counted by the results page under the package\'s filter.', 'Von der Ergebnisseite '
                . 'unter dem Filter des Pakets gezählt.'),
            'reason' => $c(
                'string',
                'Why not counted (its validity state under the filter\'s validity); empty where counted.',
                'Warum nicht gezählt (Gültigkeitszustand unter der Gültigkeit des Filters); leer, wenn gezählt.'
            ),
        ];
    }
}

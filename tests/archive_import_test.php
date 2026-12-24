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

namespace local_catquizlab;

use local_catquizlab\local\archive_import;
use local_catquizlab\local\execution_queue;
use local_catquizlab\local\experiment_io;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\archive_import::class)]
/**
 * ZIP import of several definitions (#195 AK01/AK02): an archive is checked as a whole before anything is read — paths,
 * links, encryption, nesting, entry count, sizes and compression ratio — and the chosen valid entries are stored once each,
 * a resubmission of the same import storing nothing twice.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\archive_import
 */
final class archive_import_test extends \advanced_testcase {
    /** @var string A valid definition, exported from an experiment that was removed again. */
    protected $json;

    /**
     * A fresh database and one valid definition to put into archives.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $id = (int) $generator->create_experiment()->id;
        $this->json = experiment_io::export($id);
        $DB->delete_records('local_catquizlab_experiment', ['id' => $id]);
    }

    /**
     * The definition under another name.
     *
     * @param string $name The name.
     * @return string JSON.
     */
    protected function named(string $name): string {
        $payload = json_decode($this->json, true);
        $payload['experiment']['name'] = $name;
        $payload['definition']['name'] = $name;

        return json_encode($payload);
    }

    /**
     * An archive built from entries.
     *
     * @param string[] $entries Path => bytes.
     * @param \Closure|null $after Called with the open archive before it is closed.
     * @return string The archive's path.
     */
    protected function zip(array $entries, ?\Closure $after = null): string {
        $path = make_request_directory() . '/a.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        if ($after) {
            $after($zip);
        }
        $zip->close();

        return $path;
    }

    /**
     * Paths are taken only inside the archive: no absolute path, no "..", no drive, no backslash, no null byte.
     *
     * @return void
     */
    public function test_paths_outside_the_archive_are_refused(): void {
        $this->assertSame('a/b.json', archive_import::normalise('a/./b.json'));
        $this->assertSame('a/b.json', archive_import::normalise('a//b.json'));
        foreach (['../x.json', 'a/../../x.json', '/etc/x.json', 'C:/x.json', 'a\\..\\x.json', "a\0.json", '', '/', './'] as $raw) {
            $this->assertNull(archive_import::normalise($raw), $raw);
        }
        $inspected = archive_import::inspect($this->zip(['ok.json' => $this->json, '../evil.json' => $this->json]));
        $this->assertFalse($inspected['ok']);
        $this->assertSame('unsafe-path', $inspected['error']);
        $this->assertSame([], $inspected['entries'], 'nothing of a refused archive is read');
    }

    /**
     * Several definitions, in folders, with their totals; other files and nested archives are named, not opened.
     *
     * @return void
     */
    public function test_an_archive_lists_each_definition_with_its_findings(): void {
        $path = $this->zip([
            'study/one.json' => $this->named('One'),
            'study/two.json' => $this->named('Two'),
            'other/two.json' => $this->named('two'),
            'broken.json' => '{"name": ',
            'readme.txt' => 'hello',
            'inner.zip' => 'PK',
        ], static function (\ZipArchive $zip): void {
            $zip->addEmptyDir('empty');
        });
        $inspected = archive_import::inspect($path);
        $this->assertTrue($inspected['ok']);
        $this->assertSame('', $inspected['error']);
        $bypath = array_column($inspected['entries'], null, 'path');
        $this->assertSame(
            ['study/one.json', 'study/two.json', 'other/two.json', 'broken.json', 'readme.txt', 'inner.zip'],
            array_keys($bypath)
        );
        $this->assertTrue($bypath['study/one.json']['ok']);
        $this->assertFalse($bypath['broken.json']['ok']);
        $this->assertNotEmpty($bypath['broken.json']['errors']);
        $this->assertSame('study/two.json', $bypath['other/two.json']['duplicateof'], 'same name, case aside');
        $this->assertSame([get_string('import:entry_type', 'local_catquizlab')], $bypath['readme.txt']['errors']);
        $this->assertSame([get_string('import:entry_nested', 'local_catquizlab')], $bypath['inner.zip']['errors']);
        $this->assertSame(3, $inspected['totals']['valid']);
        $this->assertSame(3, $inspected['totals']['invalid']);
        $this->assertGreaterThan(0, $inspected['totals']['runs']);
        $this->assertGreaterThan(0, $inspected['totals']['sittings']);
    }

    /**
     * Links, encryption, duplicate paths, too many entries, oversized and over-compressed entries refuse the archive whole.
     *
     * @return void
     */
    public function test_a_dangerous_archive_is_refused_whole(): void {
        $symlink = $this->zip(['a.json' => $this->json, 'link.json' => '/etc/passwd'], static function (\ZipArchive $zip): void {
            $zip->setExternalAttributesName('link.json', \ZipArchive::OPSYS_UNIX, (0120777 << 16));
        });
        $this->assertSame('symlink', archive_import::inspect($symlink)['error']);

        if (\ZipArchive::isEncryptionMethodSupported(\ZipArchive::EM_AES_256, true)) {
            $encrypted = $this->zip(['a.json' => $this->json], static function (\ZipArchive $zip): void {
                $zip->setEncryptionName('a.json', \ZipArchive::EM_AES_256, 'secret');
            });
            $this->assertSame('encrypted', archive_import::inspect($encrypted)['error']);
        }

        $this->assertSame('duplicate-path', archive_import::inspect($this->zip(['A.json' => $this->json,
            'a.json' => $this->json]))['error']);

        $many = [];
        for ($i = 0; $i <= archive_import::MAX_ENTRIES; $i++) {
            $many['e' . $i . '.json'] = '{}';
        }
        $this->assertSame('too-many-entries', archive_import::inspect($this->zip($many))['error']);

        $this->assertSame('entry-too-large', archive_import::inspect($this->zip([
            'big.json' => random_string(archive_import::MAX_ENTRY + 1)]))['error']);

        // A bomb: highly compressible bytes far beyond the allowed ratio, below the entry limit.
        $this->assertSame('ratio', archive_import::inspect($this->zip([
            'bomb.json' => str_repeat('0', 900000)]))['error']);

        // Entries each within the limits and the ratio (a 20 000-byte block repeated), together over the total.
        $total = [];
        $entry = str_repeat(random_string(20000), intdiv(archive_import::MAX_ENTRY, 20000));
        for ($i = 0; $i * strlen($entry) <= archive_import::MAX_TOTAL; $i++) {
            $total['t' . $i . '.json'] = $entry;
        }
        $this->assertSame('total-too-large', archive_import::inspect($this->zip($total))['error']);

        $notzip = make_request_directory() . '/x.zip';
        file_put_contents($notzip, 'not a zip at all');
        $this->assertSame('not-an-archive', archive_import::inspect($notzip)['error']);
    }

    /**
     * An archive holding only things that are not definitions has nothing to import.
     *
     * @return void
     */
    public function test_an_archive_without_definitions_has_nothing_to_import(): void {
        $inspected = archive_import::inspect($this->zip(['readme.md' => 'x', 'nested.zip' => 'PK']));
        $this->assertFalse($inspected['ok']);
        $this->assertSame('no-json', $inspected['error']);
        $this->assertCount(2, $inspected['entries'], 'what was found is still named');
    }

    /**
     * The chosen entries are stored once each; a resubmission of the same import stores nothing again; entries not chosen
     * and invalid ones are not stored.
     *
     * @return void
     */
    public function test_the_chosen_entries_are_stored_once(): void {
        global $DB, $USER;

        $inspected = archive_import::inspect($this->zip([
            'one.json' => $this->named('Archive one'),
            'two.json' => $this->named('Archive two'),
            'three.json' => $this->named('Archive three'),
            'broken.json' => '{',
        ]));
        $before = $DB->count_records('local_catquizlab_experiment');
        $selected = ['one.json' => experiment_io::CONFLICT_NEW, 'two.json' => experiment_io::CONFLICT_NEW,
            'broken.json' => experiment_io::CONFLICT_NEW];

        $first = archive_import::store($inspected['entries'], $selected, 'tokenA', (int) $USER->id);
        $this->assertSame('stored', $first['one.json']['status']);
        $this->assertSame('stored', $first['two.json']['status']);
        $this->assertSame('skipped', $first['three.json']['status']);
        $this->assertSame('failed', $first['broken.json']['status']);
        $this->assertSame($before + 2, $DB->count_records('local_catquizlab_experiment'));
        $this->assertSame('Archive one', $DB->get_field(
            'local_catquizlab_experiment',
            'name',
            ['id' => $first['one.json']['id']]
        ));

        // The same form sent again (a double click, a reload, a retry after a timeout).
        $again = archive_import::store($inspected['entries'], $selected, 'tokenA', (int) $USER->id);
        $this->assertSame('already', $again['one.json']['status']);
        $this->assertSame($first['one.json']['id'], $again['one.json']['id']);
        $this->assertSame('already', $again['two.json']['status']);
        $this->assertSame($before + 2, $DB->count_records('local_catquizlab_experiment'), 'nothing stored twice');
        $this->assertSame(2, $DB->count_records('local_catquizlab_importlog', ['token' => 'tokenA']));

        // A new import of the same archive is a new import: by default a new version, not an overwrite.
        $versions = archive_import::store(
            $inspected['entries'],
            ['one.json' => experiment_io::CONFLICT_VERSION],
            'tokenB',
            (int) $USER->id
        );
        $this->assertSame('stored', $versions['one.json']['status']);
        $this->assertNotSame($first['one.json']['id'], $versions['one.json']['id']);
        $this->assertSame($before + 3, $DB->count_records('local_catquizlab_experiment'));
    }

    /**
     * The second step stores only what the person confirmed in the preview (#195 AK05): another archive, another target
     * state, another user, draft or token, or a mode the preview did not offer — nothing stored, a new confirmation.
     *
     * @return void
     */
    public function test_a_confirmation_is_bound_to_the_preview(): void {
        global $DB, $USER;

        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $draft = (int) $generator->create_experiment(['name' => 'Bound draft'])->id;
        $archive = archive_import::inspect($this->zip(['one.json' => $this->named('Bound draft')]));
        $this->assertTrue($archive['entries'][0]['conflict']['canreplace']);
        $this->assertSame(
            [experiment_io::CONFLICT_NEW, experiment_io::CONFLICT_VERSION, experiment_io::CONFLICT_REPLACE],
            archive_import::modes($archive['entries'][0])
        );
        $userid = (int) $USER->id;
        $signature = archive_import::preview_signature($archive, $userid, 7, 'tok195');
        $replace = [0 => experiment_io::CONFLICT_REPLACE];

        // As previewed: the replace goes through.
        $this->assertSame(
            ['ok' => true, 'error' => '', 'selected' => ['one.json' => experiment_io::CONFLICT_REPLACE]],
            archive_import::confirmed_selection($archive, $replace, $signature, $userid, 7, 'tok195')
        );

        // Another user, another draft, another token, a forged or missing signature.
        foreach (
            [[$userid + 1, 7, 'tok195', $signature], [$userid, 8, 'tok195', $signature],
                [$userid, 7, 'tokOther', $signature], [$userid, 7, 'tok195', str_repeat('0', 64)],
                [$userid, 7, 'tok195', '']] as [$user, $item, $token, $sig]
        ) {
            $this->assertSame('previewchanged', archive_import::confirmed_selection(
                $archive,
                $replace,
                $sig,
                $user,
                $item,
                $token
            )['error']);
        }

        // Other bytes under the same path.
        $changed = archive_import::inspect($this->zip(['one.json' => $this->named('Bound draft') . ' ']));
        $this->assertSame('previewchanged', archive_import::confirmed_selection(
            $changed,
            $replace,
            $signature,
            $userid,
            7,
            'tok195'
        )['error']);

        // The target is taken into the line after the preview: replacing it is no longer what was confirmed.
        $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $draft,
            'state' => execution_queue::WAITING, 'position' => 1, 'reason' => '', 'userid' => $userid,
            'timecreated' => time(), 'timestarted' => 0, 'timefinished' => 0]);
        $inline = archive_import::inspect($this->zip(['one.json' => $this->named('Bound draft')]));
        $this->assertSame(0, (int) $inline['entries'][0]['conflict']['runs']);
        $this->assertFalse($inline['entries'][0]['conflict']['canreplace']);
        $this->assertSame('previewchanged', archive_import::confirmed_selection(
            $inline,
            $replace,
            $signature,
            $userid,
            7,
            'tok195'
        )['error']);

        // A fresh preview of that state does not offer replacing, and a forged choice of it is refused.
        $fresh = archive_import::preview_signature($inline, $userid, 7, 'tok195');
        $this->assertNotContains(experiment_io::CONFLICT_REPLACE, archive_import::modes($inline['entries'][0]));
        $this->assertSame('modenotoffered', archive_import::confirmed_selection(
            $inline,
            $replace,
            $fresh,
            $userid,
            7,
            'tok195'
        )['error']);
        $this->assertTrue(archive_import::confirmed_selection(
            $inline,
            [0 => experiment_io::CONFLICT_VERSION],
            $fresh,
            $userid,
            7,
            'tok195'
        )['ok']);
        $html = \local_catquizlab\local\archive_ui::render($inline, 7, 'tok195', null);
        $this->assertStringNotContainsString('value="' . experiment_io::CONFLICT_REPLACE . '"', $html);
        $this->assertStringContainsString('name="preview" value="' . $fresh . '"', $html);
        $this->assertSame(1, $DB->count_records('local_catquizlab_experiment', ['name' => 'Bound draft']), 'nothing stored');
    }

    /**
     * An import's token is one person's (#195 AK05): another person sending the same token and entry stores nothing and
     * is not told what the first person stored.
     *
     * @return void
     */
    public function test_a_token_is_one_persons(): void {
        global $DB, $USER;

        $archive = archive_import::inspect($this->zip(['one.json' => $this->named('Token owner')]));
        $selected = ['one.json' => experiment_io::CONFLICT_NEW];
        $mine = archive_import::store($archive['entries'], $selected, 'tokOwn', (int) $USER->id);
        $this->assertSame('stored', $mine['one.json']['status']);

        $other = (int) $this->getDataGenerator()->create_user()->id;
        $theirs = archive_import::store($archive['entries'], $selected, 'tokOwn', $other);
        $this->assertSame(['status' => 'failed', 'id' => 0, 'error' => 'foreign-token'], $theirs['one.json']);
        $this->assertSame(1, $DB->count_records('local_catquizlab_experiment', ['name' => 'Token owner']));
        $this->assertSame('already', archive_import::store(
            $archive['entries'],
            $selected,
            'tokOwn',
            (int) $USER->id
        )['one.json']['status']);
    }

    /**
     * A failure of one entry leaves the others stored and stores nothing of itself.
     *
     * @return void
     */
    public function test_one_failing_entry_does_not_take_the_others_with_it(): void {
        global $DB, $USER;

        $inspected = archive_import::inspect($this->zip(['one.json' => $this->named('Kept'),
            'two.json' => $this->named('Not replaced')]));
        $before = $DB->count_records('local_catquizlab_experiment');
        // Replace with nothing to replace: refused by experiment_io::store().
        $result = archive_import::store($inspected['entries'], ['one.json' => experiment_io::CONFLICT_NEW,
            'two.json' => experiment_io::CONFLICT_REPLACE], 'tokenC', (int) $USER->id);
        $this->assertSame('stored', $result['one.json']['status']);
        $this->assertSame('failed', $result['two.json']['status']);
        $this->assertSame($before + 1, $DB->count_records('local_catquizlab_experiment'));
        $this->assertSame(1, $DB->count_records('local_catquizlab_importlog', ['token' => 'tokenC']));
    }

    /**
     * The imported experiments can be handed to the batch start as one list.
     *
     * @return void
     */
    public function test_batch_parameters_carry_the_order(): void {
        $this->assertSame(['ids[0]' => 5, 'ids[1]' => 3], execution_queue::batch_params([5, 3, 5]));
        $url = new \moodle_url('/local/catquizlab/batch.php', execution_queue::batch_params([5, 3]));
        $this->assertStringContainsString('ids%5B0%5D=5', $url->out(false));
    }

    /**
     * The archive the browser scenarios upload: three definitions in a folder and beside it, one broken; stored as they
     * are, seeds and parameters kept.
     *
     * @return void
     */
    public function test_the_shipped_archive_keeps_seeds_and_parameters(): void {
        global $DB, $USER;

        $inspected = archive_import::inspect(__DIR__ . '/fixtures/archive_three.zip');
        $this->assertTrue($inspected['ok']);
        $this->assertSame(3, $inspected['totals']['valid']);
        $this->assertSame(1, $inspected['totals']['invalid']);
        $alpha = array_column($inspected['entries'], null, 'path')['study/alpha.json'];
        $stored = archive_import::store(
            $inspected['entries'],
            ['study/alpha.json' => experiment_io::CONFLICT_NEW],
            'tokenD',
            (int) $USER->id
        );
        $this->assertSame('stored', $stored['study/alpha.json']['status']);
        $config = json_decode((string) $DB->get_field(
            'local_catquizlab_experiment',
            'configjson',
            ['id' => $stored['study/alpha.json']['id']]
        ), true);
        $this->assertSame(4711, (int) $config['seed']);
        $this->assertEquals($alpha['definition']['budgets'] ?? null, $config['budgets'] ?? null);
        $this->assertSame(
            0,
            $DB->count_records('local_catquizlab_run', ['experimentid' => $stored['study/alpha.json']['id']]),
            'an import starts and provisions nothing'
        );
        $this->assertNull(execution_queue::entry_of((int) $stored['study/alpha.json']['id']));

        $this->assertSame('unsafe-path', archive_import::inspect(__DIR__ . '/fixtures/archive_unsafe.zip')['error']);
    }
}

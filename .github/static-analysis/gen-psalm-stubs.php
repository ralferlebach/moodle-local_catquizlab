<?php
// Writes Psalm's stubs of Moodle core (#190 AK01): its class aliases, and the list of Moodle's function libraries the
// plugin includes.
//
// Class aliases. Moodle declares old class names at run time: as
// class_alias calls at the end of the class files that moved and through its list of renamed classes. Psalm does not
// follow either to the alias name, but it reads class_alias calls with literal names in stub files; this script
// collects all of them into one stub file that psalm.xml loads. Psalm 5 does not resolve an alias in the parent
// position (a class extending or implementing an old name crashes its inheritance lookup), so the old names that
// some Moodle class extends or implements become a declared subclass or subinterface of the new name instead; a
// value of the new class is then not accepted where the old name is required, which Psalm would report and this
// project would see.
//
// Function libraries: the plugin includes them as require_once($CFG->libdir . '/x.php') or $CFG->dirroot, which Psalm
// cannot resolve (it reports UnresolvableInclude, suppressed in psalm.xml for that reason) and so does not know their
// functions. Every such include of the plugin's production code is given to Psalm as a stub file, and two libraries
// Moodle loads itself where the plugin's code runs: lib/upgradelib.php (db/upgrade.php) and lib/authlib.php (every CLI
// script on an installed site, lib/setup.php). A function of the plugin's own lib.php is deliberately not global:
// Moodle loads lib.php only for its callbacks, and code that relies on it elsewhere is a finding (see #190).
//
// Usage: MOODLE_ROOT=... PLUGIN_DIR=... PHPSTAN_MOODLE_DIR=... php gen-psalm-stubs.php <alias stub file> <stub list>
// The stub list is the <file name="..."/> lines run.sh puts into psalm.xml.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/autoload-phpstan-moodle.php';
(new \PhpstanMoodle\MoodleRootManager((string) getenv('MOODLE_ROOT'), true))->initialise();

$readstatic = static function (string $name) {
    $property = new \ReflectionProperty(\core_component::class, $name);
    $property->setAccessible(true);

    return (array) $property->getValue();
};

/**
 * Resolves a class name written in a file to its full name.
 *
 * @param string $name The name as written (with ::class removed, or a string literal).
 * @param string $namespace The file's namespace.
 * @param string[] $uses The file's use imports (alias => full name).
 * @param bool $literal Whether the name was a string literal (always fully qualified).
 * @return string
 */
$resolve = static function (string $name, string $namespace, array $uses, bool $literal): string {
    if ($literal || $name[0] === '\\') {
        return ltrim($name, '\\');
    }
    $first = strtolower(explode('\\', $name)[0]);
    if (isset($uses[$first])) {
        $rest = substr($name, strlen($first));

        return $uses[$first] . $rest;
    }

    return $namespace === '' ? $name : $namespace . '\\' . $name;
};

$aliases = [];
foreach ($readstatic('classmaprenames') as $old => $new) {
    $aliases[strtolower($old)] = [ltrim($new, '\\'), $old];
}
$part = '(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)::class|\'([^\']+)\'|"([^"]+)"';
foreach (array_unique($readstatic('classmap')) as $file) {
    $code = (string) @file_get_contents($file);
    if (stripos($code, 'class_alias') === false) {
        continue;
    }
    $namespace = preg_match('/^\s*namespace\s+([^;\s{]+)/m', $code, $m) ? $m[1] : '';
    $uses = [];
    if (preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+([A-Za-z0-9_]+))?\s*;/m', $code, $um, PREG_SET_ORDER)) {
        foreach ($um as $u) {
            $full = ltrim($u[1], '\\');
            $short = $u[2] ?? '';
            if ($short === '') {
                $short = substr($full, (int) strrpos('\\' . $full, '\\'));
            }
            $uses[strtolower($short)] = $full;
        }
    }
    if (!preg_match_all('/\bclass_alias\(\s*(?:' . $part . ')\s*,\s*(?:' . $part . ')/', $code, $cm, PREG_SET_ORDER)) {
        continue;
    }
    foreach ($cm as $c) {
        $c = array_pad($c, 7, '');
        $target = $c[1] !== '' ? $resolve($c[1], $namespace, $uses, false) : ltrim($c[2] . $c[3], '\\');
        $alias = $c[4] !== '' ? $resolve($c[4], $namespace, $uses, false) : ltrim($c[5] . $c[6], '\\');
        if ($target === '' || $alias === '' || strcasecmp($target, $alias) === 0) {
            continue;
        }
        $aliases[strtolower($alias)] = [$target, $alias];
    }
}
// Old names in the parent position anywhere in Moodle's code.
$parents = [];
$root = (string) getenv('MOODLE_ROOT');
$files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
    static fn (\SplFileInfo $f): bool => !$f->isDir() || !in_array($f->getFilename(), ['vendor', 'node_modules', '.git'], true)
));
foreach ($files as $f) {
    if (substr($f->getFilename(), -4) !== '.php') {
        continue;
    }
    $code = (string) @file_get_contents($f->getPathname());
    if (!preg_match_all('/\b(?:extends|implements)\s+([^{;]+?)\s*(?:\{|$)/m', $code, $pm)) {
        continue;
    }
    foreach ($pm[1] as $list) {
        foreach (preg_split('/\s*(?:,|\bimplements\b)\s*/', $list) as $name) {
            $parents[strtolower(ltrim(trim($name), '\\'))] = true;
        }
    }
}
// Old names that psalm.xml gives a global as its type ($ADMIN: \admin_root). Psalm resolves a global's type before it
// takes a class_alias() of a stub into account and failed with "Could not get class storage for admin_root" under Moodle
// 5.3, where admin_root is an alias of core_admin\setting\tree\root (0.8.0): such a name is declared as a subtype too.
if (preg_match_all('/<var\s+name="[^"]+"\s+type="\\\\?([A-Za-z_][A-Za-z0-9_]*)"/', (string) file_get_contents(__DIR__ . '/psalm.xml'), $gm)) {
    foreach ($gm[1] as $name) {
        $parents[strtolower($name)] = true;
    }
}
ksort($aliases);
$out = "<?php\n// Generated by gen-psalm-stubs.php from Moodle's class aliases; do not edit.\n";
$subtypes = 0;
foreach ($aliases as $key => [$target, $alias]) {
    if (isset($parents[$key]) && strpos($alias, '\\') === false) {
        if (interface_exists($target)) {
            $out .= 'interface ' . $alias . ' extends \\' . $target . " {}\n";
            $subtypes++;
            continue;
        }
        if (class_exists($target) && !(new \ReflectionClass($target))->isFinal()) {
            $abstract = (new \ReflectionClass($target))->isAbstract() ? 'abstract ' : '';
            $out .= $abstract . 'class ' . $alias . ' extends \\' . $target . " {}\n";
            $subtypes++;
            continue;
        }
    }
    $out .= 'class_alias(' . var_export($target, true) . ', ' . var_export($alias, true) . ");\n";
}
// Constants lib/setup.php defines on every request: the site's course id, and how the code runs (web, CLI, test) — of
// unknown value to the analysis, as phpstan.neon's dynamicConstantNames say for PHPStan. A type, not a value: the
// analysis must not take a branch for always or never taken.
$out .= "\\define('SITEID', (int) getenv('MOODLE_SITEID'));\n";
foreach (['CLI_SCRIPT', 'PHPUNIT_TEST', 'BEHAT_SITE_RUNNING', 'AJAX_SCRIPT', 'NO_MOODLE_COOKIES', 'ABORT_AFTER_CONFIG'] as $name) {
    $out .= "\\define('" . $name . "', (bool) getenv('MOODLE_" . $name . "'));\n";
}
// The context levels lib/accesslib.php defines (CONTEXT_SYSTEM …), with their values: Psalm does not take a define() of
// a stub library as a constant.
$accesslib = (string) file_get_contents(rtrim((string) ($GLOBALS['CFG']->dirroot ?? $root), '/') . '/lib/accesslib.php');
if (preg_match_all("/^define\\('(CONTEXT_[A-Z]+)', (\\d+)\\);/m", $accesslib, $levels, PREG_SET_ORDER)) {
    foreach ($levels as $level) {
        $out .= "\\define('" . $level[1] . "', " . (int) $level[2] . ");\n";
    }
}
// Moodle's function libraries the plugin's production code includes.
$plugin = rtrim((string) getenv('PLUGIN_DIR'), '/');
// Moodle 5.1 and later keep the code under public/: $CFG->dirroot says where.
global $CFG;
$dirroot = rtrim((string) ($CFG->dirroot ?? $root), '/');
// lib/ddllib.php (database_manager, xmldb_*, XMLDB_*): moodle_database::get_manager() loads it before it hands out a
// manager. Moodle 4.5's lib/adminlib.php included it on the way, 5.3's does not, and Psalm reported database_manager
// and the XMLDB constants as undefined there (0.8.0).
$libs = [$dirroot . '/lib/upgradelib.php' => true, $dirroot . '/lib/authlib.php' => true, $dirroot . '/lib/ddllib.php' => true];
$skip = ['tests', 'worker', 'node_modules', 'amd', '.github'];
$pfiles = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
    new \RecursiveDirectoryIterator($plugin, \FilesystemIterator::SKIP_DOTS),
    static fn (\SplFileInfo $f): bool => !$f->isDir() || !in_array($f->getFilename(), $skip, true)
));
$pattern = '/require(?:_once)?\s*\(?\s*(?:\$CFG->(dirroot|libdir)\s*\.\s*\'([^\']+)\'|"\$CFG->(dirroot|libdir)([^"$]+)")/';
foreach ($pfiles as $f) {
    if (substr($f->getFilename(), -4) !== '.php') {
        continue;
    }
    $code = (string) file_get_contents($f->getPathname());
    if (!preg_match_all($pattern, $code, $im, PREG_SET_ORDER)) {
        continue;
    }
    foreach ($im as $m) {
        $m = array_pad($m, 5, '');
        $base = ($m[1] !== '' ? $m[1] : $m[3]) === 'libdir' ? $dirroot . '/lib' : $dirroot;
        $file = $base . ($m[2] !== '' ? $m[2] : $m[4]);
        // The plugin's own files are project files; another plugin's that is not installed is not a stub.
        if (strpos($file, $plugin . '/') === 0 || !is_file($file)) {
            continue;
        }
        $libs[$file] = true;
    }
}
// Psalm reads a stub without the files it includes. The parts lib/ddllib.php includes (lib/xmldb/*,
// lib/ddl/database_manager.php and its SQL generator) are given to Psalm as stubs too.
// Under Moodle 5.3 they were missing and Psalm reported database_manager, xmldb_* and the XMLDB constants as undefined
// (0.8.0); under 4.5 another library had declared them on the way.
foreach (array_keys($libs) as $lib) {
    if (!preg_match_all($pattern, (string) @file_get_contents($lib), $lm, PREG_SET_ORDER)) {
        continue;
    }
    foreach ($lm as $m) {
        $m = array_pad($m, 5, '');
        $base = ($m[1] !== '' ? $m[1] : $m[3]) === 'libdir' ? $dirroot . '/lib' : $dirroot;
        $file = $base . ($m[2] !== '' ? $m[2] : $m[4]);
        if (is_file($file) && (strpos($file, $dirroot . '/lib/xmldb/') === 0 || strpos($file, $dirroot . '/lib/ddl/') === 0)) {
            $libs[$file] = true;
        }
    }
}
// The form elements: formslib.php registers each with the file that declares it (MoodleQuickForm::registerElementType())
// and loads that file only when a form adds the element. The element classes the plugin's code names (in a docblock
// such as "@var \MoodleQuickForm_select") are given to Psalm with their files.
$formslib = $dirroot . '/lib/formslib.php';
if (isset($libs[$formslib])) {
    $registered = [];
    $flcode = (string) file_get_contents($formslib);
    $elpattern = '/registerElementType\(\s*\'\w+\'\s*,\s*"\$CFG->libdir(\/form\/\w+\.php)"\s*,\s*\'(MoodleQuickForm_\w+)\'/';
    if (preg_match_all($elpattern, $flcode, $em, PREG_SET_ORDER)) {
        foreach ($em as $e) {
            $registered[strtolower($e[2])] = $dirroot . '/lib' . $e[1];
        }
    }
    foreach ($pfiles as $f) {
        if (substr($f->getFilename(), -4) !== '.php'
                || !preg_match_all('/\bMoodleQuickForm_\w+/', (string) file_get_contents($f->getPathname()), $named)) {
            continue;
        }
        foreach ($named[0] as $class) {
            $file = $registered[strtolower($class)] ?? '';
            if ($file !== '' && is_file($file)) {
                $libs[$file] = true;
            }
        }
    }
}
ksort($libs);
$list = '';
foreach (array_keys($libs) as $file) {
    $list .= '        <file name="' . htmlspecialchars($file, ENT_XML1) . '" />' . "\n";
}
$target = $argv[1] ?? '';
$listfile = $argv[2] ?? '';
if ($target === '' || $listfile === '' || file_put_contents($target, $out) === false
        || file_put_contents($listfile, $list) === false) {
    fwrite(STDERR, "gen-psalm-stubs.php: cannot write the stub files\n");
    exit(1);
}
echo count($aliases), " aliases, ", $subtypes, " of them declared as subtypes (parent position); ",
    count($libs), " function libraries\n";

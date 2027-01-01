<?php
// Psalm's autoloader for local_catquizlab (#190 AK01): Moodle's class loader, standard libraries and class aliases as
// phpstan-moodle sets them up, so that both analysers read Moodle core the same way. MOODLE_ROOT: the Moodle code root.
// Psalm finds a class's file through a registered Composer class loader, not through Moodle's own; Moodle's class map
// (core_component) is therefore handed to one.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/autoload-phpstan-moodle.php';
(new \PhpstanMoodle\MoodleRootManager((string) getenv('MOODLE_ROOT'), true))->initialise();

$readstatic = static function (string $name) {
    $property = new \ReflectionProperty(\core_component::class, $name);
    $property->setAccessible(true);

    return $property->getValue();
};
// Moodle's class map names one file under several names (current, legacy, renamed; the old names are class_alias
// calls at the end of the file). Psalm finds a class's file through the registered Composer loaders, so every name is
// handed over; a Composer loader includes with "include" and would declare a class twice when a second name of an
// already loaded file is asked for, so this loader requires each file once.
final class catquizlab_psalm_classloader extends \Composer\Autoload\ClassLoader {
    /**
     * Loads a class from Moodle's class map, each file once.
     *
     * @param string $class The class name.
     * @return true|null
     */
    public function loadClass($class) {
        $file = $this->findFile($class);
        if ($file === false) {
            return null;
        }
        require_once $file;

        return true;
    }
}
$loader = new catquizlab_psalm_classloader();
$loader->addClassMap((array) $readstatic('classmap'));
$loader->register(false);

<?php
// PSR-4 autoloading of the phpstan-moodle extension (#190), which CI fetches at a pinned tag instead of through
// Composer (the extension's own Composer install pulls the phpstan phar from api.github.com, refused without a token).
if (PHP_SAPI !== 'cli') {
    exit(1);
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'PhpstanMoodle\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $root = getenv('PHPSTAN_MOODLE_DIR') ?: __DIR__ . '/phpstan-moodle';
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

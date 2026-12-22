<?php

// Runs the plugin's tests on the Craft 6 test site's packages. The runner (tests/pest-craft6) has already
// loaded that site's autoloader (Craft 6, Laravel and the Yii 2 adapter); only the tests namespace is added.
ini_set('memory_limit', '512M');

spl_autoload_register(static function(string $class): void {
    $prefix = 'wedevstudios\\quickseo\\tests\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

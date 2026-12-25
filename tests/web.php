<?php

/**
 * The front controller of the web server that Support\Web starts for tests.
 */

declare(strict_types=1);

use wedevstudios\quickseo\tests\Support\CraftApp;

$file = getenv('QS_TEST_RUN') . '/web' . rawurldecode((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (is_file($file)) {
    header('Content-Type: ' . mime_content_type($file));
    readfile($file);
    exit;
}

// As a web server that rewrites every address to index.php says it.
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = getenv('QS_TEST_RUN') . '/web/index.php';
unset($_SERVER['PATH_INFO']);
if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
    // Craft 6 only believes the header from proxies it knows.
    $_SERVER['HTTPS'] = 'on';
}

require getenv('QS_TEST_AUTOLOAD');
if (getenv('QS_CRAFT6_ROOT')) {
    require __DIR__ . '/bootstrap-craft6.php';
}
CraftApp::serve();

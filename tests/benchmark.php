<?php

/**
 * Starts the test install for a benchmark, with the version of Craft that the first argument names.
 */

declare(strict_types=1);

use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\IntegrationTestCase;

$version = $_SERVER['argv'][1] ?? '';
if (!in_array($version, ['craft5', 'craft6'], true)) {
    fwrite(STDERR, "Usage: QS_TEST_DB=pgsql|mysql php {$_SERVER['argv'][0]} craft5|craft6\n");
    exit(1);
}
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');
$craft6 = getenv('QS_CRAFT6_ROOT') ?: dirname(__DIR__, 3) . '/craft6';
require $version === 'craft6' ? "$craft6/vendor/autoload.php" : dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/bootstrap-craft6.php';
ini_set('memory_limit', '256M');
putenv('QS_TEST_FRESH=0');
CraftApp::boot();
IntegrationTestCase::stayOffline();

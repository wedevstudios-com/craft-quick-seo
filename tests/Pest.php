<?php

use wedevstudios\quickseo\tests\Support\IntegrationTestCase;

require_once __DIR__ . '/Support/sites.php';
require_once __DIR__ . '/Support/users.php';

uses(IntegrationTestCase::class)->in('Integration');

/** What a person's browser says it is. */
const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';

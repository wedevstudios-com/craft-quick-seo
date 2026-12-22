<?php

// Unit tests need only the autoloader. Integration tests boot Craft through Support\CraftApp.
require dirname(__DIR__) . '/vendor/autoload.php';

// The whole suite runs in one process.
ini_set('memory_limit', '512M');

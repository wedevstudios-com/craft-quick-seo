<?php

use craft\config\GeneralConfig;

return GeneralConfig::create()
    ->devMode(true)
    ->allowAdminChanges(true)
    ->omitScriptNameInUrls(true)
    ->runQueueAutomatically(false)
    ->enableTwigSandbox(true)
    ->securityKey('quick-seo-test-security-key-not-secret');

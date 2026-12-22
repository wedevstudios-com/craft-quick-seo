<?php

use craft\helpers\App;

return [
    'id' => App::env('CRAFT_APP_ID') ?: 'quick-seo-tests',
    'components' => [
        // An in-memory cache: tests share nothing through files, and a cache miss on a file that was
        // never written isn't reported as a warning.
        'cache' => [
            'class' => getenv('QS_TEST_ENVIRONMENT') === 'visitors' ? yii\caching\FileCache::class : yii\caching\ArrayCache::class,
            'defaultDuration' => 86400,
        ],
        // Tests capture emails with the mailer’s file transport; nothing leaves the machine.
        'mailer' => static function() {
            $config = App::mailerConfig();
            $config['useFileTransport'] = true;
            $config['fileTransportPath'] = '@runtime/mail';

            return Craft::createObject($config);
        },
    ],
];

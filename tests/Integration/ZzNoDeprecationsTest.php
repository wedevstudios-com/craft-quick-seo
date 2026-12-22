<?php

// Runs last (files run in name order). The Craft 6 adapter requires that the plugin's own code raises
// no deprecation warnings. Warnings raised by Craft itself (the Craft 6 betas log a few) are ignored.
it('logged no deprecation warnings from plugin code', function() {
    $src = realpath(dirname(__DIR__, 2) . '/src');
    $fromPlugin = static function(object $log) use ($src): bool {
        $files = [(string)($log->file ?? '')];
        foreach ((array)($log->traces ?? []) as $trace) {
            $files[] = (string)($trace['file'] ?? '');
        }
        foreach ($files as $file) {
            if ($file !== '' && str_starts_with((string)realpath($file) ?: $file, (string)$src)) {
                return true;
            }
        }

        return false;
    };

    $messages = array_values(array_map(
        fn($log) => $log->key . ': ' . $log->message,
        array_filter(Craft::$app->getDeprecator()->getLogs(), $fromPlugin),
    ));

    expect($messages)->toBe([]);
});

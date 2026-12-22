<?php

use wedevstudios\quickseo\tests\Support\CraftApp;

/**
 * On Craft 6 most of Craft 5's class names are aliases of the new classes. Some are subclasses instead, which
 * only plugins' own objects have: a type declaration or `instanceof` with one of those fails on Craft's own
 * objects. This finds every such name the plugin uses, so each is there on purpose.
 */
it('uses Craft 5 names on Craft 6 only where they work', function() {
    $allowed = [
        // Named only as what they are on Craft 5.
        'craft\base\FieldInterface', 'craft\elements\Asset',
        // Craft 6 has categories only in the adapter.
        'craft\elements\Category',
        // An attribute that only Craft 5 reads.
        'craft\mcp\attributes\RequiresPermission',
    ];
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src')) as $file) {
        if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), 'compat/craft5')) {
            continue;
        }
        preg_match_all('/(?:^use |[\s(!|?]\\\\)(craft\\\\[A-Za-z0-9_\\\\]+)/m', (string)file_get_contents($file->getPathname()), $matches);
        foreach ($matches[1] as $name) {
            if (str_starts_with($name, 'craft\commerce') || in_array($name, $allowed, true)) {
                continue;
            }
            if (!class_exists($name) && !interface_exists($name) && !trait_exists($name)) {
                $found[] = "$name is missing (" . $file->getBasename() . ')';
            } elseif (
                (new ReflectionClass($name))->getName() === $name
                && (interface_exists($name) || is_a($name, 'craft\base\ElementInterface', true) || is_a($name, 'craft\fields\BaseRelationField', true))
            ) {
                $found[] = "$name isn’t an alias (" . $file->getBasename() . ')';
            }
        }
    }

    expect($found)->toBe([]);
})->skip(fn() => !CraftApp::isCraft6(), 'Only Craft 6 has aliases');

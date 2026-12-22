<?php

use wedevstudios\quickseo\schema\Mapping;

it('suggests fields that fit a property by name and kind', function() {
    $layout = Craft::$app->getEntries()->getEntryTypeByHandle('qsEvent')->getFieldLayout();
    $fields = Mapping::fields([$layout]);
    $labels = array_column($fields, 'label');
    $suggest = static fn(string $name, string $label, string $kind): ?string => Mapping::suggest($name, ['label' => $label, 'kind' => $kind], $fields);

    expect($labels)->toContain('Summary', 'Date and place', 'Image')
        ->and($suggest('image', 'Image', 'images'))->toBe('field:qsImage')
        // A text field can't hold a picture, whatever its name.
        ->and($suggest('summary', 'Summary', 'images'))->toBeNull()
        ->and($suggest('place', 'Place', 'text'))->toBe('field:qsPlace')
        ->and($suggest('isbn', 'ISBN', 'text'))->toBeNull();
});

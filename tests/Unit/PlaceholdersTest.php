<?php

use wedevstudios\quickseo\services\Placeholders;

// The same cases as tests/js/text.test.mjs.
it('fills in templates like the live preview does', function(string $template, array $values, string $expected) {
    expect(Placeholders::fill($template, $values['separator'] ?? '–', static fn(string $name): string => $values[$name] ?? ''))->toBe($expected);
})->with(static function(): iterable {
    foreach (json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/placeholders.json'), true) as $case) {
        yield $case['name'] => [$case['template'], $case['values'], $case['expected']];
    }
});

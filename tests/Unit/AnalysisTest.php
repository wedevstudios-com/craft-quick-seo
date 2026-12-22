<?php

use wedevstudios\quickseo\analysis\Check;
use wedevstudios\quickseo\analysis\SearchChecks;
use wedevstudios\quickseo\analysis\Words;

// The same cases as tests/js/analysis.test.mjs.
$cases = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/analysis.json'), true);
$named = static fn(array $cases): array => array_combine(array_column($cases, 'name'), array_map(static fn(array $case): array => [$case], $cases));

test('splits text into words to compare', function(string $text, array $expected) {
    expect(Words::tokens($text))->toBe($expected);
})->with($cases['tokens']);

test('checks what is typed', function(array $case) use ($cases) {
    $checks = SearchChecks::run($case['page'], $case['facts']);

    expect(array_map(static fn(Check $check): string => "$check->id.$check->finding", $checks))->toBe($case['expected'])
        ->and(array_column($checks, 'state'))->toBe(array_map(static fn(string $name): string => $cases['states'][$name], $case['expected']));
})->with($named($cases['checks']));

test('looks for the other keywords', function(array $case) {
    expect(SearchChecks::others($case['page'], $case['facts']))->toBe($case['expected']);
})->with($named($cases['others']));

test('makes one score', function(array $case) {
    expect(Check::score(array_map(static fn(array $check): Check => new Check($check[0], $check[1], ''), $case['checks'])))->toBe($case['score']);
})->with($named($cases['scores']));

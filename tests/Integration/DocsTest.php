<?php

use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\SeedProject;

function docs(string $name): string
{
    return (string)file_get_contents(dirname(__DIR__, 2) . "/docs/$name.md");
}

/** @return string[] The examples in one language */
function examples(string $name, string $language): array
{
    preg_match_all("/^```$language\n(.*?)^```$/ms", docs($name), $matches);

    return $matches[1];
}

/** @return ReflectionClass<object>[] The plugin's classes in a folder */
function classesIn(string $folder): array
{
    return array_values(array_filter(array_map(static function(string $file) use ($folder): ?ReflectionClass {
        $class = 'wedevstudios\\quickseo\\' . str_replace('/', '\\', $folder) . '\\' . basename($file, '.php');

        return class_exists($class) ? new ReflectionClass($class) : null;
    }, glob(dirname(__DIR__, 2) . "/src/$folder/*.php") ?: [])));
}

it('describes every event', function() {
    $events = [];
    foreach (classesIn('services') as $class) {
        foreach ($class->getReflectionConstants() as $constant) {
            if (str_starts_with($constant->getName(), 'EVENT_') && $constant->getDeclaringClass()->getName() === $class->getName()) {
                $events[] = "{$class->getShortName()}::{$constant->getName()}";
            }
        }
    }
    preg_match_all('/^\| \[`(\w+::EVENT_\w+)`\]/m', docs('events'), $listed);
    expect($listed[1])->toEqualCanonicalizing($events);
    foreach (classesIn('events') as $class) {
        expect(docs('events'))->toContain("use {$class->getName()};");
    }
});

it('has examples of events that are right', function() {
    foreach (examples('events', 'php') as $index => $example) {
        // Names of classes that don't exist only show when they're used, so they're looked up here.
        preg_match_all('/^use ([\w\\\\]+);$/m', $example, $used);
        foreach ($used[1] as $class) {
            expect(class_exists($class))->toBeTrue($class);
        }
        token_get_all("<?php\n$example", TOKEN_PARSE);
        foreach (array_slice(explode('Event::on(', $example), 1) as $listener) {
            preg_match_all('/\$event->(\w+)/', $listener, $names);
            preg_match('/function\((\w+) \$event/', $listener, $type);
            foreach (array_unique($names[1]) as $name) {
                expect(property_exists("wedevstudios\\quickseo\\events\\$type[1]", $name))->toBeTrue("$type[1]::$name");
            }
        }
    }
    expect($index)->toBeGreaterThan(4);
});

it('has examples for templates that work', function(string $example) {
    $html = Craft::$app->getView()->renderString($example, ['query' => 'red shoes', 'entry' => SeedProject::element('about')], 'site');
    expect($html)->toBeString();
    Plugin::getInstance()->getCurrentPage()->set(array_fill_keys(['title', 'noindex'], null));
})->with(fn() => examples('templates', 'twig'));

it('has GraphQL examples that work', function(string $example) {
    $scope = ['quickSeo:read'];
    foreach (Craft::$app->getSites()->getAllSites() as $site) {
        $scope[] = "sites.$site->uid:read";
    }
    foreach (Craft::$app->getEntries()->getAllSections() as $section) {
        $scope[] = "sections.$section->uid:read";
    }
    expect(gql($example, $scope)['errors'] ?? [])->toBe([]);
})->with(fn() => examples('graphql', 'graphql'));

it('lists every console command', function() {
    $commands = [];
    foreach (classesIn('console/controllers') as $class) {
        $controller = craft\helpers\StringHelper::toKebabCase(substr($class->getShortName(), 0, -strlen('Controller')));
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (preg_match('/^action[A-Z]/', $method->getName()) && $method->getDeclaringClass()->getName() === $class->getName()) {
                $commands[] = "quick-seo/$controller/" . craft\helpers\StringHelper::toKebabCase(substr($method->getName(), 6));
            }
        }
    }
    preg_match_all('~^\| `(quick-seo/[\w/-]+)~m', docs('console'), $listed);
    expect(array_values(array_unique($listed[1])))->toEqualCanonicalizing($commands);
});

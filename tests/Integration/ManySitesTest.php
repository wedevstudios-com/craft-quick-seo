<?php

use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\IntegrationTestCase;
use wedevstudios\quickseo\tests\Support\SeedProject;

function outputAbout(): string
{
    $element = SeedProject::element('about');
    Plugin::getInstance()->getCurrentPage()->set(['element' => $element]);

    return Plugin::getInstance()->getHead()->inject('<head><title>x</title></head>');
}

afterEach(function() {
    // The sites are rolled back with the transaction, so forget them after it.
    $this->withoutTransaction();
    forgetSites();
    Plugin::getInstance()->getSettings()->productionEnvironments = [];
});

it('costs no more with fifty sites, and nothing once cached', function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = ['test'];
    $element = SeedProject::element('about');
    $measure = static function() use ($element): array {
        Craft::$app->getCache()->flush();
        $pages = Plugin::getInstance()->getPages();
        $start = hrtime(true);
        $miss = queriesDuring(fn() => $pages->forElement($element));
        $milliseconds = (hrtime(true) - $start) / 1e6;
        IntegrationTestCase::resetPluginServices();
        $hit = queriesDuring(static function() use ($element) {
            Plugin::getInstance()->getCurrentPage()->set(['element' => $element]);
            Plugin::getInstance()->getHead()->inject('<head><title>x</title></head>');
        });

        return ['miss' => $miss, 'hit' => $hit, 'ms' => round($milliseconds, 1)];
    };

    $measure();
    $few = $measure();
    growTo(50);
    $measure();
    $many = $measure();

    expect(count(Craft::$app->getSites()->getAllSites()))->toBe(50)
        ->and(substr_count(outputAbout(), 'rel="alternate"'))->toBe(51)
        ->and($many['miss'])->toBeLessThanOrEqual($few['miss'])
        ->and($many['miss'])->toBeLessThanOrEqual(12)
        ->and($few['hit'])->toBe(0)
        ->and($many['hit'])->toBe(0);
});

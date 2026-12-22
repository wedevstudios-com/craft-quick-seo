<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\fields\Addresses;
use craft\fields\Assets;
use craft\fields\Date;
use craft\fields\Dropdown;
use craft\fields\Entries;
use craft\fields\Lightswitch;
use craft\fields\Link;
use craft\fields\Money;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\fields\Table;
use wedevstudios\quickseo\Plugin;

/**
 * The seed project's sample pages: one for each structured data type, in a section whose fields are mapped to
 * the types' properties.
 */
final class SeedSamples
{
    /** Where each type's properties come from in the samples. */
    public const MAP = [
        'Article' => ['articleSection' => 'text:Workshop', 'keywords' => 'field:qsLines'],
        'Event' => [
            'startDate' => 'field:qsWhen', 'endDate' => 'field:qsUntil', 'locationName' => 'field:qsPlace', 'locationAddress' => 'field:qsAddress',
            'eventStatus' => 'text:EventScheduled', 'performer' => 'field:qsPeople', 'price' => 'field:qsPrice', 'availability' => 'text:in stock',
        ],
        'Recipe' => [
            'recipeIngredient' => 'field:qsLines', 'recipeInstructions' => 'field:qsRows', 'prepTime' => 'text:15 min', 'cookTime' => 'field:qsDuration',
            'totalTime' => 'text:PT1H45M', 'recipeYield' => 'text:4 servings', 'recipeCategory' => 'text:Dinner', 'recipeCuisine' => 'text:Italian',
            'keywords' => 'text:pasta', 'calories' => 'field:qsNumber', 'ratingValue' => 'text:4.6', 'ratingCount' => 'text:18',
        ],
        'JobPosting' => [
            'validThrough' => 'field:qsUntil', 'jobLocation' => 'field:qsAddress', 'employmentType' => 'field:qsChoice', 'salary' => 'field:qsPrice',
            'salaryUnit' => 'text:hour', 'directApply' => 'field:qsYes', 'identifier' => 'text:NW-{year}',
        ],
        'VideoObject' => ['contentUrl' => 'field:qsLink', 'duration' => 'field:qsDuration'],
        'ProfilePage' => ['alternateName' => 'field:qsPlace', 'jobTitle' => 'text:Mechanic', 'sameAs' => 'field:qsLink'],
        'SoftwareApplication' => [
            'price' => 'text:0', 'priceCurrency' => 'text:EUR', 'applicationCategory' => 'text:Travel application', 'operatingSystem' => 'text:Android, iOS',
            'ratingValue' => 'text:4.6', 'ratingCount' => 'text:8864',
        ],
        'Product' => [
            'brand' => 'text:Northwind', 'sku' => 'text:NW-1', 'gtin' => 'text:4006381333931', 'price' => 'field:qsPrice', 'availability' => 'text:InStock',
            'itemCondition' => 'text:new condition', 'ratingValue' => 'text:4.6', 'ratingCount' => 'text:18',
        ],
        'CourseList' => ['itemListElement' => 'field:qsRelated'],
        'Dataset' => [
            'license' => 'text:https://creativecommons.org/licenses/by/4.0/', 'distribution' => 'field:qsFiles', 'keywords' => 'field:qsLines',
            'identifier' => 'text:doi:10.1000/182', 'temporalCoverage' => 'text:2020/2025', 'spatialCoverage' => 'text:Hamburg', 'variableMeasured' => 'field:qsRows',
            'version' => 'text:2', 'isAccessibleForFree' => 'field:qsYes',
        ],
    ];

    /** Slug and title of the sample of each type. */
    private const SAMPLES = [
        'Article' => ['choosing-a-chain', 'Choosing a chain'],
        'NewsArticle' => ['new-bike-lane', 'New bike lane opens'],
        'BlogPosting' => ['a-ride-to-the-sea', 'A ride to the sea'],
        'Event' => ['night-ride', 'Night ride'],
        'Recipe' => ['riders-pasta', 'Rider’s pasta'],
        'JobPosting' => ['mechanic-wanted', 'Bicycle mechanic'],
        'VideoObject' => ['fixing-a-flat', 'Fixing a flat tire'],
        'ProfilePage' => ['ada-berg', 'Ada Berg'],
        'SoftwareApplication' => ['route-planner', 'Route planner'],
        'Product' => ['city-helmet', 'City helmet'],
        'Course' => ['course-brakes', 'Brakes'],
        'CourseList' => ['courses', 'Our courses'],
        'Dataset' => ['bicycle-counts', 'Bicycle counts'],
        'AboutPage' => ['about-the-samples', 'About the samples'],
        'ContactPage' => ['contact', 'Contact'],
        'CollectionPage' => ['all-samples', 'All samples'],
    ];

    /**
     * @return string[]
     */
    public static function types(): array
    {
        return array_keys(self::SAMPLES);
    }

    public static function element(string $type, string $site = 'default'): ElementInterface
    {
        return Entry::find()->section('qsSamples')->slug(self::SAMPLES[$type][0])->siteId(SeedProject::siteId($site))->status(null)->one();
    }

    public static function structure(): void
    {
        $volumeUid = Craft::$app->getVolumes()->getVolumeByHandle('qsImages')->uid;
        foreach ([
            [Date::class, 'qsWhen', 'When', ['showTime' => true]],
            [Date::class, 'qsUntil', 'Until', ['showTime' => true]],
            [Addresses::class, 'qsAddress', 'Address', ['maxAddresses' => 1]],
            [Money::class, 'qsPrice', 'Price', ['currency' => 'EUR']],
            [Number::class, 'qsNumber', 'Number', ['decimals' => 1]],
            [PlainText::class, 'qsDuration', 'Duration', []],
            [PlainText::class, 'qsPeople', 'People', []],
            [PlainText::class, 'qsLines', 'Lines', ['multiline' => true]],
            [Table::class, 'qsRows', 'Rows', ['columns' => ['col1' => ['heading' => 'Text', 'handle' => 'text', 'type' => 'multiline']], 'defaults' => []]],
            [Dropdown::class, 'qsChoice', 'Choice', ['options' => [['label' => 'Full-time', 'value' => 'fullTime', 'default' => true], ['label' => 'Part-time', 'value' => 'partTime', 'default' => false]]]],
            [Lightswitch::class, 'qsYes', 'Yes or no', []],
            [Link::class, 'qsLink', 'Link', ['types' => ['url']]],
            [Assets::class, 'qsFiles', 'Files', ['sources' => ["volume:$volumeUid"], 'defaultUploadLocationSource' => "volume:$volumeUid"]],
            [Entries::class, 'qsRelated', 'Related entries', ['sources' => '*']],
        ] as [$class, $handle, $name, $config]) {
            $field = SeedProject::craft($class, ['name' => $name, 'handle' => $handle] + $config);
            SeedProject::check(Craft::$app->getFields()->saveField($field), $field);
        }
        SeedProject::section('qsSamples', 'Samples', 'channel', 'samples/{slug}', ['qsSample' => ['Sample', [
            'qsSummary', 'qsBody', 'qsImage', 'qsWhen', 'qsUntil', 'qsPlace', 'qsAddress', 'qsPrice', 'qsNumber', 'qsDuration', 'qsPeople', 'qsLines', 'qsRows', 'qsChoice',
            'qsYes', 'qsLink', 'qsFiles', 'qsRelated', 'qsSeo',
        ]]]);
        Plugin::getInstance()->getDefaults()->save('section', Craft::$app->getEntries()->getSectionByHandle('qsSamples')->uid, null, ['schemaMap' => self::MAP]);
    }

    public static function content(int $imageId): void
    {
        $file = SeedProject::file('counts.csv', "month,bicycles\n2025-01,18204\n2025-02,19377\n");
        $courses = [];
        foreach (['Gears' => 'course-gears', 'Wheels' => 'course-wheels'] as $title => $slug) {
            $courses[] = self::sample('Course', $slug, $title, $imageId)->id;
        }
        foreach (self::SAMPLES as $type => [$slug, $title]) {
            $entry = self::sample($type, $slug, $title, $imageId, match ($type) {
                'CourseList' => ['qsRelated' => $courses],
                'Dataset' => ['qsFiles' => [$file->id]],
                default => [],
            });
            if ($type === 'Course') {
                $courses[] = $entry->id;
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function sample(string $type, string $slug, string $title, int $imageId, array $values = []): Entry
    {
        return SeedProject::newEntry('qsSamples', 'qsSample', $title, $slug, $values + [
            'qsSummary' => "A sample page of the type $type, for the shop’s visitors.",
            'qsBody' => SeedProject::text(strtolower($title)),
            'qsImage' => [$imageId],
            'qsWhen' => '2027-06-04T18:30:00+00:00',
            'qsUntil' => '2027-06-04T21:00:00+00:00',
            'qsPlace' => 'Market Hall',
            'qsAddress' => ['new1' => ['title' => 'Market Hall', 'countryCode' => 'DE', 'addressLine1' => 'Market Square 4', 'locality' => 'Hamburg', 'postalCode' => '20095']],
            'qsPrice' => ['value' => '24.50', 'locale' => 'en-US'],
            'qsNumber' => 640,
            'qsDuration' => '1:30',
            'qsPeople' => 'Ada Berg, Jonas Lind',
            'qsLines' => "400 g pasta\n2 tomatoes\nA handful of basil",
            'qsRows' => [['col1' => 'Boil the pasta.'], ['col1' => 'Cut the tomatoes.'], ['col1' => 'Mix everything.']],
            'qsChoice' => 'fullTime',
            'qsYes' => true,
            'qsLink' => ['type' => 'url', 'value' => 'https://media.example.test/video.mp4'],
            'qsSeo' => ['schemaType' => $type],
        ]);
    }
}

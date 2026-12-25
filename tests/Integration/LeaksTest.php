<?php

use craft\elements\Entry;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\FakeWeb;
use wedevstudios\quickseo\tests\Support\SeedProject;

/** A word that’s only in what nobody may see. */
const SECRET = 'kryptonite';

/** @return array<string, mixed> Values with the word in all of them */
function secretValues(): array
{
    return [
        'qsSummary' => 'The kryptonite deal is signed in May.',
        'qsBody' => 'All about the kryptonite deal, which nobody knows of yet.',
        'qsSeo' => [
            'title' => 'Kryptonite deal',
            'description' => 'What the kryptonite deal means for us.',
            'socialTitle' => 'Kryptonite!',
            'breadcrumbTitle' => 'Kryptonite',
            'keywords' => ['kryptonite'],
        ],
    ];
}

/** @param array<string, mixed> $attributes */
function secretEntry(array $attributes = [], string $section = 'qsNews', string $type = 'qsArticle', string $slug = 'kryptonite-deal'): Entry
{
    return SeedProject::newEntry($section, $type, 'The kryptonite deal', $slug, secretValues(), attributes: $attributes);
}

/** The first chapter of “About us”, with the word in all its texts. */
function secretChapter(string $slug = 'kryptonite-deal'): Entry
{
    $chapter = SeedProject::element('chapter1');
    $chapter->title = 'The kryptonite deal';
    $chapter->slug = $slug;
    $chapter->setFieldValues(array_diff_key(secretValues(), ['qsBody' => 1]));

    return SeedProject::save($chapter);
}

/**
 * Everything the plugin tells people who aren't signed in, and other services, by where it does.
 *
 * @return array<string, string>
 */
function everythingTold(): array
{
    $plugin = Plugin::getInstance();
    $told = [];
    foreach (['default', SeedProject::SITE_DE, SeedProject::SITE_UK] as $handle) {
        $site = siteOf($handle);
        foreach (sitemapFiles($handle) as $name => $text) {
            $told["$handle $name"] = $text;
        }
        foreach (['robots.txt', 'llms.txt', 'sitemap.xml', 'security.txt'] as $name) {
            $told["$handle $name"] = $plugin->getRootFiles()->get($site, $name)['text'] ?? '';
        }
        // The pages that are public, with their links to others.
        foreach (Entry::find()->siteId($site->id)->uri(':notempty:')->all() as $entry) {
            if (PublicPages::isPublic($entry)) {
                $page = $plugin->getPages()->forElement($entry);
                $told["$handle page $entry->uri"] = $plugin->getHead()->html($page) . json_encode($plugin->getHead()->data($page), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
    }
    $scope = ['quickSeo:read', ...array_map(static fn(string $handle): string => 'sections.' . sectionUid($handle) . ':read', ['qsPages', 'qsNews']), 'nestedentryfields.' . Craft::$app->getFields()->getFieldByHandle('qsChapters')->uid . ':read'];
    foreach (Craft::$app->getSites()->getAllSites() as $site) {
        $scope[] = "sites.$site->uid:read";
    }
    foreach (['news/kryptonite-deal', 'about/kryptonite-deal', 'about/chapters/kryptonite-deal', 'kryptonite-deal'] as $i => $uri) {
        $told["GraphQL by URI $i"] = json_encode(gql("{ quickSeo(uri: \"$uri\") { title description html } }", $scope), JSON_THROW_ON_ERROR);
    }
    $told['GraphQL entries'] = json_encode(gql('{ entries(site: "*") { quickSeo { title description html } } }', $scope), JSON_THROW_ON_ERROR);
    $told['IndexNow'] = implode(' ', announced());

    // Which pages the audit opens, on this site and on others.
    $web = Compat::$httpHandler = new FakeWeb();
    audits()->runNow(siteOf(), static fn() => null);
    $told['the audit'] = implode(' ', $web->log);

    return $told;
}

/** @return string[] The places that tell the word */
function leaks(): array
{
    return array_keys(array_filter(everythingTold(), static fn(string $text): bool => str_contains(mb_strtolower($text), SECRET)));
}

beforeEach(function() {
    $settings = Plugin::getInstance()->getSettings();
    $settings->productionEnvironments = ['test'];
    $settings->indexNow = true;
    $settings->llmsTxt = true;
    wedevstudios\quickseo\helpers\PublicHosts::$resolver = static fn(): array => ['93.184.215.14'];
});

afterEach(function() {
    wedevstudios\quickseo\helpers\PublicHosts::$resolver = null;
});

it('would notice', function() {
    // The same page when it's public is everywhere, so the test below looks where it should.
    indexAll();
    $entry = secretEntry();
    afterSaving($entry);
    later();

    expect(leaks())->toContain('default sitemap-default-entries-qsNews-1', 'default llms.txt', 'default page news/kryptonite-deal', 'GraphQL by URI 0', 'GraphQL entries', 'IndexNow', 'the audit');
});

it('tells nobody about content that isn’t public', function(Closure $make) {
    $fake = fakeAi();
    $author = anAuthor();
    indexAll();
    $element = $make();
    afterSaving($element);
    foreach ([false, true] as $isAllNew) {
        // As it is right after the change, and when everything is made again.
        if ($isAllNew) {
            indexAll();
        }
        later();
        expect(leaks())->toBe([]);
    }
    expect(PublicPages::isPublic($element))->toBeFalse()
        ->and(writer()->request([$element], ['title', 'description'], $author)['asked'])->toBe(0)
        ->and($fake->requests)->toBe([]);
})->with([
    'disabled' => [fn() => secretEntry(['enabled' => false])],
    'disabled on its sites' => [fn() => secretEntry(['enabledForSite' => array_fill_keys(Craft::$app->getSites()->getAllSiteIds(true), false)])],
    'waiting for its day' => [fn() => secretEntry(['postDate' => new DateTime('+1 day')])],
    'expired' => [fn() => secretEntry(['expiryDate' => new DateTime('-1 day')])],
    'deleted' => [function() {
        $entry = secretEntry();
        Craft::$app->getElements()->deleteElement($entry);

        return $entry;
    }],
    'never published' => [function() {
        $about = SeedProject::element('about');
        $entry = new Entry(['sectionId' => $about->sectionId, 'typeId' => $about->typeId, 'title' => 'The kryptonite deal', 'slug' => 'kryptonite-deal']);
        $entry->setAuthorId(1);
        $entry->setFieldValues(secretValues());
        Craft::$app->getDrafts()->saveElementAsDraft($entry, null, null, null, false);

        return $entry;
    }],
    'a draft of a page' => [function() {
        $draft = Craft::$app->getDrafts()->createDraft(SeedProject::element('about'), null, 'Kryptonite');
        $draft->title = 'The kryptonite deal';
        $draft->slug = 'kryptonite-deal';
        $draft->setFieldValues(secretValues());

        return SeedProject::save($draft);
    }],
    'a chapter in a draft' => [function() {
        $draft = Craft::$app->getDrafts()->createDraft(SeedProject::element('about'), null, 'Kryptonite');
        $chapter = $draft->getFieldValue('qsChapters')->status(null)->one();
        $draft->setFieldValue('qsChapters', [
            'entries' => [$chapter->id => ['type' => 'qsChapter', 'title' => 'The kryptonite deal', 'slug' => 'kryptonite-deal', 'fields' => ['qsSummary' => 'The kryptonite deal is signed in May.']]],
            'sortOrder' => [$chapter->id],
        ]);
        SeedProject::save($draft);

        return Craft::$app->getElements()->getElementById($draft->id, Entry::class, $draft->siteId)->getFieldValue('qsChapters')->status(null)->one();
    }],
    'a disabled chapter' => [function() {
        // In one go: the old address mustn't tell the new one.
        $chapter = SeedProject::element('chapter1');
        $chapter->title = 'The kryptonite deal';
        $chapter->slug = 'kryptonite-deal';
        $chapter->enabled = false;

        return SeedProject::save($chapter);
    }],
    'a chapter of a page that’s switched off' => [function() {
        $about = SeedProject::element('about');
        $about->enabled = false;
        SeedProject::save($about);

        return secretChapter();
    }],
    'a chapter that was open until its page expired' => [function() {
        $chapter = secretChapter('getting-started');
        afterSaving($chapter);
        indexAll();
        $about = SeedProject::element('about');
        $about->expiryDate = new DateTime('-1 minute');
        SeedProject::save($about);
        afterSaving($about);

        return Entry::find()->id($chapter->id)->status(null)->one();
    }],
    'an old version' => [function() {
        $entry = secretEntry(['enabled' => false], slug: 'deal');
        $entry->title = 'A deal';
        $entry->setFieldValues(['qsSummary' => 'We have a deal.', 'qsBody' => 'More about it soon.', 'qsSeo' => null]);
        $entry->enabled = true;
        SeedProject::save($entry);
        // Each site has its own texts.
        foreach (Entry::find()->id($entry->id)->siteId(['not', $entry->siteId])->status(null)->all() as $translation) {
            $translation->title = 'A deal';
            $translation->setFieldValues(['qsSummary' => 'We have a deal.', 'qsBody' => 'More about it soon.', 'qsSeo' => null]);
            SeedProject::save($translation);
        }

        return Entry::find()->revisionOf($entry)->status(null)->siteId($entry->siteId)->orderBy(['elements.id' => SORT_ASC])->one();
    }],
    'the parent of a public page' => [function() {
        $parent = secretEntry(['enabled' => false], 'qsPages', 'qsPage', 'plans');
        SeedProject::newEntry('qsPages', 'qsPage', 'Something open', 'open', ['qsSummary' => 'Everybody may read this.'], $parent);

        return $parent;
    }],
    'a page in another language' => [function() {
        $entry = SeedProject::element('team', SeedProject::SITE_DE);
        $entry->title = 'Der Kryptonite-Vertrag';
        $entry->slug = 'kryptonite-deal';
        $entry->setFieldValues(secretValues());
        $entry->setEnabledForSite([$entry->siteId => false]);

        return SeedProject::save($entry);
    }],
]);

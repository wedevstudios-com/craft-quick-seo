<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\assets\AltField;
use craft\fieldlayoutelements\assets\AssetTitleField;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fieldlayoutelements\TitleField;
use craft\fields\Assets as AssetsField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fs\Local;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\models\Volume;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use DateTime;
use ReflectionClass;
use RuntimeException;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;

/**
 * A realistic project for the tests and the development sites: three sites in two languages on two hosts,
 * a home page, a listing page, a structure of pages, a news section with articles and events, nested
 * entries with and without URLs, images with alt text, a sample page for each structured data type and, on Craft 5, categories and Commerce products.
 *
 * Everything it makes has a handle that starts with `qs`.
 */
final class SeedProject
{
    public const SITE_DE = 'qsDe';
    public const SITE_UK = 'qsUk';


    public static function create(string $webPath, string $baseUrl = 'https://test.example.test/', string $ukBaseUrl = 'https://uk.example.test/'): void
    {
        $sites = Craft::$app->getSites();
        if ($sites->getSiteByHandle(self::SITE_DE) !== null) {
            return;
        }

        self::sites($baseUrl, $ukBaseUrl);
        self::volume($webPath, $baseUrl);
        self::fields();
        self::sections();
        SeedSamples::structure();
        if (!Compat::isCraft6()) {
            self::categories();
            if (class_exists(\craft\commerce\Plugin::class) && \craft\commerce\Plugin::getInstance() !== null) {
                SeedProducts::structure();
            }
        }
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
        self::content();
        SeedSamples::content(self::element('wideImage')->id);
        if (class_exists(\craft\commerce\Plugin::class) && \craft\commerce\Plugin::getInstance() !== null) {
            SeedProducts::content();
        }
    }

    /**
     * An element the seeder made: `home`, `newsIndex`, `about`, `team`, `history`, `launch`, `event`,
     * `chapter1`, `chapter2`, `topic`, `image`, `wideImage`, and `shirt` with Commerce.
     */
    public static function element(string $key, string $site = 'default'): ElementInterface
    {
        $slugs = [
            'home' => ['qsHome', null],
            'newsIndex' => ['qsNewsIndex', null],
            'about' => ['qsPages', 'about'],
            'team' => ['qsPages', 'team'],
            'history' => ['qsPages', 'history'],
            'launch' => ['qsNews', 'spring-launch'],
            'event' => ['qsNews', 'open-day'],
        ];
        $siteId = self::siteId($site);
        if (isset($slugs[$key])) {
            [$section, $slug] = $slugs[$key];
            // Slugs differ between sites, so find the entry on the primary site first.
            $id = Entry::find()->section($section)->slug($slug)->siteId(self::siteId('default'))->status(null)->ids()[0] ?? null;
            $element = $id !== null ? Entry::find()->id($id)->siteId($siteId)->status(null)->one() : null;
        } elseif (in_array($key, ['chapter1', 'chapter2'], true)) {
            $id = Entry::find()->field('qsChapters')->slug($key === 'chapter1' ? 'getting-started' : 'going-further')->siteId(self::siteId('default'))->status(null)->ids()[0] ?? null;
            $element = $id !== null ? Entry::find()->id($id)->siteId($siteId)->status(null)->one() : null;
        } elseif (in_array($key, ['image', 'wideImage'], true)) {
            $element = Asset::find()->volume('qsImages')->filename($key === 'image' ? 'team.png' : 'launch.png')->siteId($siteId)->one();
        } elseif ($key === 'topic') {
            $element = Category::find()->group('qsTopics')->slug('news')->siteId($siteId)->one();
        } elseif ($key === 'shirt') {
            $element = SeedProducts::shirt($siteId);
        } else {
            throw new RuntimeException("Unknown seed element: $key");
        }
        if (!$element instanceof ElementInterface) {
            throw new RuntimeException("The seed element $key is missing on $site.");
        }

        return $element;
    }

    /**
     * Takes away everything the seeder made, with its content.
     */
    public static function remove(): void
    {
        $entries = Craft::$app->getEntries();
        foreach (['qsHome', 'qsNewsIndex', 'qsPages', 'qsNews', 'qsSamples'] as $handle) {
            if ($section = $entries->getSectionByHandle($handle)) {
                $entries->deleteSection($section);
            }
        }
        if (class_exists(\craft\commerce\Plugin::class) && \craft\commerce\Plugin::getInstance() !== null) {
            SeedProducts::remove();
        }
        if (!Compat::isCraft6() && $group = Craft::$app->getCategories()->getGroupByHandle('qsTopics')) {
            Craft::$app->getCategories()->deleteGroup($group);
        }
        foreach (['qsHomePage', 'qsListing', 'qsPage', 'qsArticle', 'qsEvent', 'qsText', 'qsPicture', 'qsChapter', 'qsSample'] as $handle) {
            if ($type = $entries->getEntryTypeByHandle($handle)) {
                $entries->deleteEntryType($type);
            }
        }
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if (str_starts_with($field->handle, 'qs')) {
                Craft::$app->getFields()->deleteField($field);
            }
        }
        if ($volume = Craft::$app->getVolumes()->getVolumeByHandle('qsImages')) {
            Craft::$app->getVolumes()->deleteVolume($volume);
        }
        if ($fs = Craft::$app->getFs()->getFilesystemByHandle('qsImages')) {
            Craft::$app->getFs()->removeFilesystem($fs);
        }
        foreach ([self::SITE_DE, self::SITE_UK] as $handle) {
            if ($site = Craft::$app->getSites()->getSiteByHandle($handle)) {
                Craft::$app->getSites()->deleteSite($site);
            }
        }
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }

    public static function siteId(string $handle): int
    {
        $sites = Craft::$app->getSites();

        return $handle === 'default' ? $sites->getPrimarySite()->id : $sites->getSiteByHandle($handle)->id;
    }

    /**
     * Saves an element, or fails with its errors.
     */
    public static function save(ElementInterface $element, bool $propagate = true): ElementInterface
    {
        if (!Craft::$app->getElements()->saveElement($element, true, $propagate)) {
            throw new RuntimeException($element::class . ' could not be saved: ' . json_encode(Compat::errors($element)));
        }

        return $element;
    }

    public static function field(string $handle): mixed
    {
        return Craft::$app->getFields()->getFieldByHandle($handle) ?? throw new RuntimeException("No field $handle.");
    }

    private static function sites(string $baseUrl, string $ukBaseUrl): void
    {
        $sites = Craft::$app->getSites();
        $groupId = $sites->getPrimarySite()->groupId;
        foreach ([
            ['handle' => self::SITE_DE, 'name' => 'Deutsch', 'language' => 'de-DE', 'baseUrl' => $baseUrl . 'de/'],
            ['handle' => self::SITE_UK, 'name' => 'United Kingdom', 'language' => 'en-GB', 'baseUrl' => $ukBaseUrl],
        ] as $config) {
            $site = new Site($config + ['groupId' => $groupId, 'hasUrls' => true, 'primary' => false]);
            self::check($sites->saveSite($site), $site);
        }
        // Craft remembers that there was one site, and would send every query to it.
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
    }

    private static function volume(string $webPath, string $baseUrl): void
    {
        if (!is_dir("$webPath/qs-images")) {
            mkdir("$webPath/qs-images", 0775, true);
        }
        $fs = new Local(['name' => 'Quick SEO images', 'handle' => 'qsImages', 'hasUrls' => true, 'url' => $baseUrl . 'qs-images/', 'path' => "$webPath/qs-images"]);
        self::check(Craft::$app->getFs()->saveFilesystem($fs), $fs);
        $volume = new Volume([
            'name' => 'Quick SEO images',
            'handle' => 'qsImages',
            'propagationMethod' => PropagationMethod::All,
            'altTranslationMethod' => Compat::isCraft6() ? TranslationMethod::Site : 'site',
            // On Craft 6 it's the volume that says whether its files have URLs, not the filesystem.
            ...(Compat::isCraft6() ? ['hasUrls' => true] : []),
        ]);
        $volume->setFsHandle('qsImages');
        $volume->setFieldLayout(self::imageLayout());
        self::check(Craft::$app->getVolumes()->saveVolume($volume), $volume);
    }

    /**
     * A layout for images whose alternative text can be typed.
     */
    public static function imageLayout(): FieldLayout
    {
        $layout = new FieldLayout(['type' => (new ReflectionClass(Asset::class))->getName()]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements([self::craft(AssetTitleField::class), self::craft(AltField::class)]);
        $layout->setTabs([$tab]);

        return $layout;
    }

    /**
     * One of Craft's own fields or layout elements, of the class a site on this version has: Craft 6 moved them,
     * and turns the old ones into the new when it upgrades a site.
     *
     * @param class-string $class The class on Craft 5
     * @param array<string, mixed> $config
     */
    public static function craft(string $class, array $config = []): mixed
    {
        if (Compat::isCraft6()) {
            $class = strtr($class, ['craft\\fieldlayoutelements\\assets\\' => 'CraftCms\\Cms\\FieldLayout\\LayoutElements\\Assets\\', 'craft\\fieldlayoutelements\\entries\\' => 'CraftCms\\Cms\\FieldLayout\\LayoutElements\\Entries\\', 'craft\\fields\\' => 'CraftCms\\Cms\\Field\\']);
        }

        return new $class($config);
    }

    private static function fields(): void
    {
        $volumeUid = Craft::$app->getVolumes()->getVolumeByHandle('qsImages')->uid;
        $save = static function(mixed $field): void {
            self::check(Craft::$app->getFields()->saveField($field), $field);
        };
        $translatable = ['translationMethod' => 'site', 'searchable' => true];
        $save(self::craft(PlainText::class, ['name' => 'Summary', 'handle' => 'qsSummary'] + $translatable));
        $save(self::craft(PlainText::class, ['name' => 'Body', 'handle' => 'qsBody', 'multiline' => true, 'initialRows' => 6] + $translatable));
        $save(self::craft(PlainText::class, ['name' => 'Date and place', 'handle' => 'qsPlace'] + $translatable));
        $save(self::craft(AssetsField::class, ['name' => 'Image', 'handle' => 'qsImage', 'maxRelations' => 1, 'restrictFiles' => true, 'allowedKinds' => ['image'], 'sources' => ["volume:$volumeUid"], 'defaultUploadLocationSource' => "volume:$volumeUid"]));

        $save(new SeoField(['name' => 'SEO', 'handle' => 'qsSeo']));

        self::entryType('qsText', 'Text', ['qsBody'], hasTitle: false);
        self::entryType('qsPicture', 'Picture', ['qsImage'], hasTitle: false);
        self::entryType('qsChapter', 'Chapter', ['qsSummary', 'qsBody', 'qsSeo']);

        $matrix = static function(array $config, array $types, array $siteSettings = []): mixed {
            $field = self::craft(Matrix::class, $config + ['propagationMethod' => 'all', 'siteSettings' => $siteSettings]);
            $field->setEntryTypes(array_map(static fn(string $handle) => Craft::$app->getEntries()->getEntryTypeByHandle($handle), $types));

            return $field;
        };
        // Nested entries that are parts of their owner's page.
        $save($matrix(['name' => 'Blocks', 'handle' => 'qsBlocks'], ['qsText', 'qsPicture']));
        // Nested entries with pages of their own.
        $urls = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $urls[$site->uid] = ['uriFormat' => '{owner.uri}/{slug}', 'template' => 'qs/entry'];
        }
        $save($matrix(['name' => 'Chapters', 'handle' => 'qsChapters'], ['qsChapter'], $urls));
    }

    private static function sections(): void
    {
        $page = ['qsSummary', 'qsBody', 'qsImage', 'qsBlocks', 'qsChapters', 'qsSeo'];
        self::section('qsHome', 'Home', 'single', '__home__', ['qsHomePage' => ['Home page', ['qsSummary', 'qsBody', 'qsSeo']]]);
        self::section('qsNewsIndex', 'News index', 'single', 'news', ['qsListing' => ['Listing page', ['qsSummary', 'qsSeo']]]);
        self::section('qsPages', 'Pages', 'structure', '{parent.uri}/{slug}', ['qsPage' => ['Page', $page]]);
        self::section('qsNews', 'News', 'channel', 'news/{slug}', [
            'qsArticle' => ['Article', $page],
            'qsEvent' => ['Event', ['qsSummary', 'qsBody', 'qsPlace', 'qsImage', 'qsSeo']],
        ]);
    }

    /**
     * @param string[] $fields
     */
    private static function entryType(string $handle, string $name, array $fields, bool $hasTitle = true): EntryType
    {
        $layout = new FieldLayout(['type' => Entry::class]);
        $elements = $hasTitle ? [self::craft(EntryTitleField::class)] : [];
        foreach ($fields as $field) {
            $elements[] = new CustomField(self::field($field));
        }
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements($elements);
        $layout->setTabs([$tab]);

        $type = new EntryType(['name' => $name, 'handle' => $handle, 'hasTitleField' => $hasTitle, 'titleFormat' => $hasTitle ? null : $name]);
        $type->setFieldLayout($layout);
        self::check(Craft::$app->getEntries()->saveEntryType($type), $type);

        return $type;
    }

    /**
     * @param array<string, array{string, string[]}> $entryTypes
     */
    public static function section(string $handle, string $name, string $type, string $uriFormat, array $entryTypes): void
    {
        $types = [];
        foreach ($entryTypes as $typeHandle => [$typeName, $fields]) {
            $types[] = self::entryType($typeHandle, $typeName, $fields);
        }
        $siteSettings = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteSettings[$site->id] = new Section_SiteSettings([
                'siteId' => $site->id,
                'hasUrls' => true,
                'uriFormat' => $uriFormat,
                'template' => 'qs/entry',
                'enabledByDefault' => true,
            ]);
        }
        $section = new Section(['name' => $name, 'handle' => $handle, 'type' => $type, 'propagationMethod' => 'all']);
        $section->setSiteSettings($siteSettings);
        $section->setEntryTypes($types);
        self::check(Craft::$app->getEntries()->saveSection($section), $section);
    }

    private static function categories(): void
    {
        $siteSettings = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteSettings[$site->id] = new CategoryGroup_SiteSettings(['siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => 'topics/{slug}', 'template' => 'qs/entry']);
        }
        $group = new CategoryGroup(['name' => 'Topics', 'handle' => 'qsTopics']);
        $group->setSiteSettings($siteSettings);
        $layout = new FieldLayout(['type' => Category::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements([new TitleField(), new CustomField(self::field('qsSummary')), new CustomField(self::field('qsSeo'))]);
        $layout->setTabs([$tab]);
        $group->setFieldLayout($layout);
        self::check(Craft::$app->getCategories()->saveGroup($group), $group);
        self::save(new Category(['groupId' => $group->id, 'title' => 'News']));
    }

    private static function content(): void
    {
        $image = self::image('team.png', 1200, 800, 'Four people around a table with a laptop', 'Vier Personen an einem Tisch mit einem Laptop');
        $wide = self::image('launch.png', 1600, 900, 'A red bicycle in front of a shop window', 'Ein rotes Fahrrad vor einem Schaufenster');

        $home = self::entryIn('qsHome');
        $home->title = 'Northwind Cycles';
        $home->setFieldValues(['qsSummary' => 'Bicycles, repairs and rentals in the old town.', 'qsBody' => self::text('bicycles')]);
        self::save($home);
        self::translate($home, 'Northwind Fahrräder', ['qsSummary' => 'Fahrräder, Reparaturen und Verleih in der Altstadt.']);

        $listing = self::entryIn('qsNewsIndex');
        $listing->title = 'News';
        $listing->setFieldValues(['qsSummary' => 'What is new at the shop.']);
        self::save($listing);

        $about = self::newEntry('qsPages', 'qsPage', 'About us', 'about', [
            'qsSummary' => 'Who we are and how the shop started.',
            'qsBody' => self::text('the shop'),
            'qsImage' => [$image->id],
            'qsBlocks' => [
                'entries' => [
                    'new1' => ['type' => 'qsText', 'fields' => ['qsBody' => 'We opened in 1998 with one workbench and a kettle.']],
                    'new2' => ['type' => 'qsPicture', 'fields' => ['qsImage' => [$image->id]]],
                ],
                'sortOrder' => ['new1', 'new2'],
            ],
            'qsChapters' => [
                'entries' => [
                    'new1' => ['type' => 'qsChapter', 'title' => 'Getting started', 'slug' => 'getting-started', 'fields' => ['qsSummary' => 'Choose a frame that fits.', 'qsBody' => self::text('frames')]],
                    'new2' => ['type' => 'qsChapter', 'title' => 'Going further', 'slug' => 'going-further', 'fields' => ['qsSummary' => 'Plan a longer ride.', 'qsBody' => self::text('longer rides')]],
                ],
                'sortOrder' => ['new1', 'new2'],
            ],
        ]);
        self::translate($about, 'Über uns', ['qsSummary' => 'Wer wir sind und wie der Laden begann.'], 'ueber-uns');
        $team = self::newEntry('qsPages', 'qsPage', 'Team', 'team', ['qsSummary' => 'The people in the workshop.', 'qsImage' => [$image->id]], $about);
        self::translate($team, 'Mannschaft', ['qsSummary' => 'Die Menschen in der Werkstatt.'], 'mannschaft');
        // No summary: its description has to come from the text.
        self::newEntry('qsPages', 'qsPage', 'History', 'history', ['qsBody' => self::text('our history')], $about);

        $launch = self::newEntry('qsNews', 'qsArticle', 'Spring launch', 'spring-launch', [
            'qsSummary' => 'Six new city bikes are in the shop.',
            'qsBody' => self::text('city bikes'),
            'qsImage' => [$wide->id],
        ]);
        self::translate($launch, 'Start in den Frühling', ['qsSummary' => 'Sechs neue Stadträder sind im Laden.'], 'fruehling');
        self::newEntry('qsNews', 'qsEvent', 'Open day', 'open-day', [
            'qsSummary' => 'Try any bike for free.',
            'qsBody' => self::text('the open day'),
            'qsPlace' => 'Market Square 4',
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $attributes
     */
    public static function newEntry(string $section, string $type, string $title, string $slug, array $values = [], ?Entry $parent = null, array $attributes = []): Entry
    {
        $entry = new Entry();
        $entry->sectionId = Craft::$app->getEntries()->getSectionByHandle($section)->id;
        $entry->setTypeId(Craft::$app->getEntries()->getEntryTypeByHandle($type)->id);
        $entry->setAuthorId(1);
        $entry->title = $title;
        $entry->slug = $slug;
        $entry->postDate = new DateTime('2026-03-02 09:00:00');
        if ($parent !== null) {
            $entry->setParentId($parent->id);
        }
        $entry->setFieldValues($values);
        Craft::configure($entry, $attributes);
        self::save($entry);

        return $entry;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function translate(Entry $entry, string $title, array $values, ?string $slug = null): void
    {
        $german = Entry::find()->id($entry->id)->siteId(self::siteId(self::SITE_DE))->status(null)->one();
        $german->title = $title;
        if ($slug !== null) {
            $german->slug = $slug;
        }
        $german->setFieldValues($values);
        self::save($german);
    }

    private static function entryIn(string $section): Entry
    {
        return Entry::find()->section($section)->status(null)->one() ?? throw new RuntimeException("No entry in $section.");
    }

    private static function image(string $filename, int $width, int $height, string $alt, string $germanAlt): Asset
    {
        $path = Craft::$app->getPath()->getTempPath() . '/' . uniqid('qs') . '.png';
        $canvas = imagecreatetruecolor($width, $height);
        imagefilledrectangle($canvas, 0, 0, $width, $height, imagecolorallocate($canvas, 62, 210, 167));
        imagefilledellipse($canvas, intdiv($width, 2), intdiv($height, 2), intdiv($height, 2), intdiv($height, 2), imagecolorallocate($canvas, 24, 27, 49));
        imagepng($canvas, $path);
        $asset = self::upload($filename, $path, $alt);

        $german = Asset::find()->id($asset->id)->siteId(self::siteId(self::SITE_DE))->one();
        if ($german !== null) {
            $german->alt = $germanAlt;
            self::save($german, false);
        }

        return $asset;
    }

    public static function file(string $filename, string $content): Asset
    {
        $path = Craft::$app->getPath()->getTempPath() . '/' . uniqid('qs') . '.' . pathinfo($filename, PATHINFO_EXTENSION);
        file_put_contents($path, $content);

        return self::upload($filename, $path);
    }

    private static function upload(string $filename, string $path, ?string $alt = null): Asset
    {
        $folder = Craft::$app->getAssets()->getRootFolderByVolumeId(Craft::$app->getVolumes()->getVolumeByHandle('qsImages')->id);
        $asset = new Asset();
        $asset->tempFilePath = $path;
        $asset->setFilename($filename);
        $asset->newFolderId = $folder->id;
        $asset->setVolumeId($folder->volumeId);
        $asset->avoidFilenameConflicts = true;
        $asset->title = pathinfo($filename, PATHINFO_FILENAME);
        $asset->alt = $alt;
        self::save($asset);

        return $asset;
    }

    public static function text(string $subject): string
    {
        return "This page is about $subject. We keep the text short and plain, so it is easy to read.\n\n"
            . "People ask us about $subject every week. The answers below come from the workshop, and we update them when something changes.\n\n"
            . 'If you still have a question, call us or come by. The shop is open from Tuesday to Saturday.';
    }

    public static function check(bool $saved, object $model): void
    {
        if (!$saved) {
            throw new RuntimeException($model::class . ' could not be saved: ' . json_encode(Compat::errors($model)));
        }
    }
}

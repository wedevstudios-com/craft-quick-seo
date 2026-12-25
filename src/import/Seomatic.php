<?php

namespace wedevstudios\quickseo\import;

use Craft;
use craft\base\ElementInterface;
use craft\commerce\elements\Product;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\models\Site;
use Throwable;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\StoredSettings;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Defaults;

/**
 * Brings over what SEOmatic knows: whose site it is, what applies to each kind of pages, and what editors said about
 * single pages. It reads SEOmatic's tables, so SEOmatic doesn't have to be on, and changes nothing in them.
 *
 * @phpstan-type Bundle array{kind: string, sourceId: int, typeId: ?int, name: string, siteId: int, vars: array<string, mixed>, settings: array<string, mixed>, sitemap: array<string, mixed>, siteVars: array<string, mixed>, files: array<string, mixed>}
 * @phpstan-type Place array{scope: string, uid: string, label: string, sectionId: ?int, handles: string[]}
 */
final class Seomatic extends Importer
{
    public const IDENTITY = 'identity';
    public const DEFAULTS = 'defaults';
    public const FILES = 'files';
    public const ADDRESSES = 'addresses';
    public const PAGES = 'pages';

    private const FIELD = 'nystudio107\seomatic\fields\SeoSettings';
    private const EVERYWHERE = '__GLOBAL_BUNDLE__';
    private const CHUNK = 50;

    /** Values its field has whether or not editors see them. */
    private const ALWAYS = ['twitterTitle', 'twitterDescription', 'twitterImage', 'ogTitle', 'ogDescription', 'ogImage'];

    /** @var array<string, Bundle>|null By kind, source, entry type and site */
    private ?array $bundles = null;

    /** @var array<int, array{uid: string, enabled: string[]}>|null By layout */
    private ?array $layouts = null;

    public static function label(): string
    {
        return 'SEOmatic';
    }

    public static function isThere(): bool
    {
        return self::hasTable('seomatic_metabundles') && (new Query())->from('{{%seomatic_metabundles}}')->exists();
    }

    public static function parts(): array
    {
        return [
            self::IDENTITY => Craft::t('quick-seo', 'Site identities'),
            self::DEFAULTS => Craft::t('quick-seo', 'Defaults for sections and groups'),
            self::FILES => Craft::t('quick-seo', 'robots.txt and other files'),
            self::ADDRESSES => Craft::t('quick-seo', 'More addresses for the sitemap'),
            self::PAGES => Craft::t('quick-seo', 'Pages with values of their own'),
        ];
    }

    public function step(string $part, int $cursor): ?int
    {
        match ($part) {
            self::IDENTITY => $this->identities(),
            self::DEFAULTS => $this->defaults(),
            self::FILES => $this->files(),
            self::ADDRESSES => $this->addresses(),
            default => null,
        };

        return $part === self::PAGES ? $this->pages($cursor) : null;
    }

    /**
     * The entry types and groups whose editors have SEOmatic's field but not this plugin's, by the keys that
     * {@see \wedevstudios\quickseo\services\FieldSetup} knows them by.
     *
     * @return array<string, string> Labels by key
     */
    public static function placesWithoutField(): array
    {
        $layouts = (new self())->layouts();
        $places = [];
        foreach (Plugin::getInstance()->getFieldSetup()->places() as $key => $place) {
            if (!$place['hasField'] && isset($layouts[$place['layoutId']])) {
                $places[$key] = $place['label'];
            }
        }

        return $places;
    }

    private function identities(): void
    {
        $identities = Plugin::getInstance()->getIdentities();
        foreach ($this->everywhere() as [$site, $bundle]) {
            $source = $this->site($bundle);
            $values = $source->identity();
            foreach (['logo', 'socialImage'] as $name) {
                if (isset($values[$name]) && Craft::$app->getAssets()->getAssetById($values[$name], $site->id) === null) {
                    unset($values[$name]);
                }
            }
            $current = $identities->get($site->id)->toArray();
            if (array_keys($current) === ['type']) {
                // Nobody has said anything yet.
                $current = [];
            }
            foreach (['values', 'current'] as $list) {
                // Each service's code is a value of its own.
                foreach ($$list['verification'] ?? [] as $service => $code) {
                    $$list["verification.$service"] = $code;
                }
                unset($$list['verification']);
            }
            $outcomes = $this->compare($values, $current);
            $this->report->count(self::IDENTITY, Report::of($outcomes) ?? Report::SAME);
            $this->notes(self::IDENTITY, array_fill_keys($source->problems, ''), $site->getName());
            $this->noteKept(self::IDENTITY, $outcomes, $site->getName());
            $changes = self::changes($values, $outcomes);
            if ($changes === [] || $this->isDryRun) {
                continue;
            }
            $merged = $changes + $current;
            foreach (SiteIdentity::VERIFICATION as $service) {
                if (isset($merged["verification.$service"])) {
                    $merged['verification'][$service] = $merged["verification.$service"];
                }
            }
            $identities->save($site->id, SiteIdentity::from($merged));
        }
    }

    private function defaults(): void
    {
        $sites = Craft::$app->getSites();
        $everywhere = [];
        $found = [];
        foreach ($this->everywhere() as [$site, $bundle]) {
            $everywhere[$site->id] = $this->siteDefaults($bundle);
            $found['site'][$site->id] = ['place' => null, 'values' => array_filter($everywhere[$site->id], static fn(mixed $value, string $name): bool => $value !== DefaultValues::BUILT_IN[$name], ARRAY_FILTER_USE_BOTH), 'problems' => []];
        }
        foreach ($this->bundles() as $bundle) {
            $site = $sites->getSiteById($bundle['siteId'], true);
            if ($bundle['kind'] === self::EVERYWHERE || $site === null) {
                continue;
            }
            $place = $this->place($bundle);
            if ($place === null) {
                $this->report->count(self::DEFAULTS, Report::LEFT);
                $this->report->note(self::DEFAULTS, Craft::t('quick-seo', 'This doesn’t exist any more, or Quick SEO doesn’t know this kind of pages.'), $bundle['name']);
                continue;
            }
            $found["$place[scope] $place[uid]"][$site->id] = $this->placeDefaults($bundle, $place, $site, $everywhere[$site->id] ?? []) + ['place' => $place];
        }
        foreach ($found as $bySite) {
            $this->saveDefaults($bySite);
        }
    }

    /**
     * What SEOmatic does on every page of a site.
     *
     * @param Bundle $bundle
     * @return array<string, mixed> With the plugin's own defaults where it's the same
     */
    private function siteDefaults(array $bundle): array
    {
        $texts = $this->texts($bundle['vars'], $bundle['settings'], []);
        $separator = Craft::$app->getProjectConfig()->get('plugins.seomatic.settings.separatorChar');

        return [
            'title' => SeomaticTexts::withSiteName('{title}', (string)($bundle['vars']['siteNamePosition'] ?? '')),
            'separator' => is_string($separator) && trim($separator) !== '' ? trim($separator) : '|',
            'xCard' => ($bundle['vars']['twitterCard'] ?? '') === 'summary' ? 'summary' : 'summary_large_image',
        ] + $texts->robots() + array_intersect_key(DefaultValues::BUILT_IN, array_flip(['noindex', 'nofollow', 'noimageindex', 'nosnippet']));
    }

    /**
     * What SEOmatic does for a kind of pages, without what applies on the whole site anyway.
     *
     * @param Bundle $bundle
     * @param Place $place
     * @param array<string, mixed> $everywhere
     * @return array{values: array<string, mixed>, problems: array<string, string>}
     */
    private function placeDefaults(array $bundle, array $place, Site $site, array $everywhere): array
    {
        ['vars' => $vars, 'settings' => $settings, 'sitemap' => $sitemap] = $bundle;
        $texts = $this->texts($vars, $settings, $place['handles']);
        $title = $texts->text('seoTitle') ?? ($texts->problems === [] ? '{title}' : null);
        $image = $texts->image();
        $values = [
            'title' => $title !== null ? SeomaticTexts::withSiteName($title, $this->position($site->id, $vars)) : null,
            'description' => $texts->text('seoDescription'),
            'socialImage' => is_string($image) ? $image : null,
            'xCard' => in_array($vars['twitterCard'] ?? '', DefaultValues::XCARDS, true) ? $vars['twitterCard'] : null,
            'sitemap' => ($sitemap['sitemapUrls'] ?? true) ? null : false,
            'news' => ($sitemap['newsSitemap'] ?? false) ? true : null,
            'schemaType' => $texts->schemaType(),
        ] + $texts->social($this->position($site->id, $vars, 'ogSiteNamePosition'), '{title}') + $texts->robots();
        if (is_int($image)) {
            $this->placeImage($image, $place, $site, $texts);
        }
        $values = array_filter($values, static fn(mixed $value, string $name): bool => $value !== null && $value !== ($everywhere[$name] ?? DefaultValues::BUILT_IN[$name] ?? null), ARRAY_FILTER_USE_BOTH);

        return ['values' => DefaultValues::sanitize($values), 'problems' => $texts->problems];
    }

    /**
     * One image for a whole kind of pages: a single has a page to put it on, others don't.
     *
     * @param Place $place
     */
    private function placeImage(int $image, array $place, Site $site, SeomaticTexts $texts): void
    {
        $section = $place['sectionId'] !== null ? Craft::$app->getEntries()->getSectionById($place['sectionId']) : null;
        $entry = $section !== null && Compat::isSingle($section) ? Entry::find()->sectionId($section->id)->siteId($site->id)->status(null)->one() : null;
        if ($entry === null || SeoField::of($entry) === null) {
            $texts->addProblem(Craft::t('quick-seo', 'All its pages share one social image. Choose an image field for them, or use the one of the site’s identity.'));

            return;
        }
        if (Craft::$app->getAssets()->getAssetById($image, $site->id) !== null) {
            $this->savePage($entry, ['socialImage' => $image]);
        }
    }

    /**
     * Saves what one place has in each site. What's the same in all of them is saved once, for all.
     *
     * @param array<int, array{place: Place|null, values: array<string, mixed>, problems: array<string, string>}> $bySite
     */
    private function saveDefaults(array $bySite): void
    {
        $defaults = Plugin::getInstance()->getDefaults();
        $place = reset($bySite)['place'];
        $scope = $place['scope'] ?? 'site';
        $uid = $place['uid'] ?? null;
        $shared = $defaults->get($scope, $uid);
        $own = $changes = [];
        foreach ($bySite as $siteId => ['values' => $values, 'problems' => $problems]) {
            $site = Craft::$app->getSites()->getSiteById($siteId, true);
            $own[$siteId] = $defaults->get($scope, $uid, $site->uid);
            $outcomes = $this->compare($values, $own[$siteId] + $shared);
            $changes[$siteId] = self::changes($values, $outcomes);
            $outcome = Report::of($outcomes) ?? ($problems !== [] ? Report::LEFT : Report::SAME);
            if ($changes[$siteId] !== [] && !self::allowsChanges()) {
                $outcome = Report::LEFT;
                $this->report->note(self::DEFAULTS, self::locked());
            }
            $label = ($place !== null ? "$place[label] – " : '') . $site->getName();
            $this->noteKept(self::DEFAULTS, $outcomes, $label, $place !== null);
            if ($place !== null) {
                $this->report->count(self::DEFAULTS, $outcome);
                $this->notes(self::DEFAULTS, $problems, $label);
            }
        }
        if ($this->isDryRun || !self::allowsChanges() || array_filter($changes) === []) {
            return;
        }
        $everySite = array_filter(reset($changes), static fn(mixed $value, string $name): bool => array_filter($changes, static fn(array $values): bool => ($values[$name] ?? null) !== $value) === [], ARRAY_FILTER_USE_BOTH);
        if ($everySite !== []) {
            $defaults->save($scope, $uid, null, $everySite + $shared);
        }
        foreach ($changes as $siteId => $values) {
            $values = array_diff_key($values, $everySite) + array_diff_key($own[$siteId], $everySite);
            if ($values !== $own[$siteId]) {
                $defaults->save($scope, $uid, Craft::$app->getSites()->getSiteById($siteId, true)->uid, $values);
            }
        }
    }

    private function files(): void
    {
        $defaults = Plugin::getInstance()->getDefaults();
        foreach ($this->everywhere() as [$site, $bundle]) {
            foreach ($this->site($bundle)->files() as $name => $text) {
                if ($text === '') {
                    $this->report->count(self::FILES, Report::SAME);
                    continue;
                }
                $label = ['robotsTxt' => 'robots.txt', 'adsTxt' => 'ads.txt', 'securityTxt' => 'security.txt'][$name] . " – {$site->getName()}";
                $problem = $text === null
                    ? Craft::t('quick-seo', 'The file is made by Twig code. Copy the lines you need by hand.')
                    : Plugin::getInstance()->getRootFiles()->problems([$name => $text])[$name] ?? (self::allowsChanges() ? null : self::locked());
                if ($problem !== null) {
                    $this->report->count(self::FILES, Report::LEFT);
                    $this->report->note(self::FILES, $problem, $label);
                    continue;
                }
                $values = DefaultValues::sanitize([$name => $text], true);
                $own = $defaults->get('site', null, $site->uid);
                $outcomes = $this->compare($values, $own + $defaults->get('site'));
                $this->report->count(self::FILES, Report::of($outcomes) ?? Report::SAME);
                $changes = self::changes($values, $outcomes);
                if ($changes !== [] && !$this->isDryRun) {
                    $defaults->save('site', null, $site->uid, $changes + $own);
                }
            }
        }
    }

    private function addresses(): void
    {
        $pages = StoredSettings::get()->sitemapPages;
        $new = [];
        foreach ($this->everywhere() as [$site, $bundle]) {
            foreach ($this->site($bundle)->addresses() as $url) {
                $address = Addresses::typed($url, $site);
                if ($address === null) {
                    $this->report->count(self::ADDRESSES, Report::LEFT);
                    $this->report->note(self::ADDRESSES, Craft::t('quick-seo', 'This address is on another website, whose sitemap it belongs in.'), $url);
                    continue;
                }
                $page = ['site' => (string)$address['site']->handle, 'path' => ltrim($address['path'], '/')];
                $isThere = array_filter([...$pages, ...$new], static fn(array $other): bool => trim($other['path'], '/') === $page['path'] && in_array($other['site'], [$page['site'], ''], true)) !== [];
                $isLocked = !$isThere && !self::allowsChanges();
                $this->report->count(self::ADDRESSES, $isThere ? Report::SAME : ($isLocked ? Report::LEFT : Report::NEW));
                if ($isLocked) {
                    $this->report->note(self::ADDRESSES, self::locked());
                } elseif (!$isThere) {
                    $new[] = $page;
                }
            }
        }
        if ($new !== [] && !$this->isDryRun) {
            StoredSettings::save(['sitemapPages' => [...$pages, ...$new]]);
        }
    }

    /**
     * What editors said about single pages, some at a time.
     */
    private function pages(int $after): ?int
    {
        $layouts = $this->layouts();
        $rows = $layouts === [] ? [] : (new Query())
            ->select(['es.id', 'es.elementId', 'es.siteId', 'es.content', 'e.fieldLayoutId', 'e.type'])
            ->from(['es' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where(['e.fieldLayoutId' => array_keys($layouts), 'e.draftId' => null, 'e.revisionId' => null, 'e.dateDeleted' => null])
            ->andWhere(['>', 'es.id', $after])
            ->orderBy(['es.id' => SORT_ASC])
            ->limit(self::CHUNK)
            ->all();
        $changed = [];
        foreach ($rows as $row) {
            ['uid' => $uid, 'enabled' => $enabled] = $layouts[(int)$row['fieldLayoutId']];
            $content = is_string($row['content']) ? Json::decodeIfJson($row['content']) : $row['content'];
            $stored = is_array($content) ? $content[$uid] ?? null : null;
            $stored = is_string($stored) ? Json::decodeIfJson($stored) : $stored;
            if (!is_array($stored)) {
                continue;
            }
            $element = Craft::$app->getElements()->getElementById((int)$row['elementId'], null, (int)$row['siteId']);
            if ($element === null) {
                continue;
            }
            $outcome = $this->page($element, $stored, $enabled);
            if ($outcome === null) {
                continue;
            }
            $this->report->count(self::PAGES, $outcome);
            if (in_array($outcome, [Report::NEW, Report::REPLACED], true)) {
                $changed[$element::class][] = (int)$element->id;
            }
        }
        if (!$this->isDryRun) {
            foreach ($changed as $type => $ids) {
                Plugin::getInstance()->getPageIndex()->update($type, array_values(array_unique($ids)));
            }
        }

        return count($rows) === self::CHUNK ? (int)end($rows)['id'] : null;
    }

    /**
     * @param array<string, mixed> $stored
     * @param string[] $enabled What the field leaves for editors to change
     * @return string|null The outcome; null when the page has no values of its own
     */
    private function page(ElementInterface $element, array $stored, array $enabled): ?string
    {
        // SEOmatic ignores what its field hides, and what editors set to be inherited.
        $visible = static function(mixed $values) use ($enabled): array {
            $values = is_array($values) ? $values : [];

            return array_diff_key(array_intersect_key($values, array_flip([...$enabled, ...self::ALWAYS])), (array)($values['inherited'] ?? []));
        };
        $vars = $visible($stored['metaGlobalVars'] ?? null);
        $sitemap = $visible($stored['metaSitemapVars'] ?? null);
        $settings = is_array($stored['metaBundleSettings'] ?? null) ? $stored['metaBundleSettings'] : [];
        foreach (['seoImage', 'ogImage', 'twitterImage'] as $name) {
            if (!isset($vars[$name])) {
                unset($settings["{$name}Ids"], $settings["{$name}Source"]);
            }
        }
        if (!isset($vars['mainEntityOfPage'])) {
            unset($settings['siteType'], $settings['siteSubType'], $settings['siteSpecificType']);
        }
        $siteId = (int)$element->siteId;
        $bundle = $this->bundleOf($element);
        $kind = $bundle['vars'] ?? [];
        $handles = $this->handlesOf($element);
        $texts = $this->texts($vars, $settings, $handles);
        $title = $texts->text('seoTitle');
        $title = $title !== null ? SeomaticTexts::withSiteName($title, $this->position($siteId, $vars, 'siteNamePosition', $kind)) : null;
        $social = $texts->social($this->position($siteId, $vars, 'ogSiteNamePosition', $kind), $title);
        $ofKind = $this->texts($kind, $bundle['settings'] ?? [], $handles);
        if ($ofKind->ownSocialTitle() !== null && $texts->ownSocialTitle() === null && !isset($vars['ogTitle'])) {
            // The title for social media that all pages of its kind have.
            unset($social['socialTitle']);
        } elseif ($title !== null && !isset($social['socialTitle']) && isset($ofKind->social($this->position($siteId, $kind, 'ogSiteNamePosition'), '{title}')['socialTitle'])) {
            // It would get the one of its kind instead of its own.
            $social['socialTitle'] = $title;
        }
        $image = $texts->image();
        if (is_string($image)) {
            $image = $this->imageIn($element, substr($image, 6));
        }
        $canonical = is_scalar($vars['canonicalUrl'] ?? null) ? trim((string)$vars['canonicalUrl']) : '';
        if (TwigTexts::hasCode($canonical)) {
            if (!preg_match('/^\{+\s*((entry|category|product)\.)?url\s*\}+$/', $canonical)) {
                $texts->addProblem(Craft::t('quick-seo', 'The canonical URL is made by Twig code. Enter it again on the page.'), $canonical);
            }
            $canonical = '';
        }
        $values = [
            'title' => $title,
            'description' => $texts->text('seoDescription'),
            'keywords' => is_string($vars['seoKeywords'] ?? null) && !TwigTexts::hasCode($vars['seoKeywords']) ? $vars['seoKeywords'] : null,
            'socialImage' => $image,
            'canonical' => $canonical !== '' && $canonical !== $element->getUrl() ? $canonical : null,
            'sitemap' => in_array($sitemap['sitemapUrls'] ?? null, [false, 0, '0'], true) ? false : null,
            'schemaType' => $texts->schemaType(),
        ] + $social + $texts->robots();
        $values = SeoValue::from($values)->toArray();
        $problems = Plugin::getInstance()->getPages()->problems(SeoValue::from($values));
        $this->notes(self::PAGES, $texts->problems + array_fill_keys(array_values($problems), ''), $this->labelOf($element));
        $values = array_diff_key($values, $problems);
        if ($values === []) {
            return $texts->problems !== [] || $problems !== [] ? Report::LEFT : null;
        }
        if (SeoField::of($element) === null) {
            $this->report->note(self::PAGES, Craft::t('quick-seo', 'These pages have no Quick SEO field yet. Add it, then import again.'), self::kindOf($element));

            return Report::LEFT;
        }

        return $this->savePage($element, $values);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function savePage(ElementInterface $element, array $values): string
    {
        $field = SeoField::of($element);
        $current = SeoField::valueOf($element)->toArray();
        $outcomes = $this->compare($values, $current);
        $changes = self::changes($values, $outcomes);
        $outcome = (string)Report::of($outcomes);
        $this->noteKept(self::PAGES, $outcomes, $this->labelOf($element));
        if ($this->isDryRun || $changes === []) {
            return $outcome;
        }
        $element->setFieldValue($field->handle, SeoValue::from($changes + $current));
        // As when Craft saves pages again by itself: no new revision, and it doesn't count as a change of the page.
        $element->resaving = true;
        try {
            if (Craft::$app->getElements()->saveElement($element, false, false, false)) {
                return $outcome;
            }
        } catch (Throwable $exception) {
            Craft::error("The SEO values of element $element->id couldn't be saved: $exception", 'quick-seo');
        }
        $this->report->note(self::PAGES, Craft::t('quick-seo', 'This page couldn’t be saved.'), $element->getUiLabel());

        return Report::LEFT;
    }

    /**
     * Where the site's name goes. A page can say it, else its kind does, else the site.
     *
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $kind
     */
    private function position(int $siteId, array $vars, string $name = 'siteNamePosition', array $kind = []): string
    {
        $everywhere = $this->bundles()[self::key(self::EVERYWHERE, 0, null, $siteId)]['vars'] ?? [];
        foreach ([$vars, $kind, $everywhere] as $values) {
            if (in_array($values[$name] ?? null, ['before', 'after', 'none'], true)) {
                return $values[$name];
            }
        }

        return 'none';
    }

    /**
     * The first image in one of a page's fields.
     */
    private function imageIn(ElementInterface $element, string $handle): ?int
    {
        $value = $element->getFieldLayout()?->getFieldByHandle($handle) !== null ? $element->getFieldValue($handle) : null;
        $asset = is_object($value) && method_exists($value, 'one') ? $value->one() : null;

        return is_object($asset) && isset($asset->id) ? (int)$asset->id : null;
    }

    /**
     * SEOmatic's settings for the kind of pages an element belongs to.
     *
     * @return Bundle|null
     */
    private function bundleOf(ElementInterface $element): ?array
    {
        foreach (Defaults::scopesOf($element) as [$scope]) {
            $key = match (true) {
                $element instanceof Entry && $element->getSection() !== null => $scope === 'entryType'
                    ? self::key('section', (int)$element->getSection()->id, (int)$element->getType()->id, (int)$element->siteId)
                    : self::key('section', (int)$element->getSection()->id, null, (int)$element->siteId),
                $element instanceof Category => self::key('categorygroup', (int)$element->groupId, null, (int)$element->siteId),
                $element instanceof Product => self::key('product', (int)$element->typeId, null, (int)$element->siteId),
                default => '',
            };
            if (isset($this->bundles()[$key])) {
                return $this->bundles()[$key];
            }
        }

        return null;
    }

    /**
     * What a set of SEOmatic's settings is for in this site.
     *
     * @param Bundle $bundle
     * @return Place|null
     */
    private function place(array $bundle): ?array
    {
        $handlesIn = static fn(array $owners): array => array_values(array_unique(array_merge([], ...array_map(static fn(object $owner): array => array_column($owner->getFieldLayout()?->getCustomFields() ?? [], 'handle'), $owners))));
        if ($bundle['kind'] === 'section') {
            $section = Craft::$app->getEntries()->getSectionById($bundle['sourceId']);
            $types = $section?->getEntryTypes() ?? [];
            if ($bundle['typeId'] !== null) {
                $types = array_values(array_filter($types, static fn(object $type): bool => (int)$type->id === $bundle['typeId']));
            }
            if ($section === null || $types === []) {
                return null;
            }
            $isType = $bundle['typeId'] !== null;
            $name = Craft::t('site', $section->name);

            return [
                'scope' => $isType ? 'entryType' : 'section',
                'uid' => (string)($isType ? $types[0]->uid : $section->uid),
                'label' => $isType ? "$name, " . Craft::t('site', $types[0]->name) : $name,
                'sectionId' => (int)$section->id,
                'handles' => $handlesIn($types),
            ];
        }
        $source = match ($bundle['kind']) {
            'categorygroup' => Craft::$app->getCategories()->getGroupById($bundle['sourceId']),
            'product' => class_exists(\craft\commerce\Plugin::class) && Craft::$app->getPlugins()->isPluginEnabled('commerce') ? \craft\commerce\Plugin::getInstance()->getProductTypes()->getProductTypeById($bundle['sourceId']) : null,
            default => null,
        };

        return $source === null ? null : [
            'scope' => $bundle['kind'] === 'product' ? 'productType' : 'categoryGroup',
            'uid' => (string)$source->uid,
            'label' => Craft::t('site', $source->name),
            'sectionId' => null,
            'handles' => $handlesIn([$source]),
        ];
    }

    /**
     * SEOmatic's settings for whole sites, for the sites there are.
     *
     * @return array<int, array{Site, Bundle}>
     */
    private function everywhere(): array
    {
        $found = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $bundle = $this->bundles()[self::key(self::EVERYWHERE, 0, null, (int)$site->id)] ?? null;
            if ($bundle !== null) {
                $found[] = [$site, $bundle];
            }
        }

        return $found;
    }

    /**
     * @param Bundle $bundle
     */
    private function site(array $bundle): SeomaticSite
    {
        return new SeomaticSite($bundle['siteVars'], $bundle['vars'], $bundle['settings'], $bundle['files']);
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $settings
     * @param string[] $handles Of the fields the pages have
     */
    private function texts(array $vars, array $settings, array $handles): SeomaticTexts
    {
        return new SeomaticTexts($vars, $settings, static fn(string $handle): bool => in_array($handle, $handles, true));
    }

    /**
     * @return string[]
     */
    private function handlesOf(ElementInterface $element): array
    {
        return array_column($element->getFieldLayout()?->getCustomFields() ?? [], 'handle');
    }

    private function labelOf(ElementInterface $element): string
    {
        return $element->getUiLabel() . (Craft::$app->getIsMultiSite() ? " – {$element->getSite()->getName()}" : '');
    }

    /**
     * @param array<string, string> $messages With the code they're about
     */
    private function notes(string $part, array $messages, string $subject): void
    {
        foreach ($messages as $message => $code) {
            $this->report->note($part, $message, $subject, $code);
        }
    }

    /**
     * Everything SEOmatic has settings for.
     *
     * @return array<string, Bundle>
     */
    private function bundles(): array
    {
        if ($this->bundles !== null) {
            return $this->bundles;
        }
        $this->bundles = [];
        $decode = static function(mixed $json): array {
            $value = is_string($json) ? Json::decodeIfJson($json) : $json;

            return is_array($value) ? $value : [];
        };
        $rows = (new Query())
            ->select(['sourceBundleType', 'sourceId', 'sourceName', 'typeId', 'sourceSiteId', 'metaGlobalVars', 'metaSiteVars', 'metaSitemapVars', 'metaBundleSettings', 'frontendTemplatesContainer'])
            ->from('{{%seomatic_metabundles}}')
            ->orderBy(['id' => SORT_ASC]);
        foreach ($rows->each() as $row) {
            $kind = (string)$row['sourceBundleType'];
            $isEverywhere = $kind === self::EVERYWHERE;
            $typeId = (int)$row['typeId'] ?: null;
            $this->bundles[self::key($kind, $isEverywhere ? 0 : (int)$row['sourceId'], $typeId, (int)$row['sourceSiteId'])] = [
                'kind' => $kind,
                'sourceId' => (int)$row['sourceId'],
                'typeId' => $typeId,
                'name' => (string)$row['sourceName'],
                'siteId' => (int)$row['sourceSiteId'],
                'vars' => $decode($row['metaGlobalVars']),
                'settings' => $decode($row['metaBundleSettings']),
                'sitemap' => $decode($row['metaSitemapVars']),
                'siteVars' => $isEverywhere ? $decode($row['metaSiteVars']) : [],
                'files' => $isEverywhere ? $decode($row['frontendTemplatesContainer']) : [],
            ];
        }

        return $this->bundles;
    }

    /**
     * What the layout belongs to that would need the field.
     */
    private static function kindOf(ElementInterface $element): string
    {
        return match (true) {
            $element instanceof Entry => Craft::t('site', $element->getType()->name),
            $element instanceof Category => Craft::t('site', $element->getGroup()->name),
            $element instanceof Product => Craft::t('site', $element->getType()->name),
            default => $element::displayName(),
        };
    }

    private static function key(string $kind, int $sourceId, ?int $typeId, int $siteId): string
    {
        return "$kind $sourceId $typeId $siteId";
    }

    /**
     * The layouts that have SEOmatic's field, what its values are stored under, and what editors see of it. This reads
     * the database, since the field has no class of its own while SEOmatic is off.
     *
     * @return array<int, array{uid: string, enabled: string[]}>
     */
    private function layouts(): array
    {
        if ($this->layouts !== null) {
            return $this->layouts;
        }
        $this->layouts = $fields = [];
        foreach ((new Query())->select(['uid', 'settings'])->from(CraftTable::FIELDS)->where(['type' => self::FIELD])->all() as $row) {
            $settings = is_string($row['settings']) ? Json::decodeIfJson($row['settings']) : $row['settings'];
            $enabled = [];
            foreach (['general', 'twitter', 'facebook', 'sitemap'] as $tab) {
                $enabled = [...$enabled, ...(array)($settings["{$tab}EnabledFields"] ?? [])];
            }
            $fields[$row['uid']] = array_filter($enabled, is_string(...));
        }
        if ($fields === []) {
            return [];
        }
        foreach ((new Query())->select(['id', 'config'])->from(CraftTable::FIELDLAYOUTS)->where(['dateDeleted' => null])->all() as $row) {
            $config = is_string($row['config']) ? Json::decodeIfJson($row['config']) : $row['config'];
            foreach (is_array($config) ? $config['tabs'] ?? [] : [] as $tab) {
                foreach ($tab['elements'] ?? [] as $element) {
                    if (isset($element['fieldUid'], $element['uid'], $fields[$element['fieldUid']])) {
                        $this->layouts[(int)$row['id']] ??= ['uid' => (string)$element['uid'], 'enabled' => $fields[$element['fieldUid']]];
                    }
                }
            }
        }

        return $this->layouts;
    }

    private static function allowsChanges(): bool
    {
        return (bool)Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    private static function locked(): string
    {
        return Craft::t('quick-seo', 'This is part of the project config, which can’t change in this environment. Import it where administrative changes are allowed, and deploy it from there.');
    }
}

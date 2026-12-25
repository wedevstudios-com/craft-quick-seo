<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use wedevstudios\quickseo\audit\Kinds;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\OtherPlugins;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * How a site is doing, in one sentence, and what to do next.
 */
class Overview extends Component
{
    /** How often a missing address was asked for before the overview mentions it. */
    private const OFTEN = 10;

    /**
     * What to do next, the most important first.
     *
     * @return array<int, array{state: string, title: string, text: string, action: ?string, url: ?string}>
     */
    public function steps(Site $site): array
    {
        $counts = Plugin::getInstance()->getPageIndex()->counts($site->id);
        $steps = [];
        $add = static function(string $state, string $title, string $text, ?string $action = null, ?string $url = null) use (&$steps): void {
            $steps[] = ['state' => $state, 'title' => $title, 'text' => $text, 'action' => $action, 'url' => $url];
        };
        $content = static fn(string $filter): string => UrlHelper::cpUrl('quick-seo/content', ['site' => $site->handle, 'show' => $filter]);

        $check = $this->headCheck($site->id);
        if ($check !== null && $check['error'] !== null) {
            $add('bad', Craft::t('quick-seo', 'The tags don’t reach your pages'), $check['error'], Craft::t('quick-seo', 'Inspect the page'), UrlHelper::cpUrl('quick-seo/audit/inspector', ['url' => $check['url']]));
        }
        if (Indexing::isAllowed()) {
            foreach (['robots' => Craft::t('quick-seo', 'Your robots.txt needs a look'), 'sitemap' => Craft::t('quick-seo', 'Search engines can’t open the sitemap')] as $file => $title) {
                if (isset($check[$file])) {
                    $add('bad', $title, $check[$file], Craft::t('quick-seo', 'Open the settings'), Permissions::can(Permissions::MANAGE_SETTINGS) ? UrlHelper::cpUrl($file === 'robots' ? 'quick-seo/settings/files' : 'quick-seo/settings/sitemaps') : null);
                }
            }
        }
        $this->addAlerts($site, $check, $add);
        foreach (OtherPlugins::withTags() as $handle => $name) {
            $canImport = Permissions::can(Permissions::IMPORT_DATA) && isset(Plugin::getInstance()->getImports()->plugins()[$handle]);
            $add(
                'warn',
                Craft::t('quick-seo', '{plugin} adds tags to your pages too', ['plugin' => $name]),
                $canImport
                    ? Craft::t('quick-seo', 'Search engines then find everything twice. Import its data, then switch its tags off in its settings.')
                    : Craft::t('quick-seo', 'Search engines then find everything twice. Switch its tags off in its settings.'),
                $canImport ? Craft::t('quick-seo', 'Go to the import') : null,
                $canImport ? UrlHelper::cpUrl('quick-seo/settings/import') : null,
            );
        }
        if ($counts['no-description'] > 0) {
            $add(
                'warn',
                Craft::t('quick-seo', '{number, plural, one{# page has no description} other{# pages have no description}}', ['number' => $counts['no-description']]),
                Craft::t('quick-seo', 'Google picks a passage from the page instead.'),
                Craft::t('quick-seo', 'Write them'),
                $content('no-description'),
            );
        }
        if ($counts['same-title'] > 0) {
            $add(
                'warn',
                Craft::t('quick-seo', '{number, plural, one{# page shares its title} other{# pages share a title with another page}}', ['number' => $counts['same-title']]),
                Craft::t('quick-seo', 'People can’t tell them apart in search results.'),
                Craft::t('quick-seo', 'Compare them'),
                $content('same-title'),
            );
        }
        if ($counts['low-score'] > 0) {
            $add(
                'warn',
                Craft::t('quick-seo', '{number, plural, one{# page has a low score} other{# pages have a low score}}', ['number' => $counts['low-score']]),
                Craft::t('quick-seo', 'Their text could say more clearly what they’re about.'),
                Craft::t('quick-seo', 'See them'),
                $content('low-score'),
            );
        }
        if (Permissions::can(Permissions::VIEW_REDIRECTS) && ($missing = Plugin::getInstance()->getNotFound()->count([(int)$site->id], self::OFTEN)) > 0) {
            $add(
                'warn',
                Craft::t('quick-seo', '{number, plural, one{# address without a page is asked for a lot} other{# addresses without a page are asked for a lot}}', ['number' => $missing]),
                Craft::t('quick-seo', 'Lead people to a page that fits, or ignore it.'),
                Craft::t('quick-seo', 'See them'),
                UrlHelper::cpUrl('quick-seo/redirects/not-found', ['for' => $site->handle]),
            );
        }
        if (Permissions::can(Permissions::VIEW_SEARCH_CONSOLE)) {
            $this->addSearchConsole($site, $add);
        }
        usort($steps, static fn(array $a, array $b): int => ['bad' => 0, 'warn' => 1, 'info' => 2][$a['state']] <=> ['bad' => 0, 'warn' => 1, 'info' => 2][$b['state']]);

        return $steps;
    }

    /**
     * What the last audit and the alerts say that matters most.
     *
     * @param array{date: DateTime, url: string, error: ?string, robots: ?string, sitemap: ?string}|null $check
     * @param callable(string, string, string, ?string, ?string): void $add
     */
    private function addAlerts(Site $site, ?array $check, callable $add): void
    {
        $plugin = Plugin::getInstance();
        $places = [
            Alerts::HOME => true,
            Alerts::SITEMAP => !isset($check['sitemap']),
            Alerts::MISSING => Permissions::can(Permissions::VIEW_REDIRECTS),
            Alerts::TRAFFIC => Permissions::can(Permissions::VIEW_SEARCH_CONSOLE),
        ];
        foreach ($plugin->getAlerts()->open((int)$site->id) as $alert) {
            if ($places[$alert['kind']] ?? false) {
                $words = Alerts::describe($alert['kind'], $alert['data'], false);
                $isBad = in_array($alert['kind'], [Alerts::HOME, Alerts::SITEMAP], true);
                $add($isBad ? 'bad' : 'warn', $words['title'], $words['text'], $words['path'] !== 'quick-seo' ? Craft::t('quick-seo', 'See more') : null, $words['path'] !== 'quick-seo' ? UrlHelper::cpUrl($words['path'], ['site' => $site->handle]) : null);
            }
        }
        $user = Craft::$app->getUser()->getIdentity();
        $counts = $plugin->getAuditIssues()->counts((int)$site->id, $user !== null ? $plugin->getPageIndex()->sourcesFor($user) : []);
        // The check of the head has the files already.
        $kinds = array_diff(array_intersect(array_keys($counts), Kinds::all(Kinds::BAD)), ['robots', 'sitemap']);
        if ($kinds !== []) {
            $add(
                'bad',
                Craft::t('quick-seo', '{number, plural, one{The audit has an important finding} other{The audit has # important findings}}', ['number' => count($kinds)]),
                implode(' · ', array_map(static fn(string $kind): string => Kinds::describe($kind)['title'], array_slice($kinds, 0, 3))),
                Craft::t('quick-seo', 'Open the audit'),
                UrlHelper::cpUrl('quick-seo/audit', ['site' => $site->handle]),
            );
        }
    }

    /**
     * What Search Console shows that needs somebody.
     *
     * @param callable(string, string, string, ?string, ?string): void $add
     */
    private function addSearchConsole(Site $site, callable $add): void
    {
        $plugin = Plugin::getInstance();
        if ($plugin->getSearchConsole()->stateOf((int)$site->id) === null) {
            return;
        }
        $url = UrlHelper::cpUrl('quick-seo/search-console', ['site' => $site->handle]);
        if (($plugin->getGoogle()->connection()['ended'] ?? null) !== null) {
            $canConnect = Permissions::can(Permissions::MANAGE_CONNECTIONS);
            $add('warn', Craft::t('quick-seo', 'Search Console is no longer connected'), Craft::t('quick-seo', 'There are no new figures until somebody connects it again.'), Craft::t('quick-seo', 'Connect again'), $canConnect ? UrlHelper::cpUrl('quick-seo/settings/google') : null);
        }
        $missing = array_sum($plugin->getIndexMonitor()->counts((int)$site->id)['states']);
        if ($missing > 0) {
            $add('info', Craft::t('quick-seo', '{number, plural, one{# page isn’t in Google’s index} other{# pages aren’t in Google’s index}}', ['number' => $missing]), Craft::t('quick-seo', 'New pages often take a while. For the others, see why.'), Craft::t('quick-seo', 'See the reasons'), "$url#index");
        }
        $losing = count($plugin->getSearchReports()->losing((int)$site->id));
        if ($losing > 0) {
            $add('info', Craft::t('quick-seo', '{number, plural, one{# page loses clicks} other{# pages lose clicks}}', ['number' => $losing]), Craft::t('quick-seo', 'Fewer people find them in Google than three months ago.'), Craft::t('quick-seo', 'See them'), "$url#losing-heading");
        }
    }

    /**
     * One sentence about the whole site.
     *
     * @return array{state: string, title: string, text: string}
     */
    public function verdict(Site $site): array
    {
        $counts = Plugin::getInstance()->getPageIndex()->counts($site->id);
        $open = $counts['all'] - $counts['hidden'];
        $home = Craft::$app->getElements()->getElementByUri(Element::HOMEPAGE_URI, $site->id, true);

        return match (true) {
            !Indexing::isAllowed() => [
                'state' => 'info',
                'title' => Craft::t('quick-seo', 'Search engines are kept out of this copy'),
                'text' => Craft::t('quick-seo', 'It isn’t the live site, so every page says “noindex”. That’s how it should be: on the live site, pages are open to search.'),
            ],
            !$site->getEnabled() => [
                'state' => 'info',
                'title' => Craft::t('quick-seo', 'This site is switched off'),
                'text' => Craft::t('quick-seo', 'Nobody can see its pages, and nor can search engines.'),
            ],
            $counts['all'] === 0 => [
                'state' => 'info',
                'title' => Craft::t('quick-seo', 'There are no pages yet'),
                'text' => Craft::t('quick-seo', 'They appear here once they’re public.'),
            ],
            $open === 0 => [
                'state' => 'bad',
                'title' => Craft::t('quick-seo', 'No page can appear in search results'),
                'text' => Craft::t('quick-seo', 'All pages are hidden from search. If that isn’t on purpose, look at the defaults for the whole site.'),
            ],
            $home !== null && Plugin::getInstance()->getPages()->summary($home)['noindex'] => [
                'state' => 'bad',
                'title' => Craft::t('quick-seo', 'The home page is hidden from search'),
                'text' => Craft::t('quick-seo', 'Open it and set “Show in search results” to yes.'),
            ],
            default => [
                'state' => 'good',
                'title' => Craft::t('quick-seo', 'Search engines can read this site'),
                'text' => Craft::t('quick-seo', '{number, plural, one{# page} other{# pages}}, {open, number} open to search.', ['number' => $counts['all'], 'open' => $open]),
            ],
        };
    }

    /**
     * What has to be set up once, and whether it is. Only what the user may do has a link.
     *
     * @return array<int, array{label: string, isDone: bool, url: ?string}>
     */
    public function setup(Site $site): array
    {
        $plugin = Plugin::getInstance();
        $identity = $plugin->getIdentities()->get($site->id);
        $canSetUp = Permissions::can(Permissions::MANAGE_SETTINGS);
        $check = $this->headCheck($site->id);
        $step = static fn(string $label, bool $isDone, bool $isAllowed, string $url): array => [
            'label' => $label,
            'isDone' => $isDone,
            'url' => $isAllowed ? UrlHelper::cpUrl($url, ['site' => $site->handle]) : null,
        ];

        return [
            $step(Craft::t('quick-seo', 'SEO field on your pages'), in_array(true, array_column($plugin->getFieldSetup()->places(), 'hasField'), true), $canSetUp, 'quick-seo/setup/field'),
            $step(Craft::t('quick-seo', 'Site name and logo'), $identity->name !== '' && $identity->logo !== null, Permissions::can(Permissions::EDIT_SITE_IDENTITY), 'quick-seo/identity'),
            $step(Craft::t('quick-seo', 'Titles and defaults'), $plugin->getDefaults()->areChanged(), $canSetUp, 'quick-seo/setup/titles'),
            $step(Craft::t('quick-seo', 'Tags appear in the page head'), $check !== null && $check['error'] === null, true, 'quick-seo/setup/check'),
            $step(Craft::t('quick-seo', 'Sitemap and robots.txt can be read'), $check !== null && !isset($check['robots']) && !isset($check['sitemap']) && $plugin->getSettings()->sitemap, $canSetUp, 'quick-seo/settings/sitemaps'),
            $step(Craft::t('quick-seo', 'Search Console'), $plugin->getGoogle()->isConnected() && $plugin->getSearchConsole()->stateOf((int)$site->id) !== null, Permissions::can(Permissions::MANAGE_CONNECTIONS), 'quick-seo/settings/google'),
            $step(Craft::t('quick-seo', 'Alerts when something goes wrong'), $plugin->getAlerts()->channels() !== [], $canSetUp, 'quick-seo/settings/alerts'),
        ];
    }

    /**
     * Opens a page of the site as a visitor would, and notes whether it says what the plugin says. Does the same
     * with robots.txt and the sitemap.
     *
     * @return array{date: string, url: string, error: ?string, robots: ?string, sitemap: ?string}
     */
    public function checkHead(Site $site): array
    {
        $url = $this->examplePage($site);
        if ($url === null) {
            $check = ['url' => '', 'error' => Craft::t('quick-seo', 'There’s no public page to check yet.')];
        } else {
            $result = Plugin::getInstance()->getInspector()->inspect($url);
            $errors = array_column(array_filter($result['issues'], static fn(array $issue): bool => $issue['level'] === 'error'), 'message');
            $check = ['url' => $url, 'error' => $result['error'] ?? $errors[0] ?? null];
        }
        $check = ['date' => (string)Db::prepareDateForDb(new DateTime())] + $check + Plugin::getInstance()->getRootFiles()->check($site);
        Db::upsert(Table::SITES, ['siteId' => $site->id, 'headCheck' => Json::encode($check)]);

        return $check;
    }

    /**
     * The last check of a site's head; null before the first.
     *
     * @return array{date: DateTime, url: string, error: ?string, robots: ?string, sitemap: ?string}|null
     */
    public function headCheck(int $siteId): ?array
    {
        $check = (new Query())->select(['headCheck'])->from(Table::SITES)->where(['siteId' => $siteId])->scalar();
        $check = $check ? Json::decodeIfJson((string)$check) : null;

        return is_array($check) ? ['date' => DateTimeHelper::toDateTime((string)$check['date']) ?: new DateTime(), 'url' => (string)$check['url'], 'error' => $check['error'] ?? null, 'robots' => $check['robots'] ?? null, 'sitemap' => $check['sitemap'] ?? null] : null;
    }

    /**
     * The home page, or else the page that changed last.
     */
    private function examplePage(Site $site): ?string
    {
        $home = PublicPages::find('', $site);
        if ($home !== null) {
            return Urls::absolute((string)$home->getUrl(), $site->id);
        }
        $row = Plugin::getInstance()->getPageIndex()->find($site->id, [], 1)['rows'][0] ?? null;

        return $row !== null ? Urls::page((string)$row['uri'], $site->id) : null;
    }
}

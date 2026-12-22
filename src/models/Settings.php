<?php

namespace wedevstudios\quickseo\models;

use Craft;
use craft\base\Model;
use wedevstudios\quickseo\ai\HttpGenerator;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\services\Alerts;

/**
 * The plugin's general settings. They are in project config, and `config/quick-seo.php` can override them.
 * What pages get by default is in {@see \wedevstudios\quickseo\services\Defaults}.
 */
class Settings extends Model
{
    /** What visitors to a deleted page get: that it's gone for good, the page above it, or nothing special. */
    public const DELETED_GONE = 'gone';
    public const DELETED_PARENT = 'parent';
    public const DELETED_NOTHING = 'nothing';

    /** When sites are audited by themselves. */
    public const AUDIT_NEVER = 'never';
    public const AUDIT_DAILY = 'daily';
    public const AUDIT_WEEKLY = 'weekly';
    public const AUDIT_MONTHLY = 'monthly';

    /** Whether the plugin adds its tags to every page's head by itself. */
    public bool $automaticHead = true;

    /**
     * @var string[] The environments search engines may index. When empty, the plugin tells by the environment's
     * name: everything except names such as `dev`, `staging` and `test`.
     */
    public array $productionEnvironments = [];

    /** Whether sites in different site groups are versions of each other for hreflang. */
    public bool $alternatesAcrossGroups = false;

    /** Whether front ends outside Craft can read pages' tags as JSON, without signing in. */
    public bool $jsonEndpoint = false;

    /** Whether the plugin serves sitemaps. */
    public bool $sitemap = true;

    /** Whether sitemaps list the images in pages' asset fields. */
    public bool $sitemapImages = true;

    /**
     * @var array<int, array{site: string, path: string}> Pages without an entry of their own to list in the sitemap,
     * such as a listing made by a template. An empty site stands for all of them, and else it's a site's UID.
     */
    public array $sitemapPages = [];

    /** Whether the plugin serves robots.txt. */
    public bool $robotsTxt = true;

    /** Whether search engines that take part in IndexNow are told about new, changed and deleted pages. */
    public bool $indexNow = false;

    /** What happens with the addresses of deleted pages. */
    public string $deletedPages = self::DELETED_GONE;

    /** Whether addresses that visitors ask for and that have no page are listed. */
    public bool $logNotFound = true;

    /** Days after which an address nobody asked for any more leaves that list. */
    public int $notFoundDays = 90;

    /** Whether the plugin serves llms.txt, a list of the pages for AI tools. */
    public bool $llmsTxt = false;

    /** Whether whoever asks for a page as Markdown gets its content that way. */
    public bool $markdownViews = false;

    /** Whether the public GraphQL API is listed at `/.well-known/api-catalog`. */
    public bool $apiCatalog = false;

    /** Whether visits from AI assistants and by AI crawlers are counted. */
    public bool $aiTraffic = true;

    /** The client ID of the site's own app in Google Cloud, or the environment variable that has it. */
    public string $googleClientId = '$QUICK_SEO_GOOGLE_CLIENT_ID';

    /** The environment variable that has the client secret. The secret itself doesn't belong in project config. */
    public string $googleClientSecret = '$QUICK_SEO_GOOGLE_CLIENT_SECRET';

    /** Whether Google's index is asked about each page, a part of them every day. */
    public bool $indexMonitor = true;

    /** How often sites are audited by themselves. */
    public string $auditSchedule = self::AUDIT_WEEKLY;

    /** Whether audits open the pages on other websites that this one links to, to see if they're still there. */
    public bool $checkLinks = true;

    /** The environment variable that has the key for Google's PageSpeed Insights. */
    public string $pageSpeedKey = '$QUICK_SEO_PAGESPEED_KEY';

    /** Who gets alerts: e-mail addresses, or an environment variable that has them, with commas between. */
    public string $alertEmails = '';

    /** The environment variable that has the address of a webhook that gets alerts, in Slack, Discord or elsewhere. */
    public string $alertWebhook = '';

    /** @var string[] What nobody is alerted about. */
    public array $mutedAlerts = [];

    /** Whether people with the permission can have titles, descriptions and social texts written by an AI service. */
    public bool $aiText = false;

    /** Who writes them on Craft 5, one of {@see HttpGenerator::PROVIDERS}. Craft 6 has settings of its own for that. */
    public string $aiProvider = '';

    /** The address of the API of a service that isn't in the list. */
    public string $aiUrl = '';

    /** The environment variable that has the key. */
    public string $aiKey = '$QUICK_SEO_AI_KEY';

    /** The model's name, as the service calls it. */
    public string $aiModel = '';

    /** What the AI should know about the site's style. */
    public string $aiNotes = '';

    /** How often each user can ask in a day, and all users of a site in a month. */
    public int $aiUserLimit = 50;
    public int $aiSiteLimit = 1000;

    /** Whether uninstalling the plugin deletes its data. */
    public bool $deleteDataOnUninstall = false;

    /**
     * @param array<string, mixed> $values
     */
    public function setAttributes($values, $safeOnly = true): void
    {
        if (isset($values['productionEnvironments'])) {
            $environments = $values['productionEnvironments'];
            $environments = is_string($environments) ? (preg_split('/[\s,]+/', $environments) ?: []) : (array)$environments;
            $values['productionEnvironments'] = array_values(array_unique(array_filter(array_map(static fn(mixed $name): string => trim((string)$name), $environments))));
        }
        if (isset($values['sitemapPages'])) {
            $pages = [];
            foreach (is_array($values['sitemapPages']) ? $values['sitemapPages'] : [] as $page) {
                $path = is_array($page) && is_scalar($page['path'] ?? null) ? self::path((string)$page['path']) : '';
                $site = is_array($page) && is_scalar($page['site'] ?? null) ? (string)$page['site'] : '';
                if ($path !== '') {
                    $pages["$site $path"] = ['site' => $site, 'path' => $path];
                }
            }
            $values['sitemapPages'] = array_values($pages);
        }
        if (isset($values['mutedAlerts'])) {
            $values['mutedAlerts'] = array_values(array_intersect(Alerts::KINDS, (array)$values['mutedAlerts']));
        }
        parent::setAttributes($values, $safeOnly);
    }

    /**
     * Somebody who can change these settings could otherwise have any secret of the server sent to an address of
     * their own.
     */
    private function checkAi(): void
    {
        if ($this->aiProvider !== HttpGenerator::COMPATIBLE) {
            return;
        }
        if (!preg_match('/^\$QUICK_SEO_AI_\w+$/', $this->aiKey)) {
            $this->addError('aiKey', Craft::t('quick-seo', 'For another service, the variable’s name has to start with {prefix}.', ['prefix' => 'QUICK_SEO_AI_']));
        }
        if (!preg_match('#^https://[a-z0-9-]+(\.[a-z0-9-]+)+(/[^\s?\#]*)?$#i', $this->aiUrl)) {
            $this->addError('aiUrl', Craft::t('quick-seo', 'Enter an address that starts with https://, such as {example}.', ['example' => 'https://ai.example.com/v1']));
        }
    }

    private function checkEmails(): void
    {
        if (preg_match('/^\$\w+$/', $this->alertEmails)) {
            return;
        }
        foreach (array_filter(array_map(trim(...), explode(',', $this->alertEmails))) as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $this->addError('alertEmails', Craft::t('quick-seo', '“{address}” isn’t an email address.', ['address' => $address]));
            }
        }
    }

    /**
     * What somebody typed as a page's address, as a path within its site.
     */
    private static function path(string $path): string
    {
        $path = Text::clean($path, 500);
        if (preg_match('#^https?://[^/]+(/.*)?$#i', $path, $match)) {
            $path = $match[1] ?? '';
        }

        return ltrim(explode('#', $path, 2)[0], '/');
    }

    /**
     * @return array<int, mixed>
     */
    protected function defineRules(): array
    {
        return [
            [['automaticHead', 'alternatesAcrossGroups', 'jsonEndpoint', 'sitemap', 'sitemapImages', 'robotsTxt', 'indexNow', 'logNotFound', 'llmsTxt', 'markdownViews', 'apiCatalog', 'aiTraffic', 'indexMonitor', 'checkLinks', 'aiText', 'deleteDataOnUninstall'], 'boolean'],
            [['googleClientId', 'googleClientSecret', 'pageSpeedKey', 'alertEmails', 'alertWebhook', 'aiUrl', 'aiKey', 'aiModel', 'aiNotes'], 'trim'],
            [['googleClientId'], 'string', 'max' => 200],
            [['googleClientSecret'], 'match', 'pattern' => '/^\$\w+$/', 'message' => Craft::t('quick-seo', 'Enter the name of an environment variable, such as {example}. The secret itself would end up in your project config files.', ['example' => '$QUICK_SEO_GOOGLE_CLIENT_SECRET'])],
            [['pageSpeedKey'], 'match', 'pattern' => '/^\$\w+$/', 'message' => Craft::t('quick-seo', 'Enter the name of an environment variable, such as {example}. The key itself would end up in your project config files.', ['example' => '$QUICK_SEO_PAGESPEED_KEY'])],
            [['alertWebhook'], 'match', 'pattern' => '/^\$\w+$/', 'message' => Craft::t('quick-seo', 'Enter the name of an environment variable, such as {example}. Whoever knows the address itself can post there.', ['example' => '$QUICK_SEO_ALERT_WEBHOOK'])],
            [['alertEmails'], 'string', 'max' => 500],
            [['alertEmails'], $this->checkEmails(...)],
            [['aiProvider'], 'in', 'range' => ['', ...HttpGenerator::PROVIDERS]],
            [['aiKey'], 'match', 'pattern' => '/^\$\w+$/', 'message' => Craft::t('quick-seo', 'Enter the name of an environment variable, such as {example}. The key itself would end up in your project config files.', ['example' => '$QUICK_SEO_AI_KEY'])],
            [['aiUrl', 'aiModel'], 'string', 'max' => 200],
            [['aiNotes'], 'string', 'max' => 1000],
            [['aiUserLimit', 'aiSiteLimit'], 'integer', 'min' => 1, 'max' => 100000],
            [['aiProvider'], $this->checkAi(...), 'skipOnEmpty' => true],
            [['auditSchedule'], 'in', 'range' => [self::AUDIT_NEVER, self::AUDIT_DAILY, self::AUDIT_WEEKLY, self::AUDIT_MONTHLY]],
            [['deletedPages'], 'in', 'range' => [self::DELETED_GONE, self::DELETED_PARENT, self::DELETED_NOTHING]],
            [['notFoundDays'], 'integer', 'min' => 1, 'max' => 730],
            [['productionEnvironments', 'sitemapPages', 'mutedAlerts'], 'safe'],
        ];
    }
}

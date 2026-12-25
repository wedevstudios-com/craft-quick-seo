<?php

namespace wedevstudios\quickseo\mcp;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\helpers\ElementHelper;
use craft\models\Site;
use DateTime;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use ReflectionClass;
use ReflectionMethod;
use wedevstudios\quickseo\analysis\Check;
use wedevstudios\quickseo\analysis\Messages;
use wedevstudios\quickseo\audit\Kinds;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Actor;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Assistants;
use wedevstudios\quickseo\services\AuditIssues;
use wedevstudios\quickseo\services\PageIndex;
use wedevstudios\quickseo\services\SearchConsole;

/**
 * Tools for AI assistants, served by Craft's own MCP server.
 *
 * Each one runs as the user the assistant acts for. The attributes hide a tool from users who can't use it, and every
 * tool checks again before it does something, only sees sites the user may edit and pages the user may open, and writes
 * through the same services as the control panel. The activity log says that an assistant did it.
 */
final class Tools
{
    private const MAX_LIMIT = 50;

    private const LIMIT = ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT];
    private const OFFSET = ['type' => 'integer', 'minimum' => 0];

    /**
     * What there is, for people: the attributes below are for assistants.
     *
     * @return array<int, array{name: string, title: string, writes: bool, permission: string}>
     */
    public static function list(): array
    {
        $tools = [];
        foreach ((new ReflectionClass(self::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $tool = ($method->getAttributes(McpTool::class)[0] ?? null)?->newInstance();
            if ($tool !== null) {
                $tools[] = [
                    'name' => (string)$tool->name,
                    'title' => Craft::t('quick-seo', (string)$tool->annotations?->title),
                    'writes' => $tool->annotations?->readOnlyHint !== true,
                    // Only one version of Craft has each of the two classes, so they're never made here.
                    'permission' => (string)$method->getAttributes(\craft\mcp\attributes\RequiresPermission::class)[0]->getArguments()[0],
                ];
            }
        }

        return $tools;
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_page_audit',
        description: 'Checks the SEO of one page: what search engines get as its title and description, which values its SEO field has, its score, what to fix in the text, and what the last site audit found on it.',
        annotations: new ToolAnnotations(title: 'Check a page’s SEO', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_OVERVIEW)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_OVERVIEW)]
    public function auditPage(
        #[Schema(description: 'The ID of the entry, category or product.')]
        int $elementId,
        #[Schema(description: 'The handle of a site. Without it, the first site you may edit.')]
        ?string $site = null,
    ): array {
        return $this->run(Permissions::VIEW_OVERVIEW, function() use ($elementId, $site): array {
            $element = $this->element($elementId, $this->site($site));
            $plugin = Plugin::getInstance();
            $summary = $plugin->getPages()->summary($element);
            $report = $plugin->getAnalysis()->forElement($element, $summary);
            $toFix = array_filter($report->checks, static fn(Check $check): bool => in_array($check->state, [Check::WARN, Check::BAD], true));

            return $this->page($element) + [
                'score' => $report->score(),
                'words' => $report->words,
                'readingEase' => $report->ease,
                'toFix' => array_values(array_map(static fn(Check $check): array => ['importance' => $check->state === Check::BAD ? 'high' : 'medium'] + Messages::of($check), $toFix)),
                'auditFindings' => array_map(static fn(array $issue): array => array_filter([
                    'kind' => $issue['kind'],
                    'title' => Kinds::describe($issue['kind'])['title'],
                    'url' => is_string($issue['data']['url'] ?? null) ? $issue['data']['url'] : null,
                    'detail' => AuditIssues::detail($issue),
                ]), $plugin->getAuditIssues()->ofPage((int)$element->siteId, (int)$element->getCanonicalId())),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_pages_list',
        description: 'Lists pages with their search titles, descriptions and scores. Use the filter to find pages without a description, pages that share a title, pages hidden from search or pages with a low score.',
        annotations: new ToolAnnotations(title: 'List pages and their SEO', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_OVERVIEW)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_OVERVIEW)]
    public function listPages(
        #[Schema(enum: ['all', ...PageIndex::FILTERS])]
        string $filter = 'all',
        #[Schema(description: 'Words in the page’s name, address or title.')]
        string $search = '',
        ?string $site = null,
        #[Schema(definition: self::LIMIT)]
        int $limit = 25,
        #[Schema(definition: self::OFFSET)]
        int $offset = 0,
    ): array {
        return $this->run(Permissions::VIEW_OVERVIEW, function() use ($filter, $search, $site, $limit, $offset): array {
            $site = $this->site($site);
            $index = Plugin::getInstance()->getPageIndex();
            $found = $index->find((int)$site->id, [
                'filter' => in_array($filter, PageIndex::FILTERS, true) ? $filter : null,
                'search' => mb_substr($search, 0, 100),
                'sources' => $index->sourcesFor($this->user()),
            ], $this->limit($limit), max(0, $offset));

            return ['site' => $site->handle, 'total' => $found['total'], 'pages' => array_map(static fn(array $row): array => [
                'elementId' => $row['elementId'],
                'name' => $row['name'],
                'url' => Urls::page((string)$row['uri'], (int)$site->id),
                'title' => $row['title'],
                'titleFrom' => $row['titleSource'],
                'description' => $row['description'],
                'descriptionFrom' => $row['descriptionSource'],
                'noindex' => (bool)$row['noindex'],
                'inSitemap' => (bool)$row['inSitemap'],
                'score' => $row['score'],
            ], $found['rows'])];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_issues_list',
        description: 'Lists what the last site audit found. Without a kind it returns how many findings of each kind there are; with one, the pages, links or redirects it’s about.',
        annotations: new ToolAnnotations(title: 'List site audit findings', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_OVERVIEW)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_OVERVIEW)]
    public function listIssues(
        #[Schema(description: 'One of the kinds that a call without a kind returns, such as broken-link or same-title.')]
        ?string $kind = null,
        ?string $site = null,
        #[Schema(definition: self::LIMIT)]
        int $limit = 25,
        #[Schema(definition: self::OFFSET)]
        int $offset = 0,
    ): array {
        return $this->run(Permissions::VIEW_OVERVIEW, function() use ($kind, $site, $limit, $offset): array {
            $site = $this->site($site);
            $plugin = Plugin::getInstance();
            $sources = $plugin->getPageIndex()->sourcesFor($this->user());
            $counts = $plugin->getAuditIssues()->counts((int)$site->id, $sources);
            $audit = $plugin->getAudits()->last((int)$site->id);
            $answer = ['site' => $site->handle, 'lastAudit' => ($audit['finished'] ?? null) !== null ? (new DateTime("$audit[finished] UTC"))->format(DATE_ATOM) : null];
            if ($kind === null || $kind === '') {
                return $answer + ['issues' => array_map(static fn(string $kind, array $count): array => [
                    'kind' => $kind,
                    'importance' => Kinds::level($kind) === Kinds::BAD ? 'high' : 'medium',
                    'number' => $count['number'],
                ] + Kinds::describe($kind), array_keys($counts), $counts)];
            }
            if (!Kinds::isKnown($kind)) {
                throw new ToolCallException('There’s no such kind. Call this tool without a kind to see them.');
            }

            return $answer + ['kind' => $kind] + Kinds::describe($kind) + ['total' => $counts[$kind]['rows'] ?? 0, 'findings' => array_map(static fn(array $row): array => array_filter([
                'elementId' => $row['elementId'],
                'page' => $row['title'],
                'pageUrl' => $row['url'],
                'url' => is_string($row['data']['url'] ?? null) ? $row['data']['url'] : null,
                'detail' => AuditIssues::detail($row),
            ]), $plugin->getAuditIssues()->rows((int)$site->id, $kind, $sources, limit: $this->limit($limit), offset: max(0, $offset)))];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_sitemap_status',
        description: 'Tells whether a site’s sitemap is on, whether search engines may index the site here, where the sitemap is, and which files with how many pages it has.',
        annotations: new ToolAnnotations(title: 'Check the sitemap', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_OVERVIEW)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_OVERVIEW)]
    public function sitemapStatus(?string $site = null): array
    {
        return $this->run(Permissions::VIEW_OVERVIEW, function() use ($site): array {
            $site = $this->site($site);
            $sitemaps = Plugin::getInstance()->getSitemaps();
            $isOn = Plugin::getInstance()->getSettings()->sitemap;

            return [
                'site' => $site->handle,
                'isOn' => $isOn,
                'searchEnginesMayIndex' => Indexing::isAllowed(),
                'url' => $isOn ? $sitemaps->indexUrl($site) : null,
                'files' => $isOn ? array_map(static fn(array $file): array => [
                    'url' => $file['url'],
                    'about' => $file['label'],
                    'pages' => $file['count'],
                    'lastChange' => $file['lastmod'],
                ], $sitemaps->files($site)) : [],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_not_found_list',
        description: 'Lists addresses that visitors asked for but that have no page (404), most visited first, with a page each could lead to when one is similar.',
        annotations: new ToolAnnotations(title: 'List missing addresses', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_REDIRECTS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_REDIRECTS)]
    public function listNotFound(
        string $search = '',
        ?string $site = null,
        #[Schema(definition: self::LIMIT)]
        int $limit = 25,
        #[Schema(definition: self::OFFSET)]
        int $offset = 0,
    ): array {
        return $this->run(Permissions::VIEW_REDIRECTS, function() use ($search, $site, $limit, $offset): array {
            $site = $this->site($site);
            $notFound = Plugin::getInstance()->getNotFound();
            $found = $notFound->list(['siteId' => (int)$site->id, 'search' => mb_substr($search, 0, 100)], $this->limit($limit), max(0, $offset));
            $suggestions = $notFound->suggest($site, array_column($found['rows'], 'path'));

            return ['site' => $site->handle, 'isListing' => Plugin::getInstance()->getSettings()->logNotFound, 'total' => $found['total'], 'addresses' => array_map(static fn(array $row): array => array_filter([
                'path' => $row['path'],
                'visits' => $row['hits'],
                'lastVisit' => $row['lastHit']->format(DATE_ATOM),
                'from' => $row['referrer'],
                'similarPage' => $suggestions[$row['path']]['path'] ?? null,
            ]), $found['rows'])];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_redirects_search',
        description: 'Searches redirects by words in the old or new address. Returns where each one leads, its kind and how often it was used.',
        annotations: new ToolAnnotations(title: 'Search redirects', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_REDIRECTS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_REDIRECTS)]
    public function searchRedirects(
        string $search = '',
        ?string $site = null,
        #[Schema(definition: self::LIMIT)]
        int $limit = 25,
        #[Schema(definition: self::OFFSET)]
        int $offset = 0,
    ): array {
        return $this->run(Permissions::VIEW_REDIRECTS, function() use ($search, $site, $limit, $offset): array {
            $site = $this->site($site);
            $found = Plugin::getInstance()->getRedirects()->list(['siteId' => (int)$site->id, 'search' => mb_substr($search, 0, 100)], $this->limit($limit), max(0, $offset));

            return ['site' => $site->handle, 'total' => $found['total'], 'redirects' => array_map(self::redirect(...), $found['rows'])];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_search_figures',
        description: 'Returns Google Search Console figures: clicks, times shown, click rate and position. For a whole site it adds the top pages and searches and the pages that lost most clicks; with an element ID it’s about that page.',
        annotations: new ToolAnnotations(title: 'Get Search Console figures', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_SEARCH_CONSOLE)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_SEARCH_CONSOLE)]
    public function searchFigures(
        ?int $elementId = null,
        #[Schema(enum: [7, 28, 90])]
        int $days = 28,
        ?string $site = null,
    ): array {
        return $this->run(Permissions::VIEW_SEARCH_CONSOLE, function() use ($elementId, $days, $site): array {
            $site = $this->site($site);
            $days = in_array($days, [7, 28, 90], true) ? $days : 28;
            $reports = Plugin::getInstance()->getSearchReports();
            if ($elementId !== null) {
                $element = $this->element($elementId, $site);
                $figures = $reports->ofPage($element, $days) ?? throw new ToolCallException('There are no Search Console figures for this site.');

                return ['site' => $site->handle, 'elementId' => $elementId, 'period' => $figures['period'], 'now' => $figures['now'], 'before' => $figures['before']];
            }
            $trend = $reports->trend((int)$site->id, $days) ?? throw new ToolCallException('There are no Search Console figures for this site.');
            $row = static fn(array $row): array => ['value' => $row['value'], 'clicks' => $row['clicks'], 'shown' => $row['impressions'], 'position' => round($row['position'], 1), 'clicksBefore' => $row['before']];

            return [
                'site' => $site->handle,
                'period' => $trend['period'],
                'now' => $trend['now'],
                'before' => $trend['before'],
                'topPages' => array_map($row, $reports->top((int)$site->id, SearchConsole::PAGE, $days, 10)),
                'topSearches' => array_map($row, $reports->top((int)$site->id, SearchConsole::QUERY, $days, 20)),
                'losingPages' => array_map($row, $reports->losing((int)$site->id, 10)),
            ];
        });
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_page_update',
        description: 'Changes values of a page’s SEO field, such as its search title and description. Values you leave out stay as they are; an empty text removes one, so the site’s default counts again. The change is live at once if the page is.',
        annotations: new ToolAnnotations(title: 'Change a page’s SEO', readOnlyHint: false, destructiveHint: false, idempotentHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::BULK_EDIT)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::BULK_EDIT)]
    public function updatePage(
        int $elementId,
        #[Schema(definition: [
            'type' => 'object',
            'minProperties' => 1,
            'additionalProperties' => false,
            'properties' => [
                'title' => ['type' => 'string', 'description' => 'The whole title for search results, about 60 characters.'],
                'description' => ['type' => 'string', 'description' => 'One or two sentences of up to about 155 characters.'],
                'keywords' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => SeoValue::MAX_KEYWORDS, 'description' => 'Focus keywords for the content analysis. They aren’t output.'],
                'socialTitle' => ['type' => 'string', 'description' => 'The title on social media, when it should differ.'],
                'socialDescription' => ['type' => 'string', 'description' => 'The description on social media, when it should differ.'],
                'breadcrumbTitle' => ['type' => 'string', 'description' => 'A shorter title for breadcrumbs.'],
                'noindex' => ['type' => ['boolean', 'null'], 'description' => 'Keeps the page out of search results. Null takes the site’s default. Needs permission.'],
                'sitemap' => ['type' => ['boolean', 'null'], 'description' => 'Whether the page is in the sitemap. Null takes the site’s default. Needs permission.'],
                'canonical' => ['type' => 'string', 'description' => 'The URL of the original when this page is a copy. Needs permission.'],
                'schemaType' => ['type' => 'string', 'description' => 'The structured data type, such as Article or Event. Needs permission.'],
            ],
        ])]
        array $values,
        ?string $site = null,
    ): array {
        return $this->run(Permissions::BULK_EDIT, function() use ($elementId, $values, $site): array {
            $element = $this->element($elementId, $this->site($site));
            $allowed = ['title', 'description', 'keywords', 'socialTitle', 'socialDescription', 'breadcrumbTitle', 'noindex', 'sitemap', 'canonical', 'schemaType'];
            $unknown = array_diff(array_keys($values), $allowed);
            if ($unknown !== [] || $values === []) {
                throw new ToolCallException('Use one or more of these values: ' . implode(', ', $allowed) . '.');
            }
            // The control panel leaves such values out of the form; an assistant should know why nothing happens.
            $refused = !Permissions::can(Permissions::EDIT_ADVANCED, $this->user()) ? array_intersect(array_keys($values), SeoValue::ADVANCED) : [];
            if ($refused !== []) {
                throw new ToolCallException('You don’t have permission to change: ' . implode(', ', $refused) . '.');
            }
            $problem = Plugin::getInstance()->getPageEditor()->save($element, $values, $this->user());
            if ($problem !== null) {
                throw new ToolCallException($problem);
            }

            return ['message' => 'Saved.'] + $this->page($element);
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_seo_redirect_create',
        description: 'Creates a redirect from an old address of a site to a page or URL. It’s live at once. Search for existing redirects first.',
        annotations: new ToolAnnotations(title: 'Create a redirect', readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::MANAGE_REDIRECTS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::MANAGE_REDIRECTS)]
    public function createRedirect(
        #[Schema(description: 'The old path, such as /old-page.')]
        string $from,
        #[Schema(description: 'The new path, such as /new-page, or a full URL. Leave it out for 410 (gone).')]
        ?string $to = null,
        #[Schema(enum: [301, 302, 410])]
        int $statusCode = 301,
        #[Schema(enum: [Redirect::EXACT, Redirect::PREFIX], description: 'Whether it’s for exactly this address or for everything that starts with it.')]
        string $match = Redirect::EXACT,
        ?string $site = null,
    ): array {
        return $this->run(Permissions::MANAGE_REDIRECTS, function() use ($from, $to, $statusCode, $match, $site): array {
            $redirect = new Redirect();
            $redirect->source = trim($from);
            $redirect->target = trim((string)$to) ?: null;
            $redirect->statusCode = in_array($statusCode, [301, 302, 410], true) ? $statusCode : 301;
            $redirect->matchType = $match === Redirect::PREFIX ? Redirect::PREFIX : Redirect::EXACT;
            $redirect->siteId = (int)$this->site($site)->id;
            if (!Plugin::getInstance()->getRedirects()->save($redirect, siteIds: array_map(static fn(Site $site): int => (int)$site->id, $this->sites()))) {
                throw new ToolCallException(implode(' ', array_merge(...array_values(Compat::errors($redirect)))) ?: 'The redirect couldn’t be saved.');
            }

            return ['message' => 'Saved.', 'redirect' => self::redirect($redirect)];
        });
    }

    /**
     * Does what a tool does, if the user may.
     *
     * @param callable(): array<string, mixed> $do
     * @return array<string, mixed>
     */
    private function run(string $permission, callable $do): array
    {
        if (!Permissions::can($permission, $this->user())) {
            throw new ToolCallException('You don’t have permission for this.');
        }
        if (Plugin::getInstance()->getAssistants()->isPaused()) {
            throw new ToolCallException(Assistants::pausedMessage());
        }

        return Actor::as(Actor::ASSISTANT, $do);
    }

    /**
     * What a page has now.
     *
     * @return array<string, mixed>
     */
    private function page(ElementInterface $element): array
    {
        $summary = Plugin::getInstance()->getPages()->summary($element);

        return [
            'elementId' => (int)$element->id,
            'name' => $element->getUiLabel(),
            'site' => $element->getSite()->handle,
            'url' => $element->uri !== null ? Urls::page($element->uri, (int)$element->siteId) : null,
            'editUrl' => $element->getCpEditUrl(),
            'title' => $summary['title'],
            'titleFrom' => $summary['titleSource'],
            'description' => $summary['description'],
            'descriptionFrom' => $summary['descriptionSource'],
            'noindex' => $summary['noindex'],
            'inSitemap' => $summary['inSitemap'],
            // An empty list would be JSON's `[]`, which is no object.
            'values' => (object)SeoField::valueOf($element)->toArray(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function redirect(Redirect $redirect): array
    {
        return [
            'id' => $redirect->id,
            'from' => $redirect->source,
            'to' => $redirect->target,
            'statusCode' => $redirect->statusCode,
            'match' => $redirect->matchType,
            'site' => $redirect->siteId !== null ? Craft::$app->getSites()->getSiteById($redirect->siteId, true)?->handle : 'all',
            'isOn' => $redirect->enabled,
            'visits' => $redirect->hits,
            'lastVisit' => $redirect->lastHit?->format(DATE_ATOM),
        ];
    }

    private function element(int $id, Site $site): ElementInterface
    {
        $element = Craft::$app->getElements()->getElementById($id, null, $site->id);
        // Users, images and drafts have IDs too, and none of them is a page.
        if ($element === null || !$element::hasUris() || ElementHelper::isDraftOrRevision($element) || !Compat::canView($element, $this->user())) {
            throw new ToolCallException("There’s no page with ID $id on the site “{$site->handle}” that you may open.");
        }

        return $element;
    }

    /**
     * The site a tool is asked about, if the user may edit it.
     */
    private function site(?string $handle): Site
    {
        $sites = $this->sites();
        foreach ($sites as $site) {
            if ($handle === null || $handle === '' || $site->handle === $handle) {
                return $site;
            }
        }
        throw new ToolCallException($sites === [] ? 'You can’t edit any site.' : 'Use one of these sites: ' . implode(', ', array_map(static fn(Site $site): string => (string)$site->handle, $sites)) . '.');
    }

    /**
     * @return Site[] The primary one first
     */
    private function sites(): array
    {
        $sites = array_values(Craft::$app->getSites()->getEditableSites());
        usort($sites, static fn(Site $a, Site $b): int => $b->primary <=> $a->primary);

        return $sites;
    }

    private function user(): User
    {
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user instanceof User) {
            throw new ToolCallException('Sign in to use Quick SEO’s tools.');
        }

        return $user;
    }

    private function limit(int $limit): int
    {
        return max(1, min(self::MAX_LIMIT, $limit));
    }
}

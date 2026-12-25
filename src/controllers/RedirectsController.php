<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\UploadedFile;
use craft\web\View;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Dates;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\NotFound;
use wedevstudios\quickseo\services\RedirectFiles;
use wedevstudios\quickseo\services\Redirects;
use yii\base\Action;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Redirects, the addresses that have no page, and both as files.
 *
 * People see the rules of the sites they may edit. A rule for all sites can be seen by everybody who may see redirects,
 * and changed by those who may edit every site.
 */
class RedirectsController extends BaseCpController
{
    private const PER_PAGE = 50;
    private const MAX_IDS = 200;

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::VIEW_REDIRECTS);

        return true;
    }

    public function actionIndex(): Response
    {
        $list = $this->rules();

        return $this->screen('redirects', 'index', $list + [
            'kinds' => [
                ['label' => Craft::t('quick-seo', 'All kinds'), 'value' => ''],
                ['optgroup' => Craft::t('quick-seo', 'Kind')],
                ...self::options(Redirect::kinds()),
                ['optgroup' => Craft::t('quick-seo', 'Origin')],
                ...self::options(Redirect::origins()),
            ],
        ]);
    }

    /**
     * The table of redirects by itself, after something changed.
     */
    public function actionRows(): Response
    {
        $this->requireAcceptsJson();

        return $this->rows('_rules', $this->rules());
    }

    /**
     * @param Redirect|null $rule What was typed, when saving it failed. It isn't called `redirect`, which is where Craft
     *   goes after a form.
     */
    public function actionEdit(?int $id = null, ?Redirect $rule = null): Response
    {
        $this->requirePermission(Permissions::MANAGE_REDIRECTS);
        $id ??= (int)$this->request->getParam('id') ?: null;
        $redirect = $rule ?? ($id !== null ? $this->rule($id) : $this->fresh());
        $sites = array_map(static fn(Site $site): array => ['label' => Craft::t('site', $site->getName()), 'value' => $site->id], $this->editableSites());
        if ($this->mayChangeAll() && count($sites) > 1) {
            array_unshift($sites, ['label' => Craft::t('quick-seo', 'All sites'), 'value' => '']);
        }

        $title = $redirect->id === null ? Craft::t('quick-seo', 'New redirect') : Craft::t('quick-seo', 'Redirect {address}', ['address' => $redirect->source]);

        return $this->asCpScreen()
            ->title($title)
            ->selectedSubnavItem('redirects')
            ->crumbs([
                ['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo'],
                ['label' => Craft::t('quick-seo', 'Redirects'), 'url' => 'quick-seo/redirects'],
            ])
            ->action('quick-seo/redirects/save')
            ->redirectUrl('quick-seo/redirects')
            ->contentTemplate('quick-seo/_redirects/edit', [
                'redirect' => $redirect,
                'title' => $title,
                'isSlideout' => $this->request->getHeaders()->has('X-Craft-Container-Id'),
                'sites' => $sites,
                'kinds' => self::options(Redirect::kinds()),
                'matches' => self::options(Redirect::matches()),
                'config' => ['gone' => Redirect::GONE, 'checkUrl' => UrlHelper::actionUrl('quick-seo/redirects/check')],
            ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Permissions::MANAGE_REDIRECTS);
        $id = (int)$this->request->getBodyParam('id') ?: null;
        $redirect = $id !== null ? $this->rule($id) : new Redirect();
        $input = (array)$this->request->getBodyParam('rule', []);
        $text = static fn(string $name, string $default = ''): string => is_scalar($input[$name] ?? null) ? trim((string)$input[$name]) : $default;
        $redirect->source = $text('source');
        $redirect->target = $text('target') ?: null;
        $redirect->matchType = $text('matchType', Redirect::EXACT);
        $redirect->statusCode = (int)$text('statusCode', '301');
        $redirect->siteId = (int)$text('siteId') ?: null;
        $redirect->keepQuery = (bool)$text('keepQuery', '1');
        $redirect->early = (bool)$text('early');
        $redirect->priority = (int)$text('priority');
        $redirect->enabled = (bool)$text('enabled', '1');
        if (!in_array($redirect->origin, Redirect::BY_HAND, true)) {
            $redirect->origin = Redirect::MANUAL;
        }
        if (!Plugin::getInstance()->getRedirects()->save($redirect, siteIds: $this->siteIds())) {
            return $this->asModelFailure($redirect, Craft::t('quick-seo', 'Couldn’t save the redirect.'), 'rule');
        }

        return $this->asModelSuccess($redirect, Craft::t('quick-seo', 'Redirect saved.'), 'rule');
    }

    /**
     * What's at the address a rule leads to, for the form.
     */
    public function actionCheck(): Response
    {
        $this->requireAcceptsJson();
        $target = trim((string)$this->request->getParam('target', ''));
        $siteId = (int)$this->request->getParam('siteId');

        return $this->asJson($this->facts($target, $siteId !== 0 ? $siteId : null) ?? ['state' => null, 'text' => '']);
    }

    /**
     * What visitors of an address get, and why.
     */
    public function actionTest(): Response
    {
        $this->requireAcceptsJson();
        $typed = trim((string)$this->request->getParam('address', ''));
        if ($typed === '') {
            return $this->asJson(['state' => 'info', 'text' => Craft::t('quick-seo', 'Enter an address.'), 'steps' => []]);
        }
        $place = Addresses::typed($typed, $this->requestedSite());
        if ($place === null || $place['site'] === null) {
            return $this->asJson(['state' => 'info', 'text' => Craft::t('quick-seo', 'This address is on another website. Enter one of this site.'), 'steps' => []]);
        }
        ['site' => $site, 'path' => $path, 'query' => $query] = $place;
        $answer = Plugin::getInstance()->getRedirects()->resolve($site, $path, $query);
        $page = PublicPages::find(ltrim($path, '/'), $site);
        if ($page !== null && ($answer === null || !$answer['steps'][0]['early'])) {
            return $this->asJson(['state' => 'good', 'text' => Craft::t('quick-seo', 'There’s a page at this address: “{page}”.', ['page' => $page->title]), 'steps' => []]);
        }
        if ($answer === null) {
            return $this->asJson(['state' => 'warn', 'text' => Craft::t('quick-seo', 'No redirect, and no entry or category at this address.'), 'steps' => []]);
        }

        return $this->asJson([
            'state' => 'good',
            'text' => $answer['url'] !== null
                ? Craft::t('quick-seo', 'Visitors go to {url} ({kind}).', ['url' => $answer['url'], 'kind' => Redirect::kinds()[$answer['status']]])
                : Craft::t('quick-seo', 'Visitors see that the page is gone ({status}).', ['status' => $answer['status']]),
            'steps' => array_map(static fn(array $rule): string => $rule['source'] . ' → ' . ($rule['target'] ?? $rule['statusCode']), $answer['steps']),
        ]);
    }

    public function actionSetEnabled(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $ids = $this->changeableIds();
        Plugin::getInstance()->getRedirects()->setEnabled($ids, (bool)$this->request->getBodyParam('enabled'));

        return $this->asSuccess($this->request->getBodyParam('enabled')
            ? Craft::t('quick-seo', '{count, plural, one{Redirect switched on.} other{# redirects switched on.}}', ['count' => count($ids)])
            : Craft::t('quick-seo', '{count, plural, one{Redirect switched off.} other{# redirects switched off.}}', ['count' => count($ids)]));
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $ids = $this->changeableIds();
        Plugin::getInstance()->getRedirects()->delete($ids);

        return $this->asSuccess(Craft::t('quick-seo', '{count, plural, one{Redirect deleted.} other{# redirects deleted.}}', ['count' => count($ids)]));
    }

    public function actionNotFound(): Response
    {
        return $this->screen('not-found', 'not-found', $this->missing() + [
            'isOn' => Plugin::getInstance()->getSettings()->logNotFound,
            'days' => Plugin::getInstance()->getSettings()->notFoundDays,
            'canManageSettings' => Permissions::can(Permissions::MANAGE_SETTINGS),
        ]);
    }

    /**
     * The table of missing addresses by itself, after something changed.
     */
    public function actionNotFoundRows(): Response
    {
        $this->requireAcceptsJson();

        return $this->rows('_missing', $this->missing());
    }

    public function actionIgnore(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Permissions::MANAGE_REDIRECTS);
        $isIgnored = (bool)$this->request->getBodyParam('ignored', true);
        $this->notFound()->ignore($this->ids(), $isIgnored, array_column($this->editableSites(), 'id'));

        return $this->asSuccess($isIgnored ? Craft::t('quick-seo', 'Ignored from now on.') : Craft::t('quick-seo', 'Back on the list.'));
    }

    public function actionClear(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Permissions::MANAGE_REDIRECTS);
        $site = $this->filterSite();
        $this->notFound()->clear($site !== null ? [(int)$site->id] : array_column($this->editableSites(), 'id'));

        return $this->asSuccess(Craft::t('quick-seo', 'The list is empty now.'));
    }

    public function actionFiles(): Response
    {
        return $this->screen('files', 'files', [
            'maxRows' => RedirectFiles::MAX_ROWS,
        ]);
    }

    public function actionImport(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Permissions::MANAGE_REDIRECTS);
        $file = UploadedFile::getInstanceByName('file');
        if ($file === null || $file->error !== UPLOAD_ERR_OK || $file->size > RedirectFiles::MAX_BYTES) {
            return $this->asFailure($file === null
                ? Craft::t('quick-seo', 'Choose a file first.')
                : Craft::t('quick-seo', 'The file couldn’t be uploaded. It can have up to {size} MB.', ['size' => RedirectFiles::MAX_BYTES / 1024 / 1024]));
        }
        $handle = (string)$this->request->getBodyParam('site', '');
        $site = $handle !== '' ? $this->requestedSite() : null;
        if ($site === null && !$this->mayChangeAll()) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'You can’t make redirects for all sites.'));
        }
        $result = Plugin::getInstance()->getRedirectFiles()->import((string)file_get_contents($file->tempName), $site, (bool)$this->request->getBodyParam('replace'), $this->siteIds());

        return $this->asJson(['html' => Compat::view()->renderTemplate('quick-seo/_redirects/_imported', ['result' => $result], View::TEMPLATE_MODE_CP)]);
    }

    /**
     * The rules somebody may see, as a file.
     */
    public function actionExport(string $format = 'csv'): Response
    {
        $rules = Plugin::getInstance()->getRedirects()->list(['siteIds' => array_column($this->editableSites(), 'id'), 'sort' => 'source'], null)['rows'];
        $files = Plugin::getInstance()->getRedirectFiles();
        [$content, $name, $type] = match ($format) {
            'csv' => [$files->csv($rules), 'redirects.csv', 'text/csv'],
            'cloud' => [$files->cloud($rules)['yaml'], 'craft-cloud-redirects.yaml', 'application/yaml'],
            default => throw new BadRequestHttpException('There’s no such format.'),
        };

        return $this->response->sendContentAsFile($content, $name, ['mimeType' => $type]);
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function screen(string $tab, string $template, array $variables): Response
    {
        $canEdit = Permissions::can(Permissions::MANAGE_REDIRECTS);
        $siteIds = array_column($this->editableSites(), 'id');
        $screen = $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Redirects'))
            ->selectedSubnavItem('redirects')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate("quick-seo/_redirects/$template", $variables + [
                'tab' => $tab,
                'missingCount' => $this->notFound()->count($siteIds),
                'sites' => $this->editableSites(),
                'canEdit' => $canEdit,
                'mayChangeAll' => $this->mayChangeAll(),
                'config' => ['strings' => [
                    'selected' => Craft::t('quick-seo', '{number} selected'),
                    'delete' => Craft::t('quick-seo', 'Delete the selected redirects? Their old addresses will show “not found” again.'),
                    'clear' => Craft::t('quick-seo', 'Empty the list? Addresses appear again when somebody asks for them.'),
                    'failed' => Craft::t('quick-seo', 'That didn’t work. Reload the page and try again.'),
                ]],
            ]);
        if ($canEdit) {
            $screen->additionalButtonsHtml(Compat::view()->renderTemplate('quick-seo/_redirects/_new', [], View::TEMPLATE_MODE_CP));
        }

        return $screen;
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function rows(string $template, array $variables): Response
    {
        return $this->asJson([
            'html' => Compat::view()->renderTemplate("quick-seo/_redirects/$template", $variables + [
                'canEdit' => Permissions::can(Permissions::MANAGE_REDIRECTS),
                'sites' => $this->editableSites(),
            ], View::TEMPLATE_MODE_CP),
            'missing' => $this->notFound()->count(array_column($this->editableSites(), 'id')),
        ]);
    }

    /**
     * The redirects that the address of the screen asks for.
     *
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $site = $this->filterSite();
        $kind = (string)$this->request->getParam('kind', '');
        $sort = (string)$this->request->getParam('sort', '');
        $criteria = [
            'search' => mb_substr(trim((string)$this->request->getParam('search', '')), 0, 200),
            'kind' => isset(Redirect::kinds()[$kind]) || isset(Redirect::origins()[$kind]) ? $kind : '',
            'site' => $site,
            'sort' => in_array($sort, Redirects::SORTS, true) ? $sort : 'newest',
        ];
        $page = max(1, (int)$this->request->getParam('page', 1));
        $found = Plugin::getInstance()->getRedirects()->list([
            'search' => $criteria['search'],
            'status' => ctype_digit($criteria['kind']) ? (int)$criteria['kind'] : null,
            'origin' => $criteria['kind'] !== '' && !ctype_digit($criteria['kind']) ? $criteria['kind'] : null,
            'siteId' => $site?->id,
            'siteIds' => array_column($this->editableSites(), 'id'),
            'sort' => $criteria['sort'],
        ], self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $siteIds = $this->siteIds();

        return [
            'criteria' => $criteria,
            'total' => $found['total'],
            'page' => $page,
            'pages' => (int)ceil($found['total'] / self::PER_PAGE),
            'perPage' => self::PER_PAGE,
            'rows' => array_map(static fn(Redirect $redirect): array => [
                'redirect' => $redirect,
                'kind' => Redirect::kinds()[$redirect->statusCode] ?? (string)$redirect->statusCode,
                'origin' => Redirect::origins()[$redirect->origin] ?? $redirect->origin,
                'site' => $redirect->siteId !== null ? Craft::t('site', Craft::$app->getSites()->getSiteById($redirect->siteId)?->getName() ?? '') : Craft::t('quick-seo', 'All sites'),
                'lastVisit' => Dates::day($redirect->lastHit),
                'canChange' => $siteIds === null || in_array($redirect->siteId, $siteIds, true),
            ], $found['rows']),
        ];
    }

    /**
     * The missing addresses that the address of the screen asks for.
     *
     * @return array<string, mixed>
     */
    private function missing(): array
    {
        $site = $this->filterSite();
        $sort = (string)$this->request->getParam('sort', '');
        $criteria = [
            'search' => mb_substr(trim((string)$this->request->getParam('search', '')), 0, 200),
            'site' => $site,
            'ignored' => (bool)$this->request->getParam('ignored'),
            'sort' => in_array($sort, NotFound::SORTS, true) ? $sort : 'hits',
        ];
        $page = max(1, (int)$this->request->getParam('page', 1));
        $found = $this->notFound()->list([
            'search' => $criteria['search'],
            'siteId' => $site?->id,
            'siteIds' => array_column($this->editableSites(), 'id'),
            'isIgnored' => $criteria['ignored'],
            'sort' => $criteria['sort'],
        ], self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $paths = [];
        foreach ($found['rows'] as $row) {
            $paths[$row['siteId']][] = $row['path'];
        }
        $closest = [];
        foreach ($paths as $siteId => $list) {
            $closest[$siteId] = $this->notFound()->suggest(Craft::$app->getSites()->getSiteById($siteId), $list);
        }

        return [
            'criteria' => $criteria,
            'total' => $found['total'],
            'page' => $page,
            'pages' => (int)ceil($found['total'] / self::PER_PAGE),
            'perPage' => self::PER_PAGE,
            'rows' => array_map(static fn(array $row): array => $row + [
                'site' => Craft::t('site', Craft::$app->getSites()->getSiteById($row['siteId'])?->getName() ?? ''),
                'lastVisit' => Dates::day($row['lastHit']),
                'closest' => $closest[$row['siteId']][$row['path']] ?? null,
            ], $found['rows']),
        ];
    }

    /**
     * What's at an address that visitors are sent to.
     *
     * @return array{state: string, text: string}|null
     */
    private function facts(string $target, ?int $siteId): ?array
    {
        if ($target === '') {
            return null;
        }
        if (preg_match('/\*|\$[0-9]/', $target)) {
            return ['state' => 'info', 'text' => Craft::t('quick-seo', 'Put together from each visitor’s address, so it can’t be checked here.')];
        }
        $site = $siteId !== null ? Craft::$app->getSites()->getSiteById($siteId) : Craft::$app->getSites()->getPrimarySite();
        $place = $site !== null ? Addresses::typed(explode('#', $target)[0], $site) : null;
        if ($place === null || $place['site'] === null) {
            return ['state' => 'info', 'text' => Craft::t('quick-seo', 'On another website, so it isn’t checked.')];
        }
        $page = PublicPages::find(ltrim($place['path'], '/'), $place['site']);
        if ($page !== null) {
            return ['state' => 'good', 'text' => Craft::t('quick-seo', '“{page}” is live', ['page' => $page->title])];
        }
        $answer = Plugin::getInstance()->getRedirects()->resolve($place['site'], $place['path'], $place['query']);
        if ($answer !== null) {
            return $answer['url'] !== null
                ? ['state' => 'info', 'text' => Craft::t('quick-seo', 'This address is redirected to {url}. Visitors go straight there.', ['url' => $answer['url']])]
                : ['state' => 'warn', 'text' => Craft::t('quick-seo', 'This address says that its page is gone.')];
        }

        return ['state' => 'warn', 'text' => Craft::t('quick-seo', 'No entry or category has this address. That’s fine for templates, routes and files.')];
    }

    /**
     * A new rule, filled in as far as the link to the form says it.
     */
    private function fresh(): Redirect
    {
        $sites = $this->editableSites();
        $siteId = (int)$this->request->getParam('siteId');
        $isKnown = in_array($siteId, array_column($sites, 'id'), true);

        return new Redirect([
            'source' => mb_substr((string)$this->request->getParam('source', ''), 0, Addresses::LENGTH),
            'target' => mb_substr((string)$this->request->getParam('target', ''), 0, Addresses::LENGTH) ?: null,
            'siteId' => match (true) {
                $isKnown => $siteId,
                $this->mayChangeAll() && count($sites) > 1 => null,
                default => (int)$this->requestedSite()->id,
            },
        ]);
    }

    private function rule(int $id): Redirect
    {
        $redirect = Plugin::getInstance()->getRedirects()->get($id) ?? throw new NotFoundHttpException(Craft::t('quick-seo', 'That redirect doesn’t exist any more.'));
        $siteIds = $this->siteIds();
        if ($siteIds !== null && !in_array($redirect->siteId, $siteIds, true)) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'You can’t change redirects for this site.'));
        }

        return $redirect;
    }

    /**
     * @return int[] The rules that were sent and that the user may change
     */
    private function changeableIds(): array
    {
        $this->requirePermission(Permissions::MANAGE_REDIRECTS);
        $siteIds = $this->siteIds();
        $ids = [];
        foreach (Plugin::getInstance()->getRedirects()->several($this->ids()) as $redirect) {
            if ($siteIds === null || in_array($redirect->siteId, $siteIds, true)) {
                $ids[] = (int)$redirect->id;
            }
        }
        if ($ids === []) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'That redirect doesn’t exist any more.'));
        }

        return $ids;
    }

    /**
     * @return int[]
     */
    private function ids(): array
    {
        $ids = (array)$this->request->getRequiredBodyParam('ids');
        if (count($ids) > self::MAX_IDS) {
            throw new BadRequestHttpException('Too many at once.');
        }

        return array_values(array_filter(array_map(static fn(mixed $id): int => is_scalar($id) ? (int)$id : 0, $ids)));
    }

    /**
     * The sites the user may make rules for; null for all of them, and for all at once.
     *
     * @return int[]|null
     */
    private function siteIds(): ?array
    {
        return $this->mayChangeAll() ? null : array_column($this->editableSites(), 'id');
    }

    private function mayChangeAll(): bool
    {
        return count($this->editableSites()) === count(Craft::$app->getSites()->getAllSites());
    }

    /**
     * The one site a list is for, if it is. The parameter isn't called `site`, which Craft adds to the control panel's
     * requests by itself.
     */
    private function filterSite(): ?Site
    {
        $handle = (string)$this->request->getParam('for', '');
        foreach ($this->editableSites() as $site) {
            if ($site->handle === $handle) {
                return $site;
            }
        }

        return null;
    }

    private function notFound(): NotFound
    {
        return Plugin::getInstance()->getNotFound();
    }

    /**
     * @param array<int|string, string> $labels
     * @return array<int, array{label: string, value: string}>
     */
    private static function options(array $labels): array
    {
        return array_map(static fn(int|string $value, string $label): array => ['label' => $label, 'value' => (string)$value], array_keys($labels), $labels);
    }
}

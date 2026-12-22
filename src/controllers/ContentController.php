<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\helpers\UrlHelper;
use craft\models\Site;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Csv;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\PageIndex;
use wedevstudios\quickseo\services\Previews;
use yii\base\Action;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * All pages of a site with their titles and descriptions, which can be changed right in the table.
 */
class ContentController extends BaseCpController
{
    private const PER_PAGE = 25;
    private const MAX_CHANGES = 100;

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!Permissions::can(Permissions::VIEW_OVERVIEW)) {
            $this->requirePermission(Permissions::BULK_EDIT);
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $site = $this->requestedSite();
        $index = Plugin::getInstance()->getPageIndex();
        $user = $this->user();
        $sources = $index->sourcesFor($user);
        $criteria = $this->criteria($sources);
        $page = max(1, (int)$this->request->getParam('page', 1));
        $found = $index->find($site->id, $criteria, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $counts = $index->counts($site->id, $sources);
        $canEdit = Permissions::can(Permissions::BULK_EDIT);

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Content'))
            ->selectedSubnavItem('content')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate('quick-seo/content/index', [
                'site' => $site,
                'sites' => $this->editableSites(),
                'criteria' => $criteria,
                'filters' => $this->filters($counts),
                'counts' => $counts,
                'places' => $this->places($sources),
                'sorts' => [
                    'changed' => Craft::t('quick-seo', 'Last changed'),
                    'title' => Craft::t('quick-seo', 'Name'),
                ] + ($counts['scored'] > 0 ? ['score' => Craft::t('quick-seo', 'Lowest score')] : []),
                'total' => $found['total'],
                'rows' => $this->rows($found['rows'], $site, $canEdit ? $user : null),
                'page' => $page,
                'pages' => (int)ceil($found['total'] / self::PER_PAGE),
                'perPage' => self::PER_PAGE,
                'canEdit' => $canEdit,
                'canHide' => $canEdit && Permissions::can(Permissions::EDIT_ADVANCED),
                'config' => [
                    'site' => $site->handle,
                    'saveUrl' => UrlHelper::actionUrl('quick-seo/content/save'),
                    'limits' => ['title' => Previews::TITLE_WIDTH, 'description' => Previews::DESCRIPTION_WIDTH],
                    'strings' => Previews::strings() + [
                        'missing' => Craft::t('quick-seo', 'Missing'),
                        'saved' => Craft::t('quick-seo', 'Changes saved.'),
                        'failed' => Craft::t('quick-seo', 'Some changes couldn’t be saved.'),
                        'oneChange' => Craft::t('quick-seo', '1 change not saved yet'),
                        'manyChanges' => Craft::t('quick-seo', '{number} changes not saved yet'),
                        'selected' => Craft::t('quick-seo', '{number} selected'),
                    ],
                ],
            ]);
    }

    /**
     * Saves changes to several pages. Each page is saved for itself: one that can't be saved doesn't hold up the rest.
     */
    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Permissions::BULK_EDIT);
        $site = $this->requestedSite();
        $changes = $this->request->getRequiredBodyParam('changes');
        if (!is_array($changes) || count($changes) > self::MAX_CHANGES) {
            throw new BadRequestHttpException('Too many changes at once.');
        }

        $user = $this->user();
        $sources = Plugin::getInstance()->getPageIndex()->sourcesFor($user);
        $answers = [];
        foreach ($changes as $id => $input) {
            $element = is_array($input) ? Craft::$app->getElements()->getElementById((int)$id, null, $site->id) : null;
            $error = match (true) {
                $element === null, !Compat::canView($element, $user) => Craft::t('quick-seo', 'That page doesn’t exist.'),
                default => Plugin::getInstance()->getPageEditor()->save($element, array_intersect_key($input, array_flip(['title', 'description', 'noindex'])), $user),
            };
            $answers[(int)$id] = $error === null ? $this->answer($element) : ['error' => $error];
        }

        return $this->asJson(['pages' => $answers, 'counts' => Plugin::getInstance()->getPageIndex()->counts($site->id, $sources)]);
    }

    /**
     * The pages the table shows now, all of them, as a file for a spreadsheet.
     */
    public function actionExport(): Response
    {
        $site = $this->requestedSite();
        $index = Plugin::getInstance()->getPageIndex();
        $criteria = $this->criteria($index->sourcesFor($this->user()));
        $labels = $this->places(null);
        $lines = [['ID', 'Site', 'URL', 'Name', 'Section', 'Search title', 'Title written by hand', 'Search description', 'Description from', 'Hidden from search', 'In sitemap', 'Score']];
        for ($offset = 0; ; $offset += 500) {
            $rows = $index->find($site->id, $criteria, 500, $offset)['rows'];
            foreach ($rows as $row) {
                $lines[] = [
                    $row['elementId'],
                    $site->handle,
                    Urls::page((string)$row['uri'], $site->id),
                    $row['name'],
                    $labels[$row['source']] ?? '',
                    $row['title'],
                    $row['titleSource'] === 'own' ? 'yes' : 'no',
                    $row['description'],
                    $row['descriptionSource'],
                    $row['noindex'] ? 'yes' : 'no',
                    $row['inSitemap'] ? 'yes' : 'no',
                    $row['score'],
                ];
            }
            if (count($rows) < 500) {
                break;
            }
        }

        return $this->response->sendContentAsFile(Csv::encode($lines), "seo-$site->handle-" . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    /**
     * @param string[]|null $sources
     * @return array{filter: ?string, search: string, source: ?string, sort: string, sources: string[]|null}
     */
    private function criteria(?array $sources): array
    {
        $text = fn(string $name): string => is_string($this->request->getParam($name)) ? trim($this->request->getParam($name)) : '';

        return [
            'filter' => in_array($text('show'), PageIndex::FILTERS, true) ? $text('show') : null,
            'search' => mb_substr($text('search'), 0, 100),
            'source' => isset($this->places($sources)[$text('source')]) ? $text('source') : null,
            'sort' => in_array($text('sort'), PageIndex::SORTS, true) ? $text('sort') : 'changed',
            'sources' => $sources,
        ];
    }

    /**
     * @param array<string, int> $counts
     * @return array<int, array{value: ?string, label: string, count: int}>
     */
    private function filters(array $counts): array
    {
        $filter = static fn(?string $value, string $label): array => ['value' => $value, 'label' => $label, 'count' => $counts[$value ?? 'all']];

        return array_values(array_filter([
            $filter(null, Craft::t('quick-seo', 'All pages')),
            $filter('no-description', Craft::t('quick-seo', 'No description')),
            $filter('same-title', Craft::t('quick-seo', 'Same title')),
            $filter('hidden', Craft::t('quick-seo', 'Hidden from search')),
            $counts['scored'] > 0 ? $filter('low-score', Craft::t('quick-seo', 'Low score')) : null,
        ]));
    }

    /**
     * What pages can belong to, by the index's name for it.
     *
     * @param string[]|null $sources
     * @return array<string, string>
     */
    private function places(?array $sources): array
    {
        $labels = [];
        foreach (Plugin::getInstance()->getDefaults()->places() as $list) {
            foreach ($list['places'] as $place) {
                $source = "{$place['scope']}:{$place['uid']}";
                if (!in_array($place['scope'], ['site', 'entryType'], true) && ($sources === null || in_array($source, $sources, true))) {
                    $labels[$source] = $place['label'];
                }
            }
        }

        return $labels;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param User|null $editor The user, when they may use the inputs
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $rows, Site $site, ?User $editor): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[$row['elementType']][] = $row['elementId'];
        }
        $elements = [];
        foreach ($ids as $type => $typeIds) {
            if (is_subclass_of($type, ElementInterface::class)) {
                foreach ($type::find()->id($typeIds)->siteId($site->id)->status(null)->all() as $element) {
                    $elements[$element->id] = $element;
                }
            }
        }
        $labels = $this->places(null);
        $list = [];
        foreach ($rows as $row) {
            $element = $elements[$row['elementId']] ?? null;
            if ($element === null) {
                continue;
            }
            $canEdit = $editor !== null && Plugin::getInstance()->getPageEditor()->canEdit($element, $editor);
            $list[] = $row + $this->answer($element) + [
                'place' => $labels[$row['source']] ?? '',
                'editUrl' => Compat::canView($element) ? $element->getCpEditUrl() : null,
                'canEdit' => $canEdit,
                'hasField' => SeoField::of($element) !== null,
                'isScheduled' => $row['liveFrom'] !== null && strtotime($row['liveFrom'] . ' UTC') > time(),
                'preview' => $canEdit ? Plugin::getInstance()->getPreviews()->texts($element) : null,
            ];
        }

        return $list;
    }

    /**
     * What an editor wrote for a page.
     *
     * @return array{own: array{title: string, description: string}, isHidden: bool}
     */
    private function answer(ElementInterface $element): array
    {
        $value = SeoField::valueOf($element);

        return [
            'own' => ['title' => (string)$value->title, 'description' => (string)$value->description],
            'isHidden' => $value->noindex ?? Plugin::getInstance()->getDefaults()->forElement($element)->flag('noindex'),
        ];
    }

    private function user(): User
    {
        return Craft::$app->getUser()->getIdentity() ?? throw new ForbiddenHttpException();
    }
}

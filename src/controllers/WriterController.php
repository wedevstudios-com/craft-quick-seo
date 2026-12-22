<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\helpers\UrlHelper;
use craft\models\Site;
use wedevstudios\quickseo\errors\AiException;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\ElementRows;
use wedevstudios\quickseo\helpers\Names;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Previews;
use wedevstudios\quickseo\services\Writer;
use yii\base\Action;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Texts written by AI: some to choose from in the SEO field, and suggestions for many pages that somebody reads
 * one by one. Nothing gets on a page before a user puts it there.
 */
class WriterController extends BaseCpController
{
    private const PER_PAGE = 25;
    private const MAX_PAGES = 100;

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::USE_AI);
        // All but the field's button are about many pages.
        if ($action->id !== 'options') {
            $this->requirePermission(Permissions::BULK_EDIT);
        }

        return true;
    }

    /**
     * Suggestions that wait for somebody to read them.
     */
    public function actionIndex(): Response
    {
        $site = $this->requestedSite();
        $sources = Plugin::getInstance()->getPageIndex()->sourcesFor($this->user());
        $counts = $this->writer()->counts($site->id, $sources);
        $total = $counts['ready'] + $counts['failed'];
        $pages = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int)$this->request->getParam('page', 1)));
        $problem = $this->writer()->problem();

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Suggestions'))
            ->selectedSubnavItem('content')
            ->crumbs([
                ['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo'],
                ['label' => Craft::t('quick-seo', 'Content'), 'url' => UrlHelper::cpUrl('quick-seo/content', ['site' => $site->handle])],
            ])
            ->contentTemplate('quick-seo/content/suggestions', [
                'site' => $site,
                'sites' => $this->editableSites(),
                'counts' => $counts,
                'total' => $total,
                'rows' => $this->rows($this->writer()->suggestions($site->id, $sources, self::PER_PAGE, ($page - 1) * self::PER_PAGE), $site),
                'page' => $page,
                'pages' => $pages,
                'perPage' => self::PER_PAGE,
                'problem' => $problem !== null ? AiException::explain($problem) : null,
                'config' => [
                    'site' => $site->handle,
                    'waiting' => $counts['waiting'],
                    'limits' => ['title' => Previews::TITLE_WIDTH, 'description' => Previews::DESCRIPTION_WIDTH],
                    'strings' => [
                        'failed' => Craft::t('quick-seo', 'That didn’t work. Try again.'),
                        'width' => Previews::strings()['width'],
                        'long' => Previews::strings()['long'],
                        'reads' => Craft::t('quick-seo', 'Reads: {text}'),
                    ],
                ],
            ]);
    }

    /**
     * Some texts to choose from, for one property of a page that somebody is working on.
     */
    public function actionOptions(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $property = (string)$this->request->getRequiredBodyParam('property');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');
        if (!in_array($property, Writer::PROPERTIES, true)) {
            throw new BadRequestHttpException('Unknown property.');
        }
        $element = Craft::$app->getElements()->getElementById((int)$this->request->getRequiredBodyParam('elementId'), null, $siteId);
        if ($element === null) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'Page not found.'));
        }
        $this->requireEditable($element);
        try {
            $options = $this->writer()->options($element, $property, $this->user());
        } catch (AiException $e) {
            return $this->asFailure(AiException::explain($e->reason));
        }

        return $this->asSuccess(
            Craft::t('quick-seo', '{number, plural, one{One suggestion.} other{# suggestions.}}', ['number' => count($options)]),
            ['options' => $options],
        );
    }

    /**
     * Has a text written for each of some pages, in the background.
     */
    public function actionRequest(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $site = $this->requestedSite();
        $ids = array_filter(array_map(intval(...), (array)$this->request->getRequiredBodyParam('ids')));
        $properties = array_intersect(Writer::PROPERTIES, (array)$this->request->getRequiredBodyParam('properties'));
        if ($ids === [] || $properties === [] || count($ids) > self::MAX_PAGES) {
            throw new BadRequestHttpException('Choose up to ' . self::MAX_PAGES . ' pages.');
        }
        $problem = $this->writer()->problem();
        if ($problem !== null) {
            return $this->asFailure(AiException::explain($problem));
        }
        $user = $this->user();
        $elements = array_filter(
            array_map(static fn(int $id): ?ElementInterface => Craft::$app->getElements()->getElementById($id, null, $site->id), $ids),
            static fn(?ElementInterface $element): bool => $element !== null && Compat::canView($element, $user),
        );
        $result = $this->writer()->request($elements, $properties, $user);
        $message = $result['asked'] > 0
            ? Craft::t('quick-seo', '{number, plural, one{One text is} other{# texts are}} being written.', ['number' => $result['asked']])
            : Craft::t('quick-seo', 'There’s nothing to write.');
        if ($result['protected'] > 0) {
            $message .= ' ' . Craft::t('quick-seo', '{number, plural, one{One page is} other{# pages are}} left out: hidden from search, or not open to visitors.', ['number' => $result['protected']]);
        }

        return $result['asked'] > 0 ? $this->asSuccess($message, $this->progress($site)) : $this->asFailure($message);
    }

    public function actionProgress(): Response
    {
        $this->requireAcceptsJson();

        return $this->asJson($this->progress($this->requestedSite()));
    }

    /**
     * Puts a suggestion on its page, as it was written or as somebody has changed it.
     */
    public function actionAccept(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $site = $this->requestedSite();
        $problem = $this->writer()->accept((int)$this->request->getRequiredBodyParam('id'), $site->id, $this->user(), (string)$this->request->getRequiredBodyParam('text'));

        return $problem === null
            ? $this->asSuccess(Craft::t('quick-seo', 'Saved on the page.'), $this->progress($site))
            : $this->asFailure($problem);
    }

    public function actionDismiss(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $site = $this->requestedSite();
        $ids = array_map(intval(...), (array)$this->request->getRequiredBodyParam('ids'));
        if (count($ids) > self::MAX_PAGES) {
            throw new BadRequestHttpException('Too many at once.');
        }
        $count = $this->writer()->dismiss($ids, $site->id, $this->user());

        return $count > 0
            ? $this->asSuccess(Craft::t('quick-seo', '{number, plural, one{Dismissed.} other{# suggestions dismissed.}}', ['number' => $count]), $this->progress($site))
            : $this->asFailure(Craft::t('quick-seo', 'This suggestion isn’t there any more.'));
    }

    /**
     * @param array<int, array{id: int, elementId: int, elementType: string, property: string, state: string, text: ?string, problem: ?string}> $suggestions
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $suggestions, Site $site): array
    {
        $plugin = Plugin::getInstance();
        $user = $this->user();
        $elements = ElementRows::load($suggestions, (int)$site->id);
        $pages = [];
        $rows = [];
        foreach ($suggestions as $row) {
            $element = $elements[$row['elementId']] ?? null;
            if ($element === null || !Compat::canView($element, $user)) {
                continue;
            }
            $id = (int)$element->id;
            $pages[$id] ??= $plugin->getPages()->subject($element)->page;
            $now = [
                'title' => $pages[$id]->title,
                'description' => $pages[$id]->description,
                'socialTitle' => $pages[$id]->social['title'] ?? '',
                'socialDescription' => $pages[$id]->social['description'] ?? '',
            ][$row['property']] ?? '';
            $rows[] = [
                'id' => $row['id'],
                'elementId' => $id,
                'name' => $element->getUiLabel(),
                'editUrl' => $element->getCpEditUrl(),
                'property' => $row['property'],
                'label' => Names::of($row['property']),
                'now' => is_string($now) ? $now : '',
                'text' => $row['state'] === Writer::READY ? (string)$row['text'] : null,
                'problem' => $row['state'] === Writer::FAILED ? AiException::explain((string)$row['problem']) : null,
                'values' => $plugin->getPreviews()->texts($element)['values'],
                'canEdit' => $plugin->getPageEditor()->canEdit($element, $user),
            ];
        }

        return $rows;
    }

    /**
     * @return array{waiting: int, ready: int, failed: int, text: string}
     */
    private function progress(Site $site): array
    {
        $counts = $this->writer()->counts($site->id, Plugin::getInstance()->getPageIndex()->sourcesFor($this->user()));

        return $counts + ['text' => Craft::t('quick-seo', '{number, plural, one{One text is} other{# texts are}} still being written.', ['number' => $counts['waiting']])];
    }

    private function requireEditable(ElementInterface $element): void
    {
        if (!in_array((int)$element->siteId, array_map(intval(...), Craft::$app->getSites()->getEditableSiteIds()), true) || !Compat::canView($element) || !Plugin::getInstance()->getPageEditor()->canEdit($element, $this->user())) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'User is not authorized to perform this action.'));
        }
    }

    private function writer(): Writer
    {
        return Plugin::getInstance()->getWriter();
    }

    private function user(): User
    {
        return Craft::$app->getUser()->getIdentity() ?? throw new ForbiddenHttpException();
    }
}

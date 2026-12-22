<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\web\View;
use wedevstudios\quickseo\audit\Kinds;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\ElementRows;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\AuditIssues;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Checks a page again while someone works on it.
 */
class AnalysisController extends BaseCpController
{
    /**
     * What the SEO field shows about an element as it's saved now, which can be the user's draft.
     */
    public function actionPage(): Response
    {
        $element = $this->element();

        return $this->asJson([
            'config' => Plugin::getInstance()->getPreviews()->forElement($element),
            'analysis' => Plugin::getInstance()->getAnalysis()->forEditor($element),
        ]);
    }

    /**
     * The links to and from a page, and which ones would make sense.
     */
    public function actionLinks(): Response
    {
        $element = $this->element();
        if ($element->uri === null) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'Page not found.'));
        }
        $plugin = Plugin::getInstance();
        $links = $plugin->getLinks();
        $siteId = (int)$element->siteId;
        $user = Craft::$app->getUser()->getIdentity();
        $sources = $user !== null ? $plugin->getPageIndex()->sourcesFor($user) : [];
        $canSee = static fn(array $row): bool => $sources === null || in_array($row['source'], $sources, true);
        $to = $links->to($element);
        $pages = array_filter($to['pages'], $canSee);
        $mentions = array_filter($links->mentions($element), static fn(array $found): bool => $canSee($found['row']));
        $targets = $links->targets($element);
        $names = ElementRows::describe([...$pages, ...array_column($mentions, 'row'), ...array_column($targets, 'row')], $siteId);
        $name = static fn(array $row): array => ($names[(int)$row['elementId']] ?? ['title' => (string)$row['uri'], 'editUrl' => null]) + ['url' => Urls::page((string)$row['uri'], $siteId)];
        $suggest = static fn(array $found): array => $name($found['row']) + ['passage' => $found['passage'], 'phrase' => $found['phrase']];
        $problems = array_filter(
            $plugin->getAuditIssues()->ofPage($siteId, (int)$element->getCanonicalId()),
            static fn(array $issue): bool => in_array($issue['kind'], ['broken-link', 'detour'], true),
        );

        return $this->asJson(['html' => Compat::view()->renderTemplate('quick-seo/_field/links', [
            'total' => $to['total'],
            'isInTemplates' => $to['isInTemplates'],
            'pages' => array_map($name, array_values($pages)),
            'problems' => array_map(static fn(array $issue): array => ['level' => Kinds::level($issue['kind']), 'url' => (string)($issue['data']['url'] ?? ''), 'detail' => AuditIssues::detail($issue)], $problems),
            'mentions' => array_map($suggest, array_values($mentions)),
            'targets' => array_map($suggest, $targets),
            'hasKeywords' => $links->hasKeywords($element),
        ], View::TEMPLATE_MODE_CP)]);
    }

    /**
     * The element a request is about, when the user may see it.
     */
    private function element(): ElementInterface
    {
        $this->requireAcceptsJson();
        $id = (int)$this->request->getRequiredParam('elementId');
        $siteId = (int)$this->request->getRequiredParam('siteId');
        $element = Craft::$app->getElements()->getElementById($id, null, $siteId);
        if ($element === null || SeoField::of($element) === null) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'Page not found.'));
        }
        if (!in_array($siteId, Craft::$app->getSites()->getEditableSiteIds(), false) || !Compat::canView($element)) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'User is not authorized to perform this action.'));
        }

        return $element;
    }
}

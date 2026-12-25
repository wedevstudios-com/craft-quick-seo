<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use yii\web\Response;

/**
 * Shows what any page of the site tells search engines and social networks.
 */
class InspectorController extends BaseCpController
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Permissions::VIEW_OVERVIEW);
        $url = trim((string)$this->request->getQueryParam('url', ''));

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Audit'))
            ->selectedSubnavItem('audit')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate('quick-seo/_inspector/index', [
                'tab' => 'inspector',
                'site' => $this->requestedSite(),
                'sites' => [],
                'config' => [],
                'url' => $url,
                'result' => $url !== '' ? Plugin::getInstance()->getInspector()->inspect($url) : null,
                'sourceLabels' => self::sourceLabels(),
            ]);
    }

    /**
     * @return array<string, string>
     */
    private static function sourceLabels(): array
    {
        $labels = [
            'field' => Craft::t('quick-seo', 'SEO field'),
            'content' => Craft::t('quick-seo', 'The page’s content'),
            'url' => Craft::t('quick-seo', 'The page’s URL'),
            'template' => Craft::t('quick-seo', 'Its template, or an old copy'),
            'builtIn' => Craft::t('quick-seo', 'Quick SEO’s default'),
        ];
        foreach ([
            'entryType' => Craft::t('quick-seo', 'Entry type defaults'),
            'section' => Craft::t('quick-seo', 'Section defaults'),
            'productType' => Craft::t('quick-seo', 'Product type defaults'),
            'categoryGroup' => Craft::t('quick-seo', 'Category group defaults'),
            'site' => Craft::t('quick-seo', 'Site defaults'),
        ] as $source => $label) {
            $labels[$source] = $label;
            $labels["$source:site"] = $label;
        }

        return $labels;
    }
}

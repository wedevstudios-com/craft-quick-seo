<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\commerce\elements\Product;
use craft\elements\Category;
use craft\elements\Entry;
use craft\events\DefineAttributeHtmlEvent;
use craft\events\RegisterElementTableAttributesEvent;
use craft\helpers\Html;
use wedevstudios\quickseo\Plugin;

/**
 * Columns for Craft's own lists of entries, categories and products.
 */
final class IndexColumns
{
    private const PREFIX = 'quickSeo:';

    public static function register(): void
    {
        foreach ([Entry::class, Category::class, Product::class] as $type) {
            ClassEvents::on($type, Element::EVENT_REGISTER_TABLE_ATTRIBUTES, static function(RegisterElementTableAttributesEvent $event): void {
                if (Permissions::can(Permissions::VIEW_OVERVIEW)) {
                    $event->tableAttributes += [
                        self::PREFIX . 'score' => ['label' => Craft::t('quick-seo', 'SEO score')],
                        self::PREFIX . 'title' => ['label' => Craft::t('quick-seo', 'Search title')],
                        self::PREFIX . 'description' => ['label' => Craft::t('quick-seo', 'Search description')],
                        self::PREFIX . 'visibility' => ['label' => Craft::t('quick-seo', 'In search results')],
                    ];
                }
            });
            ClassEvents::on($type, Element::EVENT_DEFINE_ATTRIBUTE_HTML, static function(DefineAttributeHtmlEvent $event): void {
                if (str_starts_with($event->attribute, self::PREFIX)) {
                    /** @var ElementInterface $element */
                    $element = $event->sender;
                    $event->html = Permissions::can(Permissions::VIEW_OVERVIEW) ? self::html($element, substr($event->attribute, strlen(self::PREFIX))) : '';
                }
            });
        }
    }

    private static function html(ElementInterface $element, string $column): string
    {
        $row = Plugin::getInstance()->getPageIndex()->rowFor($element);
        if ($row === null) {
            return '';
        }
        $quiet = static fn(string $text): string => Html::tag('span', Html::encode($text), ['class' => 'light']);

        return match ($column) {
            'title' => $row['titleSource'] === 'own' ? Html::encode($row['title']) : $quiet($row['title']),
            'description' => match ($row['descriptionSource']) {
                'own' => Html::encode($row['description']),
                'default', 'summary' => $quiet($row['description']),
                default => $quiet(Craft::t('quick-seo', 'Missing')),
            },
            'visibility' => match (true) {
                $row['noindex'] => Html::encode(Craft::t('quick-seo', 'Hidden')),
                $row['isCopy'] => Html::encode(Craft::t('quick-seo', 'Copy of another page')),
                default => Html::encode(Craft::t('quick-seo', 'Shown')),
            },
            'score' => $row['score'] === null
                ? $quiet(Craft::t('quick-seo', 'Not scored yet'))
                : Html::tag('strong', (string)$row['score']) . ' ' . Html::encode(self::scoreLabel($row['score'])),
            default => '',
        };
    }

    public static function scoreLabel(int $score): string
    {
        return match (true) {
            $score >= \wedevstudios\quickseo\services\PageIndex::GOOD_SCORE => Craft::t('quick-seo', 'Good'),
            $score >= \wedevstudios\quickseo\services\PageIndex::FAIR_SCORE => Craft::t('quick-seo', 'Needs work'),
            default => Craft::t('quick-seo', 'Poor'),
        };
    }
}

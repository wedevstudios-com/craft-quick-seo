<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\Plugin;

/**
 * Fills in the placeholders in title and description templates, such as `{title} {separator} {site.name}`.
 *
 * This is a fixed list, not a template language: nothing in a template is ever run, and what a placeholder
 * brings in isn't looked at for more placeholders. `{a|b}` takes the first that has a value.
 */
class Placeholders extends Component
{
    private const PATTERN = '/\{([a-z][a-zA-Z0-9.:_]*(?:\|[a-z][a-zA-Z0-9.:_]*)*)\}/';

    /**
     * The placeholders with what they stand for, for the settings screens.
     *
     * @return array<string, string>
     */
    public static function definitions(): array
    {
        return [
            'title' => Craft::t('quick-seo', 'The page’s title'),
            'site.name' => Craft::t('quick-seo', 'The site’s name'),
            'site.description' => Craft::t('quick-seo', 'The site’s description'),
            'separator' => Craft::t('quick-seo', 'The separator'),
            'page' => Craft::t('quick-seo', '“Page 2” on the second page of a list, and so on'),
            'parent.title' => Craft::t('quick-seo', 'The title of the page above it'),
            'section.name' => Craft::t('quick-seo', 'The section, product type or category group'),
            'type.name' => Craft::t('quick-seo', 'The entry type'),
            'author.name' => Craft::t('quick-seo', 'The author’s name'),
            'date' => Craft::t('quick-seo', 'The post date'),
            'date.updated' => Craft::t('quick-seo', 'The date of the last change'),
            'year' => Craft::t('quick-seo', 'This year'),
            'text' => Craft::t('quick-seo', 'The start of the page’s text'),
            'field:handle' => Craft::t('quick-seo', 'The text of one of the page’s fields'),
        ];
    }

    /**
     * The placeholders in a template that don't exist.
     *
     * @return string[]
     */
    public function unknown(string $template): array
    {
        $known = array_diff(array_keys(self::definitions()), ['field:handle']);
        $unknown = [];
        preg_match_all(self::PATTERN, $template, $matches);
        foreach ($matches[1] as $names) {
            foreach (explode('|', $names) as $name) {
                if (!in_array($name, $known, true) && !preg_match('/^field:[a-zA-Z][a-zA-Z0-9_]*$/', $name)) {
                    $unknown[] = $name;
                }
            }
        }

        return array_values(array_unique($unknown));
    }

    /**
     * @param array{element?: ?ElementInterface, siteId: int, separator?: string, page?: int, title?: string} $context
     */
    public function render(string $template, array $context): string
    {
        $separator = $context['separator'] ?? '–';
        $parts = [];
        $offset = 0;
        preg_match_all(self::PATTERN, $template, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as $i => [$placeholder, $position]) {
            $parts[] = substr($template, $offset, $position - $offset);
            $offset = $position + strlen($placeholder);
            foreach (explode('|', $matches[1][$i][0]) as $name) {
                // A marker, so separators next to an empty value can be found and left out.
                $value = $name === 'separator' ? "\x00" : $this->value($name, $context);
                if ($value !== '') {
                    $parts[] = $value;
                    break;
                }
            }
        }
        $parts[] = substr($template, $offset);

        $text = (string)preg_replace('/\s+/u', ' ', implode('', $parts));
        $text = (string)preg_replace('/\x00(?:\s*\x00)+/', "\x00", $text);
        $text = trim((string)preg_replace('/^\s*\x00|\x00\s*$/', '', trim($text)));

        return str_replace("\x00", $separator, $text);
    }

    /**
     * @param array{element?: ?ElementInterface, siteId: int, separator?: string, page?: int, title?: string} $context
     */
    private function value(string $name, array $context): string
    {
        $element = $context['element'] ?? null;
        $siteId = $context['siteId'];
        if (str_starts_with($name, 'field:')) {
            return $element !== null ? Plugin::getInstance()->getContent()->fieldText($element, substr($name, 6)) : '';
        }

        $value = match ($name) {
            'title' => $context['title'] ?? ($element !== null ? (string)$element->title : ''),
            'site.name' => $this->siteName($siteId),
            'site.description' => Plugin::getInstance()->getIdentities()->get($siteId)->description,
            'page' => ($context['page'] ?? 1) > 1 ? $this->pageLabel($context['page'], $siteId) : '',
            'parent.title' => $element !== null ? $this->parentTitle($element) : '',
            'section.name' => $element !== null ? $this->groupName($element) : '',
            'type.name' => $element instanceof Entry ? Craft::t('site', $element->getType()->name) : '',
            'author.name' => $element !== null ? implode(', ', Plugin::getInstance()->getContent()->authors($element)) : '',
            'date' => $element !== null ? $this->date($element->postDate ?? $element->dateCreated, $siteId) : '',
            'date.updated' => $element !== null ? $this->date($element->dateUpdated, $siteId) : '',
            'year' => DateTimeHelper::now()->format('Y'),
            'text' => $element !== null ? Text::truncate(Plugin::getInstance()->getContent()->firstText($element), 155) : '',
            default => '',
        };

        return Text::plain($value);
    }

    /**
     * The site's name for search engines: its identity's, or the Craft site's.
     */
    public function siteName(int $siteId): string
    {
        $name = Plugin::getInstance()->getIdentities()->get($siteId)->name;

        return $name !== '' ? $name : (string)Craft::$app->getSites()->getSiteById($siteId)?->getName();
    }

    private function pageLabel(int $page, int $siteId): string
    {
        return Compat::withLanguage(
            Craft::$app->getSites()->getSiteById($siteId)?->language,
            static fn(): string => Craft::t('quick-seo', 'Page {number}', ['number' => $page]),
        );
    }

    private function parentTitle(ElementInterface $element): string
    {
        if ($element instanceof NestedElementInterface && $element->getOwnerId() !== null) {
            return (string)$element->getOwner()?->title;
        }

        return (string)$element->getParent()?->title;
    }

    private function groupName(ElementInterface $element): string
    {
        $name = match (true) {
            $element instanceof Entry => $element->getSection()?->name,
            $element instanceof \craft\elements\Category => $element->getGroup()->name,
            is_a($element, 'craft\commerce\elements\Product') => $element->getType()->name,
            default => null,
        };

        return $name !== null ? Craft::t('site', $name) : '';
    }

    private function date(mixed $date, int $siteId): string
    {
        if (!$date instanceof \DateTime) {
            return '';
        }

        return Compat::withLanguage(
            Craft::$app->getSites()->getSiteById($siteId)?->language,
            static fn(): string => (string)Craft::$app->getFormatter()->asDate($date, 'long'),
        );
    }
}

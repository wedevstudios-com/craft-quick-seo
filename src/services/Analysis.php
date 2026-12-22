<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Entry;
use DateTime;
use ReflectionClass;
use wedevstudios\quickseo\analysis\Check;
use wedevstudios\quickseo\analysis\Language;
use wedevstudios\quickseo\analysis\Messages;
use wedevstudios\quickseo\analysis\Reader;
use wedevstudios\quickseo\analysis\Report;
use wedevstudios\quickseo\analysis\SearchChecks;
use wedevstudios\quickseo\analysis\Structure;
use wedevstudios\quickseo\analysis\TextChecks;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Subject;

/**
 * Checks what a page says and how it's written, and gives it one score.
 *
 * The text comes from the element's own fields, for the site the element was loaded for. Nothing is rendered, so
 * what a template adds isn't seen, and checks an entry can't pass with the fields it has are left out.
 */
class Analysis extends Component
{
    /** @var string[]|null */
    private ?array $hosts = null;

    /**
     * @param array<string, mixed>|null $summary What {@see Pages::summary()} said, if it's known already
     */
    public function forElement(ElementInterface $element, ?array $summary = null): Report
    {
        $summary ??= Plugin::getInstance()->getPages()->summary($element);
        [$facts, $checks, $ease, $structure] = $this->readText($element);
        $page = [
            'title' => $summary['title'],
            'description' => $summary['description'],
            'descriptionSource' => $summary['descriptionSource'],
            'keywords' => SeoField::valueOf($element)->keywords,
        ];

        return new Report([...SearchChecks::run($page, $facts), ...$checks], SearchChecks::others($page, $facts), $ease, $structure->words, [...array_values($structure->internalLinks), ...array_values($structure->externalLinks)]);
    }

    /**
     * What the SEO field needs to check a page while someone types: the checks of the text, and what the others
     * have to know about it.
     *
     * @return array{facts: array<string, mixed>, checks: array<int, array<string, mixed>>}
     */
    public function forEditor(ElementInterface $element): array
    {
        [$facts, $checks] = $this->readText($element);

        return [
            'facts' => $facts,
            'checks' => array_map(static fn(Check $check): array => [
                'id' => $check->id,
                'state' => $check->state,
                'images' => array_map(self::openable(...), $check->images),
            ] + Messages::of($check), $checks),
        ];
    }

    /**
     * An image for the field to show. It has no ID when opening it wouldn't help: because the user may not, or
     * because its volume has no field for the alternative text, which `note` says then.
     *
     * @param array{id: ?int, name: string, place: string} $image
     * @return array{id: ?int, name: string, place: string, note: string}
     */
    private static function openable(array $image): array
    {
        $asset = $image['id'] !== null ? Asset::find()->id($image['id'])->siteId('*')->unique()->one() : null;
        $hasField = $asset instanceof Asset && $asset->getFieldLayout()?->isFieldIncluded('alt');

        return [
            'id' => $hasField && Compat::canView($asset) ? $image['id'] : null,
            'note' => $asset instanceof Asset && !$hasField
                ? Craft::t('quick-seo', 'Images of the volume “{volume}” have no field for it. An admin can add “Alternative Text” to the volume’s field layout.', ['volume' => Craft::t('site', $asset->getVolume()->name)])
                : '',
        ] + $image;
    }

    /**
     * What an element's own fields say, in order.
     */
    public function read(ElementInterface $element): Structure
    {
        return Reader::read($element, Plugin::getInstance()->getContent(), $this->hosts());
    }

    /**
     * What never changes while someone types.
     *
     * @return array{weights: array<string, int>, good: int, fair: int, imageType: string, messages: array<string, array{string, string}>, strings: array<string, mixed>}
     */
    public function rules(): array
    {
        return ['weights' => Check::WEIGHTS, 'good' => PageIndex::GOOD_SCORE, 'fair' => PageIndex::FAIR_SCORE, 'imageType' => (new ReflectionClass(Asset::class))->getName(), 'messages' => Messages::templates(), 'strings' => Messages::strings()];
    }

    /**
     * @return array{array{address: ?string, intro: string, sentences: string[], headings: string[], alts: string[], forms: array<int, array{string, string}>}, Check[], ?int, Structure}
     */
    private function readText(ElementInterface $element): array
    {
        $content = Plugin::getInstance()->getContent();
        $language = Language::of((string)$element->getSite()->language);
        $structure = $this->read($element);
        $uri = (string)$element->uri;
        // The home page's address has no words, and a new draft has none of its own yet.
        $address = $uri !== '' && $uri !== Element::HOMEPAGE_URI && !str_contains($uri, '__temp_') ? $uri : null;
        $type = Subject::typeFor($element, SeoField::valueOf($element)->schemaType ?? Plugin::getInstance()->getDefaults()->forElement($element)->text('schemaType'));
        $isArticle = $element instanceof Entry && in_array($type, Schemas::ARTICLES, true);
        $changed = $element->dateUpdated ?? new DateTime();
        $age = (new DateTime())->diff($changed);
        $checks = new TextChecks($structure, $language, $isArticle ? $content->authors($element) : null, $age->y * 12 + $age->m);

        return [SearchChecks::facts($structure, $address, $language), $checks->run(), $checks->ease(), $structure];
    }

    /**
     * After a site was saved.
     */
    public function forgetSites(): void
    {
        $this->hosts = null;
    }

    /**
     * @return string[]
     */
    private function hosts(): array
    {
        return $this->hosts ??= array_values(array_unique(array_filter(array_map(
            static fn(object $site): string => strtolower((string)parse_url((string)$site->getBaseUrl(), PHP_URL_HOST)),
            Craft::$app->getSites()->getAllSites(),
        ))));
    }
}

<?php

namespace wedevstudios\quickseo\fields;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\helpers\Html;
use GraphQL\Type\Definition\Type;
use wedevstudios\quickseo\gql\Types;
use wedevstudios\quickseo\helpers\Actor;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Catalogue;
use wedevstudios\quickseo\schema\Subject;
use yii\db\Schema;

/**
 * The SEO field: what an editor sets for one page. Craft stores it as JSON with the rest of the element's
 * content, so drafts, revisions, propagation and translation work as for any field.
 */
class SeoField extends SeoFieldBase
{
    public static function displayName(): string
    {
        return Craft::t('quick-seo', 'SEO');
    }

    public static function icon(): string
    {
        return 'magnifying-glass-chart';
    }

    public static function phpType(): string
    {
        return '\\' . SeoValue::class;
    }

    /**
     * The parts of the value that queries can use, such as “noindex pages”.
     *
     * @return array<string, string>
     */
    public static function dbType(): array
    {
        return [
            'title' => Schema::TYPE_TEXT,
            'description' => Schema::TYPE_TEXT,
            'canonical' => Schema::TYPE_TEXT,
            'noindex' => Schema::TYPE_BOOLEAN,
            'sitemap' => Schema::TYPE_BOOLEAN,
            'socialImage' => Schema::TYPE_INTEGER,
        ];
    }

    /**
     * A page has one title, so an element has one SEO field.
     */
    public static function isMultiInstance(): bool
    {
        return false;
    }

    public static function isRequirable(): bool
    {
        return false;
    }

    /**
     * The SEO field in an element's field layout, if it has one.
     */
    public static function of(ElementInterface $element): ?self
    {
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof self) {
                return $field;
            }
        }

        return null;
    }

    /**
     * What the field's values are stored under for elements with a layout; null when it has no SEO field.
     */
    public static function layoutElementUid(int $layoutId): ?string
    {
        foreach (Craft::$app->getFields()->getLayoutById($layoutId)?->getCustomFields() ?? [] as $field) {
            if ($field instanceof self) {
                return $field->layoutElement?->uid;
            }
        }

        return null;
    }

    /**
     * What an editor set for an element; empty when its layout has no SEO field.
     */
    public static function valueOf(ElementInterface $element): SeoValue
    {
        $field = self::of($element);

        return $field !== null ? SeoValue::from($element->getFieldValue($field->handle)) : new SeoValue();
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return SeoValue::from($value);
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        $value = SeoValue::from($value);

        return $value->isEmpty() ? null : $value->toArray();
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        return SeoValue::from($value)->isEmpty();
    }

    /**
     * Applies what a user may change to what's there. Values that aren't in the input keep what they had, and
     * so do values the user has no permission for.
     */
    public function applyInput(mixed $input, SeoValue $current, ?User $user = null): SeoValue
    {
        if ($input instanceof SeoValue) {
            $input = $input->all();
        }
        if (!is_array($input)) {
            return $current;
        }
        if (!Permissions::can(Permissions::EDIT_ADVANCED, $user)) {
            $input = array_diff_key($input, array_flip(SeoValue::ADVANCED));
        }
        if (!Permissions::can(Permissions::EDIT_CUSTOM_SCHEMA, $user)) {
            $input = array_diff_key($input, array_flip(SeoValue::CUSTOM_SCHEMA));
        }

        return $current->with($input);
    }

    public function beforeElementSave(ElementInterface $element, bool $isNew): bool
    {
        if (!parent::beforeElementSave($element, $isNew)) {
            return false;
        }
        $plugin = Plugin::getInstance();
        if (Actor::isAssistant()) {
            $problem = $plugin->getAssistants()->problemWith($element, $this);
            if ($problem !== null) {
                Compat::addError($element, $this->handle, $problem);

                return false;
            }
        }
        $plugin->getActivity()->noteBefore($element, $this);

        return true;
    }

    public function afterElementSave(ElementInterface $element, bool $isNew): void
    {
        parent::afterElementSave($element, $isNew);
        Plugin::getInstance()->getActivity()->noteAfter($element, $this);
    }

    public function getSearchKeywords(mixed $value, ElementInterface $element): string
    {
        $value = SeoValue::from($value);

        return implode(' ', array_filter([$value->title, $value->description, ...$value->keywords]));
    }

    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        $value = SeoValue::from($value);

        return Html::encode($value->title ?? $value->description ?? '');
    }

    /**
     * What the field accepts, for AI assistants that write entries through Craft's MCP server.
     *
     * @return array<string, mixed>
     */
    public function getInputSchema(): array
    {
        $text = static fn(string $description): array => ['type' => 'string', 'description' => $description];
        $flag = static fn(string $description): array => ['type' => ['boolean', 'null'], 'description' => "$description Null takes the site’s default."];

        return [
            'type' => 'object',
            'description' => 'Search and social settings of the page. Everything is optional: what is left out comes from the site’s defaults, which usually suit the page.',
            'additionalProperties' => false,
            'properties' => [
                'title' => $text('The whole title for search results, about 60 characters.'),
                'description' => $text('The description for search results, one or two sentences of up to about 155 characters.'),
                'keywords' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => SeoValue::MAX_KEYWORDS, 'description' => 'Focus keywords for the content analysis. They aren’t output.'],
                'socialTitle' => $text('The title on social media, when it should differ from the title.'),
                'socialDescription' => $text('The description on social media, when it should differ.'),
                'socialImage' => ['type' => ['integer', 'null'], 'description' => 'The ID of an image asset for social media.'],
                'breadcrumbTitle' => $text('A shorter title for breadcrumbs.'),
                'schemaType' => $text('The structured data type of the page, such as Article or Event. Needs permission.'),
                'canonical' => $text('The URL of the original when this page is a copy. Needs permission.'),
                'noindex' => $flag('Keeps the page out of search results. Needs permission.'),
                'nofollow' => $flag('Asks search engines not to follow the page’s links. Needs permission.'),
                'noimageindex' => $flag('Keeps the page’s images out of image search. Needs permission.'),
                'nosnippet' => $flag('Shows no text from the page in search results. Needs permission.'),
                'sitemap' => $flag('Whether the page is in the sitemap. Needs permission.'),
                'customSchema' => $text('Extra JSON-LD. Needs permission.'),
            ],
        ];
    }

    public function getContentGqlType(): Type|array
    {
        return Types::seoValue();
    }

    public function getContentGqlMutationArgumentType(): Type|array
    {
        return [
            'name' => $this->handle,
            'type' => Types::seoValueInput(),
            'description' => $this->instructions,
        ];
    }

    protected function problemsWith(ElementInterface $element): array
    {
        return Plugin::getInstance()->getPages()->problems(SeoValue::from($element->getFieldValue($this->handle)));
    }

    /**
     * The tab with a property, to open the one with a problem.
     */
    private static function tabOf(string $property): string
    {
        return match ($property) {
            'canonical', 'customSchema' => 'advanced',
            'socialTitle', 'socialDescription' => 'social',
            default => 'search',
        };
    }

    protected function valueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        $current = $element !== null ? SeoValue::from($element->getFieldValue($this->handle)) : new SeoValue();

        return $this->applyInput($value, $current);
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        if ($element === null) {
            return '';
        }
        $plugin = Plugin::getInstance();
        $defaults = $plugin->getDefaults()->forElement($element);
        $types = Catalogue::labels();
        $defaultType = Subject::typeFor($element, $defaults->text('schemaType'));

        return Compat::view()->renderTemplate('quick-seo/_field/input', [
            'field' => $this,
            'element' => $element,
            'value' => SeoValue::from($value),
            'defaults' => $defaults,
            'preview' => $plugin->getPreviews()->forElement($element),
            'rules' => $plugin->getAnalysis()->rules(),
            'analysis' => $plugin->getAnalysis()->forEditor($element),
            'googlePage' => self::isInGoogle($element) ? $element->getCanonicalId() : null,
            'hasLinks' => $element->id !== null && !$element->getIsUnpublishedDraft() && $element->uri !== null,
            'canWrite' => $element->id !== null && $element->uri !== null && $plugin->getWriter()->isFor(),
            'canEditAdvanced' => Permissions::can(Permissions::EDIT_ADVANCED),
            'canEditSchema' => Permissions::can(Permissions::EDIT_CUSTOM_SCHEMA),
            'maxKeywords' => SeoValue::MAX_KEYWORDS,
            'schemaTypes' => $types,
            'defaultSchemaLabel' => $types[$defaultType ?? ''] ?? Craft::t('quick-seo', 'None'),
            'schemaProblems' => $element->id !== null ? $plugin->getSchemas()->problems($element) : [],
            'selectedTab' => isset(Compat::errors($element)[$this->handle]) ? self::tabOf((string)array_key_first($this->problemsWith($element))) : 'search',
        ]);
    }

    /**
     * Whether Search Console can know anything about a page that the user may see.
     */
    private static function isInGoogle(ElementInterface $element): bool
    {
        return $element->getCanonicalId() !== null
            && !$element->getIsUnpublishedDraft()
            && $element->uri !== null
            && Permissions::can(Permissions::VIEW_SEARCH_CONSOLE)
            && Plugin::getInstance()->getSearchConsole()->hasFigures((int)$element->siteId);
    }
}

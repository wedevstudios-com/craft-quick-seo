<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\commerce\elements\Product;
use craft\elements\Category;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\models\Site;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\models\Form;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Catalogue;
use wedevstudios\quickseo\schema\Mapping;
use wedevstudios\quickseo\services\Placeholders;
use yii\base\Action;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * What pages get when nobody set anything on them: for the whole site, a section, an entry type, a category
 * group or a product type. Defaults live in project config, so they're read-only where admin changes are off.
 */
class DefaultsController extends BaseCpController
{
    private const EXAMPLES = 20;
    private const TEMPLATES = ['title', 'description', 'socialTitle', 'socialDescription'];

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::MANAGE_SETTINGS);

        return true;
    }

    /**
     * @param Form|null $form What was typed, when saving it failed
     */
    public function actionIndex(string $scope = 'site', ?string $uid = null, ?Form $form = null): Response
    {
        $plugin = Plugin::getInstance();
        $places = $plugin->getDefaults()->places();
        $place = $this->place($places, $scope, $uid);
        $site = $this->site((string)$this->request->getParam('for', ''));
        $path = $scope === 'site' ? 'quick-seo/defaults' : "quick-seo/defaults/$scope/$uid";
        $own = $form->values ?? $plugin->getDefaults()->get($scope, $uid, $site?->uid);
        $inherited = $plugin->getDefaults()->inherited($scope, $uid, $site?->uid);
        $examples = $this->examples($scope, $uid, $site);
        $type = $own['schemaType'] ?? $inherited->text('schemaType');
        $fields = Mapping::fields($this->layouts($scope, $uid));
        $readOnly = !$this->allowsAdminChanges();

        $screen = $this->asCpScreen()
            ->title($place['label'])
            ->selectedSubnavItem('defaults')
            ->crumbs([
                ['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo'],
                ['label' => Craft::t('quick-seo', 'Defaults'), 'url' => 'quick-seo/defaults'],
            ])
            ->pageSidebarTemplate('quick-seo/defaults/_nav', ['lists' => $places, 'scope' => $scope, 'uid' => $uid])
            ->contentTemplate('quick-seo/defaults/index', [
                'form' => $form ?? Form::of($own),
                'own' => $own,
                'inherited' => $inherited,
                'scope' => $scope,
                'uid' => $uid,
                'path' => $path,
                'site' => $site,
                'sites' => Craft::$app->getIsMultiSite() ? Craft::$app->getSites()->getAllSites() : [],
                'readOnly' => $readOnly,
                'placeholders' => self::placeholders($fields),
                'imageFields' => array_filter($fields, static fn(array $option): bool => Compat::isField($option['field'], 'Assets') && !str_contains($option['label'], ' › ')),
                'schemaTypes' => Catalogue::labels(),
                'mapping' => $this->mapping($type, $own['schemaMap'][$type] ?? [], $inherited->schemaMap($type), $fields),
                'mappingUrl' => UrlHelper::actionUrl('quick-seo/defaults/mapping', array_filter(['scope' => $scope, 'uid' => $uid, 'for' => $site?->handle])),
                'examples' => $examples,
                'exampleUrl' => UrlHelper::actionUrl('quick-seo/defaults/example'),
                'preview' => $examples !== [] ? $this->preview($examples[0]) : null,
            ]);
        if (!$readOnly) {
            $screen->action('quick-seo/defaults/save')->redirectUrl($path . ($site !== null ? "?for=$site->handle" : ''));
        }

        return $screen;
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'Administrative changes are disallowed in this environment.'));
        }
        $defaults = Plugin::getInstance()->getDefaults();
        $scope = (string)$this->request->getRequiredBodyParam('scope');
        $uid = (string)$this->request->getBodyParam('uid') ?: null;
        $this->place($defaults->places(), $scope, $uid);
        $site = $this->site((string)$this->request->getBodyParam('for', ''));

        $values = (array)$this->request->getBodyParam('defaults', []);
        $stored = $defaults->get($scope, $uid, $site?->uid);
        $mapped = (string)$this->request->getBodyParam('mappedType', '');
        $values['schemaMap'] = $stored['schemaMap'] ?? [];
        // The files have a screen of their own.
        $values = array_diff_key($values, array_flip(DefaultValues::FILES)) + array_intersect_key($stored, array_flip(DefaultValues::FILES));
        if ($mapped !== '') {
            $texts = (array)$this->request->getBodyParam('mappingText', []);
            $map = [];
            foreach ((array)$this->request->getBodyParam('mapping', []) as $property => $source) {
                $map[$property] = $source === 'text' ? 'text:' . (is_scalar($texts[$property] ?? null) ? $texts[$property] : '') : $source;
            }
            $values['schemaMap'][$mapped] = $map;
        }

        $problems = self::problems($values);
        if ($problems !== []) {
            return $this->asModelFailure(Form::of($values, $problems), Craft::t('quick-seo', 'Couldn’t save the defaults.'), 'form', [], ['scope' => $scope, 'uid' => $uid]);
        }
        $defaults->save($scope, $uid, $site?->uid, $values);

        return $this->asModelSuccess(Form::of([]), Craft::t('quick-seo', 'Defaults saved.'), 'form');
    }

    /**
     * What one page inherits, for the live example.
     */
    public function actionExample(int $elementId, int $siteId): Response
    {
        $element = Craft::$app->getElements()->getElementById($elementId, null, $siteId);
        if ($element === null || !Compat::canView($element)) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'That page doesn’t exist.'));
        }

        return $this->asJson($this->preview($element));
    }

    /**
     * Where the properties of another structured data type come from.
     */
    public function actionMapping(string $type, string $scope = 'site', ?string $uid = null): Response
    {
        $defaults = Plugin::getInstance()->getDefaults();
        $this->place($defaults->places(), $scope, $uid);
        $site = $this->site((string)$this->request->getParam('for', ''));
        $own = $defaults->get($scope, $uid, $site?->uid);
        $inherited = $defaults->inherited($scope, $uid, $site?->uid);
        $type = $type !== '' ? $type : $inherited->text('schemaType');

        return $this->asJson(['html' => Compat::view()->renderTemplate('quick-seo/defaults/_mapping', [
            'type' => $type,
            'mapping' => $this->mapping($type, $own['schemaMap'][$type] ?? [], $inherited->schemaMap($type), Mapping::fields($this->layouts($scope, $uid))),
            'readOnly' => !$this->allowsAdminChanges(),
        ])]);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, string> Messages by the value they're about
     */
    private static function problems(array $values): array
    {
        $problems = [];
        foreach (self::TEMPLATES as $name) {
            $unknown = is_string($values[$name] ?? null) ? Plugin::getInstance()->getPlaceholders()->unknown($values[$name]) : [];
            if ($unknown !== []) {
                $problems[$name] = Craft::t('quick-seo', 'There’s no placeholder {names}.', ['names' => implode(', ', array_map(static fn(string $unknown): string => '{' . $unknown . '}', $unknown))]);
            }
        }
        $hreflang = is_string($values['hreflang'] ?? null) ? trim($values['hreflang']) : '';
        if ($hreflang !== '' && !preg_match('/^(x-default|[a-z]{2,3}(-[A-Z][a-z]{3})?(-[A-Z]{2})?)$/', $hreflang)) {
            $problems['hreflang'] = Craft::t('quick-seo', 'Enter a language such as “en”, or a language and a region such as “en-GB”.');
        }

        return $problems;
    }

    /**
     * @param array<int, array{heading: string, places: array<int, array{scope: string, uid: ?string, label: string, isChanged: bool}>}> $lists
     * @return array{scope: string, uid: ?string, label: string, isChanged: bool}
     */
    private function place(array $lists, string $scope, ?string $uid): array
    {
        foreach ($lists as $list) {
            foreach ($list['places'] as $place) {
                if ($place['scope'] === $scope && $place['uid'] === $uid) {
                    return $place;
                }
            }
        }

        throw new NotFoundHttpException(Craft::t('quick-seo', 'There are no defaults for that.'));
    }

    /**
     * The site the defaults are for; null for all of them.
     */
    private function site(string $handle): ?Site
    {
        if ($handle === '') {
            return null;
        }

        return Craft::$app->getSites()->getSiteByHandle($handle) ?? throw new NotFoundHttpException(Craft::t('quick-seo', 'That site doesn’t exist.'));
    }

    /**
     * @return FieldLayout[]
     */
    private function layouts(string $scope, ?string $uid): array
    {
        $layouts = match ($scope) {
            'entryType' => [Craft::$app->getEntries()->getEntryTypeByUid((string)$uid)?->getFieldLayout()],
            'section' => array_map(static fn(object $type): FieldLayout => $type->getFieldLayout(), Craft::$app->getEntries()->getSectionByUid((string)$uid)?->getEntryTypes() ?? []),
            'categoryGroup' => [Craft::$app->getCategories()->getGroupByUid((string)$uid)?->getFieldLayout()],
            'productType' => [\craft\commerce\Plugin::getInstance()->getProductTypes()->getProductTypeByUid((string)$uid)?->getFieldLayout()],
            default => [],
        };

        return array_values(array_filter($layouts));
    }

    /**
     * Some pages the defaults are for, the last changed first.
     *
     * @return ElementInterface[]
     */
    private function examples(string $scope, ?string $uid, ?Site $site): array
    {
        /** @var ElementQueryInterface $query */
        $query = match ($scope) {
            'categoryGroup' => Category::find()->groupId(Craft::$app->getCategories()->getGroupByUid((string)$uid)?->id),
            'productType' => Product::find()->typeId(\craft\commerce\Plugin::getInstance()->getProductTypes()->getProductTypeByUid((string)$uid)?->id),
            'entryType' => Entry::find()->typeId(Craft::$app->getEntries()->getEntryTypeByUid((string)$uid)?->id),
            'section' => Entry::find()->sectionId(Craft::$app->getEntries()->getSectionByUid((string)$uid)?->id),
            default => Entry::find(),
        };
        if ($site !== null) {
            $query->siteId($site->id);
        } else {
            $query->siteId('*')->unique();
        }

        return array_values(array_filter(
            Compat::lastChangedFirst($query->uri(':notempty:'))->limit(self::EXAMPLES)->all(),
            static fn(ElementInterface $element): bool => Compat::canView($element),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(ElementInterface $element): array
    {
        $value = SeoField::valueOf($element);

        return Plugin::getInstance()->getPreviews()->forElement($element) + [
            'isWritten' => ['title' => $value->title !== null, 'description' => $value->description !== null],
        ];
    }

    /**
     * What can go into a title or description, the most used first.
     *
     * @param array<string, array{label: string, field: \wedevstudios\quickseo\fields\FieldInterface}> $fields
     * @return array<string, array{label: string, help: string}>
     */
    private static function placeholders(array $fields): array
    {
        $placeholders = Placeholders::definitions();
        unset($placeholders['field:handle']);
        foreach ($fields as $source => $option) {
            if (!str_contains($source, '.') && Plugin::getInstance()->getContent()->isText($option['field'])) {
                $placeholders[$source] = ['label' => $option['label'], 'help' => Craft::t('quick-seo', 'The text of this field')];
            }
        }

        return $placeholders;
    }

    /**
     * The rows of the table that says where each property comes from.
     *
     * @param array<string, string> $own
     * @param array<string, string> $inherited
     * @param array<string, array{label: string, field: \wedevstudios\quickseo\fields\FieldInterface}> $fields
     * @return array{rows: array<int, array<string, mixed>>, sources: array<int, array<string, mixed>>}
     */
    private function mapping(string $type, array $own, array $inherited, array $fields): array
    {
        $sources = array_map(static fn(array $option): string => $option['label'], $fields);
        $attributes = Mapping::attributes();
        $known = $sources + $attributes + ['none' => Craft::t('quick-seo', 'Leave out')];
        $rows = [];
        foreach (Catalogue::properties($type) as $name => $property) {
            $automatic = Mapping::automaticLabel($property['auto'] ?? null);
            $source = $own[$name] ?? '';
            $suggestion = $source === '' && !isset($inherited[$name]) && $automatic === null ? Mapping::suggest($name, $property, $fields) : null;
            $isText = str_starts_with($source, 'text:');
            $rows[] = [
                'name' => $name,
                'label' => Craft::t('quick-seo', $property['label']),
                'level' => $property['level'] ?? null,
                'source' => $isText ? 'text' : ($suggestion ?? $source),
                'text' => $isText ? substr($source, 5) : '',
                'isSuggested' => $suggestion !== null,
                'default' => match (true) {
                    isset($inherited[$name]) => Craft::t('quick-seo', 'Default: {value}', ['value' => $known[$inherited[$name]] ?? substr((string)strstr($inherited[$name], ':'), 1)]),
                    $automatic !== null => $automatic,
                    default => Craft::t('quick-seo', 'Choose a field'),
                },
                // A field that was deleted, or one this place doesn't have: kept, and shown for what it is.
                'missing' => $source !== '' && !$isText && !isset($known[$source]) ? $source : null,
            ];
        }

        return ['rows' => $rows, 'sources' => array_values(array_filter([
            $sources !== [] ? ['label' => Craft::t('quick-seo', 'Fields'), 'options' => $sources] : null,
            ['label' => Craft::t('quick-seo', 'About the page'), 'options' => $attributes],
        ]))];
    }
}

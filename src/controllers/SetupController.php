<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\helpers\OtherPlugins;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\import\Importer;
use wedevstudios\quickseo\models\Form;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;
use yii\base\Action;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Takes someone through what a new site needs, one step at a time. Every step can be skipped and come back to.
 */
class SetupController extends BaseCpController
{
    private const STEPS = ['field', 'plugins', 'identity', 'titles', 'check'];

    /** Titles most sites use one of. */
    private const TITLES = ['{title} {separator} {site.name}', '{site.name} {separator} {title}', '{title}'];
    private const SEPARATORS = ['–', '|', '·', '•', '»'];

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
    public function actionIndex(string $step = '', ?Form $form = null): Response
    {
        $plugin = Plugin::getInstance();
        $site = $this->requestedSite();
        $steps = $this->steps();
        $step = $step !== '' ? $step : (string)array_key_first($steps);
        if (!isset($steps[$step])) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'That step doesn’t exist.'));
        }
        $names = array_keys($steps);
        $at = (int)array_search($step, $names, true);
        $own = $plugin->getDefaults()->get('site');
        $current = $plugin->getDefaults()->forSite($site->id);
        $canSave = match ($step) {
            'field', 'titles' => $this->allowsAdminChanges(),
            'identity' => true,
            default => false,
        };

        $screen = $this->asCpScreen()
            ->title($steps[$step])
            ->selectedSubnavItem('overview')
            ->crumbs([
                ['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo'],
                ['label' => Craft::t('quick-seo', 'Setup'), 'url' => 'quick-seo/setup'],
            ])
            ->contentTemplate("quick-seo/_setup/$step", [
                'site' => $site,
                'steps' => $steps,
                'step' => $step,
                'previous' => $names[$at - 1] ?? null,
                'next' => $names[$at + 1] ?? null,
                'canSave' => $canSave,
                'form' => $form ?? Form::of($step === 'identity' ? $plugin->getIdentities()->get($site->id)->toArray() : []),
                'found' => OtherPlugins::found(),
                'withTags' => OtherPlugins::withTags(),
                ...self::imports($step === 'plugins' && Permissions::can(Permissions::IMPORT_DATA) ? $plugin->getImports()->plugins() : []),
                'places' => $step === 'field' ? $plugin->getFieldSetup()->places() : [],
                'titles' => self::TITLES,
                'separators' => array_values(array_unique([$current->text('separator'), ...self::SEPARATORS])),
                'title' => $own['title'] ?? self::TITLES[0],
                'separator' => $current->text('separator'),
                'siteName' => $plugin->getPlaceholders()->siteName($site->id),
                'check' => $step === 'check' ? $plugin->getOverview()->headCheck($site->id) : null,
            ]);
        if ($canSave) {
            $following = $names[$at + 1] ?? null;
            $screen
                ->action('quick-seo/setup/save')
                ->submitButtonLabel(Craft::t('quick-seo', 'Save and continue'))
                ->redirectUrl($following !== null ? "quick-seo/setup/$following?site=$site->handle" : 'quick-seo');
        }

        return $screen;
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $step = (string)$this->request->getRequiredBodyParam('step');
        if ($step !== 'identity' && !$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'Administrative changes are disallowed in this environment.'));
        }

        return match ($step) {
            'field' => $this->saveField(),
            'identity' => $this->saveIdentity(),
            'titles' => $this->saveTitles(),
            default => throw new NotFoundHttpException(Craft::t('quick-seo', 'That step doesn’t exist.')),
        };
    }

    /**
     * Which plugins' data can be taken over, and which has been.
     *
     * @param array<string, class-string<Importer>> $importers
     * @return array{importable: string[], imported: string[]}
     */
    private static function imports(array $importers): array
    {
        $isDone = static fn(string $kind): bool => Plugin::getInstance()->getImports()->isDone($kind);
        $names = static fn(bool $done): array => array_values(array_map(static fn(string $importer): string => $importer::label(), array_filter($importers, static fn(string $kind): bool => $isDone($kind) === $done, ARRAY_FILTER_USE_KEY)));

        return ['importable' => $names(false), 'imported' => $names(true)];
    }

    private function saveField(): Response
    {
        $keys = $this->request->getBodyParam('places', []);
        if (is_array($keys) && $keys !== []) {
            Plugin::getInstance()->getFieldSetup()->add(array_map(strval(...), array_filter($keys, is_scalar(...))));
        }

        return $this->asModelSuccess(Form::of([]), Craft::t('quick-seo', 'SEO field added.'), 'form');
    }

    private function saveIdentity(): ?Response
    {
        $this->requirePermission(Permissions::EDIT_SITE_IDENTITY);
        $site = $this->requestedSite();
        $identities = Plugin::getInstance()->getIdentities();
        // The step shows only a part of the identity; the rest stays.
        $values = array_intersect_key((array)$this->request->getBodyParam('identity', []), array_flip(['type', 'name', 'description', 'logo', 'profiles']))
            + $identities->get($site->id)->toArray();
        $problems = SiteIdentity::problems($values);
        if ($problems !== []) {
            return $this->asModelFailure(Form::of($values, $problems), Craft::t('quick-seo', 'Couldn’t save the site’s identity.'), 'form', [], ['step' => 'identity']);
        }
        $identities->save($site->id, SiteIdentity::from($values));

        return $this->asModelSuccess(Form::of([]), Craft::t('quick-seo', 'Site identity saved.'), 'form');
    }

    private function saveTitles(): Response
    {
        $defaults = Plugin::getInstance()->getDefaults();
        $title = $this->request->getBodyParam('title');
        $separator = $this->request->getBodyParam('separator');
        $values = $defaults->get('site');
        if (in_array($title, self::TITLES, true)) {
            $values['title'] = $title;
        }
        if (is_string($separator)) {
            $values['separator'] = $separator;
        }
        $defaults->save('site', null, null, $values);

        return $this->asModelSuccess(Form::of([]), Craft::t('quick-seo', 'Defaults saved.'), 'form');
    }

    /**
     * The steps that apply to this site and user.
     *
     * @return array<string, string>
     */
    private function steps(): array
    {
        $labels = [
            'field' => Craft::t('quick-seo', 'SEO field'),
            'plugins' => Craft::t('quick-seo', 'Other SEO plugins'),
            'identity' => Craft::t('quick-seo', 'Whose site is this?'),
            'titles' => Craft::t('quick-seo', 'Titles'),
            'check' => Craft::t('quick-seo', 'Check'),
        ];
        $hidden = array_filter([
            OtherPlugins::found() === [] && Plugin::getInstance()->getImports()->plugins() === [] ? 'plugins' : null,
            !Permissions::can(Permissions::EDIT_SITE_IDENTITY) ? 'identity' : null,
        ]);

        return array_diff_key(array_replace(array_flip(self::STEPS), $labels), array_flip($hidden));
    }
}

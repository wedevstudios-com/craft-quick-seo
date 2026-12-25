<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\models\Site;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\Form;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Catalogue;
use yii\base\Action;
use yii\web\Response;

/**
 * Who a site belongs to. It's content, so it can be edited where admin changes are off.
 */
class IdentityController extends BaseCpController
{
    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::EDIT_SITE_IDENTITY);

        return true;
    }

    /**
     * @param Form|null $form What was typed, when saving it failed
     */
    public function actionIndex(?Form $form = null): Response
    {
        $site = $this->requestedSite();
        $values = $form->values ?? Plugin::getInstance()->getIdentities()->get($site->id)->toArray();

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Site identity'))
            ->selectedSubnavItem('identity')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->action('quick-seo/identity/save')
            ->redirectUrl("quick-seo/identity?site=$site->handle")
            ->contentTemplate('quick-seo/_identity/index', [
                'form' => $form ?? Form::of($values),
                'values' => $values,
                'type' => $values['type'] ?? 'organization',
                'site' => $site,
                'sites' => $this->editableSites(),
                'types' => [
                    'organization' => Craft::t('quick-seo', 'An organization'),
                    'localBusiness' => Craft::t('quick-seo', 'A local business'),
                    'person' => Craft::t('quick-seo', 'A person'),
                ],
                'businesses' => Catalogue::businesses(),
                'countries' => ['' => ''] + Craft::$app->getAddresses()->getCountryRepository()->getList(Craft::$app->language),
                'days' => self::days(),
                'hours' => self::hours($values),
                'logo' => self::image($values['logo'] ?? null, $site),
                'socialImage' => self::image($values['socialImage'] ?? null, $site),
                'verification' => [
                    'google' => 'Google',
                    'bing' => 'Bing',
                    'yandex' => 'Yandex',
                    'pinterest' => 'Pinterest',
                    'facebook' => 'Facebook',
                ],
            ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $site = $this->requestedSite();
        $values = (array)$this->request->getBodyParam('identity', []);
        $values['openingHours'] = [];
        foreach (is_array($values['hours'] ?? null) ? $values['hours'] : [] as $day => $times) {
            foreach (is_array($times) ? $times : [] as $row) {
                if (is_array($row) && array_filter($row) !== []) {
                    $values['openingHours'][] = ['days' => [(string)$day], 'opens' => $row['opens'] ?? '', 'closes' => $row['closes'] ?? ''];
                }
            }
        }
        unset($values['hours']);
        foreach (['shipping', 'returns', 'verification'] as $key) {
            // A table without rows is submitted as an empty text.
            $values[$key] = is_array($values[$key] ?? null) ? $values[$key] : [];
        }

        $problems = SiteIdentity::problems($values);
        if ($problems !== []) {
            return $this->asModelFailure(Form::of($values, $problems), Craft::t('quick-seo', 'Couldn’t save the site’s identity.'), 'form');
        }
        Plugin::getInstance()->getIdentities()->save($site->id, SiteIdentity::from($values));

        return $this->asModelSuccess(Form::of([]), Craft::t('quick-seo', 'Site identity saved.'), 'form');
    }

    private static function image(mixed $id, Site $site): ?Asset
    {
        $id = is_array($id) ? reset($id) : $id;

        $image = is_numeric($id) ? Asset::find()->id((int)$id)->siteId($site->id)->one() : null;

        return $image instanceof Asset ? $image : null;
    }

    /**
     * @return array<string, string>
     */
    private static function days(): array
    {
        $days = [];
        foreach (SiteIdentity::DAYS as $i => $day) {
            $days[$day] = Craft::$app->getLocale()->getWeekDayName(($i + 1) % 7);
        }

        return $days;
    }

    /**
     * The opening hours by day, with room for two rows a day: many shops close for lunch.
     *
     * @param array<string, mixed> $values
     * @return array<string, array<int, array{opens: string, closes: string}>>
     */
    private static function hours(array $values): array
    {
        $hours = array_fill_keys(SiteIdentity::DAYS, []);
        foreach (is_array($values['openingHours'] ?? null) ? $values['openingHours'] : [] as $row) {
            foreach ($row['days'] as $day) {
                if (isset($hours[$day])) {
                    $hours[$day][] = ['opens' => (string)$row['opens'], 'closes' => (string)$row['closes']];
                }
            }
        }

        return array_map(static fn(array $rows): array => array_pad($rows, 2, ['opens' => '', 'closes' => '']), $hours);
    }
}

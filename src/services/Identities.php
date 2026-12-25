<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;

/**
 * Each site's identity.
 */
class Identities extends Component
{
    public function get(int $siteId): SiteIdentity
    {
        $data = Plugin::getInstance()->getCaches()->remember("identity:$siteId", static function() use ($siteId): array {
            $row = (new Query())
                ->select(['identity', 'description', 'socialImageId'])
                ->from(Table::SITES)
                ->where(['siteId' => $siteId])
                ->one();
            if (!$row) {
                return [];
            }
            $identity = Json::decodeIfJson((string)$row['identity']);

            return ['description' => $row['description'], 'socialImage' => $row['socialImageId']] + (is_array($identity) ? $identity : []);
        });

        return SiteIdentity::from($data);
    }

    /**
     * What a site shows of its identity: the site's own name counts when no other was set.
     */
    public function shown(int $siteId): SiteIdentity
    {
        return SiteIdentity::from(['name' => Plugin::getInstance()->getPlaceholders()->siteName($siteId)] + $this->get($siteId)->toArray());
    }

    public function save(int $siteId, SiteIdentity $identity): void
    {
        $before = $this->get($siteId);
        $data = $identity->toArray();
        unset($data['description'], $data['socialImage']);
        Db::upsert(Table::SITES, [
            'siteId' => $siteId,
            'identity' => Json::encode($data),
            'description' => $identity->description ?: null,
            'socialImageId' => $identity->socialImage,
        ]);
        Plugin::getInstance()->getCaches()->invalidateAll();
        // Titles and descriptions can have the site's name and description in them.
        Plugin::getInstance()->getPageIndex()->rebuild();
        $name = Craft::t('site', (string)Craft::$app->getSites()->getSiteById($siteId, true)?->getName());
        Plugin::getInstance()->getActivity()->logDifference(Activity::IDENTITY, $name, $before->toArray(), $identity->toArray(), $siteId);
    }
}

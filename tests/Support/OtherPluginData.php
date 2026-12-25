<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;

/**
 * What SEOmatic and Retour leave in a site's database, taken from a real install by tests/capture-importers. Neither
 * plugin is installed here, as on a site that has moved to Craft 6.
 */
final class OtherPluginData
{
    private const FIELD = 'nystudio107\seomatic\fields\SeoSettings';

    /**
     * Makes their tables, which stay empty until a test needs them. MySQL can't make tables within a transaction.
     */
    public static function createTables(): void
    {
        if (Craft::$app->getDb()->tableExists('{{%seomatic_metabundles}}')) {
            return;
        }
        ob_start();
        $migration = new class() extends Migration {
            public function safeUp(): bool
            {
                $this->createTable('{{%seomatic_metabundles}}', [
                    'id' => $this->primaryKey(),
                    'bundleVersion' => $this->string()->notNull()->defaultValue(''),
                    'sourceBundleType' => $this->string()->notNull()->defaultValue(''),
                    'sourceId' => $this->integer()->null(),
                    'sourceName' => $this->string()->notNull()->defaultValue(''),
                    'sourceHandle' => $this->string()->notNull()->defaultValue(''),
                    'sourceType' => $this->string(64)->notNull()->defaultValue(''),
                    'typeId' => $this->integer()->null(),
                    'sourceTemplate' => $this->string(500)->defaultValue(''),
                    'sourceSiteId' => $this->integer()->null(),
                    'sourceAltSiteSettings' => $this->text(),
                    'sourceDateUpdated' => $this->dateTime()->notNull(),
                    'metaGlobalVars' => $this->text(),
                    'metaSiteVars' => $this->text(),
                    'metaSitemapVars' => $this->text(),
                    'frontendTemplatesContainer' => $this->text(),
                    'metaBundleSettings' => $this->text(),
                ]);
                $this->createTable('{{%retour_static_redirects}}', [
                    'id' => $this->primaryKey(),
                    'siteId' => $this->integer()->null(),
                    'associatedElementId' => $this->integer()->notNull(),
                    'enabled' => $this->boolean(),
                    'redirectSrcUrl' => $this->string()->defaultValue(''),
                    'redirectSrcUrlParsed' => $this->string()->defaultValue(''),
                    'redirectSrcMatch' => $this->string(32)->defaultValue('pathonly'),
                    'redirectMatchType' => $this->string(32)->defaultValue('exactmatch'),
                    'redirectDestUrl' => $this->string()->defaultValue(''),
                    'redirectHttpCode' => $this->integer()->defaultValue(301),
                    'priority' => $this->integer()->null()->defaultValue(5),
                    'hitCount' => $this->integer()->defaultValue(1),
                    'hitLastTime' => $this->dateTime(),
                    'dateCreated' => $this->dateTime()->notNull(),
                    'dateUpdated' => $this->dateTime()->notNull(),
                    'uid' => $this->uid(),
                ]);
                $this->createTable('{{%retour_stats}}', [
                    'id' => $this->primaryKey(),
                    'siteId' => $this->integer()->null(),
                    'redirectSrcUrl' => $this->string()->defaultValue(''),
                    'referrerUrl' => $this->string(2000)->defaultValue(''),
                    'remoteIp' => $this->string(45)->defaultValue(''),
                    'userAgent' => $this->string()->defaultValue(''),
                    'exceptionMessage' => $this->string()->defaultValue(''),
                    'exceptionFilePath' => $this->string()->defaultValue(''),
                    'exceptionFileLine' => $this->integer()->defaultValue(0),
                    'hitCount' => $this->integer()->defaultValue(1),
                    'hitLastTime' => $this->dateTime(),
                    'handledByRetour' => $this->boolean()->defaultValue(false),
                    'dateCreated' => $this->dateTime()->notNull(),
                    'dateUpdated' => $this->dateTime()->notNull(),
                    'uid' => $this->uid(),
                ]);

                return true;
            }
        };
        $migration->safeUp();
        ob_end_clean();
        Craft::$app->getDb()->getSchema()->refresh();
    }

    public static function retour(): array
    {
        $data = self::read('retour');
        foreach (['static_redirects' => 'retour_static_redirects', 'stats' => 'retour_stats'] as $key => $table) {
            foreach ($data[$key] as $row) {
                $row['siteId'] = self::siteId($data, $row['siteId']);
                self::insert($table, $row);
            }
        }

        return $data;
    }

    /**
     * SEOmatic's settings, and its field with what editors have typed into it.
     */
    public static function seomatic(): array
    {
        $data = self::read('seomatic');
        $images = array_map(static fn(string $key): int => (int)SeedProject::element($key)->id, $data['images']);
        $entries = Craft::$app->getEntries();
        foreach ($data['metabundles'] as $row) {
            $source = match ($row['sourceBundleType']) {
                'section' => $entries->getSectionByHandle($row['sourceHandle']),
                'categorygroup' => Craft::$app->getCategories()->getGroupByHandle($row['sourceHandle']),
                default => null,
            };
            $row['sourceId'] = $source->id ?? ($row['sourceBundleType'] === '__GLOBAL_BUNDLE__' ? 1 : 99999);
            $row['sourceSiteId'] = self::siteId($data, $row['sourceSiteId']);
            foreach (['metaSiteVars', 'metaBundleSettings'] as $column) {
                $row[$column] = $row[$column] !== null ? Json::encode(self::withImages(Json::decode($row[$column]), $images)) : null;
            }
            self::insert('seomatic_metabundles', $row);
        }

        $now = Db::prepareDateForDb(new \DateTime());
        $field = ['uid' => StringHelper::UUID(), 'name' => 'Meta', 'handle' => 'qsMeta', 'context' => 'global', 'searchable' => false, 'translationMethod' => 'site', 'type' => self::FIELD, 'settings' => Json::encode($data['fieldSettings']), 'dateCreated' => $now, 'dateUpdated' => $now];
        Craft::$app->getDb()->createCommand()->insert('{{%fields}}', $field)->execute();
        $element = ['type' => 'craft\fieldlayoutelements\CustomField', 'uid' => StringHelper::UUID(), 'fieldUid' => $field['uid'], 'label' => null, 'handle' => null, 'instructions' => null, 'required' => false, 'width' => 100];
        foreach (['qsPage', 'qsArticle'] as $handle) {
            $layoutId = $entries->getEntryTypeByHandle($handle)->fieldLayoutId;
            $config = (new Query())->select(['config'])->from('{{%fieldlayouts}}')->where(['id' => $layoutId])->scalar();
            $config = is_string($config) ? Json::decode($config) : $config;
            $config['tabs'][] = ['uid' => StringHelper::UUID(), 'name' => 'SEOmatic', 'elements' => [$element]];
            Db::update('{{%fieldlayouts}}', ['config' => $config], ['id' => $layoutId], [], false);
        }
        foreach ($data['values'] as $value) {
            $entry = \craft\elements\Entry::find()->section($value['section'])->slug($value['slug'])->siteId(SeedProject::siteId('default'))->status(null)->one();
            $where = ['elementId' => $entry->id, 'siteId' => SeedProject::siteId($value['site'])];
            $content = (new Query())->select(['content'])->from('{{%elements_sites}}')->where($where)->scalar();
            $content = (is_string($content) ? Json::decode($content) : $content) ?: [];
            $content[$element['uid']] = self::withImages($value['value'], $images);
            Db::update('{{%elements_sites}}', ['content' => $content], $where, [], false);
        }
        self::refresh();

        return $data;
    }

    /**
     * Takes everything away again, for tests that really save.
     */
    public static function forget(): void
    {
        foreach (['retour_static_redirects', 'retour_stats', 'seomatic_metabundles'] as $table) {
            Craft::$app->getDb()->createCommand()->delete("{{%$table}}")->execute();
        }
        if (Craft::$app->getDb()->createCommand()->delete('{{%fields}}', ['type' => self::FIELD])->execute() === 0) {
            return;
        }
        foreach (['qsPage', 'qsArticle'] as $handle) {
            $layoutId = Craft::$app->getEntries()->getEntryTypeByHandle($handle)->fieldLayoutId;
            $config = (new Query())->select(['config'])->from('{{%fieldlayouts}}')->where(['id' => $layoutId])->scalar();
            $config = is_string($config) ? Json::decode($config) : $config;
            $config['tabs'] = array_values(array_filter($config['tabs'], static fn(array $tab): bool => $tab['name'] !== 'SEOmatic'));
            Db::update('{{%fieldlayouts}}', ['config' => $config], ['id' => $layoutId], [], false);
        }
        self::refresh();
    }

    /**
     * Makes Craft read fields and layouts from the database again.
     */
    public static function refresh(): void
    {
        if (CraftApp::isCraft6()) {
            app(\CraftCms\Cms\Field\Fields::class)->refreshFields();
            app(\CraftCms\Cms\Entry\EntryTypes::class)->refreshEntryTypes();
        } else {
            Craft::$app->getFields()->refreshFields();
            // Craft only forgets layouts when it saves one itself.
            (fn() => $this->_layouts = null)->call(Craft::$app->getFields());
            // Craft writes this list to a file when it saves a field, and reads it once.
            \craft\behaviors\CustomFieldBehavior::$fieldHandles['qsMeta'] = true;
            // Sections remember their entry types.
            Craft::$app->set('entries', \craft\services\Entries::class);
        }
        Craft::$app->getElements()->invalidateAllCaches();
        IntegrationTestCase::settleCaches();
    }

    private static function read(string $name): array
    {
        return Json::decode(file_get_contents(dirname(__DIR__) . "/fixtures/$name.json"));
    }

    private static function siteId(array $data, ?int $id): ?int
    {
        return $id !== null ? SeedProject::siteId((string)array_search($id, $data['sites'], true)) : null;
    }

    /**
     * @param array<int, int> $images The images here, by the IDs they had
     */
    private static function withImages(array $values, array $images): array
    {
        array_walk_recursive($values, static function(mixed &$value, int|string $key) use ($images): void {
            $value = is_int($value) && is_int($key) && isset($images[$value]) ? $images[$value] : $value;
        });

        return $values;
    }

    public static function insert(string $table, array $row): void
    {
        unset($row['id']);
        Craft::$app->getDb()->createCommand()->insert("{{%$table}}", $row)->execute();
    }
}

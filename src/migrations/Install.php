<?php

namespace wedevstudios\quickseo\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\Plugin;

/**
 * Creates the complete Quick SEO schema.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        // Data kept when the plugin was uninstalled: use it as it is.
        if ($this->db->tableExists(Table::SITES, true)) {
            $this->reattach();

            return true;
        }

        $this->createTables();
        $this->createIndexes();
        $this->addForeignKeys();

        return true;
    }

    public function safeDown(): bool
    {
        // Nothing uses the access to Google any more.
        if (Plugin::getInstance()->getGoogle()->isConnected()) {
            Plugin::getInstance()->getGoogle()->disconnect();
        }

        // Redirects and site identity are content, so they stay unless the settings say otherwise.
        if (!Plugin::getInstance()->getSettings()->deleteDataOnUninstall) {
            $this->keep();

            return true;
        }

        $this->dropTableIfExists(Table::KEPT);
        Craft::$app->getProjectConfig()->remove(Plugin::PROJECT_CONFIG_PATH, 'Uninstall Quick SEO');
        foreach (Table::data() as $table) {
            $this->dropTableIfExists($table);
        }

        return true;
    }

    /**
     * Keeps the tables and notes which of the plugin's migrations the data has had: Craft forgets them on
     * uninstall.
     */
    private function keep(): void
    {
        $plugin = Plugin::getInstance();

        $this->dropTableIfExists(Table::KEPT);
        $this->createTable(Table::KEPT, [
            'id' => $this->primaryKey(),
            'migrations' => $this->text()->notNull(),
            'schemaVersion' => $this->string(15),
            'dateKept' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->insert(Table::KEPT, [
            'migrations' => Json::encode(array_values(Compat::appliedMigrations($plugin->getMigrator()))),
            'schemaVersion' => $plugin->schemaVersion,
            'dateKept' => Db::prepareDateForDb(new DateTime()),
        ]);
    }

    /**
     * Installing over kept data: runs the migrations released since it was kept, and nothing else. Without
     * the note (data kept by hand, say), the data is taken to be up to date.
     */
    private function reattach(): void
    {
        $had = null;
        if ($this->db->tableExists(Table::KEPT, true)) {
            $row = (new Query())->select(['migrations'])->from(Table::KEPT)->orderBy(['id' => SORT_DESC])->one();
            $had = $row ? (array)Json::decode((string)$row['migrations']) : null;
        }
        if ($had === null) {
            Craft::warning('Quick SEO found its tables without a note of their migrations, and takes them to be up to date.', __METHOD__);
        } else {
            Compat::runMigrationsExcept(Plugin::getInstance()->getMigrator(), array_map('strval', $had));
        }
        $this->dropTableIfExists(Table::KEPT);
    }

    private function createTables(): void
    {
        $this->createTable(Table::SITES, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'identity' => $this->text(),
            'description' => $this->text(),
            'socialImageId' => $this->integer(),
            'headCheck' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::PAGES, [
            'id' => $this->primaryKey(),
            'elementId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'elementType' => $this->string(150)->notNull(),
            'source' => $this->string(60)->notNull(),
            'title' => $this->text(),
            'titleHash' => $this->char(40)->notNull(),
            'titleSource' => $this->string(10)->notNull(),
            'description' => $this->text(),
            'descriptionSource' => $this->string(10)->notNull(),
            'noindex' => $this->boolean()->notNull()->defaultValue(false),
            'isCopy' => $this->boolean()->notNull()->defaultValue(false),
            'inSitemap' => $this->boolean()->notNull()->defaultValue(true),
            'uri' => $this->string()->notNull(),
            'lastmod' => $this->dateTime()->notNull(),
            'video' => $this->text(),
            'liveFrom' => $this->dateTime(),
            'liveUntil' => $this->dateTime(),
            'score' => $this->smallInteger(),
            'readability' => $this->smallInteger(),
            'issues' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::STATE, [
            'id' => $this->primaryKey(),
            'name' => $this->string(50)->notNull(),
            'value' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::INDEX_NOW, [
            'id' => $this->primaryKey(),
            'host' => $this->string()->notNull(),
            'urls' => $this->text()->notNull(),
            'number' => $this->smallInteger()->notNull(),
            'status' => $this->smallInteger(),
            'error' => $this->string(),
            'attempts' => $this->smallInteger()->notNull()->defaultValue(1),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::REDIRECTS, [
            'id' => $this->primaryKey(),
            // Without a site it's for all of them.
            'siteId' => $this->integer(),
            'matchType' => $this->string(10)->notNull(),
            'source' => $this->string(1000)->notNull(),
            'sourceHash' => $this->char(40)->notNull(),
            'target' => $this->string(1000),
            'targetHash' => $this->char(40),
            'statusCode' => $this->smallInteger()->notNull(),
            'keepQuery' => $this->boolean()->notNull()->defaultValue(true),
            'early' => $this->boolean()->notNull()->defaultValue(false),
            'priority' => $this->smallInteger()->notNull()->defaultValue(0),
            'origin' => $this->string(10)->notNull(),
            'enabled' => $this->boolean()->notNull()->defaultValue(true),
            'hits' => $this->integer()->notNull()->defaultValue(0),
            'lastHit' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::NOT_FOUND, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'path' => $this->string(500)->notNull(),
            'pathHash' => $this->char(40)->notNull(),
            'hits' => $this->integer()->notNull()->defaultValue(1),
            'lastHit' => $this->dateTime()->notNull(),
            'referrer' => $this->string(),
            'isIgnored' => $this->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::AI_TRAFFIC, [
            'id' => $this->primaryKey(),
            'day' => $this->date()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'kind' => $this->string(10)->notNull(),
            'source' => $this->string(40)->notNull(),
            'path' => $this->string(500)->notNull(),
            'pathHash' => $this->char(40)->notNull(),
            'hits' => $this->integer()->notNull()->defaultValue(1),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::GSC_SITES, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'property' => $this->string(500)->notNull(),
            // The last day with final figures, and the days whose pages and queries are there too.
            'lastDay' => $this->date(),
            'newestDay' => $this->date(),
            'oldestDay' => $this->date(),
            'problem' => $this->string(20),
            'dateSynced' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::GSC_KEYS, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'kind' => $this->string(10)->notNull(),
            'hash' => $this->char(40)->notNull(),
            'value' => $this->text()->notNull(),
        ]);
        $this->createTable(Table::GSC_DAYS, [
            'id' => $this->bigPrimaryKey(),
            'siteId' => $this->integer()->notNull(),
            'day' => $this->date()->notNull(),
            'kind' => $this->string(10)->notNull(),
            // Without one, the row is for the whole site.
            'keyId' => $this->integer()->notNull()->defaultValue(0),
            'clicks' => $this->integer()->notNull(),
            'impressions' => $this->integer()->notNull(),
            'position' => $this->float()->notNull()->defaultValue(0),
        ]);
        $this->createTable(Table::GSC_PAGES, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'elementId' => $this->integer()->notNull(),
            'state' => $this->string(20)->notNull(),
            'coverage' => $this->string(),
            'googleCanonical' => $this->text(),
            'link' => $this->text(),
            'lastCrawl' => $this->dateTime(),
            'dateInspected' => $this->dateTime()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    private function createIndexes(): void
    {
        $this->createIndex(null, Table::REDIRECTS, ['sourceHash']);
        $this->createIndex(null, Table::REDIRECTS, ['targetHash']);
        $this->createIndex(null, Table::REDIRECTS, ['matchType', 'enabled']);
        $this->createIndex(null, Table::NOT_FOUND, ['pathHash', 'siteId'], true);
        $this->createIndex(null, Table::NOT_FOUND, ['dateCreated']);
        $this->createIndex(null, Table::NOT_FOUND, ['lastHit']);
        $this->createIndex(null, Table::AI_TRAFFIC, ['day', 'siteId', 'source', 'pathHash'], true);
        $this->createIndex(null, Table::AI_TRAFFIC, ['siteId', 'day']);
        $this->createIndex(null, Table::GSC_SITES, ['siteId'], true);
        $this->createIndex(null, Table::GSC_KEYS, ['siteId', 'kind', 'hash'], true);
        $this->createIndex(null, Table::GSC_DAYS, ['siteId', 'kind', 'day', 'keyId'], true);
        $this->createIndex(null, Table::GSC_DAYS, ['keyId', 'day']);
        $this->createIndex(null, Table::GSC_PAGES, ['siteId', 'elementId'], true);
        $this->createIndex(null, Table::GSC_PAGES, ['siteId', 'state']);
        $this->createIndex(null, Table::PAGES, ['elementId', 'siteId'], true);
        $this->createIndex(null, Table::PAGES, ['siteId', 'source', 'elementId']);
        $this->createIndex(null, Table::PAGES, ['siteId', 'liveFrom']);
        $this->createIndex(null, Table::PAGES, ['siteId', 'titleHash']);
        $this->createIndex(null, Table::SITES, ['siteId'], true);
        $this->createIndex(null, Table::STATE, ['name'], true);
        $this->createIndex(null, Table::INDEX_NOW, ['dateCreated']);
    }

    private function addForeignKeys(): void
    {
        $this->addForeignKey(null, Table::REDIRECTS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::NOT_FOUND, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::AI_TRAFFIC, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_SITES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_KEYS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_DAYS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_PAGES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_PAGES, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::PAGES, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::PAGES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::SITES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::SITES, ['socialImageId'], CraftTable::ASSETS, ['id'], 'SET NULL', null);
    }
}

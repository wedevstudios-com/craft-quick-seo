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
            'keywords' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::IMPORTS, [
            'id' => $this->primaryKey(),
            'kind' => $this->string(20)->notNull(),
            'state' => $this->string(10)->notNull(),
            // A dry run says what would happen and changes nothing.
            'isDryRun' => $this->boolean()->notNull()->defaultValue(false),
            'isReplacing' => $this->boolean()->notNull()->defaultValue(false),
            'part' => $this->string(20),
            // What comes next within the part, so that a job that runs twice does nothing twice.
            'cursor' => $this->integer()->notNull()->defaultValue(0),
            'report' => $this->mediumText(),
            // The rows of a file, for as long as they're needed.
            'data' => $this->mediumText(),
            'userId' => $this->integer(),
            'dateFinished' => $this->dateTime(),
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
            // The last day somebody asked, and how often that day.
            'day' => $this->date()->notNull(),
            'dayHits' => $this->integer()->notNull()->defaultValue(1),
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
        $this->createTable(Table::ADDRESSES, [
            'id' => $this->primaryKey(),
            // The site that links there. Each has its own list, so audits of two sites don't get in each other's way.
            'forSiteId' => $this->integer()->notNull(),
            'hash' => $this->char(40)->notNull(),
            'url' => $this->text()->notNull(),
            'host' => $this->string()->notNull(),
            // The site it's on, when it's one of the install's own, and the element whose page it is.
            'siteId' => $this->integer(),
            'elementId' => $this->integer(),
            'state' => $this->string(10)->notNull(),
            'status' => $this->smallInteger(),
            'problem' => $this->string(20),
            'target' => $this->text(),
            'hops' => $this->smallInteger()->notNull()->defaultValue(0),
            'fails' => $this->smallInteger()->notNull()->defaultValue(0),
            'dateChecked' => $this->dateTime(),
            // The audit that saw it last, and on how many pages.
            'auditId' => $this->integer(),
            'pages' => $this->integer()->notNull()->defaultValue(0),
        ]);
        $this->createTable(Table::LINKS, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            // The page that has the link: an element's, or one that only has an address.
            'elementId' => $this->integer(),
            'fromId' => $this->integer(),
            'addressId' => $this->integer()->notNull(),
            // Whether it's in the element's fields. If not, an audit saw it on the page.
            'inContent' => $this->boolean()->notNull(),
            'auditId' => $this->integer(),
        ]);
        $this->createTable(Table::AUDITS, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'state' => $this->string(10)->notNull(),
            'phase' => $this->string(10)->notNull(),
            // The element that comes next, so that a job that runs twice does nothing twice.
            'cursor' => $this->integer(),
            'total' => $this->integer()->notNull()->defaultValue(0),
            'done' => $this->integer()->notNull()->defaultValue(0),
            'found' => $this->integer()->notNull()->defaultValue(0),
            'isComplete' => $this->boolean()->notNull()->defaultValue(false),
            'score' => $this->smallInteger(),
            'problem' => $this->string(20),
            'dateFinished' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::ISSUES, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'kind' => $this->string(30)->notNull(),
            'hash' => $this->char(40)->notNull(),
            // Without one, it's about the whole site.
            'elementId' => $this->integer(),
            'source' => $this->string(60),
            'data' => $this->text(),
            'number' => $this->integer()->notNull()->defaultValue(1),
            'isOpen' => $this->boolean()->notNull()->defaultValue(true),
            'isIgnored' => $this->boolean()->notNull()->defaultValue(false),
            'auditId' => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::ALERTS, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'kind' => $this->string(20)->notNull(),
            'data' => $this->text(),
            'dateResolved' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::ACTIVITY, [
            'id' => $this->primaryKey(),
            // Without one, it's about all sites.
            'siteId' => $this->integer(),
            'elementId' => $this->integer(),
            'userId' => $this->integer(),
            'source' => $this->string(10)->notNull(),
            'agent' => $this->string(60),
            'kind' => $this->string(20)->notNull(),
            'action' => $this->string(20)->notNull(),
            // The name it had then, for when it's gone.
            'subject' => $this->string()->notNull(),
            'data' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::AI_USAGE, [
            'id' => $this->primaryKey(),
            'day' => $this->date()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'userId' => $this->integer(),
            'requests' => $this->integer()->notNull()->defaultValue(0),
            'inputTokens' => $this->bigInteger()->notNull()->defaultValue(0),
            'outputTokens' => $this->bigInteger()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createTable(Table::SUGGESTIONS, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'elementId' => $this->integer()->notNull(),
            // Who asked for it.
            'userId' => $this->integer(),
            'property' => $this->string(20)->notNull(),
            'state' => $this->string(10)->notNull(),
            'text' => $this->text(),
            'problem' => $this->string(20),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    private function createIndexes(): void
    {
        $this->createIndex(null, Table::ACTIVITY, ['dateCreated']);
        $this->createIndex(null, Table::ACTIVITY, ['elementId', 'siteId']);
        $this->createIndex(null, Table::ACTIVITY, ['userId']);
        $this->createIndex(null, Table::AI_USAGE, ['day', 'siteId', 'userId'], true);
        $this->createIndex(null, Table::AI_USAGE, ['userId', 'day']);
        $this->createIndex(null, Table::SUGGESTIONS, ['siteId', 'elementId', 'property'], true);
        $this->createIndex(null, Table::SUGGESTIONS, ['siteId', 'state']);
        $this->createIndex(null, Table::REDIRECTS, ['sourceHash']);
        $this->createIndex(null, Table::REDIRECTS, ['targetHash']);
        $this->createIndex(null, Table::REDIRECTS, ['matchType', 'enabled']);
        $this->createIndex(null, Table::NOT_FOUND, ['pathHash', 'siteId'], true);
        $this->createIndex(null, Table::NOT_FOUND, ['dateCreated']);
        $this->createIndex(null, Table::NOT_FOUND, ['lastHit']);
        $this->createIndex(null, Table::NOT_FOUND, ['siteId', 'day']);
        $this->createIndex(null, Table::AI_TRAFFIC, ['day', 'siteId', 'source', 'pathHash'], true);
        $this->createIndex(null, Table::AI_TRAFFIC, ['siteId', 'day']);
        $this->createIndex(null, Table::GSC_SITES, ['siteId'], true);
        $this->createIndex(null, Table::GSC_KEYS, ['siteId', 'kind', 'hash'], true);
        $this->createIndex(null, Table::GSC_DAYS, ['siteId', 'kind', 'day', 'keyId'], true);
        $this->createIndex(null, Table::GSC_DAYS, ['keyId', 'day']);
        $this->createIndex(null, Table::GSC_PAGES, ['siteId', 'elementId'], true);
        $this->createIndex(null, Table::GSC_PAGES, ['siteId', 'state']);
        $this->createIndex(null, Table::ADDRESSES, ['forSiteId', 'hash'], true);
        $this->createIndex(null, Table::ADDRESSES, ['hash']);
        $this->createIndex(null, Table::ADDRESSES, ['elementId', 'siteId']);
        $this->createIndex(null, Table::ADDRESSES, ['auditId', 'state']);
        $this->createIndex(null, Table::LINKS, ['elementId', 'siteId']);
        $this->createIndex(null, Table::LINKS, ['addressId']);
        $this->createIndex(null, Table::LINKS, ['fromId']);
        $this->createIndex(null, Table::AUDITS, ['siteId', 'state']);
        $this->createIndex(null, Table::ISSUES, ['siteId', 'hash'], true);
        $this->createIndex(null, Table::ISSUES, ['siteId', 'kind']);
        $this->createIndex(null, Table::ISSUES, ['elementId']);
        $this->createIndex(null, Table::ALERTS, ['siteId', 'kind']);
        $this->createIndex(null, Table::PAGES, ['elementId', 'siteId'], true);
        $this->createIndex(null, Table::PAGES, ['siteId', 'source', 'elementId']);
        $this->createIndex(null, Table::PAGES, ['siteId', 'liveFrom']);
        $this->createIndex(null, Table::PAGES, ['siteId', 'titleHash']);
        $this->createIndex(null, Table::SITES, ['siteId'], true);
        $this->createIndex(null, Table::IMPORTS, ['kind', 'isDryRun']);
        $this->createIndex(null, Table::STATE, ['name'], true);
        $this->createIndex(null, Table::INDEX_NOW, ['dateCreated']);
    }

    private function addForeignKeys(): void
    {
        $this->addForeignKey(null, Table::IMPORTS, ['userId'], CraftTable::USERS, ['id'], 'SET NULL', null);
        $this->addForeignKey(null, Table::ACTIVITY, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::ACTIVITY, ['elementId'], CraftTable::ELEMENTS, ['id'], 'SET NULL', null);
        $this->addForeignKey(null, Table::ACTIVITY, ['userId'], CraftTable::USERS, ['id'], 'SET NULL', null);
        $this->addForeignKey(null, Table::AI_USAGE, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::AI_USAGE, ['userId'], CraftTable::USERS, ['id'], 'SET NULL', null);
        $this->addForeignKey(null, Table::SUGGESTIONS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::SUGGESTIONS, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::SUGGESTIONS, ['userId'], CraftTable::USERS, ['id'], 'SET NULL', null);
        $this->addForeignKey(null, Table::REDIRECTS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::NOT_FOUND, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::AI_TRAFFIC, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_SITES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_KEYS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_DAYS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_PAGES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::GSC_PAGES, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::ADDRESSES, ['forSiteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::ADDRESSES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::ADDRESSES, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::LINKS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::LINKS, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::LINKS, ['fromId'], Table::ADDRESSES, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::LINKS, ['addressId'], Table::ADDRESSES, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::AUDITS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::ISSUES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::ISSUES, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::ALERTS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::PAGES, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::PAGES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::SITES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::SITES, ['socialImageId'], CraftTable::ASSETS, ['id'], 'SET NULL', null);
    }
}

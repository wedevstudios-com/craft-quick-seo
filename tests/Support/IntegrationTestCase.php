<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use craft\db\Query;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\Plugin;
use yii\db\Transaction;

/**
 * Base class for tests that need a booted Craft application.
 *
 * Each test runs inside a database transaction that is rolled back afterwards, so tests never see each
 * other's data. Tests that need real commits (for example concurrency tests) can call
 * {@see self::withoutTransaction()} at the start.
 */
abstract class IntegrationTestCase extends TestCase
{
    private const SETTINGS = 'plugins.quick-seo.settings';

    private mixed $storedSettings = null;
    private ?Transaction $transaction = null;

    /** The plugin's project config before the test. Craft keeps changes in memory, where no rollback reaches. */
    private mixed $config = null;

    /** @var array<string, mixed> The plugin's settings before the test, which has the same model as all others */
    private array $settings = [];

    /** Whether the test changes field layouts, which Craft remembers after they're rolled back */
    public bool $changesLayouts = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CraftApp::boot();
        OtherPluginData::createTables();
    }

    protected function setUp(): void
    {
        parent::setUp();
        CraftApp::boot();
        $this->transaction = Craft::$app->getDb()->beginTransaction();
        $this->config = Craft::$app->getProjectConfig()->get(Plugin::PROJECT_CONFIG_PATH);
        $this->settings = Plugin::getInstance()->getSettings()->getAttributes();
        $this->storedSettings = Craft::$app->getProjectConfig()->get(self::SETTINGS);
        self::stayOffline();
    }

    /**
     * Refuses every request to another server. Tests that need an answer give the plugin a recorded one.
     */
    public static function stayOffline(): void
    {
        Compat::$httpHandler = static fn(RequestInterface $request): never => throw new RuntimeException("A test tried to open {$request->getUri()}.");
        if (CraftApp::isCraft6()) {
            // Craft 6's AI services use Laravel's client.
            \Illuminate\Support\Facades\Http::preventStrayRequests();
        }
    }

    protected function tearDown(): void
    {
        if (Craft::$app->getProjectConfig()->get(Plugin::PROJECT_CONFIG_PATH) !== $this->config) {
            Craft::$app->getProjectConfig()->set(Plugin::PROJECT_CONFIG_PATH, $this->config);
        }
        if (Craft::$app->getProjectConfig()->get(self::SETTINGS) !== $this->storedSettings) {
            Craft::$app->getProjectConfig()->set(self::SETTINGS, $this->storedSettings);
        }
        if ($this->transaction !== null && $this->transaction->getIsActive()) {
            $this->transaction->rollBack();
        }
        $this->transaction = null;
        // Craft remembers the version of a config that was rolled back, and then takes its own for out of date.
        $info = CraftApp::isCraft6() ? \CraftCms\Cms\Shared\Models\Info::fetch() : Craft::$app->getInfo();
        $info->configVersion = (string)(new Query())->select(['configVersion'])->from(['{{%info}}'])->scalar();
        if ($this->changesLayouts) {
            OtherPluginData::refresh();
        }
        foreach ($this->settings as $name => $value) {
            Plugin::getInstance()->getSettings()->$name = $value;
        }
        self::forgetCachedData();
        self::resetPluginServices();
        Craft::$app->getUser()->setIdentity(null);
        self::stayOffline();
        parent::tearDown();
    }

    /**
     * Replaces the plugin's services with fresh instances, so nothing they memoised during a test
     * (and rolled back in the database) leaks into the next one.
     */
    public static function resetPluginServices(): void
    {
        $plugin = Plugin::getInstance();
        foreach (Plugin::config()['components'] as $id => $definition) {
            $plugin->set($id, $definition);
        }
    }

    /**
     * Forgets data cached from rows that were rolled back. Craft 6 also still waits for that transaction's
     * commit to clear what it changed, and caches nothing until then.
     */
    private static function forgetCachedData(): void
    {
        Craft::$app->getCache()->flush();
        self::settleCaches();
    }

    /**
     * Clears what changes in this test's transaction should clear: Craft 6 waits for a commit that never comes.
     */
    public static function settleCaches(): void
    {
        if (CraftApp::isCraft6()) {
            app(\CraftCms\Cms\Cache\CacheInvalidator::class)->invalidatePendingTags();
        }
    }

    protected function withoutTransaction(): void
    {
        if ($this->transaction !== null && $this->transaction->getIsActive()) {
            $this->transaction->rollBack();
        }
        $this->transaction = null;
        self::forgetCachedData();
    }
}

<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use PHPUnit\Framework\TestCase;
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
    private ?Transaction $transaction = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        CraftApp::boot();
    }

    protected function setUp(): void
    {
        parent::setUp();
        CraftApp::boot();
        $this->transaction = Craft::$app->getDb()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->transaction !== null && $this->transaction->getIsActive()) {
            $this->transaction->rollBack();
        }
        $this->transaction = null;
        self::resetPluginServices();
        Craft::$app->getUser()->setIdentity(null);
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

    protected function withoutTransaction(): void
    {
        if ($this->transaction !== null && $this->transaction->getIsActive()) {
            $this->transaction->rollBack();
        }
        $this->transaction = null;
    }
}

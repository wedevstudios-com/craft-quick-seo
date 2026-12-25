<?php

namespace wedevstudios\quickseo\web\assets\cp;

use Craft;
use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;

/**
 * Scripts and styles of the plugin's control panel screens. The scripts are plain modules that define custom
 * elements, so a form that's loaded later (a slide-out, a new block) works without being set up.
 */
class CpAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CraftCpAsset::class];
        $this->js = ['field.js', 'defaults.js', 'identity.js', 'content.js', 'redirects.js', 'chart.js', 'copy.js', 'later.js', 'audit.js', 'alerts.js', 'assistants.js', 'suggestions.js', 'import.js'];
        $this->jsOptions = ['type' => 'module'];
        $this->css = ['cp.css'];

        parent::init();
    }

    /**
     * Craft takes the address of these files from `@web`. When that's another one than the control panel is open at,
     * such as another site's, browsers load Craft's scripts from there, but not modules. The files are here too.
     */
    public function publish($am): void
    {
        parent::publish($am);

        $request = Craft::$app->getRequest();
        $web = rtrim((string)Craft::getAlias('@web', false), '/');
        if (!$request->getIsConsoleRequest() && $web !== '' && str_starts_with((string)$this->baseUrl, "$web/") && !str_starts_with("$web/", $request->getHostInfo() . '/')) {
            $this->baseUrl = $request->getBaseUrl() . substr((string)$this->baseUrl, strlen($web));
        }
    }
}

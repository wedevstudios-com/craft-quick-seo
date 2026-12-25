<?php

namespace wedevstudios\quickseo\web\assets\cp;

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
}

<?php

namespace manonkindt\seoschema\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;

/**
 * Styles and behaviour for the plugin's own CP pages (redirects, 404s).
 */
class CpAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CraftCpAsset::class];
        $this->js = ['cp.js'];
        $this->css = ['cp.css'];
        parent::init();
    }
}

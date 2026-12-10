<?php

namespace manonkindt\seoschema\jobs;

use Craft;
use craft\queue\BaseJob;
use manonkindt\seoschema\Plugin;

/**
 * Sends changed URLs to IndexNow.
 */
class IndexNowJob extends BaseJob
{
    /** @var string[] */
    public array $urls = [];

    public function execute($queue): void
    {
        Plugin::getInstance()->indexNow->submit($this->urls);
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('seo-schema', 'Notifying IndexNow of {n, plural, =1{1 page} other{# pages}}', ['n' => count($this->urls)]);
    }
}

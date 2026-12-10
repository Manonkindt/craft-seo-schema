<?php

namespace manonkindt\seoschema\jobs;

use Craft;
use craft\queue\BaseJob;
use manonkindt\seoschema\Plugin;

/**
 * Crawls one site for the SEO audit.
 */
class CrawlJob extends BaseJob
{
    public int $siteId;

    public function execute($queue): void
    {
        $site = Craft::$app->getSites()->getSiteById($this->siteId);
        if (!$site) {
            return;
        }
        Plugin::getInstance()->crawler->crawl($site, function(int $done, int $total) use ($queue) {
            $this->setProgress($queue, $total ? $done / $total : 0, Craft::t('seo-schema', '{done} of {total} pages', ['done' => $done, 'total' => $total]));
        });
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('seo-schema', 'Crawling the site for the SEO audit');
    }

    public function getTtr(): int
    {
        return 3600;
    }
}

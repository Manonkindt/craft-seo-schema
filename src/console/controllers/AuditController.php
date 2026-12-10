<?php

namespace manonkindt\seoschema\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use manonkindt\seoschema\Plugin;
use yii\console\ExitCode;

/**
 * SEO audit from the command line, e.g. weekly with cron:
 *
 *   php craft seo-schema/audit/crawl            all sites
 *   php craft seo-schema/audit/crawl --site=nl  one site
 */
class AuditController extends Controller
{
    /** Site handle; empty for all sites with URLs. */
    public string $site = '';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site']);
    }

    /**
     * Crawls the site(s) and prints the health score and top issues.
     */
    public function actionCrawl(): int
    {
        $plugin = Plugin::getInstance();
        $sites = $this->site !== ''
            ? array_filter([Craft::$app->getSites()->getSiteByHandle($this->site)])
            : array_filter(Craft::$app->getSites()->getAllSites(), fn($s) => $s->hasUrls);

        if (!$sites) {
            $this->stderr("No site found.\n", Console::FG_RED);
            return ExitCode::USAGE;
        }

        $ok = true;
        foreach ($sites as $site) {
            $this->stdout("{$site->name}: crawling…\n");
            try {
                $started = false;
                $plugin->crawler->crawl($site, function(int $done, int $total) use (&$started) {
                    if (!$started) {
                        Console::startProgress(0, $total);
                        $started = true;
                    }
                    Console::updateProgress($done, $total);
                });
                Console::endProgress();
            } catch (\Throwable $e) {
                Console::endProgress();
                $this->stderr("  ✗ {$e->getMessage()}\n", Console::FG_RED);
                $ok = false;
                continue;
            }

            $audit = $plugin->audit->run($site, true);
            $this->stdout(sprintf("  Health score: %d%% · %d pages\n", $audit['score'], $audit['checked']), Console::FG_GREEN);
            foreach (array_slice($audit['top'], 0, 10) as $row) {
                $this->stdout(sprintf("  %-8s %4d  %s\n", $row['severity'], $row['count'], $row['label']));
            }
        }

        return $ok ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }
}

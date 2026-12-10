<?php

namespace manonkindt\seoschema\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use manonkindt\seoschema\Plugin;
use yii\console\ExitCode;

/**
 * Imports from other SEO plugins.
 *
 *   php craft seo-schema/import/seo-fields            fields + data
 *   php craft seo-schema/import/seo-fields --only=fields   switch field types (run locally, deploy project config)
 *   php craft seo-schema/import/seo-fields --only=data     defaults, redirects, 404s (run on every environment)
 *   php craft seo-schema/import/seo-fields --hosts=staging.example.com   treat redirects to these domains as paths
 */
class ImportController extends Controller
{
    /** fields, data, or empty for both */
    public string $only = '';

    /** Other domains of this site (staging, old domain), comma-separated: redirects to them become paths. */
    public string $hosts = '';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['only', 'hosts']);
    }

    /**
     * Imports everything from the SEO Fields plugin.
     */
    public function actionSeoFields(): int
    {
        $import = Plugin::getInstance()->seoFieldsImport;
        if (!$import->isAvailable()) {
            $this->stderr("No SEO Fields data found.\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        $summary = $import->summary();
        $this->stdout(sprintf(
            "Found: %d field(s), defaults for %d site(s), %d redirect(s), %d open 404(s).\n",
            count($summary['fields']), $summary['sites'], $summary['redirects'], $summary['notFound'],
        ));

        $ok = true;

        if ($this->only === '' || $this->only === 'fields') {
            $fields = $import->fields();
            foreach ($fields['converted'] as $handle) {
                $this->stdout("✓ Field “{$handle}” now uses SEO & Schema.org\n", Console::FG_GREEN);
            }
            foreach ($fields['errors'] as $error) {
                $this->stderr("✗ {$error}\n", Console::FG_RED);
                $ok = false;
            }
        }

        if ($this->only === '' || $this->only === 'data') {
            $hosts = array_filter(array_map('trim', explode(',', $this->hosts)));
            $other = array_diff_key($summary['hosts'], array_flip($hosts));
            if ($other) {
                $this->stdout("Redirects to other domains stay full URLs: " . implode(', ', array_map(fn($h, $n) => "$h ($n)", array_keys($other), $other)) . "\n", Console::FG_YELLOW);
                $this->stdout("If one of them is this site (staging, old domain), run again with --hosts=" . array_key_first($other) . "\n", Console::FG_YELLOW);
            }
            $data = $import->data($hosts);
            $this->stdout("✓ Site defaults: {$data['defaults']}\n", Console::FG_GREEN);
            $this->stdout("✓ Redirects: {$data['redirects']} imported, {$data['redirectsSkipped']} skipped\n", Console::FG_GREEN);
            $this->stdout("✓ 404s: {$data['notFound']}\n", Console::FG_GREEN);
            $this->stdout("✓ Sections left out of the sitemap: {$data['sitemapExcluded']}\n", Console::FG_GREEN);
            $this->stdout("✓ Schema mappings: {$data['schemaMappings']}\n", Console::FG_GREEN);
            if ($data['robots']) {
                $this->stdout("! robots.txt imported: check it under SEO → Sitemap & robots.txt\n", Console::FG_YELLOW);
            }
            foreach ($data['errors'] as $error) {
                $this->stderr("✗ {$error}\n", Console::FG_RED);
            }
        }

        $this->stdout("\nNext: remove SEO Fields' {{ seoFields… }} tags from your templates, check the site, then uninstall SEO Fields.\n");

        return $ok ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }
}

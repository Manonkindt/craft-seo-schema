<?php
/**
 * SEO & Schema.org plugin for Craft CMS 5.x
 *
 * Meta and social fields with live previews, schema.org, redirects, 404 log,
 * sitemaps and robots.txt.
 *
 * @copyright Copyright (c) 2026 Manon Kindt
 * @license   https://craftcms.github.io/license/ Craft License
 */

namespace manonkindt\seoschema;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\Fields;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use manonkindt\seoschema\fields\SeoField;
use manonkindt\seoschema\models\Settings;
use manonkindt\seoschema\services\Defaults;
use manonkindt\seoschema\services\Meta;
use manonkindt\seoschema\services\Schema;
use manonkindt\seoschema\services\Redirects;
use manonkindt\seoschema\services\Audit;
use manonkindt\seoschema\services\Crawler;
use manonkindt\seoschema\services\IndexNow;
use manonkindt\seoschema\services\SeoFieldsImport;
use manonkindt\seoschema\services\Sitemap;
use craft\events\ElementEvent;
use craft\events\ExceptionEvent;
use craft\services\Elements;
use craft\services\ProjectConfig;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\services\Gc;
use craft\web\ErrorHandler;
use manonkindt\seoschema\variables\SeoSchemaVariable;
use yii\base\Event;

/**
 * @property-read Defaults $defaults
 * @property-read Meta $meta
 * @property-read Schema $schema
 * @property-read Redirects $redirects
 * @property-read Sitemap $sitemap
 * @property-read SeoFieldsImport $seoFieldsImport
 * @property-read Audit $audit
 * @property-read IndexNow $indexNow
 * @property-read Crawler $crawler
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const HANDLE = 'seo-schema';

    public const PERMISSION_DEFAULTS = 'seo-schema:defaults';
    public const PERMISSION_REDIRECTS = 'seo-schema:redirects';
    public const PERMISSION_NOT_FOUND = 'seo-schema:404s';
    public const PERMISSION_AUDIT = 'seo-schema:audit';

    public string $schemaVersion = '1.2.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    public static function config(): array
    {
        return [
            'components' => [
                'defaults' => Defaults::class,
                'meta' => Meta::class,
                'schema' => Schema::class,
                'redirects' => Redirects::class,
                'sitemap' => Sitemap::class,
                'seoFieldsImport' => SeoFieldsImport::class,
                'audit' => Audit::class,
                'indexNow' => IndexNow::class,
                'crawler' => Crawler::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        Event::on(
            Fields::class,
            Fields::EVENT_REGISTER_FIELD_TYPES,
            static function(RegisterComponentTypesEvent $event) {
                $event->types[] = SeoField::class;
            }
        );

        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            static function(Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('seoSchema', SeoSchemaVariable::class);
            }
        );

        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            static function(RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => 'SEO & Schema.org',
                    'permissions' => [
                        self::PERMISSION_DEFAULTS => [
                            'label' => Craft::t('seo-schema', 'Edit SEO defaults'),
                        ],
                        self::PERMISSION_REDIRECTS => [
                            'label' => Craft::t('seo-schema', 'Manage redirects'),
                        ],
                        self::PERMISSION_NOT_FOUND => [
                            'label' => Craft::t('seo-schema', 'View and manage 404s'),
                        ],
                        self::PERMISSION_AUDIT => [
                            'label' => Craft::t('seo-schema', 'View the SEO audit'),
                        ],
                    ],
                ];
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function(RegisterUrlRulesEvent $event) {
                $event->rules['seo-schema'] = 'seo-schema/defaults/index';
                $event->rules['seo-schema/defaults'] = 'seo-schema/defaults/index';
                $event->rules['seo-schema/redirects'] = 'seo-schema/redirects/index';
                $event->rules['seo-schema/redirects/new'] = 'seo-schema/redirects/edit';
                $event->rules['seo-schema/redirects/<redirectId:\\d+>'] = 'seo-schema/redirects/edit';
                $event->rules['seo-schema/404s'] = 'seo-schema/not-found/index';
                $event->rules['seo-schema/sitemap'] = 'seo-schema/sitemap-settings/index';
                $event->rules['seo-schema/import'] = 'seo-schema/import/index';
                $event->rules['seo-schema/audit'] = 'seo-schema/audit/index';
                $event->rules['seo-schema/schema'] = 'seo-schema/schema/index';
                $event->rules['seo-schema/schema/<entryTypeUid:[\\w\\-]+>'] = 'seo-schema/schema/edit';
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $settings = $this->getSettings();
                if ($settings->sitemapEnabled) {
                    $event->rules['sitemap.xml'] = 'seo-schema/sitemap/index';
                    $event->rules['sitemaps/<type:section|group>-<handle:[\\w\\-]+>-<page:\\d+>.xml'] = 'seo-schema/sitemap/page';
                }
                if ($settings->robotsEnabled) {
                    $event->rules['robots.txt'] = 'seo-schema/sitemap/robots';
                }
                if ($settings->llmsEnabled) {
                    $event->rules['llms.txt'] = 'seo-schema/sitemap/llms';
                }
                if ($settings->indexNowEnabled && $settings->indexNowKey) {
                    $event->rules[$settings->indexNowKey . '.txt'] = 'seo-schema/sitemap/index-now-key';
                }
            }
        );

        Event::on(self::class, self::EVENT_AFTER_SAVE_SETTINGS, function() {
            $this->sitemap->invalidate();
            $this->audit->invalidate();
        });

        $this->registerAutoInject();
        $this->registerRedirects();
    }

    private function registerRedirects(): void
    {
        if (Craft::$app->getRequest()->getIsCpRequest()) {
            Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, function() {
                Craft::$app->getView()->registerTranslations('seo-schema', ['Delete the selected redirects?']);
            });
        }

        Event::on(
            ErrorHandler::class,
            ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION,
            fn(ExceptionEvent $event) => $this->redirects->handleException($event)
        );

        $before = fn(ElementEvent $event) => $this->redirects->beforeElementSave($event->element);
        $after = fn(ElementEvent $event) => $this->redirects->afterElementSave($event->element);
        Event::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, $before);
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $after);
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, fn(ElementEvent $event) => $this->indexNow->afterElementSave($event->element));
        Event::on(Elements::class, Elements::EVENT_BEFORE_UPDATE_SLUG_AND_URI, $before);
        Event::on(Elements::class, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI, $after);

        Event::on(Gc::class, Gc::EVENT_RUN, fn() => $this->redirects->pruneNotFound());
    }

    public function getCpNavItem(): ?array
    {
        $user = Craft::$app->getUser();
        $subnav = [];
        if ($user->checkPermission(self::PERMISSION_AUDIT)) {
            $subnav['audit'] = [
                'label' => Craft::t('seo-schema', 'Audit'),
                'url' => 'seo-schema/audit',
            ];
        }
        if ($user->checkPermission(self::PERMISSION_DEFAULTS)) {
            $subnav['defaults'] = [
                'label' => Craft::t('seo-schema', 'Defaults'),
                'url' => 'seo-schema/defaults',
            ];
        }
        if ($user->checkPermission(self::PERMISSION_REDIRECTS)) {
            $subnav['redirects'] = [
                'label' => Craft::t('seo-schema', 'Redirects'),
                'url' => 'seo-schema/redirects',
            ];
        }
        if ($user->checkPermission(self::PERMISSION_NOT_FOUND)) {
            $subnav['404s'] = [
                'label' => Craft::t('seo-schema', '404s'),
                'url' => 'seo-schema/404s',
            ];
        }
        if ($user->getIsAdmin()) {
            $subnav['sitemap'] = [
                'label' => Craft::t('seo-schema', 'Sitemap & robots.txt'),
                'url' => 'seo-schema/sitemap',
            ];
            $subnav['schema'] = [
                'label' => 'Schema.org',
                'url' => 'seo-schema/schema',
            ];
            if ($this->seoFieldsImport->isAvailable()) {
                $subnav['import'] = [
                    'label' => Craft::t('seo-schema', 'Import'),
                    'url' => 'seo-schema/import',
                ];
            }
        }
        if (!$subnav) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = 'SEO';
        $item['url'] = reset($subnav)['url'];
        $item['subnav'] = $subnav;

        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * Craft only writes the settings that were passed to savePluginSettings()
     * to project config, so saving one screen (schema, sitemap, the settings page)
     * would drop all the others. Always store the complete set.
     */
    public function afterSaveSettings(): void
    {
        parent::afterSaveSettings();

        Craft::$app->getProjectConfig()->set(
            ProjectConfig::PATH_PLUGINS . '.' . $this->handle . '.settings',
            ProjectConfigHelper::packAssociativeArrays($this->getSettings()->toArray()),
            'Save SEO & Schema.org settings',
        );
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('seo-schema/_settings.twig', [
            'settings' => $this->getSettings(),
        ]);
    }

    /**
     * Adds the meta tags to `{{ head() }}` on every front-end page, unless
     * `autoInject` is off (then templates call `{{ craft.seoSchema.render() }}`).
     */
    private function registerAutoInject(): void
    {
        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest() || !$request->getIsSiteRequest() || $request->getIsActionRequest()) {
            return;
        }

        Event::on(
            View::class,
            View::EVENT_END_PAGE,
            function(Event $event) {
                /** @var View $view */
                $view = $event->sender;
                if (
                    $view->getTemplateMode() !== View::TEMPLATE_MODE_SITE ||
                    !$this->getSettings()->autoInject ||
                    $this->meta->hasRendered()
                ) {
                    return;
                }

                $html = $this->meta->render();
                if ($html !== '') {
                    $view->registerHtml($html, View::POS_HEAD, 'seo-schema');
                }
            }
        );
    }
}

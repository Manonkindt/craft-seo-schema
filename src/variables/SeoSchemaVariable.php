<?php

namespace manonkindt\seoschema\variables;

use craft\base\ElementInterface;
use manonkindt\seoschema\models\SeoData;
use manonkindt\seoschema\models\SiteDefaults;
use manonkindt\seoschema\Plugin;
use Twig\Markup;

/**
 * `craft.seoSchema` in templates.
 */
class SeoSchemaVariable
{
    /**
     * Renders all meta tags. Only needed when `autoInject` is off.
     *
     *     {{ craft.seoSchema.render() }}
     *     {{ craft.seoSchema.render(entry, { title: 'Search' }) }}
     */
    public function render(?ElementInterface $element = null, array $overrides = []): Markup
    {
        return new Markup(Plugin::getInstance()->meta->render($element, $overrides), 'UTF-8');
    }

    /**
     * Override values for the current page.
     *
     *     {% do craft.seoSchema.set({ title: 'Search results', noindex: true }) %}
     */
    public function set(array $overrides): void
    {
        Plugin::getInstance()->meta->setOverrides($overrides);
    }

    /**
     * Adds an extra schema.org node to the page's JSON-LD.
     *
     *     {% do craft.seoSchema.addSchema({ '@type': 'Service', name: 'Webdesign' }) %}
     */
    public function addSchema(array $node): void
    {
        Plugin::getInstance()->schema->addNode($node);
    }

    /**
     * Use another element for the current page.
     *
     *     {% do craft.seoSchema.setElement(product) %}
     */
    public function setElement(?ElementInterface $element): void
    {
        Plugin::getInstance()->meta->setElement($element);
    }

    /**
     * All resolved tag values as an array, e.g. for a custom template.
     */
    public function tags(?ElementInterface $element = null, array $overrides = []): array
    {
        return Plugin::getInstance()->meta->getTags($element, $overrides);
    }

    public function data(?ElementInterface $element): SeoData
    {
        return Plugin::getInstance()->meta->getData($element);
    }

    public function defaults(?int $siteId = null): SiteDefaults
    {
        return Plugin::getInstance()->defaults->getForSite($siteId);
    }
}

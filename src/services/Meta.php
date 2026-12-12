<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\web\View;
use manonkindt\seoschema\fields\SeoField;
use manonkindt\seoschema\models\SeoData;
use manonkindt\seoschema\Plugin;
use yii\base\Component;

/**
 * Works out the meta tags for a page and renders them.
 */
class Meta extends Component
{
    private ?ElementInterface $element = null;
    private bool $elementSet = false;
    private array $overrides = [];
    private bool $rendered = false;

    /**
     * Use this element for the current page instead of the one Craft matched
     * from the URL (handy for custom routes).
     */
    public function setElement(?ElementInterface $element): void
    {
        $this->element = $element;
        $this->elementSet = true;
    }

    /**
     * Override values for the current page. Keys: title, fullTitle,
     * description, image (Asset or URL), noindex, nofollow, canonical,
     * ogTitle, ogDescription, schema (false to drop the page's schema, or
     * an array of property paths => values for the main entity).
     */
    public function setOverrides(array $overrides): void
    {
        $this->overrides = array_merge($this->overrides, $overrides);
    }

    public function getElement(): ?ElementInterface
    {
        if ($this->elementSet) {
            return $this->element;
        }
        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest() || !$request->getIsSiteRequest()) {
            return null;
        }
        return Craft::$app->getUrlManager()->getMatchedElement() ?: null;
    }

    public function hasRendered(): bool
    {
        return $this->rendered;
    }

    /**
     * The SEO data of an element: the value of its first SEO field, or an
     * empty one (so the defaults still apply).
     */
    public function getData(?ElementInterface $element): SeoData
    {
        if ($element) {
            foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                if ($field instanceof SeoField) {
                    $value = $element->getFieldValue($field->handle);
                    if ($value instanceof SeoData) {
                        return $value;
                    }
                }
            }
        }

        $data = new SeoData();
        $data->setContext($element, null);
        return $data;
    }

    /**
     * All tag values for a page, as a plain array.
     */
    public function getTags(?ElementInterface $element = null, array $overrides = []): array
    {
        $element ??= $this->getElement();
        $overrides = array_merge($this->overrides, $overrides);
        $data = $this->getData($element);
        $defaults = $data->getDefaults();
        $settings = Plugin::getInstance()->getSettings();

        $site = $element?->getSite() ?? Craft::$app->getSites()->getCurrentSite();

        // Title
        if (isset($overrides['fullTitle'])) {
            $fullTitle = (string)$overrides['fullTitle'];
        } elseif (isset($overrides['title'])) {
            $fullTitle = $defaults->formatTitle((string)$overrides['title']);
        } else {
            $fullTitle = $data->getFullTitle();
        }
        $title = (string)($overrides['title'] ?? $data->getTitle());

        // Description
        $description = $overrides['description'] ?? $data->getDescription();

        // Robots
        $noindex = (bool)($overrides['noindex'] ?? $data->noindex);
        $nofollow = (bool)($overrides['nofollow'] ?? $data->nofollow);
        if ($settings->noindexOnNonProduction && Craft::$app->env !== 'production') {
            $noindex = $nofollow = true;
        }
        $robots = [$noindex ? 'noindex' : 'index', $nofollow ? 'nofollow' : 'follow'];
        if (!$noindex) {
            $robots[] = 'max-image-preview:large';
        }

        // Canonical
        $canonical = $overrides['canonical'] ?? $data->getCanonical() ?? $this->currentUrl();

        // Image
        $image = null;
        $imageOverride = $overrides['image'] ?? null;
        if ($imageOverride instanceof Asset) {
            $image = $this->imageTag($imageOverride);
        } elseif (is_string($imageOverride) && $imageOverride !== '') {
            $image = ['url' => $imageOverride, 'width' => null, 'height' => null, 'alt' => null];
        } elseif ($asset = $data->getOgImage()) {
            $image = $this->imageTag($asset);
        }

        // On the homepage the entry title is usually just "Home": share the homepage title or the site name instead
        $ogFallback = $title !== '' ? $title : $defaults->getSiteName();
        if ($data->isHomepage() && !$data->metaTitle && !isset($overrides['title'])) {
            $ogFallback = $defaults->homepageTitle ?: $defaults->getSiteName();
        }
        $ogTitle = $overrides['ogTitle'] ?? ($data->ogTitle ?? $ogFallback);
        $ogDescription = $overrides['ogDescription'] ?? $data->ogDescription ?? $description;

        // Open Graph type: "article" only for pages mapped to an article type in schema.org
        $ogType = $overrides['ogType'] ?? null;
        if (!$ogType && $data->isHomepage()) {
            $ogType = 'website';
        } elseif (!$ogType) {
            $mapping = Plugin::getInstance()->schema->getMapping($element);
            $ogType = $mapping && in_array($mapping['type'], ['Article', 'BlogPosting', 'NewsArticle'], true) ? 'article' : 'website';
        }

        // Open Graph wants language_TERRITORY (nl_BE); a bare language ("nl") isn't valid, so leave it out
        $locale = null;
        if (preg_match('/^([a-z]{2,3})[-_]([a-z]{2})$/i', $site->language, $m)) {
            $locale = strtolower($m[1]) . '_' . strtoupper($m[2]);
        }

        $tags = [
            'title' => $fullTitle,
            'description' => $description,
            'robots' => implode(', ', $robots),
            'canonical' => $noindex ? null : $canonical,
            'alternates' => $noindex ? [] : $this->alternates($element),
            'og' => [
                'type' => $ogType,
                'siteName' => $defaults->getSiteName(),
                'url' => $canonical,
                'locale' => $locale,
                'title' => $ogTitle,
                'description' => $ogDescription,
                'image' => $image,
            ],
            'twitter' => [
                'card' => $image ? 'summary_large_image' : 'summary',
                'site' => $defaults->getTwitterHandle(),
            ],
            'verification' => $data->isHomepage() ? $defaults->getVerificationTags() : [],
        ];

        $schema = Plugin::getInstance()->schema;
        $graph = $schema->getGraph($element, $data, $tags, $overrides['schema'] ?? null);
        $tags['jsonLd'] = $graph ? $schema->toJson($graph) : null;

        return $tags;
    }

    public function render(?ElementInterface $element = null, array $overrides = []): string
    {
        $this->rendered = true;

        return Craft::$app->getView()->renderTemplate(
            'seo-schema/_frontend/meta.twig',
            ['meta' => $this->getTags($element, $overrides)],
            View::TEMPLATE_MODE_CP,
        );
    }

    /**
     * URL of the social sharing version of an image.
     */
    public function getImageUrl(Asset $asset): ?string
    {
        $tag = $this->imageTag($asset);
        return $tag['url'] ?? null;
    }

    private function imageTag(Asset $asset): ?array
    {
        $settings = Plugin::getInstance()->getSettings();
        $transform = [
            'width' => $settings->ogImageWidth,
            'height' => $settings->ogImageHeight,
            'mode' => 'crop',
            'position' => $asset->getHasFocalPoint() ? null : 'center-center',
        ];
        if ($transform['position'] === null) {
            unset($transform['position']);
        }

        $isTransformable = in_array(strtolower((string)$asset->getExtension()), ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif'], true);
        $url = $isTransformable ? $asset->getUrl($transform, true) : $asset->getUrl();
        if (!$url) {
            return null;
        }

        return [
            'url' => $url,
            'width' => $isTransformable ? $settings->ogImageWidth : $asset->getWidth(),
            'height' => $isTransformable ? $settings->ogImageHeight : $asset->getHeight(),
            'alt' => $asset->alt ?? null,
        ];
    }

    /**
     * hreflang links to the same element in the other sites.
     */
    private function alternates(?ElementInterface $element): array
    {
        if (!$element || !$element->id || !Craft::$app->getIsMultiSite()) {
            return [];
        }

        $versions = $element::find()
            ->id($element->id)
            ->siteId('*')
            ->all();

        $links = [];
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $xDefault = null;
        foreach ($versions as $version) {
            $url = $version->getUrl();
            if (!$url) {
                continue;
            }
            $links[] = ['hreflang' => $version->getSite()->language, 'href' => $url];
            if ($version->siteId === $primarySiteId) {
                $xDefault = $url;
            }
        }

        if (count($links) < 2) {
            return [];
        }
        if ($xDefault) {
            $links[] = ['hreflang' => 'x-default', 'href' => $xDefault];
        }
        return $links;
    }

    private function currentUrl(): ?string
    {
        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest()) {
            return null;
        }
        return strtok($request->getAbsoluteUrl(), '?') ?: null;
    }
}

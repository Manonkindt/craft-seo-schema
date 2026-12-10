<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use DateTimeInterface;
use Illuminate\Support\Collection;
use manonkindt\seoschema\models\SeoData;
use manonkindt\seoschema\models\SiteDefaults;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\schema\Catalog;
use yii\base\Component;

/**
 * Builds the schema.org JSON-LD for a page.
 *
 * The main entity of a page comes from three layers, last one wins:
 * 1. the mapping of the entry type (Twig templates, set by an admin)
 * 2. the values an editor typed in the SEO field's Schema tab
 * 3. overrides from templates (`craft.seoSchema.set({schema: …})`)
 */
class Schema extends Component
{
    /** Extra nodes added from templates with craft.seoSchema.addSchema(). */
    private array $extraNodes = [];

    /** Errors from mapping templates, per property path (shown to admins in the field). */
    private array $errors = [];

    public function addNode(array $node): void
    {
        $this->extraNodes[] = $node;
    }

    // Mappings
    // -------------------------------------------------------------------------

    /**
     * The mapping for an element: ['type' => 'JobPosting', 'values' => [path => template]].
     */
    public function getMapping(?ElementInterface $element): ?array
    {
        if (!$element instanceof Entry) {
            return null;
        }
        $typeUid = $element->getType()->uid;
        return $this->getMappingByEntryType($typeUid);
    }

    public function getMappingByEntryType(string $entryTypeUid): ?array
    {
        $raw = Plugin::getInstance()->getSettings()->schemaMappings[$entryTypeUid] ?? null;
        if (!$raw || empty($raw['type']) || !Catalog::type($raw['type'])) {
            return null;
        }
        $values = [];
        foreach ($raw['values'] ?? [] as $row) {
            if (isset($row['path'], $row['template']) && $row['template'] !== '') {
                $values[$row['path']] = $row['template'];
            }
        }
        return ['type' => $raw['type'], 'values' => $values];
    }

    /**
     * Mapping values in project-config-safe form (no dots in keys).
     */
    public static function packValues(array $values): array
    {
        $rows = [];
        foreach ($values as $path => $template) {
            $template = trim((string)$template);
            if ($template !== '') {
                $rows[] = ['path' => (string)$path, 'template' => $template];
            }
        }
        return $rows;
    }

    // Resolving values
    // -------------------------------------------------------------------------

    /**
     * Runs the mapping templates for an element.
     *
     * @return array<string, mixed> path => value (string, or a raw value for bare field handles)
     */
    public function resolveMapping(ElementInterface $element, array $mapping, SeoData $data): array
    {
        $this->errors = [];
        $view = Craft::$app->getView();
        $resolved = [];

        foreach ($mapping['values'] as $path => $template) {
            // `{heroImage}` → the raw field value, so assets and dates keep their type
            if (preg_match('/^\{\s*(\w+)\s*\}$/', $template, $m) && $element->getFieldLayout()?->getFieldByHandle($m[1])) {
                $resolved[$path] = $element->getFieldValue($m[1]);
                continue;
            }
            try {
                $resolved[$path] = $view->renderObjectTemplate($template, $element, [
                    'seo' => $data,
                    'site' => $element->getSite(),
                ]);
            } catch (\Throwable $e) {
                $resolved[$path] = null;
                $this->errors[$path] = $e->getMessage();
                Craft::warning("Schema mapping “{$path}” failed: {$e->getMessage()}", __METHOD__);
            }
        }

        return $resolved;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Flat path => value map for the main entity, before conversion.
     */
    public function getFlatValues(ElementInterface $element, SeoData $data, ?array $editorValues = null): array
    {
        $mapping = $this->getMapping($element);
        if (!$mapping) {
            return [];
        }
        $values = $this->resolveMapping($element, $mapping, $data);

        $editorValues ??= $data->schema['values'] ?? [];
        foreach ($editorValues as $path => $value) {
            if (is_string($value) && trim($value) !== '') {
                $values[$path] = trim($value);
            }
        }
        return $values;
    }

    // Building the graph
    // -------------------------------------------------------------------------

    /**
     * The full JSON-LD graph for a page.
     */
    public function getGraph(?ElementInterface $element, SeoData $data, array $tags, mixed $override = null, ?array $editorValues = null, ?bool $disabled = null): array
    {
        $settings = Plugin::getInstance()->getSettings();
        if (!$settings->schemaEnabled || $override === false) {
            return [];
        }

        $defaults = $data->getDefaults();
        $site = $element?->getSite() ?? Craft::$app->getSites()->getCurrentSite();
        $siteUrl = rtrim((string)($site->getBaseUrl() ?: UrlHelper::siteUrl()), '/') . '/';
        $pageUrl = $tags['canonical'] ?? $tags['og']['url'] ?? $siteUrl;

        $graph = [];

        // Organization
        $organization = $this->organizationNode($defaults, $siteUrl);
        if ($organization) {
            $graph[] = $organization;
        }

        // Website
        $graph[] = array_filter([
            '@type' => 'WebSite',
            '@id' => $siteUrl . '#website',
            'url' => $siteUrl,
            'name' => $defaults->getSiteName(),
            'inLanguage' => $site->language,
            'publisher' => $organization ? ['@id' => $organization['@id']] : null,
        ]);

        // Breadcrumbs
        $breadcrumb = $settings->breadcrumbs ? $this->breadcrumbNode($element, $pageUrl, $siteUrl) : null;

        // Web page
        $graph[] = array_filter([
            '@type' => 'WebPage',
            '@id' => $pageUrl . '#webpage',
            'url' => $pageUrl,
            'name' => $tags['title'] ?? null,
            'description' => $tags['description'] ?? null,
            'inLanguage' => $site->language,
            'isPartOf' => ['@id' => $siteUrl . '#website'],
            'breadcrumb' => $breadcrumb ? ['@id' => $breadcrumb['@id']] : null,
        ]);
        if ($breadcrumb) {
            $graph[] = $breadcrumb;
        }

        // Main entity
        $disabled ??= !empty($data->schema['disabled']);
        if ($element && !$disabled) {
            $node = $this->mainEntity($element, $data, $editorValues, $pageUrl, is_array($override) ? $override : []);
            if ($node) {
                $graph[] = $node;
            }
        }

        foreach ($this->extraNodes as $node) {
            $graph[] = $node;
        }

        return $graph;
    }

    /**
     * The page's main entity (JobPosting, Recipe…), or null when the entry
     * type has no mapping.
     */
    public function mainEntity(ElementInterface $element, SeoData $data, ?array $editorValues = null, ?string $pageUrl = null, array $override = []): ?array
    {
        $mapping = $this->getMapping($element);
        if (!$mapping) {
            return null;
        }
        $flat = array_merge($this->getFlatValues($element, $data, $editorValues), $override);
        $site = $element->getSite();
        $siteUrl = rtrim((string)($site->getBaseUrl() ?: UrlHelper::siteUrl()), '/') . '/';
        $node = $this->buildNode($mapping['type'], $flat, $data->getDefaults(), $siteUrl);
        if (!$node) {
            return null;
        }
        $pageUrl ??= $data->getCanonical() ?? $siteUrl;
        $node['@id'] = $pageUrl . '#' . strtolower($mapping['type']);
        $node['mainEntityOfPage'] = ['@id' => $pageUrl . '#webpage'];
        return $node;
    }

    /**
     * What the mapping gives for each property, as text for the field's
     * placeholders.
     *
     * @return array<string, string>
     */
    public function placeholders(ElementInterface $element, SeoData $data): array
    {
        $mapping = $this->getMapping($element);
        if (!$mapping) {
            return [];
        }
        $def = Catalog::type($mapping['type']);
        $resolved = $this->resolveMapping($element, $mapping, $data);
        $defaults = $data->getDefaults();
        $out = [];
        foreach ($def['properties'] as $path => $prop) {
            $raw = $resolved[$path] ?? null;
            if ($prop['kind'] === 'organization') {
                $out[$path] = $this->isEmpty($raw) ? ($defaults->orgName ?: $defaults->getSiteName()) : self::text($raw);
                continue;
            }
            $value = $this->convert($prop, $raw);
            $out[$path] = $this->display($prop, $value);
        }
        return $out;
    }

    private function display(array $prop, mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($prop['kind'] === 'enum') {
            return (string)($prop['options'][$value] ?? $value);
        }
        if (is_array($value)) {
            $lines = [];
            foreach ($value as $item) {
                if (is_array($item) && isset($item['acceptedAnswer'])) {
                    $lines[] = ($item['name'] ?? '') . "\n" . ($item['acceptedAnswer']['text'] ?? '') . "\n";
                } elseif (is_array($item)) {
                    $lines[] = (string)($item['text'] ?? $item['name'] ?? '');
                } else {
                    $lines[] = (string)$item;
                }
            }
            return trim(implode("\n", $lines));
        }
        return (string)$value;
    }

    /**
     * Turns flat path values into a nested schema node of the given type.
     */
    public function buildNode(string $type, array $flat, SiteDefaults $defaults, string $siteUrl): ?array
    {
        $def = Catalog::type($type);
        if (!$def) {
            return null;
        }

        $node = ['@type' => $type];

        foreach ($def['properties'] as $path => $prop) {
            $raw = $flat[$path] ?? null;

            if ($prop['kind'] === 'organization') {
                $value = $this->isEmpty($raw)
                    ? $this->organizationReference($defaults, $siteUrl)
                    : ['@type' => 'Organization', 'name' => self::text($raw)];
            } else {
                $value = $this->convert($prop, $raw);
            }

            if ($this->isEmpty($value)) {
                continue;
            }
            $this->setPath($node, $path, $value, $def['nodes'] ?? []);
        }

        return $this->clean($node);
    }

    /**
     * Which required properties have no value.
     *
     * @return string[] labels
     */
    public function missingRequired(string $type, array $node): array
    {
        $def = Catalog::type($type);
        if (!$def) {
            return [];
        }
        $missing = [];
        foreach ($def['properties'] as $path => $prop) {
            if (empty($prop['required'])) {
                continue;
            }
            $value = $node;
            foreach (explode('.', $path) as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            if ($this->isEmpty($value)) {
                $missing[] = $prop['label'];
            }
        }
        return $missing;
    }

    /**
     * @param bool $forScriptTag escape < > & so the JSON can't break out of a <script> tag.
     *   Only turn off for display (the CP preview escapes it itself).
     */
    public function toJson(array $graph, bool $forScriptTag = true): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
        if ($forScriptTag) {
            $flags |= JSON_HEX_TAG | JSON_HEX_AMP;
        }
        return Json::encode(['@context' => 'https://schema.org', '@graph' => array_values($graph)], $flags);
    }

    // Value conversion
    // -------------------------------------------------------------------------

    public function convert(array $prop, mixed $raw): mixed
    {
        if ($this->isEmpty($raw)) {
            return null;
        }

        switch ($prop['kind']) {
            case 'image':
                return $this->imageUrl($raw);

            case 'date':
                return $this->date($raw);

            case 'number':
                $text = str_replace([' ', ','], ['', '.'], self::text($raw));
                if (!is_numeric($text)) {
                    return null;
                }
                return $text + 0;

            case 'boolean':
                $text = strtolower(self::text($raw));
                if (in_array($text, ['1', 'true', 'yes', 'ja', 'on'], true)) {
                    return true;
                }
                if (in_array($text, ['0', 'false', 'no', 'nee', 'off'], true)) {
                    return false;
                }
                return null;

            case 'duration':
                $text = self::text($raw);
                if (is_numeric($text)) {
                    $minutes = (int)$text;
                    $hours = intdiv($minutes, 60);
                    return 'PT' . ($hours ? $hours . 'H' : '') . ($minutes % 60 || !$hours ? ($minutes % 60) . 'M' : '');
                }
                return preg_match('/^P(T|\d)/', $text) ? $text : null;

            case 'url':
                $text = self::text($raw);
                return UrlHelper::isAbsoluteUrl($text) ? $text : UrlHelper::siteUrl($text);

            case 'html':
                return trim((string)$this->scalar($raw));

            case 'enum':
                $text = self::text($raw);
                if (isset($prop['options'][$text])) {
                    return $text;
                }
                // Allow the short form (InStock → https://schema.org/InStock)
                foreach (array_keys($prop['options']) as $option) {
                    if (str_ends_with($option, '/' . $text)) {
                        return $option;
                    }
                }
                return null;

            case 'list':
                return $this->lines($raw) ?: null;

            case 'steps':
                $json = $this->json($raw);
                if ($json !== null) {
                    return $json;
                }
                return array_map(fn($line) => ['@type' => 'HowToStep', 'text' => $line], $this->lines($raw)) ?: null;

            case 'faq':
                return $this->faq($raw);

            default:
                return self::text($raw);
        }
    }

    private function scalar(mixed $raw): string
    {
        if ($raw instanceof ElementQueryInterface) {
            $raw = $raw->all();
        }
        if ($raw instanceof Collection) {
            $raw = $raw->all();
        }
        if (is_array($raw)) {
            return implode(', ', array_map(fn($item) => is_object($item) && isset($item->title) ? (string)$item->title : (is_scalar($item) ? (string)$item : ''), $raw));
        }
        if ($raw instanceof DateTimeInterface) {
            return $raw->format(DATE_ATOM);
        }
        if (is_object($raw) && !method_exists($raw, '__toString')) {
            return '';
        }
        return (string)$raw;
    }

    public static function text(mixed $raw): string
    {
        return SeoData::toPlainText((new self())->scalar($raw));
    }

    private function imageUrl(mixed $raw): ?string
    {
        $asset = null;
        if ($raw instanceof Asset) {
            $asset = $raw;
        } elseif ($raw instanceof ElementQueryInterface) {
            $asset = (clone $raw)->kind('image')->one();
        } elseif ($raw instanceof Collection) {
            $asset = $raw->first(fn($a) => $a instanceof Asset);
        } elseif (is_numeric($raw)) {
            $asset = Asset::find()->id((int)$raw)->one();
        }
        if ($asset instanceof Asset) {
            return $asset->getUrl(null, true);
        }
        $text = self::text($raw);
        if ($text === '') {
            return null;
        }
        return UrlHelper::isAbsoluteUrl($text) ? $text : UrlHelper::siteUrl($text);
    }

    private function date(mixed $raw): ?string
    {
        if ($raw instanceof DateTimeInterface) {
            return $raw->format(DATE_ATOM);
        }
        $text = self::text($raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            return $text;
        }
        try {
            $date = DateTimeHelper::toDateTime($text);
        } catch (\Throwable) {
            $date = false;
        }
        return $date ? $date->format(DATE_ATOM) : null;
    }

    /**
     * @return string[]
     */
    private function lines(mixed $raw): array
    {
        $json = $this->json($raw);
        if (is_array($json)) {
            return array_values(array_filter(array_map(fn($v) => is_scalar($v) ? trim((string)$v) : '', $json)));
        }
        if ($raw instanceof ElementQueryInterface || $raw instanceof Collection || is_array($raw)) {
            $raw = str_replace(', ', "\n", $this->scalar($raw));
        }
        $text = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/li)\b[^>]*>/i', "\n", (string)$this->scalar($raw))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $text))));
    }

    private function faq(mixed $raw): ?array
    {
        $json = $this->json($raw);
        if ($json !== null) {
            return $json;
        }
        $text = trim(str_replace("\r", '', $this->scalar($raw)));
        $items = [];
        foreach (preg_split('/\n\s*\n/', $text) as $block) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", trim($block)))));
            if (count($lines) < 2) {
                continue;
            }
            $items[] = [
                '@type' => 'Question',
                'name' => array_shift($lines),
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => implode("\n", $lines)],
            ];
        }
        return $items ?: null;
    }

    private function json(mixed $raw): ?array
    {
        if (is_array($raw) && array_is_list($raw) && (empty($raw) || is_array($raw[0]))) {
            return $raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '' || ($raw[0] !== '[' && $raw[0] !== '{')) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    // Nodes
    // -------------------------------------------------------------------------

    public function organizationNode(SiteDefaults $defaults, string $siteUrl): ?array
    {
        if (!$defaults->orgType) {
            return null;
        }

        $logo = $defaults->getOrgLogo();
        $node = [
            '@type' => $defaults->orgType,
            '@id' => $siteUrl . '#organization',
            'name' => $defaults->orgName ?: $defaults->getSiteName(),
            'url' => $siteUrl,
            'logo' => $logo ? $logo->getUrl(null, true) : null,
            'description' => $defaults->orgDescription,
            'telephone' => $defaults->orgTelephone,
            'email' => $defaults->orgEmail,
            'sameAs' => $defaults->getOrgSameAs() ?: null,
        ];

        if ($defaults->orgLocality || $defaults->orgStreetAddress) {
            $node['address'] = [
                '@type' => 'PostalAddress',
                'streetAddress' => $defaults->orgStreetAddress,
                'postalCode' => $defaults->orgPostalCode,
                'addressLocality' => $defaults->orgLocality,
                'addressCountry' => $defaults->orgCountry,
            ];
        }

        if (Catalog::isLocalBusiness($defaults->orgType)) {
            if ($logo) {
                $node['image'] = $node['logo'];
            }
            $node['openingHours'] = $defaults->getOrgOpeningHours() ?: null;
            $node['priceRange'] = $defaults->orgPriceRange;
        }

        return $this->clean($node);
    }

    /**
     * The site's organization, embedded (Google wants e.g. hiringOrganization inline).
     */
    private function organizationReference(SiteDefaults $defaults, string $siteUrl): array
    {
        $logo = $defaults->getOrgLogo();
        return array_filter([
            '@type' => $defaults->orgType ?: 'Organization',
            '@id' => $defaults->orgType ? $siteUrl . '#organization' : null,
            'name' => $defaults->orgName ?: $defaults->getSiteName(),
            'sameAs' => $siteUrl,
            'logo' => $logo?->getUrl(null, true),
        ]);
    }

    private function breadcrumbNode(?ElementInterface $element, string $pageUrl, string $siteUrl): ?array
    {
        if (!$element || !$element->getUrl() || (method_exists($element, 'getIsHomepage') && $element->getIsHomepage())) {
            return null;
        }

        $crumbs = [];
        $home = Entry::find()->uri('__home__')->siteId($element->siteId)->one();
        $crumbs[] = ['name' => $home?->title ?: Craft::t('seo-schema', 'Home'), 'url' => $siteUrl];

        if (method_exists($element, 'getAncestors')) {
            foreach ($element->getAncestors()->all() as $ancestor) {
                if ($ancestor->getUrl()) {
                    $crumbs[] = ['name' => (string)$ancestor->title, 'url' => $ancestor->getUrl()];
                }
            }
        }
        $crumbs[] = ['name' => (string)$element->title, 'url' => $element->getUrl()];

        $items = [];
        foreach ($crumbs as $i => $crumb) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $crumb['name'],
                'item' => $crumb['url'],
            ];
        }

        return [
            '@type' => 'BreadcrumbList',
            '@id' => $pageUrl . '#breadcrumb',
            'itemListElement' => $items,
        ];
    }

    // Helpers
    // -------------------------------------------------------------------------

    private function setPath(array &$node, string $path, mixed $value, array $nodeTypes): void
    {
        $keys = explode('.', $path);
        $ref = &$node;
        $prefix = '';
        foreach ($keys as $i => $key) {
            $prefix = $prefix === '' ? $key : "$prefix.$key";
            if ($i === count($keys) - 1) {
                $ref[$key] = $value;
                break;
            }
            if (!isset($ref[$key]) || !is_array($ref[$key])) {
                $ref[$key] = isset($nodeTypes[$prefix]) ? ['@type' => $nodeTypes[$prefix]] : [];
            }
            $ref = &$ref[$key];
        }
    }

    /**
     * Removes empty values and nodes that only have a @type.
     */
    private function clean(array $node): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $value = $this->clean($value);
                $meaningful = array_diff_key($value, ['@type' => true]);
                if (!$meaningful) {
                    unset($node[$key]);
                    continue;
                }
                $node[$key] = $value;
            } elseif ($value === null || $value === '') {
                unset($node[$key]);
            }
        }
        return $node;
    }

    private function isEmpty(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return true;
        }
        if ($value instanceof ElementQueryInterface) {
            return !(clone $value)->exists();
        }
        if ($value instanceof Collection) {
            return $value->isEmpty();
        }
        if (is_string($value)) {
            return trim($value) === '';
        }
        return false;
    }
}

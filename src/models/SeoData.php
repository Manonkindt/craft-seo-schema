<?php

namespace manonkindt\seoschema\models;

use Craft;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\elements\Asset;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\StringHelper;
use Illuminate\Support\Collection;
use manonkindt\seoschema\fields\SeoField;
use manonkindt\seoschema\Plugin;

/**
 * The value of an SEO field, plus the fallback logic.
 *
 * The plain properties hold what the editor typed. The getters return what
 * ends up on the page: the typed value, else a fallback field, else the site
 * defaults.
 */
class SeoData extends Model
{
    public const DESCRIPTION_LENGTH = 160;

    public ?string $metaTitle = null;

    /** Use the meta title as is, without the title pattern (site name). */
    public bool $titleOnly = false;
    public ?string $metaDescription = null;
    public ?string $ogTitle = null;
    public ?string $ogDescription = null;
    public ?int $ogImageId = null;
    public bool $noindex = false;
    public bool $nofollow = false;
    public ?string $canonical = null;

    /** Reserved for schema.org (phase 2). */
    public array $schema = [];

    private ?ElementInterface $element = null;
    private ?SeoField $field = null;

    /** Keys that are stored in the database. */
    public const STORED = [
        'metaTitle', 'titleOnly', 'metaDescription', 'ogTitle', 'ogDescription', 'ogImageId',
        'noindex', 'nofollow', 'canonical', 'schema',
    ];

    public static function fromArray(array $values): self
    {
        if (self::isSeoFieldsValue($values)) {
            $values = self::fromSeoFields($values);
        }

        $data = new self();
        foreach (self::STORED as $key) {
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $value = $values[$key];
            switch ($key) {
                case 'ogImageId':
                    if (is_array($value)) {
                        $value = reset($value);
                    }
                    $data->ogImageId = $value !== null && $value !== '' && $value !== false ? (int)$value : null;
                    break;
                case 'noindex':
                case 'nofollow':
                case 'titleOnly':
                    $data->$key = (bool)$value;
                    break;
                case 'schema':
                    $data->schema = self::normalizeSchema($value);
                    break;
                default:
                    $value = is_string($value) ? trim($value) : null;
                    $data->$key = $value === '' ? null : $value;
            }
        }
        return $data;
    }

    /**
     * A value stored by the SEO Fields plugin (after switching the field type).
     */
    public static function isSeoFieldsValue(array $values): bool
    {
        return !array_key_exists('ogTitle', $values)
            && (array_key_exists('allowIndexing', $values) || array_key_exists('facebookTitle', $values));
    }

    /**
     * Maps a SEO Fields value onto ours. X/Twitter values are only used when
     * the Facebook ones are empty, since we share one set of Open Graph values.
     */
    public static function fromSeoFields(array $values): array
    {
        $pick = static function(...$candidates) {
            foreach ($candidates as $candidate) {
                if (is_array($candidate)) {
                    $candidate = reset($candidate);
                }
                if ($candidate !== null && $candidate !== '' && $candidate !== false) {
                    return $candidate;
                }
            }
            return null;
        };

        return [
            'metaTitle' => $values['metaTitle'] ?? null,
            'titleOnly' => !empty($values['hideSiteName']),
            'metaDescription' => $values['metaDescription'] ?? null,
            'ogTitle' => $pick($values['facebookTitle'] ?? null, $values['twitterTitle'] ?? null),
            'ogDescription' => $pick($values['facebookDescription'] ?? null, $values['twitterDescription'] ?? null),
            'ogImageId' => $pick($values['facebookImage'] ?? null, $values['twitterImage'] ?? null),
            'noindex' => ($values['allowIndexing'] ?? 'yes') === 'no',
            'nofollow' => false,
            'canonical' => $values['canonical'] ?? null,
        ];
    }

    /**
     * Editor schema values: ['disabled' => bool, 'values' => [path => string]].
     */
    private static function normalizeSchema(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $values = [];
        foreach (($value['values'] ?? []) as $path => $text) {
            if (is_string($path) && preg_match('/^[A-Za-z][\w.]*$/', $path) && is_scalar($text) && trim((string)$text) !== '') {
                $values[$path] = trim((string)$text);
            }
        }
        $schema = [];
        if (!empty($value['disabled'])) {
            $schema['disabled'] = true;
        }
        if ($values) {
            $schema['values'] = $values;
        }
        return $schema;
    }

    public function setContext(?ElementInterface $element, ?SeoField $field): void
    {
        $this->element = $element;
        $this->field = $field;
    }

    public function getElement(): ?ElementInterface
    {
        return $this->element;
    }

    public function toStorage(): array
    {
        $values = [];
        foreach (self::STORED as $key) {
            $values[$key] = $this->$key;
        }
        return $values;
    }

    public function isEmpty(): bool
    {
        foreach (self::STORED as $key) {
            if (!in_array($this->$key, [null, false, []], true)) {
                return false;
            }
        }
        return true;
    }

    // Resolved values
    // -------------------------------------------------------------------------

    public function getDefaults(): SiteDefaults
    {
        return Plugin::getInstance()->defaults->getForSite($this->element->siteId ?? null);
    }

    /**
     * The page title without the site name: meta title, else the element title.
     */
    public function getTitle(): string
    {
        if ($this->metaTitle) {
            return $this->metaTitle;
        }
        return trim((string)($this->element->title ?? ''));
    }

    /**
     * The full <title>: the site's title pattern applied to getTitle().
     */
    public function getFullTitle(): string
    {
        $defaults = $this->getDefaults();
        if (!$this->metaTitle && $this->isHomepage() && $defaults->homepageTitle) {
            return $defaults->homepageTitle;
        }
        if ($this->metaTitle && $this->titleOnly) {
            return $this->metaTitle;
        }
        return $defaults->formatTitle($this->getTitle());
    }

    public function getDescription(): ?string
    {
        return $this->metaDescription
            ?? $this->getFallbackDescription();
    }

    /**
     * The description used when the editor leaves the field empty.
     */
    public function getFallbackDescription(): ?string
    {
        foreach ($this->fallbackHandles('descriptionFallbackFields') as $handle) {
            $text = self::toPlainText($this->fieldValue($handle));
            if ($text !== '') {
                return StringHelper::safeTruncate($text, self::DESCRIPTION_LENGTH, '…');
            }
        }
        $default = trim((string)$this->getDefaults()->description);
        return $default !== '' ? $default : null;
    }

    public function getOgTitle(): string
    {
        return $this->ogTitle ?? $this->getTitle() ?: $this->getDefaults()->getSiteName();
    }

    public function getOgDescription(): ?string
    {
        return $this->ogDescription ?? $this->getDescription();
    }

    public function getOgImage(): ?Asset
    {
        if ($this->ogImageId) {
            $asset = Asset::find()
                ->id($this->ogImageId)
                ->siteId($this->element->siteId ?? null)
                ->one();
            if ($asset) {
                return $asset;
            }
        }
        return $this->getFallbackImage();
    }

    public function getFallbackImage(): ?Asset
    {
        foreach ($this->fallbackHandles('imageFallbackFields') as $handle) {
            $value = $this->fieldValue($handle);
            $asset = null;
            if ($value instanceof ElementQueryInterface) {
                $asset = (clone $value)->kind('image')->one();
            } elseif ($value instanceof Collection) {
                $asset = $value->first(fn($el) => $el instanceof Asset && $el->kind === Asset::KIND_IMAGE);
            } elseif ($value instanceof Asset) {
                $asset = $value;
            }
            if ($asset instanceof Asset) {
                return $asset;
            }
        }
        return $this->getDefaults()->getImage();
    }

    public function getCanonical(): ?string
    {
        return $this->canonical ?? $this->element?->getUrl();
    }

    public function isHomepage(): bool
    {
        return $this->element !== null
            && method_exists($this->element, 'getIsHomepage')
            && $this->element->getIsHomepage();
    }

    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @return string[]
     */
    private function fallbackHandles(string $setting): array
    {
        if (!$this->field || !$this->element) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', (string)$this->field->$setting))));
    }

    private function fieldValue(string $handle): mixed
    {
        $layout = $this->element?->getFieldLayout();
        if (!$layout || !$layout->getFieldByHandle($handle)) {
            return null;
        }
        try {
            return $this->element->getFieldValue($handle);
        } catch (\Throwable $e) {
            Craft::warning("Could not read fallback field “{$handle}”: {$e->getMessage()}", __METHOD__);
            return null;
        }
    }

    public static function toPlainText(mixed $value): string
    {
        if ($value === null || is_array($value) || (is_object($value) && !method_exists($value, '__toString'))) {
            return '';
        }
        $text = html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }
}

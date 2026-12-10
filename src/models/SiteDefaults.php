<?php

namespace manonkindt\seoschema\models;

use Craft;
use craft\base\Model;
use craft\elements\Asset;

/**
 * SEO defaults for one site. Editable by content editors, so these live in
 * the database, not in project config.
 */
class SiteDefaults extends Model
{
    public ?int $siteId = null;

    /** Name used in titles and og:site_name. Empty = the Craft site name. */
    public ?string $siteName = null;

    /** Pattern for the <title>. Tokens: {title}, {siteName}. */
    public string $titleTemplate = '{title} | {siteName}';

    /** Used on the homepage instead of the pattern when not empty. */
    public ?string $homepageTitle = null;

    /** Fallback meta description when a page has none. */
    public ?string $description = null;

    /** Fallback social sharing image. */
    public ?int $imageId = null;

    /** X (Twitter) handle, with or without @. */
    public ?string $twitterHandle = null;

    // Site verification (meta tags on the homepage)

    public ?string $verifyGoogle = null;
    public ?string $verifyBing = null;
    public ?string $verifyPinterest = null;
    public ?string $verifyFacebook = null;

    /** attribute => meta name */
    public const VERIFICATION = [
        'verifyGoogle' => 'google-site-verification',
        'verifyBing' => 'msvalidate.01',
        'verifyPinterest' => 'p:domain_verify',
        'verifyFacebook' => 'facebook-domain-verification',
    ];

    /**
     * Accepts the code, or the whole <meta> tag the service gives you.
     */
    public static function verificationCode(?string $value): ?string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $value, $m)) {
            $value = $m[1];
        }
        return trim($value) ?: null;
    }

    /**
     * @return array<string, string> meta name => code
     */
    public function getVerificationTags(): array
    {
        $tags = [];
        foreach (self::VERIFICATION as $attr => $name) {
            if ($this->$attr) {
                $tags[$name] = $this->$attr;
            }
        }
        return $tags;
    }

    // Organization (schema.org)
    public ?string $orgType = null;
    public ?string $orgName = null;
    public ?int $orgLogoId = null;
    public ?string $orgDescription = null;
    public ?string $orgTelephone = null;
    public ?string $orgEmail = null;
    public ?string $orgStreetAddress = null;
    public ?string $orgPostalCode = null;
    public ?string $orgLocality = null;
    public ?string $orgCountry = null;
    /** Social profile URLs, one per line. */
    public ?string $orgSameAs = null;
    /** Opening hours, one per line, e.g. "Mo-Fr 09:00-17:00". */
    public ?string $orgOpeningHours = null;
    public ?string $orgPriceRange = null;

    /** Fields stored for the organization. */
    public const ORG_FIELDS = [
        'orgType', 'orgName', 'orgLogoId', 'orgDescription', 'orgTelephone', 'orgEmail',
        'orgStreetAddress', 'orgPostalCode', 'orgLocality', 'orgCountry', 'orgSameAs',
        'orgOpeningHours', 'orgPriceRange',
    ];

    public function getSiteName(): string
    {
        if ($this->siteName !== null && trim($this->siteName) !== '') {
            return trim($this->siteName);
        }
        $site = $this->siteId ? Craft::$app->getSites()->getSiteById($this->siteId, true) : null;
        return $site ? Craft::t('site', $site->getName()) : (string)Craft::$app->getSystemName();
    }

    public function getImage(): ?Asset
    {
        if (!$this->imageId) {
            return null;
        }
        return Asset::find()->id($this->imageId)->siteId($this->siteId)->status(null)->one();
    }

    public function getOrgLogo(): ?Asset
    {
        if (!$this->orgLogoId) {
            return null;
        }
        return Asset::find()->id($this->orgLogoId)->siteId($this->siteId)->status(null)->one();
    }

    /** @return string[] */
    public function getOrgSameAs(): array
    {
        return self::lines($this->orgSameAs);
    }

    /** @return string[] */
    public function getOrgOpeningHours(): array
    {
        return self::lines($this->orgOpeningHours);
    }

    private static function lines(?string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$text))));
    }

    public function getTwitterHandle(): ?string
    {
        $handle = trim((string)$this->twitterHandle);
        if ($handle === '') {
            return null;
        }
        return '@' . ltrim($handle, '@');
    }

    /**
     * Applies the title pattern.
     */
    public function formatTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            return $this->getSiteName();
        }
        $result = strtr($this->titleTemplate ?: '{title}', [
            '{title}' => $title,
            '{siteName}' => $this->getSiteName(),
        ]);
        return trim($result);
    }

    /**
     * The values that get stored (everything except siteId).
     */
    public function toStorage(): array
    {
        return [
            'siteName' => $this->siteName,
            'titleTemplate' => $this->titleTemplate,
            'homepageTitle' => $this->homepageTitle,
            'description' => $this->description,
            'imageId' => $this->imageId,
            'twitterHandle' => $this->twitterHandle,
        ] + array_combine(array_keys(self::VERIFICATION), array_map(fn($f) => $this->$f, array_keys(self::VERIFICATION)))
          + array_combine(self::ORG_FIELDS, array_map(fn($f) => $this->$f, self::ORG_FIELDS));
    }

    protected function defineRules(): array
    {
        return [
            [['siteId'], 'required'],
            [['titleTemplate'], 'required'],
            [['titleTemplate'], 'match', 'pattern' => '/\{title\}/', 'message' => Craft::t('seo-schema', 'The pattern must contain {title}.')],
            [['siteName', 'homepageTitle', 'twitterHandle'], 'string', 'max' => 255],
            [array_keys(self::VERIFICATION), 'match', 'pattern' => '/^[\w\-.:=+\/]{1,200}$/', 'message' => Craft::t('seo-schema', 'Paste the code, or the whole meta tag.')],
            [['description'], 'string'],
            [['imageId', 'siteId'], 'integer'],
            [['orgType'], 'in', 'range' => array_keys(\manonkindt\seoschema\schema\Catalog::organizationTypes())],
            [['orgName', 'orgTelephone', 'orgStreetAddress', 'orgPostalCode', 'orgLocality', 'orgPriceRange'], 'string', 'max' => 255],
            [['orgCountry'], 'match', 'pattern' => '/^[A-Za-z]{2}$/', 'message' => Craft::t('seo-schema', 'Use a two-letter country code, e.g. BE.')],
            [['orgEmail'], 'email'],
            [['orgLogoId'], 'integer'],
            [['orgDescription', 'orgSameAs', 'orgOpeningHours'], 'string'],
            [['orgSameAs'], function($attribute) {
                foreach ($this->getOrgSameAs() as $url) {
                    if (!filter_var($url, FILTER_VALIDATE_URL)) {
                        $this->addError($attribute, Craft::t('seo-schema', '“{url}” is not a valid URL.', ['url' => $url]));
                    }
                }
            }],
            [['twitterHandle'], 'match', 'pattern' => '/^@?[A-Za-z0-9_]{1,15}$/', 'message' => Craft::t('seo-schema', 'This is not a valid X handle.')],
        ];
    }
}

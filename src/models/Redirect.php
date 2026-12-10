<?php

namespace manonkindt\seoschema\models;

use Craft;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\helpers\UrlHelper;
use DateTime;
use manonkindt\seoschema\services\Redirects;

class Redirect extends Model
{
    public const MATCH_EXACT = 'exact';
    public const MATCH_WILDCARD = 'wildcard';
    public const MATCH_REGEX = 'regex';

    public const STATUS_CODES = [301, 302, 307, 410];

    public ?int $id = null;
    /** null = all sites */
    public ?int $siteId = null;
    public string $sourceUrl = '';
    public string $matchType = self::MATCH_EXACT;
    public ?string $destinationUrl = null;
    public ?int $destinationElementId = null;
    public int $statusCode = 301;
    public bool $enabled = true;
    public int $hits = 0;
    public ?DateTime $lastHit = null;
    public ?string $note = null;
    public bool $automatic = false;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;

    public static function statusOptions(): array
    {
        return [
            301 => Craft::t('seo-schema', '301 – Moved permanently'),
            302 => Craft::t('seo-schema', '302 – Moved temporarily'),
            307 => Craft::t('seo-schema', '307 – Temporary (keeps method)'),
            410 => Craft::t('seo-schema', '410 – Gone for good'),
        ];
    }

    public static function matchOptions(): array
    {
        return [
            self::MATCH_EXACT => Craft::t('seo-schema', 'Exact URL'),
            self::MATCH_WILDCARD => Craft::t('seo-schema', 'Wildcard (*)'),
            self::MATCH_REGEX => Craft::t('seo-schema', 'Regular expression'),
        ];
    }

    public function getSourceKey(): string
    {
        return Redirects::normalizeKey($this->sourceUrl);
    }

    public function getDestinationElement(): ?ElementInterface
    {
        if (!$this->destinationElementId) {
            return null;
        }
        return Craft::$app->getElements()->getElementById($this->destinationElementId, null, $this->siteId ?? Craft::$app->getSites()->getPrimarySite()->id);
    }

    /**
     * Destination for display in the CP.
     */
    public function getDestinationLabel(): string
    {
        if ($this->statusCode === 410) {
            return '—';
        }
        if ($this->destinationElementId) {
            $element = $this->getDestinationElement();
            return $element ? (string)$element->getUrl() : Craft::t('seo-schema', '(deleted entry)');
        }
        return (string)$this->destinationUrl;
    }

    protected function defineRules(): array
    {
        return [
            [['sourceUrl'], 'required'],
            [['sourceUrl', 'destinationUrl'], 'string', 'max' => 500],
            [['note'], 'string', 'max' => 255],
            [['matchType'], 'in', 'range' => array_keys(self::matchOptions())],
            [['statusCode'], 'in', 'range' => self::STATUS_CODES],
            [['siteId', 'destinationElementId'], 'integer'],
            [['destinationUrl'], 'required', 'when' => fn() => $this->statusCode !== 410 && !$this->destinationElementId,
                'message' => Craft::t('seo-schema', 'Choose a destination: a URL or an entry.')],
            [['sourceUrl'], 'validateSource'],
            [['destinationUrl'], 'validateDestination'],
        ];
    }

    public function validateSource(string $attribute): void
    {
        if ($this->matchType === self::MATCH_REGEX) {
            if (@preg_match(Redirects::regexPattern($this->sourceUrl), '') === false) {
                $this->addError($attribute, Craft::t('seo-schema', 'This is not a valid regular expression.'));
            }
            return;
        }

        if ($this->matchType === self::MATCH_EXACT) {
            $duplicate = \manonkindt\seoschema\records\RedirectRecord::find()
                ->where(['sourceKey' => $this->getSourceKey(), 'matchType' => self::MATCH_EXACT])
                ->andWhere(['siteId' => $this->siteId])
                ->andFilterWhere(['not', ['id' => $this->id]])
                ->exists();
            if ($duplicate) {
                $this->addError($attribute, Craft::t('seo-schema', 'There already is a redirect for this URL.'));
            }
        }
    }

    public function validateDestination(string $attribute): void
    {
        if ($this->statusCode === 410 || $this->destinationElementId || !$this->destinationUrl) {
            return;
        }
        $url = trim($this->destinationUrl);
        // A pattern redirect may start with a group, e.g. "$1/new"
        $startsWithGroup = $this->matchType !== self::MATCH_EXACT && preg_match('/^\$\d/', $url);
        if (!UrlHelper::isAbsoluteUrl($url) && !str_starts_with($url, '/') && !$startsWithGroup) {
            $this->addError($attribute, Craft::t('seo-schema', 'Start with / for a page on this site, or use a full URL.'));
            return;
        }
        if ($this->matchType === self::MATCH_EXACT && Redirects::normalizeKey($url) === $this->getSourceKey()) {
            $this->addError($attribute, Craft::t('seo-schema', 'The destination is the same as the old URL.'));
        }
    }
}

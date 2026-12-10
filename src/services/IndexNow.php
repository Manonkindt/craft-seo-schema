<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use manonkindt\seoschema\jobs\IndexNowJob;
use manonkindt\seoschema\Plugin;
use yii\base\Component;

/**
 * Tells IndexNow (Bing, Yandex, Seznam, Naver…) which pages changed, so they
 * crawl them sooner. Only on production; URLs are sent in one queue job per request.
 */
class IndexNow extends Component
{
    public const ENDPOINT = 'https://api.indexnow.org/indexnow';

    /** @var array<string, true> */
    private array $pending = [];
    private bool $flushRegistered = false;

    public static function generateKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function isActive(): bool
    {
        $settings = Plugin::getInstance()->getSettings();
        return $settings->indexNowEnabled
            && $settings->indexNowKey
            && Craft::$app->env === 'production';
    }

    public function afterElementSave(ElementInterface $element): void
    {
        if (!$this->isActive()
            || !($element instanceof Entry || $element instanceof Category)
            || ElementHelper::isDraftOrRevision($element)
            || $element->propagating
            || $element->resaving
            || $element->getStatus() !== Entry::STATUS_LIVE
        ) {
            return;
        }

        $url = $element->getUrl();
        if (!$url || Plugin::getInstance()->meta->getData($element)->noindex) {
            return;
        }

        $this->add($url);
    }

    public function add(string $url): void
    {
        $this->pending[$url] = true;

        if (!$this->flushRegistered) {
            $this->flushRegistered = true;
            Craft::$app->on(\yii\base\Application::EVENT_AFTER_REQUEST, fn() => $this->flush());
        }
    }

    public function flush(): void
    {
        if (!$this->pending) {
            return;
        }
        $urls = array_keys($this->pending);
        $this->pending = [];
        Queue::push(new IndexNowJob(['urls' => $urls]));
    }

    /**
     * Sends the URLs, grouped per host (IndexNow wants one host per call).
     *
     * @param string[] $urls
     * @return array<string, int> host => HTTP status
     */
    public function submit(array $urls): array
    {
        $key = (string)Plugin::getInstance()->getSettings()->indexNowKey;
        if ($key === '' || !$urls) {
            return [];
        }

        $byHost = [];
        foreach ($urls as $url) {
            $parts = parse_url($url);
            if (!empty($parts['host'])) {
                $byHost[$parts['scheme'] . '://' . $parts['host']][] = $url;
            }
        }

        $client = Craft::createGuzzleClient(['timeout' => 10]);
        $statuses = [];
        foreach ($byHost as $origin => $list) {
            $host = (string)parse_url($origin, PHP_URL_HOST);
            foreach (array_chunk($list, 10000) as $chunk) {
                try {
                    $response = $client->post(self::ENDPOINT, [
                        'json' => [
                            'host' => $host,
                            'key' => $key,
                            'keyLocation' => $origin . '/' . $key . '.txt',
                            'urlList' => array_values($chunk),
                        ],
                        'http_errors' => false,
                    ]);
                    $statuses[$host] = $response->getStatusCode();
                    if ($statuses[$host] >= 400) {
                        Craft::warning("IndexNow returned {$statuses[$host]} for {$host}: " . substr((string)$response->getBody(), 0, 300), __METHOD__);
                    }
                } catch (\Throwable $e) {
                    $statuses[$host] = 0;
                    Craft::warning('IndexNow failed for ' . $host . ': ' . $e->getMessage(), __METHOD__);
                }
            }
        }
        return $statuses;
    }
}

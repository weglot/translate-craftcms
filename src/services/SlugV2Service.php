<?php

declare(strict_types=1);

namespace weglot\craftweglot\services;

use craft\base\Component;
use craft\queue\QueueInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use weglot\craftweglot\helpers\HelperApi;
use weglot\craftweglot\jobs\RefreshWeglotSlugsJob;
use weglot\craftweglot\Plugin;
use Weglot\Vendor\Weglot\Client\Api\LanguageEntry;
use yii\caching\TagDependency;
use yii\queue\Queue;

/**
 * Translated slugs of Weglot 2 projects, in the [external code => {forward, reverse}] shape of the
 * Weglot 1 maps of SlugService, so routing, links, the switcher and hreflang need no change.
 *
 * The API pages a language (tens of thousands of slugs on some projects), so a language is crawled
 * page by page and published only once complete; until then the previous complete slugs are served.
 * A language with nothing to serve yet is crawled in the visitor's request under a short budget,
 * resumed by the next request; an outdated one is refreshed by a queue job, never by a visitor.
 *
 * Each language has three cache entries, under one tag per API key: a small `meta` (read on every
 * request), the compressed published maps `data`, and the compressed `progress` of a crawl.
 *
 * @phpstan-type SlugMeta array{version: string|null, fetched_at: int, retry_after: int, has_data: bool}
 * @phpstan-type SlugData array{forward: array<string, string>, redirects: array<string, string>}
 * @phpstan-type SlugProgress array{version: string|null, started_at: int, next_page: int, slugs: array<string, string>, redirects: array<string, string>}
 * @phpstan-type SlugMaps array{forward: array<string, string>, reverse: array<string, string>, redirects: array<string, string>}
 * @phpstan-type PageResult array{status: 'ok', slugs: array<string, string>, redirects: array<string, string>, next_page: int|null}|array{status: 'retry'|'fatal'|'unreachable', reason: string, retry_delay: int}
 */
class SlugV2Service extends Component
{
    public const ROUTE = '/slug-translations/per-slug';

    public const PER_PAGE = 1000;

    /**
     * Refreshed at least daily: the API may not bump versions.slugTranslations when only a redirect
     * changes.
     */
    private const MAX_AGE = 86400;

    private const RETRY_DELAY = 300;

    private const MAX_PAGES = 1000;

    /**
     * Seconds one visitor request may spend crawling; the rest is resumed by the next request.
     */
    private const REQUEST_BUDGET = 5.0;

    private const REQUEST_PAGE_TIMEOUT = 3.0;

    /**
     * Kept under the default queue ttr (300 s), past which Craft hands the job to another worker.
     */
    private const JOB_BUDGET = 120.0;

    private const JOB_PAGE_TIMEOUT = 10.0;

    /**
     * A page is not started with less time left: it would time out and be fetched again.
     */
    private const MIN_TIME_FOR_A_PAGE = 1.0;

    /**
     * The API pages by offset: a crawl spread over hours could skip slugs added or removed meanwhile.
     */
    private const PROGRESS_MAX_AGE = 3600;

    /**
     * How long a pushed job is trusted to still be queued before its status is read again.
     */
    private const JOB_CHECK_INTERVAL = 3600;

    /**
     * @var array<string, array<string, SlugMaps|null>> keyed by API key, then lowercased external code;
     *                                                  null = nothing to serve in this request
     */
    private array $maps = [];

    /**
     * @var array<string, true> API keys with a language to refresh in the queue
     */
    private array $pendingRefresh = [];

    private ?float $requestDeadline = null;

    private bool $apiUnreachable = false;

    /**
     * @param array<int, string> $externalCodes
     *
     * @return array<string, SlugMaps> keyed by lowercased external code
     */
    public function getSlugMaps(string $apiKey, array $externalCodes): array
    {
        // Not gated on auto_slug_translation_enabled: that setting only drives the AI translation of
        // new slugs, and manual or earlier translations stay served when it is off.
        if (!HelperApi::isV2ApiKey($apiKey)) {
            return [];
        }

        $languages = $this->destinationLanguages();
        $cold = [];
        foreach ($externalCodes as $code) {
            $code = strtolower($code);
            $apiCode = array_search($code, $languages, true);
            if (false === $apiCode || \array_key_exists($code, $this->maps[$apiKey] ?? [])) {
                continue;
            }
            $loaded = $this->loadPublished($apiKey, $apiCode);
            if (null === $loaded) {
                $cold[$code] = $apiCode;
                continue;
            }
            $this->maps[$apiKey][$code] = $loaded;
        }

        // A language resuming a crawl first: it is the closest to being served.
        $resuming = array_filter($cold, fn (string $apiCode): bool => $this->hasProgress($apiKey, $apiCode));
        foreach ($resuming + $cold as $code => $apiCode) {
            $this->maps[$apiKey][$code] = $this->serveCold($apiKey, $apiCode);
        }

        $maps = [];
        foreach ($externalCodes as $code) {
            $code = strtolower($code);
            $map = $this->maps[$apiKey][$code] ?? null;
            if (null !== $map) {
                $maps[$code] = $map;
            }
        }

        return $maps;
    }

    /**
     * Pushes the refresh job asked for during this request. Called while an HTML page renders: Craft
     * starts a queue runner only from the response of the request that pushed the job.
     */
    public function pushPendingRefresh(): void
    {
        foreach (array_keys($this->pendingRefresh) as $apiKey) {
            try {
                $this->pushRefreshJob($apiKey);
            } catch (\Throwable $e) {
                \Craft::warning('Weglot 2 slug refresh could not be queued: '.$e->getMessage(), __METHOD__);
            }
        }
        $this->pendingRefresh = [];
    }

    /**
     * Crawls the languages to refresh of the current API key, for RefreshWeglotSlugsJob; pushes
     * another job when the budget ran out before every language was done.
     */
    public function refreshInQueue(string $apiKeyHash): void
    {
        $apiKey = Plugin::getInstance()->getTypedSettings()->getResolvedApiKey();
        // The key changed or was removed since the job was pushed: its slugs are no longer served.
        if (!HelperApi::isV2ApiKey($apiKey) || $this->hash($apiKey) !== $apiKeyHash) {
            return;
        }

        // One service serves every job of a queue worker process: nothing from a previous job applies.
        $this->apiUnreachable = false;
        $this->requestDeadline = null;
        $this->maps = [];

        $version = $this->readVersion();
        $deadline = $this->now() + self::JOB_BUDGET;
        $now = (int) $this->now();
        $left = false;
        foreach (array_keys($this->destinationLanguages()) as $apiCode) {
            $meta = $this->readMeta($apiKey, $apiCode);
            $isCold = null === $this->readData($apiKey, $apiCode, $meta);
            if ($this->isPostponed($meta, $now) || (!$isCold && !$this->isOutdated($meta, $version, $now))) {
                continue;
            }

            $mutex = \Craft::$app->getMutex();
            // Busy: a visitor request is crawling this language.
            if (!$mutex->acquire($this->lockName($apiKey, $apiCode), 0)) {
                continue;
            }
            try {
                $done = $this->crawl($apiKey, $apiCode, $version, $deadline, self::JOB_PAGE_TIMEOUT, true);
            } finally {
                $mutex->release($this->lockName($apiKey, $apiCode));
            }
            if (!$done && $this->now() >= $deadline - self::MIN_TIME_FOR_A_PAGE) {
                $left = true;
            }
        }

        \Craft::$app->getCache()->delete($this->jobKey($apiKey));
        if ($left) {
            $this->pushRefreshJob($apiKey);
        }
    }

    /**
     * Drops every cached slug of this API key, removed languages included.
     */
    public function clear(string $apiKey): void
    {
        $cache = \Craft::$app->getCache();
        TagDependency::invalidate($cache, $this->tag($apiKey));
        $cache->delete($this->jobKey($apiKey));
        // The single entry for every language of 1.2.9 to 1.3.1.
        $cache->delete('weglot_slugs_v2_'.$this->hash($apiKey));
    }

    protected function createHttpClient(): ClientInterface
    {
        return \Craft::createGuzzleClient();
    }

    protected function now(): float
    {
        return microtime(true);
    }

    /**
     * Pushes RefreshWeglotSlugsJob unless one is still queued for this key.
     */
    private function pushRefreshJob(string $apiKey): void
    {
        $cache = \Craft::$app->getCache();
        $queue = \Craft::$app->getQueue();
        $now = (int) $this->now();

        $job = $cache->get($this->jobKey($apiKey));
        if (\is_array($job) && \is_string($job['id'] ?? null) && \is_int($job['checked_at'] ?? null)) {
            if ($now - $job['checked_at'] < self::JOB_CHECK_INTERVAL) {
                return;
            }
            $status = $queue->status($job['id']);
            if (Queue::STATUS_RESERVED === $status) {
                $cache->set($this->jobKey($apiKey), ['id' => $job['id'], 'checked_at' => $now], 0, $this->dependency($apiKey));

                return;
            }
            // Without a worker, Craft starts a runner only from the HTML response of the request that
            // pushed the job: one pushed for a bot or an AJAX render may never run. Replaced, not
            // piled up.
            if (Queue::STATUS_WAITING === $status) {
                \Craft::warning(\sprintf('Weglot 2 slug refresh job %s was still waiting after an hour: queued again. Is a queue worker running?', $job['id']), __METHOD__);
                if ($queue instanceof QueueInterface) {
                    $queue->release($job['id']);
                }
            }
        }

        $id = $queue->push(new RefreshWeglotSlugsJob(['apiKeyHash' => $this->hash($apiKey)]));
        if (null !== $id) {
            $cache->set($this->jobKey($apiKey), ['id' => $id, 'checked_at' => $now], 0, $this->dependency($apiKey));
        }
    }

    private function hash(string $apiKey): string
    {
        return substr(sha1($apiKey), 0, 16);
    }

    /**
     * Published maps of a language, or null when it has none (cold). Flags an outdated language for
     * the queue: it stays served meanwhile.
     *
     * @return SlugMaps|null
     */
    private function loadPublished(string $apiKey, string $apiCode): ?array
    {
        $meta = $this->readMeta($apiKey, $apiCode);
        $data = $this->readData($apiKey, $apiCode, $meta);
        if (null === $data || null === $meta) {
            return null;
        }

        if ($this->isOutdated($meta, $this->readVersion(), (int) $this->now())) {
            $this->pendingRefresh[$apiKey] = true;
        }

        return $this->toSlugMaps($data);
    }

    /**
     * A language with nothing published: crawled here, within the request budget, by one request
     * at a time; any other request serves it without slugs rather than wait on a long crawl.
     *
     * @return SlugMaps|null
     */
    private function serveCold(string $apiKey, string $apiCode): ?array
    {
        $now = (int) $this->now();
        if ($this->isPostponed($this->readMeta($apiKey, $apiCode), $now)) {
            return null;
        }

        // Waits and crawls of every language of this request draw from one budget.
        $this->requestDeadline ??= $this->now() + self::REQUEST_BUDGET;
        $mutex = \Craft::$app->getMutex();
        $lock = $this->lockName($apiKey, $apiCode);
        if (!$mutex->acquire($lock, 0)) {
            // Only a crawl that fits in one request is worth waiting for.
            if ($this->hasProgress($apiKey, $apiCode)) {
                \Craft::info(\sprintf('Weglot 2 slugs for "%s" are being fetched by another process.', $apiCode), __METHOD__);

                return null;
            }
            $wait = (int) floor($this->requestDeadline - $this->now());
            if ($wait > 0 && $mutex->acquire($lock, $wait)) {
                $mutex->release($lock);
            }

            // Never crawl after waiting: the wait spent the budget.
            return $this->publishedOrNothing($apiKey, $apiCode);
        }

        try {
            // The request that held the lock may have just published it.
            $published = $this->publishedOrNothing($apiKey, $apiCode);
            if (null !== $published) {
                return $published;
            }

            if (!$this->crawl($apiKey, $apiCode, $this->readVersion(), $this->requestDeadline, self::REQUEST_PAGE_TIMEOUT)) {
                // Large languages finish in the queue rather than on visitors' requests; a failed
                // one waits for its retry delay instead.
                if (!$this->isPostponed($this->readMeta($apiKey, $apiCode), (int) $this->now())) {
                    $this->pendingRefresh[$apiKey] = true;
                }

                return $this->servedWithoutSlugs($apiCode);
            }
        } finally {
            $mutex->release($lock);
        }

        return $this->publishedOrNothing($apiKey, $apiCode);
    }

    /**
     * @return SlugMaps|null
     */
    private function publishedOrNothing(string $apiKey, string $apiCode): ?array
    {
        $data = $this->readData($apiKey, $apiCode, $this->readMeta($apiKey, $apiCode));

        return null !== $data ? $this->toSlugMaps($data) : null;
    }

    private function servedWithoutSlugs(string $apiCode): null
    {
        \Craft::warning(\sprintf('Weglot 2 slugs for "%s" are still being fetched: translated URLs of this language are not resolved yet.', $apiCode), __METHOD__);

        return null;
    }

    /**
     * Fetches pages from where the last crawl stopped until the language is complete or the deadline
     * is near. The caller holds the language's lock.
     *
     * @param bool $announce write the progress before the first page, so visitor requests know the
     *                       crawl spans more than one of them and do not wait on the lock
     *
     * @return bool whether the language was published
     */
    private function crawl(string $apiKey, string $apiCode, ?string $version, float $deadline, float $pageTimeout, bool $announce = false): bool
    {
        // The host is down or too slow: the next languages would only spend the rest of the budget.
        if ($this->apiUnreachable) {
            $this->postpone($apiKey, $apiCode, self::RETRY_DELAY);

            return false;
        }

        $now = (int) $this->now();
        $progress = $this->readProgress($apiKey, $apiCode);
        if (null !== $progress && ($progress['version'] !== $version || $now - $progress['started_at'] > self::PROGRESS_MAX_AGE)) {
            $progress = null;
        }
        if (null === $progress) {
            $progress = ['version' => $version, 'started_at' => $now, 'next_page' => 1, 'slugs' => [], 'redirects' => []];
            if ($announce && !$this->writeProgress($apiKey, $apiCode, $progress)) {
                return false;
            }
        }
        $pagesRead = 0;

        $host = $this->apiHost();
        while (true) {
            $remaining = $deadline - $this->now();
            if ($remaining < self::MIN_TIME_FOR_A_PAGE) {
                if ($pagesRead > 0 && !$this->writeProgress($apiKey, $apiCode, $progress)) {
                    $this->postpone($apiKey, $apiCode, self::RETRY_DELAY);
                }

                return false;
            }

            if ($progress['next_page'] > self::MAX_PAGES) {
                return $this->fail($apiKey, $apiCode, ['status' => 'fatal', 'reason' => 'more than '.self::MAX_PAGES.' pages', 'retry_delay' => self::RETRY_DELAY]);
            }

            $page = $this->fetchPage($host, $apiKey, $apiCode, $version, $progress['next_page'], min($pageTimeout, $remaining));
            if ('ok' !== $page['status']) {
                if ('fatal' !== $page['status'] && $pagesRead > 0) {
                    $this->writeProgress($apiKey, $apiCode, $progress);
                }

                return $this->fail($apiKey, $apiCode, $page);
            }

            ++$pagesRead;
            // Not array_merge: a numeric slug such as `2024` is an int key, which it would renumber.
            foreach ($page['slugs'] as $original => $translated) {
                $progress['slugs'][$original] = $translated;
            }
            foreach ($page['redirects'] as $former => $current) {
                $progress['redirects'][$former] = $current;
            }

            if (null === $page['next_page']) {
                return $this->publish($apiKey, $apiCode, $progress);
            }
            if ($progress['next_page'] + 1 !== $page['next_page']) {
                return $this->fail($apiKey, $apiCode, ['status' => 'fatal', 'reason' => \sprintf('unexpected next_page %d after page %d', $page['next_page'], $progress['next_page']), 'retry_delay' => self::RETRY_DELAY]);
            }
            $progress['next_page'] = $page['next_page'];
        }
    }

    /**
     * @param array{status: 'retry'|'fatal'|'unreachable', reason: string, retry_delay: int} $result
     */
    private function fail(string $apiKey, string $apiCode, array $result): bool
    {
        \Craft::warning(\sprintf('Weglot 2 slugs for "%s" could not be fetched: %s', $apiCode, $result['reason']), __METHOD__);

        if ('fatal' === $result['status']) {
            \Craft::$app->getCache()->delete($this->progressKey($apiKey, $apiCode));
        }
        if ('unreachable' === $result['status']) {
            $this->apiUnreachable = true;
        }
        $this->postpone($apiKey, $apiCode, $result['retry_delay']);

        return false;
    }

    /**
     * The data first, the meta announcing it next, the progress last: an interrupted publish leaves
     * the previous slugs or the progress, never a language announced without its slugs.
     *
     * @param SlugProgress $progress
     */
    private function publish(string $apiKey, string $apiCode, array $progress): bool
    {
        $cache = \Craft::$app->getCache();
        $data = $this->buildData($progress['slugs'], $progress['redirects']);
        $payload = $this->compress($data);
        // Untagged: data is only read through the tagged meta announcing it, which spares a tag read
        // per language on every request.
        if (!$cache->set($this->dataKey($apiKey, $apiCode), $payload, 0)) {
            return $this->writeFailed($apiKey, $apiCode, 'data', $payload);
        }

        $meta = ['version' => $progress['version'], 'fetched_at' => (int) $this->now(), 'retry_after' => 0, 'has_data' => true];
        if (!$cache->set($this->metaKey($apiKey, $apiCode), $meta, 0, $this->dependency($apiKey))) {
            return $this->writeFailed($apiKey, $apiCode, 'meta', serialize($meta));
        }
        $cache->delete($this->progressKey($apiKey, $apiCode));

        return true;
    }

    /**
     * @param SlugProgress $progress
     */
    private function writeProgress(string $apiKey, string $apiCode, array $progress): bool
    {
        $payload = $this->compress($progress);
        if (\Craft::$app->getCache()->set($this->progressKey($apiKey, $apiCode), $payload, 0, $this->dependency($apiKey))) {
            return true;
        }

        return $this->writeFailed($apiKey, $apiCode, 'progress', $payload);
    }

    /**
     * A cache refusing a large entry (MySQL max_allowed_packet, memcached item size) would refuse it
     * again on every request: the language waits instead of being crawled again right away.
     */
    private function writeFailed(string $apiKey, string $apiCode, string $entry, string $payload): bool
    {
        \Craft::warning(\sprintf('Weglot 2 slugs for "%s" could not be cached (%s entry, %d bytes): check the cache size limits.', $apiCode, $entry, \strlen($payload)), __METHOD__);
        $this->postpone($apiKey, $apiCode, self::RETRY_DELAY);

        return false;
    }

    /**
     * Keeps the previous slugs, if any, until the next attempt.
     */
    private function postpone(string $apiKey, string $apiCode, int $delay): void
    {
        $meta = $this->readMeta($apiKey, $apiCode) ?? ['version' => null, 'fetched_at' => 0, 'retry_after' => 0, 'has_data' => false];
        $meta['retry_after'] = (int) $this->now() + $delay;
        \Craft::$app->getCache()->set($this->metaKey($apiKey, $apiCode), $meta, 0, $this->dependency($apiKey));
    }

    /**
     * @return PageResult
     */
    private function fetchPage(string $host, string $apiKey, string $apiCode, ?string $version, int $page, float $timeout): array
    {
        // page and per_page are sent on page 1 too: without them the API answers the whole language
        // at once. v keys an edge cache, where an unknown version must not share a known one's entry.
        $query = ['language' => $apiCode];
        if (null !== $version) {
            $query['v'] = $version;
        }
        $query['page'] = $page;
        $query['per_page'] = self::PER_PAGE;

        try {
            $response = $this->createHttpClient()->request('GET', $host.self::ROUTE, [
                'query' => $query,
                'headers' => ['Authorization' => 'Key '.$apiKey],
                'timeout' => $timeout,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            return ['status' => 'unreachable', 'reason' => 'API unreachable: '.$e->getMessage(), 'retry_delay' => self::RETRY_DELAY];
        }

        $status = $response->getStatusCode();
        if (429 === $status) {
            $retryAfter = $response->getHeaderLine('Retry-After');

            return ['status' => 'retry', 'reason' => 'HTTP 429', 'retry_delay' => max(self::RETRY_DELAY, ctype_digit($retryAfter) ? (int) $retryAfter : 0)];
        }
        if ($status >= 500) {
            return ['status' => 'retry', 'reason' => 'HTTP '.$status, 'retry_delay' => self::RETRY_DELAY];
        }
        if (200 !== $status) {
            return ['status' => 'fatal', 'reason' => 'HTTP '.$status, 'retry_delay' => self::RETRY_DELAY];
        }

        $body = json_decode((string) $response->getBody(), true);
        if (!\is_array($body)) {
            return ['status' => 'retry', 'reason' => 'invalid JSON body', 'retry_delay' => self::RETRY_DELAY];
        }

        // No next_page: the API answered the whole language, as before it was paginated.
        $nextPage = $body['next_page'] ?? null;
        if (null !== $nextPage && !\is_int($nextPage)) {
            return ['status' => 'fatal', 'reason' => 'invalid next_page', 'retry_delay' => self::RETRY_DELAY];
        }

        return [
            'status' => 'ok',
            'slugs' => $this->sanitizeMap($body['slugs'] ?? []),
            'redirects' => $this->sanitizeMap($body['redirects'] ?? []),
            'next_page' => $nextPage,
        ];
    }

    private function apiHost(): string
    {
        $apiBaseUrl = Plugin::getInstance()->getOption()->getOption('api_base_url');

        return \is_string($apiBaseUrl) && '' !== $apiBaseUrl ? rtrim($apiBaseUrl, '/') : HelperApi::getApiUrlV2();
    }

    /**
     * @return array<string, string> API language code => lowercased external code
     */
    private function destinationLanguages(): array
    {
        $languages = [];
        foreach (Plugin::getInstance()->getLanguage()->getDestinationLanguages(true) as $entry) {
            $externalCode = '' !== $entry->getExternalCode() ? $entry->getExternalCode() : $entry->getInternalCode();
            $languages[$this->apiLanguageCode($entry)] = strtolower($externalCode);
        }

        return $languages;
    }

    /**
     * The API expects Weglot's internal code, even when the site shows a custom one (`/br/` for
     * `pt-br`). Not yet confirmed by real-world tests: change it here only.
     */
    private function apiLanguageCode(LanguageEntry $entry): string
    {
        return $entry->getInternalCode();
    }

    /**
     * Weglot 2 names the field in the plural; the singular versions.slugTranslation belongs to the
     * Weglot 1 CDN settings.
     */
    private function readVersion(): ?string
    {
        $versions = Plugin::getInstance()->getOption()->getOption('versions');
        $version = \is_array($versions) ? ($versions['slugTranslations'] ?? null) : null;

        return \is_int($version) || \is_string($version) ? (string) $version : null;
    }

    /**
     * @param SlugMeta|null $meta
     */
    private function isPostponed(?array $meta, int $now): bool
    {
        return null !== $meta && $meta['retry_after'] > $now;
    }

    /**
     * @param SlugMeta $meta
     */
    private function isOutdated(array $meta, ?string $version, int $now): bool
    {
        return !$this->isPostponed($meta, $now)
            && ($meta['version'] !== $version || $now - $meta['fetched_at'] > self::MAX_AGE);
    }

    /**
     * @return SlugMeta|null
     */
    private function readMeta(string $apiKey, string $apiCode): ?array
    {
        $meta = \Craft::$app->getCache()->get($this->metaKey($apiKey, $apiCode));
        if (!\is_array($meta) || !\is_int($meta['fetched_at'] ?? null) || !\is_int($meta['retry_after'] ?? null)
            || !\is_bool($meta['has_data'] ?? null) || null !== ($meta['version'] ?? null) && !\is_string($meta['version'])) {
            return null;
        }

        return ['version' => $meta['version'] ?? null, 'fetched_at' => $meta['fetched_at'], 'retry_after' => $meta['retry_after'], 'has_data' => $meta['has_data']];
    }

    /**
     * Null when the meta announces no data, or the data was evicted or cannot be read: cold.
     *
     * @param SlugMeta|null $meta
     *
     * @return SlugData|null
     */
    private function readData(string $apiKey, string $apiCode, ?array $meta): ?array
    {
        if (null === $meta || !$meta['has_data']) {
            return null;
        }

        $data = $this->decompress(\Craft::$app->getCache()->get($this->dataKey($apiKey, $apiCode)));
        if (null === $data || !\is_array($data['forward'] ?? null) || !\is_array($data['redirects'] ?? null)) {
            return null;
        }

        /* @var SlugData $data */
        return $data;
    }

    /**
     * @return SlugProgress|null
     */
    private function readProgress(string $apiKey, string $apiCode): ?array
    {
        $progress = $this->decompress(\Craft::$app->getCache()->get($this->progressKey($apiKey, $apiCode)));
        if (null === $progress || !\is_int($progress['started_at'] ?? null) || !\is_int($progress['next_page'] ?? null)
            || !\is_array($progress['slugs'] ?? null) || !\is_array($progress['redirects'] ?? null)) {
            return null;
        }

        /* @var SlugProgress $progress */
        return $progress;
    }

    /**
     * Without decompressing it: a progress entry can hold tens of thousands of slugs. A hint only:
     * exists() ignores the tag, so an entry dropped by clear() still counts until overwritten.
     */
    private function hasProgress(string $apiKey, string $apiCode): bool
    {
        return \Craft::$app->getCache()->exists($this->progressKey($apiKey, $apiCode));
    }

    /**
     * Compressed: a language of 54k slugs is ~3.8 MB serialized, ~0.4 MB compressed, which fits the
     * default limits of database and memcached caches. JSON, not serialize(): nothing to instantiate
     * on read. A slug decoded from an invalid percent-sequence is not UTF-8 and is substituted rather
     * than failing the whole language; it could never match a request path anyway.
     *
     * @param array<string, mixed> $value
     */
    private function compress(array $value): string
    {
        return (string) gzcompress((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decompress(mixed $payload): ?array
    {
        if (!\is_string($payload)) {
            return null;
        }
        $json = @gzuncompress($payload);
        if (false === $json) {
            return null;
        }
        $value = json_decode($json, true);

        /* @var array<string, mixed>|null */
        return \is_array($value) ? $value : null;
    }

    /**
     * Keeps the pairs that can stand for one path segment, decoded: Craft hands the router a decoded
     * path, so a percent-encoded slug would never match it.
     *
     * @return array<string, string>
     */
    private function sanitizeMap(mixed $map): array
    {
        if (!\is_array($map)) {
            return [];
        }

        $clean = [];
        foreach ($map as $from => $to) {
            if (!\is_string($to)) {
                continue;
            }
            $from = rawurldecode((string) $from);
            $to = rawurldecode($to);
            if ('' === $from || '' === $to || $from === $to || str_contains($from.$to, '/')) {
                continue;
            }
            $clean[$from] = $to;
        }

        return $clean;
    }

    /**
     * Built once when a language is published rather than on every request.
     *
     * @param array<string, string> $slugs
     * @param array<string, string> $redirects
     *
     * @return SlugData
     */
    private function buildData(array $slugs, array $redirects): array
    {
        $counts = array_count_values($slugs);

        $forward = [];
        $current = [];
        foreach ($slugs as $original => $translated) {
            // A translated slug shared by two pages, or equal to another page's original slug,
            // cannot be resolved to one page.
            if ($counts[$translated] > 1 || isset($slugs[$translated])) {
                continue;
            }
            $forward[(string) $original] = $translated;
            $current[$translated] = true;
        }

        $kept = [];
        foreach ($redirects as $former => $target) {
            // The current slug wins: a former slug another page now uses belongs to that page, and a
            // target that is no longer current is dropped, which also rules out loops.
            if (isset($counts[$former]) || !isset($current[$target])) {
                continue;
            }
            $kept[(string) $former] = $target;
        }

        return ['forward' => $forward, 'redirects' => $kept];
    }

    /**
     * @param SlugData $data
     *
     * @return SlugMaps
     */
    private function toSlugMaps(array $data): array
    {
        // forward is one-to-one once ambiguous slugs are left out.
        return [
            'forward' => $data['forward'],
            'reverse' => array_map(strval(...), array_flip($data['forward'])),
            'redirects' => $data['redirects'],
        ];
    }

    private function tag(string $apiKey): string
    {
        return 'weglot_slugs_v2_'.$this->hash($apiKey);
    }

    private function dependency(string $apiKey): TagDependency
    {
        return new TagDependency(['tags' => [$this->tag($apiKey)]]);
    }

    private function metaKey(string $apiKey, string $apiCode): string
    {
        return $this->tag($apiKey).'_'.$apiCode.'_meta';
    }

    private function dataKey(string $apiKey, string $apiCode): string
    {
        return $this->tag($apiKey).'_'.$apiCode.'_data';
    }

    private function progressKey(string $apiKey, string $apiCode): string
    {
        return $this->tag($apiKey).'_'.$apiCode.'_progress';
    }

    private function jobKey(string $apiKey): string
    {
        return $this->tag($apiKey).'_job';
    }

    private function lockName(string $apiKey, string $apiCode): string
    {
        return $this->tag($apiKey).'_'.$apiCode;
    }
}

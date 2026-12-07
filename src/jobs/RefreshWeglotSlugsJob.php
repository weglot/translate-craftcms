<?php

declare(strict_types=1);

namespace weglot\craftweglot\jobs;

use craft\queue\BaseJob;
use weglot\craftweglot\Plugin;

/**
 * Fetches the Weglot 2 translated slugs that are outdated, or too large to be fetched during a
 * visitor's request, so no visitor waits on them.
 */
class RefreshWeglotSlugsJob extends BaseJob
{
    /**
     * Hash of the API key the job was pushed for, not the key itself: the queue stores the job
     * payload in clear.
     */
    public string $apiKeyHash = '';

    public function execute(mixed $queue): void
    {
        Plugin::getInstance()->getSlugV2()->refreshInQueue($this->apiKeyHash);
    }

    protected function defaultDescription(): ?string
    {
        return \Craft::t('weglot', 'Fetching Weglot translated slugs');
    }
}

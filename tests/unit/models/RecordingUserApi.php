<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\models;

use weglot\craftweglot\services\UserApiService;

/**
 * Accepts every key and records the keys it was asked to check, so a test can tell which
 * value reached the API without a network call.
 */
final class RecordingUserApi extends UserApiService
{
    /** @var list<string> */
    public array $calls = [];

    /** @return array<string, mixed> */
    public function getUserInfo(string $apiKey): array
    {
        $this->calls[] = $apiKey;

        return ['succeeded' => 1];
    }
}

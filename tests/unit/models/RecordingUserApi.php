<?php

declare(strict_types=1);

namespace weglot\craftweglot\tests\unit\models;

use weglot\craftweglot\services\UserApiService;

/**
 * Answers every key with the given response (acceptance by default) and records the keys it
 * was asked to check, so a test can tell which value reached the API without a network call.
 */
final class RecordingUserApi extends UserApiService
{
    /** @var list<string> */
    public array $calls = [];

    /**
     * @param array<string, mixed> $response
     */
    public function __construct(private readonly array $response = ['succeeded' => 1])
    {
        parent::__construct();
    }

    /** @return array<string, mixed> */
    public function getUserInfo(string $apiKey): array
    {
        $this->calls[] = $apiKey;

        return $this->response;
    }
}

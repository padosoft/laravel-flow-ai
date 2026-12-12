<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI;

use Padosoft\LaravelFlowAI\Contracts\LlmClient;

/**
 * Outcome of one {@see LlmClient::structured()} call. `$data` is the decoded
 * structured answer when `$ok`; otherwise `$error` holds one of the
 * `ERROR_*` codes. Token counts, `$model`, `$provider` and `$latencyMs` are
 * reported whenever the driver knows them (0 / '' otherwise), also on
 * failures, so usage can be metered for every call made.
 *
 * @api
 */
final readonly class LlmResult
{
    public const ERROR_TIMEOUT = 'timeout';

    public const ERROR_INVALID_RESPONSE = 'invalid_response';

    public const ERROR_PROVIDER = 'provider_error';

    public const ERROR_UNAVAILABLE = 'unavailable';

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        public bool $ok,
        public ?array $data,
        public ?string $error,
        public int $inputTokens,
        public int $outputTokens,
        public string $model,
        public string $provider = '',
        public int $latencyMs = 0,
    ) {}
}

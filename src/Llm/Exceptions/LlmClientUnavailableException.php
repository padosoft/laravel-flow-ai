<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Llm\Exceptions;

use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use RuntimeException;

/**
 * No structured {@see LlmClient} can be
 * resolved for the call (nothing bound, or the host resolver refused).
 * The AI nodes turn it into the `unavailable` reason instead of failing
 * the run with a stack trace.
 *
 * @api
 */
final class LlmClientUnavailableException extends RuntimeException {}

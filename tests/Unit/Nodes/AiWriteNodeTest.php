<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Nodes;

use Padosoft\LaravelFlow\Node\Exceptions\NodeInputValidationException;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlowAI\Llm\FakeStructuredClient;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Nodes\AiWriteNode;
use Padosoft\LaravelFlowAI\Nodes\Exceptions\AiWriteFailedException;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingResolver;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingUsageMeter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AiWriteNodeTest extends TestCase
{
    private FakeStructuredClient $client;

    private RecordingUsageMeter $meter;

    /**
     * @param  list<LlmResult|\Throwable>  $script
     */
    private function node(array $script, bool $allow = true): AiWriteNode
    {
        $this->client = new FakeStructuredClient($script);
        $this->meter = new RecordingUsageMeter($allow);

        return new AiWriteNode(new RecordingResolver($this->client), $this->meter);
    }

    /**
     * @param  array<string, mixed>  $inputs
     */
    private function context(array $inputs = [], array $runInput = []): NodeContext
    {
        return new NodeContext('run-1', 'def', 'write', $inputs + ['prompt' => 'Scrivi un messaggio di benvenuto'], runInput: $runInput);
    }

    public function test_returns_text_truncated_to_max_chars(): void
    {
        $result = $this->node([new LlmResult(true, ['testo' => str_repeat('à', 50)], null, 4, 9, 'small')])
            ->execute($this->context(['max_chars' => 20]));

        self::assertTrue($result->success);
        self::assertSame(20, mb_strlen($result->outputs['out']['testo']));
        self::assertSame(str_repeat('à', 20), $result->outputs['out']['testo']);
        self::assertSame(['model' => 'small', 'input_tokens' => 4, 'output_tokens' => 9], $result->businessImpact);
        self::assertSame(20, $this->client->calls()[0]['schema']['properties']['testo']['maxLength']);
    }

    public function test_default_max_chars_and_timeout(): void
    {
        $this->node([new LlmResult(true, ['testo' => 'ciao'], null, 1, 1, 'small')])->execute($this->context());

        $call = $this->client->calls()[0];
        self::assertSame(1000, $call['schema']['properties']['testo']['maxLength']);
        self::assertSame(30, $call['timeout']);
        self::assertTrue($call['economico']);
    }

    public function test_declared_fields_reach_the_prompt(): void
    {
        $this->node([new LlmResult(true, ['testo' => 'ciao'], null, 1, 1, 'small')])
            ->execute($this->context(['fields' => ['persona.nome']], ['persona' => ['nome' => 'P-001', 'email' => 'SEGRETO']]));

        $prompt = $this->client->calls()[0]['prompt'];
        self::assertStringContainsString('persona.nome: P-001', $prompt);
        self::assertStringNotContainsString('SEGRETO', $prompt);
    }

    public function test_quota_denied_fails_without_calling(): void
    {
        $result = $this->node([], allow: false)->execute($this->context());

        self::assertFalse($result->success);
        self::assertInstanceOf(AiWriteFailedException::class, $result->error);
        self::assertSame('quota', $result->error->reason);
        self::assertSame([], $this->client->calls());
    }

    public function test_invalid_response_fails_with_code(): void
    {
        $result = $this->node([new LlmResult(true, ['text' => 'wrong key'], null, 1, 1, 'small')])->execute($this->context());

        self::assertFalse($result->success);
        self::assertInstanceOf(AiWriteFailedException::class, $result->error);
        self::assertSame('invalid_response', $result->error->reason);
    }

    public function test_timeout_and_exception_fail_with_code(): void
    {
        $node = $this->node([new LlmResult(false, null, 'timeout', 0, 0, 'small'), new RuntimeException('down')]);

        self::assertSame('timeout', $node->execute($this->context())->error?->reason);
        self::assertSame('provider_error', $node->execute($this->context())->error?->reason);
    }

    public function test_invalid_max_chars_is_invalid_input(): void
    {
        $result = $this->node([])->execute($this->context(['max_chars' => 0]));

        self::assertInstanceOf(NodeInputValidationException::class, $result->error);
    }

    public function test_usage_recorded(): void
    {
        $answer = new LlmResult(true, ['testo' => 'ciao'], null, 1, 1, 'small');
        $this->node([$answer])->execute($this->context());

        self::assertCount(1, $this->meter->records);
        self::assertSame($answer, $this->meter->records[0]['result']);
    }

    public function test_engine_timeout_covers_the_call(): void
    {
        self::assertSame(35, $this->node([])->timeoutSeconds());
    }
}

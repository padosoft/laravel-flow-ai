<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Nodes;

use Padosoft\LaravelFlow\Node\Exceptions\NodeInputValidationException;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlowAI\Llm\FakeStructuredClient;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Nodes\AiSummarizeNode;
use Padosoft\LaravelFlowAI\Nodes\Exceptions\AiWriteFailedException;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingResolver;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingUsageMeter;
use PHPUnit\Framework\TestCase;

final class AiSummarizeNodeTest extends TestCase
{
    private FakeStructuredClient $client;

    private RecordingUsageMeter $meter;

    /**
     * @param  list<LlmResult|\Throwable>  $script
     */
    private function node(array $script, bool $allow = true): AiSummarizeNode
    {
        $this->client = new FakeStructuredClient($script);
        $this->meter = new RecordingUsageMeter($allow);

        return new AiSummarizeNode(new RecordingResolver($this->client), $this->meter);
    }

    public function test_summarizes_only_the_declared_fields(): void
    {
        $result = $this->node([new LlmResult(true, ['testo' => str_repeat('x', 300)], null, 2, 3, 'small')])
            ->execute(new NodeContext('run-1', 'def', 'sum', ['fields' => ['nota'], 'max_chars' => 100], runInput: ['nota' => 'Turno coperto', 'iban' => 'SEGRETO']));

        self::assertTrue($result->success);
        self::assertSame(100, mb_strlen($result->outputs['out']['testo']));
        $prompt = $this->client->calls()[0]['prompt'];
        self::assertStringContainsString('nota: Turno coperto', $prompt);
        self::assertStringNotContainsString('SEGRETO', $prompt);
        self::assertCount(1, $this->meter->records);
    }

    public function test_fields_are_required(): void
    {
        $result = $this->node([])->execute(new NodeContext('run-1', 'def', 'sum', ['fields' => []]));

        self::assertInstanceOf(NodeInputValidationException::class, $result->error);
        self::assertSame([], $this->client->calls());
    }

    public function test_quota_denied_fails_without_calling(): void
    {
        $result = $this->node([], allow: false)->execute(new NodeContext('run-1', 'def', 'sum', ['fields' => ['nota']]));

        self::assertInstanceOf(AiWriteFailedException::class, $result->error);
        self::assertSame('quota', $result->error->reason);
        self::assertSame([], $this->client->calls());
    }
}

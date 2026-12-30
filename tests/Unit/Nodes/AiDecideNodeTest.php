<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Nodes;

use Padosoft\LaravelFlow\Node\DeclaresTimeout;
use Padosoft\LaravelFlow\Node\Exceptions\NodeInputValidationException;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\Llm\Exceptions\LlmClientUnavailableException;
use Padosoft\LaravelFlowAI\Llm\FakeStructuredClient;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Nodes\AiDecideNode;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingResolver;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingUsageMeter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AiDecideNodeTest extends TestCase
{
    private FakeStructuredClient $client;

    private RecordingResolver $resolver;

    private RecordingUsageMeter $meter;

    /**
     * @param  list<LlmResult|\Throwable>  $script
     */
    private function node(array $script, bool $allow = true): AiDecideNode
    {
        $this->client = new FakeStructuredClient($script);
        $this->resolver = new RecordingResolver($this->client);
        $this->meter = new RecordingUsageMeter($allow);

        return new AiDecideNode($this->resolver, $this->meter);
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $runInput
     */
    private function context(array $inputs, array $runInput = [], array $executionContext = []): NodeContext
    {
        return new NodeContext(
            flowRunId: 'run-1',
            definitionName: 'automazione-1',
            nodeId: 'decide',
            inputs: $inputs + ['prompt' => 'La richiesta va approvata?'],
            runInput: $runInput,
            executionContext: $executionContext,
            metadata: ['automazione_id' => 3],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function ok(array $data, int $in = 10, int $out = 5): LlmResult
    {
        return new LlmResult(true, $data, null, $in, $out, 'small-model', 'fake', 12);
    }

    private static function assertRoute(NodeResult $result, string $port, string $reason): void
    {
        self::assertTrue($result->success);
        self::assertSame([$port], $result->activePorts);
        self::assertSame($port, $result->outputs[$port]['decisione']);
        self::assertSame($reason, $result->outputs[$port]['motivo']);
    }

    public function test_yes_routes_si_with_reason_and_confidence(): void
    {
        $result = $this->node([self::ok(['decisione' => 'si', 'motivo' => 'ferie disponibili', 'confidenza' => 0.9])])
            ->execute($this->context([]));

        self::assertRoute($result, 'si', 'ferie disponibili');
        self::assertSame(['decisione' => 'si', 'motivo' => 'ferie disponibili', 'confidenza' => 0.9], $result->outputs['si']);
        self::assertSame(['model' => 'small-model', 'input_tokens' => 10, 'output_tokens' => 5], $result->businessImpact);
    }

    public function test_no_routes_no(): void
    {
        $result = $this->node([self::ok(['decisione' => 'no', 'motivo' => 'saldo negativo', 'confidenza' => 1])])
            ->execute($this->context([]));

        self::assertRoute($result, 'no', 'saldo negativo');
        self::assertSame(1.0, $result->outputs['no']['confidenza']);
    }

    public function test_quota_denied_routes_non_deciso_without_calling(): void
    {
        $result = $this->node([self::ok(['decisione' => 'si', 'motivo' => 'x', 'confidenza' => 1])], allow: false)
            ->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'quota');
        self::assertSame(0.0, $result->outputs['non_deciso']['confidenza']);
        self::assertSame([], $this->client->calls());
        self::assertSame([], $this->meter->records);
    }

    public function test_timeout_result_routes_non_deciso(): void
    {
        $result = $this->node([new LlmResult(false, null, LlmResult::ERROR_TIMEOUT, 0, 0, 'small-model')])
            ->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'timeout');
    }

    public function test_client_exception_routes_non_deciso(): void
    {
        $result = $this->node([new RuntimeException('connection reset')])->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'provider_error');
        self::assertCount(1, $this->meter->records);
    }

    public function test_unavailable_client_routes_non_deciso(): void
    {
        $resolver = new class implements LlmClientResolver
        {
            public function resolve(array $context): LlmClient
            {
                throw new LlmClientUnavailableException('none');
            }
        };
        $meter = new RecordingUsageMeter;

        $result = (new AiDecideNode($resolver, $meter))->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'unavailable');
        self::assertSame([], $meter->records);
    }

    public function test_out_of_schema_data_routes_non_deciso(): void
    {
        $result = $this->node([self::ok(['decisione' => 'forse', 'motivo' => 'boh', 'confidenza' => 0.5])])
            ->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'invalid_response');
    }

    public function test_missing_reason_routes_non_deciso(): void
    {
        $result = $this->node([self::ok(['decisione' => 'si', 'confidenza' => 0.5])])->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'invalid_response');
    }

    public function test_confidence_out_of_range_routes_non_deciso(): void
    {
        $result = $this->node([self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 1.5])])
            ->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'invalid_response');
    }

    public function test_prompt_over_1000_chars_is_invalid_input(): void
    {
        $result = $this->node([])->execute($this->context(['prompt' => str_repeat('è', 1001)]));

        self::assertFalse($result->success);
        self::assertInstanceOf(NodeInputValidationException::class, $result->error);
        self::assertArrayHasKey('prompt', $result->error->violations());
        self::assertSame([], $this->client->calls());
    }

    public function test_prompt_of_exactly_1000_multibyte_chars_is_accepted(): void
    {
        $result = $this->node([self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5])])
            ->execute($this->context(['prompt' => str_repeat('è', 1000)]));

        self::assertSame(['si'], $result->activePorts);
    }

    public function test_only_declared_fields_reach_the_prompt(): void
    {
        $this->node([self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5])])
            ->execute($this->context(
                ['fields' => ['richiesta.giorni', 'persona.reparto']],
                ['richiesta' => ['giorni' => 3, 'nota' => 'SEGRETO-NOTA'], 'persona' => ['reparto' => 'Cucina', 'iban' => 'SEGRETO-IBAN']],
            ));

        $prompt = $this->client->calls()[0]['prompt'];
        self::assertStringContainsString('La richiesta va approvata?', $prompt);
        self::assertStringContainsString('richiesta.giorni: 3', $prompt);
        self::assertStringContainsString('persona.reparto: Cucina', $prompt);
        self::assertStringNotContainsString('SEGRETO', $prompt);
    }

    public function test_fields_are_read_from_in_when_wired(): void
    {
        $this->node([self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5])])
            ->execute($this->context(
                ['fields' => ['ore'], 'in' => ['ore' => 12]],
                ['ore' => 99],
            ));

        self::assertStringContainsString('ore: 12', $this->client->calls()[0]['prompt']);
    }

    public function test_economico_flag_follows_model_config(): void
    {
        $node = $this->node([
            self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5]),
            self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5]),
        ]);

        $node->execute($this->context([]));
        $node->execute($this->context(['model' => 'principale']));

        self::assertTrue($this->client->calls()[0]['economico']);
        self::assertFalse($this->client->calls()[1]['economico']);
    }

    public function test_unknown_model_is_invalid_input(): void
    {
        $result = $this->node([])->execute($this->context(['model' => 'gpt-5']));

        self::assertFalse($result->success);
        self::assertInstanceOf(NodeInputValidationException::class, $result->error);
    }

    public function test_timeout_and_schema_reach_the_client(): void
    {
        $node = $this->node([
            self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5]),
            self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5]),
        ]);

        $node->execute($this->context([]));
        $node->execute($this->context(['timeout' => 500]));

        $call = $this->client->calls()[0];
        self::assertSame(20, $call['timeout']);
        self::assertSame(60, $this->client->calls()[1]['timeout']);
        self::assertSame(['decisione', 'motivo', 'confidenza'], $call['schema']['required']);
        self::assertSame(['si', 'no'], $call['schema']['properties']['decisione']['enum']);
        self::assertInstanceOf(DeclaresTimeout::class, $node);
        self::assertSame(65, $node->timeoutSeconds());
    }

    public function test_usage_is_recorded_once_per_call(): void
    {
        $answer = self::ok(['decisione' => 'no', 'motivo' => 'ok', 'confidenza' => 0.5]);
        $this->node([$answer])->execute($this->context([]));

        self::assertCount(1, $this->meter->records);
        self::assertSame($answer, $this->meter->records[0]['result']);
    }

    public function test_resolver_receives_execution_context(): void
    {
        $this->node([self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5])])
            ->execute($this->context([], [], ['tenant' => 'acme']));

        $expected = [
            'tenant' => 'acme',
            'run_id' => 'run-1',
            'node_id' => 'decide',
            'definition' => 'automazione-1',
            'metadata' => ['automazione_id' => 3],
            'idempotency_key' => '',
        ];
        self::assertSame([$expected], $this->resolver->contexts);
        self::assertSame([$expected], $this->meter->allowed);
        self::assertSame($expected, $this->meter->records[0]['context']);
    }

    public function test_dry_run_still_decides(): void
    {
        $node = $this->node([self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.5])]);

        $result = $node->execute(new NodeContext('run-1', 'automazione-1', 'decide', ['prompt' => 'ok?'], dryRun: true));

        self::assertSame(['si'], $result->activePorts);
    }

    public function test_a_meter_that_throws_on_record_still_routes(): void
    {
        $meter = new class implements AiUsageMeter
        {
            public function allow(array $context): bool
            {
                return true;
            }

            public function record(array $context, LlmResult $r): void
            {
                throw new RuntimeException('db down');
            }
        };
        $client = new FakeStructuredClient([self::ok(['decisione' => 'no', 'motivo' => 'ok', 'confidenza' => 0.5])]);

        $result = (new AiDecideNode(new RecordingResolver($client), $meter))->execute($this->context([]));

        self::assertRoute($result, 'no', 'ok');
    }

    public function test_unknown_error_codes_from_a_client_are_not_passed_through(): void
    {
        $result = $this->node([new LlmResult(false, null, 'SQLSTATE secret key=sk-123', 0, 0, 'm')])
            ->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'provider_error');
    }

    public function test_numeric_string_confidence_routes_non_deciso(): void
    {
        $result = $this->node([self::ok(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => '0.9'])])
            ->execute($this->context([]));

        self::assertRoute($result, 'non_deciso', 'invalid_response');
    }
}

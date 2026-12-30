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
use Padosoft\LaravelFlowAI\Nodes\AiAnalyzeNode;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingResolver;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingUsageMeter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AiAnalyzeNodeTest extends TestCase
{
    private FakeStructuredClient $client;

    private RecordingResolver $resolver;

    private RecordingUsageMeter $meter;

    /**
     * @param  list<LlmResult|\Throwable>  $script
     * @param  array<string, mixed>  $config
     */
    private function node(array $script, bool $allow = true, array $config = []): AiAnalyzeNode
    {
        $this->client = new FakeStructuredClient($script);
        $this->resolver = new RecordingResolver($this->client);
        $this->meter = new RecordingUsageMeter($allow);

        return new AiAnalyzeNode($this->resolver, $this->meter, $config);
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sintesi' => ['type' => 'string', 'maxLength' => 20],
                'priorita' => ['type' => 'string', 'enum' => ['alta', 'bassa']],
                'giorni' => ['type' => 'integer'],
            ],
            'required' => ['sintesi', 'priorita'],
        ];
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $runInput
     * @param  array<string, mixed>  $executionContext
     */
    private function context(array $inputs = [], array $runInput = [], array $executionContext = [], bool $dryRun = false): NodeContext
    {
        return new NodeContext(
            flowRunId: 'run-1',
            definitionName: 'procedura-1',
            nodeId: 'analizza',
            inputs: $inputs + ['prompt' => 'Analizza la richiesta', 'schema' => self::schema()],
            runInput: $runInput,
            executionContext: $executionContext,
            metadata: ['procedura_id' => 9],
            dryRun: $dryRun,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function ok(array $data, int $in = 10, int $out = 5): LlmResult
    {
        return new LlmResult(true, $data, null, $in, $out, 'small-model', 'fake', 12);
    }

    private static function assertFailedWith(NodeResult $result, string $motivo): void
    {
        self::assertTrue($result->success);
        self::assertSame(['non_riuscito'], $result->activePorts);
        self::assertSame(['dati' => null, 'motivo' => $motivo], $result->outputs['non_riuscito']);
    }

    public function test_valid_answer_takes_ok_with_data_and_model(): void
    {
        $result = $this->node([self::ok(['sintesi' => 'Richiesta chiara', 'priorita' => 'alta', 'giorni' => 3])])
            ->execute($this->context());

        self::assertTrue($result->success);
        self::assertSame(['ok'], $result->activePorts);
        self::assertSame(
            ['dati' => ['sintesi' => 'Richiesta chiara', 'priorita' => 'alta', 'giorni' => 3], 'modello' => 'small-model'],
            $result->outputs['ok'],
        );
        self::assertSame(['model' => 'small-model', 'input_tokens' => 10, 'output_tokens' => 5], $result->businessImpact);
    }

    public function test_answer_may_omit_optional_properties(): void
    {
        $result = $this->node([self::ok(['sintesi' => 'ok', 'priorita' => 'bassa'])])->execute($this->context());

        self::assertSame(['ok'], $result->activePorts);
        self::assertSame(['sintesi' => 'ok', 'priorita' => 'bassa'], $result->outputs['ok']['dati']);
    }

    public function test_the_model_gets_the_closed_schema_with_everything_required(): void
    {
        $this->node([self::ok(['sintesi' => 'ok', 'priorita' => 'bassa', 'giorni' => 1])])->execute($this->context());

        $schema = $this->client->calls()[0]['schema'];
        self::assertFalse($schema['additionalProperties']);
        self::assertSame(['sintesi', 'priorita', 'giorni'], $schema['required']);
        self::assertSame(['alta', 'bassa'], $schema['properties']['priorita']['enum']);
    }

    public function test_answer_outside_the_schema_takes_non_riuscito_invalid_response(): void
    {
        foreach ([
            ['sintesi' => 'x'],
            ['sintesi' => 'x', 'priorita' => 'media'],
            ['sintesi' => 'x', 'priorita' => 'alta', 'extra' => 1],
            ['sintesi' => 7, 'priorita' => 'alta'],
            ['sintesi' => 'x', 'priorita' => 'alta', 'giorni' => 'tre'],
        ] as $data) {
            self::assertFailedWith($this->node([self::ok($data)])->execute($this->context()), 'invalid_response');
        }
    }

    public function test_texts_are_cut_to_their_maximum(): void
    {
        $result = $this->node([self::ok(['sintesi' => str_repeat('è', 50), 'priorita' => 'alta'])])->execute($this->context());

        self::assertSame(str_repeat('è', 20), $result->outputs['ok']['dati']['sintesi']);
    }

    public function test_quota_denied_takes_non_riuscito_without_calling(): void
    {
        $result = $this->node([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])], allow: false)->execute($this->context());

        self::assertFailedWith($result, 'quota');
        self::assertSame([], $this->client->calls());
        self::assertSame([], $this->meter->records);
    }

    public function test_timeout_result_takes_non_riuscito(): void
    {
        $result = $this->node([new LlmResult(false, null, LlmResult::ERROR_TIMEOUT, 0, 0, 'small-model')])->execute($this->context());

        self::assertFailedWith($result, 'timeout');
    }

    public function test_provider_error_result_takes_non_riuscito(): void
    {
        $result = $this->node([new LlmResult(false, null, LlmResult::ERROR_PROVIDER, 0, 0, 'm')])->execute($this->context());

        self::assertFailedWith($result, 'provider_error');
    }

    public function test_client_exception_takes_non_riuscito_and_is_recorded(): void
    {
        $result = $this->node([new RuntimeException('connection reset')])->execute($this->context());

        self::assertFailedWith($result, 'provider_error');
        self::assertCount(1, $this->meter->records);
    }

    public function test_unavailable_client_takes_non_riuscito(): void
    {
        $resolver = new class implements LlmClientResolver
        {
            public function resolve(array $context): LlmClient
            {
                throw new LlmClientUnavailableException('none');
            }
        };
        $meter = new RecordingUsageMeter;

        $result = (new AiAnalyzeNode($resolver, $meter))->execute($this->context());

        self::assertFailedWith($result, 'unavailable');
        self::assertSame([], $meter->records);
    }

    public function test_unknown_error_codes_from_a_client_are_not_passed_through(): void
    {
        $result = $this->node([new LlmResult(false, null, 'SQLSTATE secret key=sk-123', 0, 0, 'm')])->execute($this->context());

        self::assertFailedWith($result, 'provider_error');
    }

    public function test_a_meter_that_throws_on_record_still_answers(): void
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
        $client = new FakeStructuredClient([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])]);

        $result = (new AiAnalyzeNode(new RecordingResolver($client), $meter))->execute($this->context());

        self::assertSame(['ok'], $result->activePorts);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function assertInvalidSchema(array $schema): void
    {
        $result = $this->node([])->execute($this->context(['schema' => $schema]));

        self::assertFalse($result->success);
        self::assertInstanceOf(NodeInputValidationException::class, $result->error);
        self::assertArrayHasKey('schema', $result->error->violations());
        self::assertSame([], $this->client->calls());
    }

    public function test_invalid_declared_schema_fails_the_node(): void
    {
        $this->assertInvalidSchema(['type' => 'object', 'properties' => ['Nome' => ['type' => 'string']]]);
        $this->assertInvalidSchema(['type' => 'object', 'properties' => []]);
        $this->assertInvalidSchema(['type' => 'array']);
    }

    public function test_missing_or_non_array_schema_fails_the_node(): void
    {
        foreach ([null, 'testo'] as $schema) {
            $result = $this->node([])->execute($this->context(['schema' => $schema]));

            self::assertFalse($result->success);
            self::assertInstanceOf(NodeInputValidationException::class, $result->error);
            self::assertArrayHasKey('schema', $result->error->violations());
        }
    }

    public function test_max_properties_comes_from_config(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']]];

        $result = $this->node([], config: ['max_properties' => 1])->execute($this->context(['schema' => $schema]));

        self::assertFalse($result->success);
    }

    public function test_prompt_over_the_limit_is_invalid_input(): void
    {
        $result = $this->node([])->execute($this->context(['prompt' => str_repeat('è', 1001)]));

        self::assertFalse($result->success);
        self::assertInstanceOf(NodeInputValidationException::class, $result->error);
        self::assertArrayHasKey('prompt', $result->error->violations());
        self::assertSame([], $this->client->calls());
    }

    public function test_prompt_limit_comes_from_config_and_exact_limit_is_accepted(): void
    {
        $node = $this->node([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])], config: ['max_prompt_chars' => 30]);

        self::assertSame(['ok'], $node->execute($this->context(['prompt' => str_repeat('è', 30)]))->activePorts);
        self::assertFalse($node->execute($this->context(['prompt' => str_repeat('è', 31)]))->success);
    }

    public function test_empty_prompt_is_invalid_input(): void
    {
        self::assertFalse($this->node([])->execute($this->context(['prompt' => '  ']))->success);
    }

    public function test_only_declared_fields_reach_the_prompt(): void
    {
        $this->node([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])])
            ->execute($this->context(
                ['fields' => ['richiesta.giorni', 'persona.reparto']],
                ['richiesta' => ['giorni' => 3, 'nota' => 'SEGRETO-NOTA'], 'persona' => ['reparto' => 'Cucina', 'iban' => 'SEGRETO-IBAN']],
            ));

        $prompt = $this->client->calls()[0]['prompt'];
        self::assertStringContainsString('Analizza la richiesta', $prompt);
        self::assertStringContainsString('richiesta.giorni: 3', $prompt);
        self::assertStringContainsString('persona.reparto: Cucina', $prompt);
        self::assertStringNotContainsString('SEGRETO', $prompt);
    }

    public function test_no_fields_sends_the_prompt_alone(): void
    {
        $this->node([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])])->execute($this->context([], ['x' => 'SEGRETO']));

        self::assertSame('Analizza la richiesta', $this->client->calls()[0]['prompt']);
    }

    public function test_fields_are_read_from_in_when_wired(): void
    {
        $this->node([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])])
            ->execute($this->context(['fields' => ['ore'], 'in' => ['ore' => 12]], ['ore' => 99]));

        self::assertStringContainsString('ore: 12', $this->client->calls()[0]['prompt']);
    }

    public function test_bad_fields_are_invalid_input(): void
    {
        self::assertFalse($this->node([])->execute($this->context(['fields' => 'ore']))->success);
        self::assertFalse($this->node([])->execute($this->context(['fields' => ['']]))->success);
    }

    public function test_economico_flag_follows_model_input(): void
    {
        $node = $this->node([
            self::ok(['sintesi' => 'x', 'priorita' => 'alta']),
            self::ok(['sintesi' => 'x', 'priorita' => 'alta']),
        ]);

        $node->execute($this->context());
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

    public function test_timeout_is_defaulted_and_capped(): void
    {
        $node = $this->node([
            self::ok(['sintesi' => 'x', 'priorita' => 'alta']),
            self::ok(['sintesi' => 'x', 'priorita' => 'alta']),
            self::ok(['sintesi' => 'x', 'priorita' => 'alta']),
        ]);

        $node->execute($this->context());
        $node->execute($this->context(['timeout' => 500]));
        $node->execute($this->context(['timeout' => 0]));

        self::assertSame(20, $this->client->calls()[0]['timeout']);
        self::assertSame(60, $this->client->calls()[1]['timeout']);
        self::assertSame(1, $this->client->calls()[2]['timeout']);
        self::assertInstanceOf(DeclaresTimeout::class, $node);
        self::assertSame(65, $node->timeoutSeconds());
    }

    public function test_timeout_cap_and_default_come_from_config(): void
    {
        $node = $this->node([
            self::ok(['sintesi' => 'x', 'priorita' => 'alta']),
            self::ok(['sintesi' => 'x', 'priorita' => 'alta']),
        ], config: ['default_timeout' => 7, 'max_timeout_seconds' => 10]);

        $node->execute($this->context());
        $node->execute($this->context(['timeout' => 500]));

        self::assertSame(7, $this->client->calls()[0]['timeout']);
        self::assertSame(10, $this->client->calls()[1]['timeout']);
        self::assertSame(15, $node->timeoutSeconds());
    }

    public function test_usage_is_recorded_once_per_call(): void
    {
        $answer = self::ok(['sintesi' => 'x', 'priorita' => 'alta']);
        $this->node([$answer])->execute($this->context());

        self::assertCount(1, $this->meter->records);
        self::assertSame($answer, $this->meter->records[0]['result']);
    }

    public function test_an_invalid_answer_is_still_recorded(): void
    {
        $this->node([self::ok(['sintesi' => 'x'])])->execute($this->context());

        self::assertCount(1, $this->meter->records);
    }

    public function test_resolver_receives_execution_context(): void
    {
        $this->node([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])])->execute($this->context([], [], ['tenant' => 'acme']));

        $expected = [
            'tenant' => 'acme',
            'run_id' => 'run-1',
            'node_id' => 'analizza',
            'definition' => 'procedura-1',
            'metadata' => ['procedura_id' => 9],
            'idempotency_key' => '',
        ];
        self::assertSame([$expected], $this->resolver->contexts);
        self::assertSame([$expected], $this->meter->allowed);
        self::assertSame($expected, $this->meter->records[0]['context']);
    }

    public function test_dry_run_really_calls_and_records_usage(): void
    {
        $node = $this->node([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])]);

        $result = $node->execute($this->context(dryRun: true));

        self::assertSame(['ok'], $result->activePorts);
        self::assertCount(1, $this->client->calls());
        self::assertCount(1, $this->meter->records);
    }

    public function test_custom_instructions_come_from_config(): void
    {
        $this->node([self::ok(['sintesi' => 'x', 'priorita' => 'alta'])], config: ['instructions' => 'Host rules'])->execute($this->context());

        self::assertSame('Host rules', $this->client->calls()[0]['instructions']);
    }

    public function test_queue_comes_from_config(): void
    {
        self::assertNull($this->node([])->queue());
        self::assertSame('ai', $this->node([], config: ['queue' => 'ai'])->queue());
    }
}

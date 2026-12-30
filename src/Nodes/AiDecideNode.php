<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Nodes;

use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Input;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\DeclaresExternalEffects;
use Padosoft\LaravelFlow\Node\DeclaresQueue;
use Padosoft\LaravelFlow\Node\DeclaresTimeout;
use Padosoft\LaravelFlow\Node\Exceptions\NodeInputValidationException;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortProvenance;
use Padosoft\LaravelFlow\Node\PortType;
use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Nodes\Support\PromptInputs;
use Padosoft\LaravelFlowAI\Nodes\Support\StructuredCall;

/**
 * Yes/no decision by a model, with three exits: `si`, `no` and
 * `non_deciso`. Whatever goes wrong — quota denied, no client, timeout,
 * provider error, an exception, an answer outside the schema — the node
 * takes `non_deciso` with the error code as `motivo`, never `si`. Every
 * exit carries `{decisione, motivo, confidenza}`.
 *
 * Config: `prompt` (the question, at most `max_prompt_chars` characters,
 * default 1000), `fields` (dotted paths read from `in`, or from the run
 * input when `in` is not wired; only these reach the model), `timeout`
 * (seconds, default 20, capped at `max_timeout_seconds`), `model`
 * (`economico`, the default, or `principale`).
 *
 * It also runs on a dry run: it has no side effect of its own, but the call
 * is real and counts against the quota.
 *
 * The model call is an external effect: in embedded mode Flow runs this
 * handler with no open store transaction (close, call, reopen, write the
 * node row). An already-open host transaction refuses the call.
 *
 * @api
 */
#[FlowNode(
    type: 'ai.decide',
    category: 'ai',
    name: 'AI decide',
    description: 'Asks a model a yes/no question about selected fields; exits si, no or non_deciso.',
)]
final class AiDecideNode implements DeclaresExternalEffects, DeclaresQueue, DeclaresTimeout, FlowNodeHandler
{
    public const DECISIONE_SI = 'si';

    public const DECISIONE_NO = 'no';

    public const NON_DECISO = 'non_deciso';

    public const MODELS = ['economico', 'principale'];

    private const DEFAULT_INSTRUCTIONS = 'You decide a yes/no question for an automated workflow. '
        .'Answer only from the data provided; never invent facts. '
        .'Set "decisione" to "si" (yes) or "no", "motivo" to a short reason in the language of the question, '
        .'and "confidenza" to your confidence between 0 and 1. If the data is not enough, answer "no" with a low confidence.';

    #[Input(type: PortType::Text, required: true, requiresTrusted: true)]
    public string $prompt = '';

    /** @var list<string> */
    #[Input(type: PortType::Json, required: false, requiresTrusted: true)]
    public array $fields = [];

    #[Input(type: PortType::Int, required: false, requiresTrusted: true)]
    public int $timeout = 20;

    #[Input(type: PortType::Text, required: false, requiresTrusted: true)]
    public string $model = 'economico';

    /** @var array<string, mixed> */
    #[Input(type: PortType::Json, required: false)]
    public array $in = [];

    /** @var array{decisione: string, motivo: string, confidenza: float} */
    #[Output(type: PortType::Json, key: 'si', provenance: PortProvenance::Untrusted)]
    public array $si;

    /** @var array{decisione: string, motivo: string, confidenza: float} */
    #[Output(type: PortType::Json, key: 'no', provenance: PortProvenance::Untrusted)]
    public array $no;

    /** @var array{decisione: string, motivo: string, confidenza: float} */
    #[Output(type: PortType::Json, key: 'non_deciso', provenance: PortProvenance::Untrusted)]
    public array $nonDeciso;

    private readonly StructuredCall $call;

    /**
     * @param  array<string, mixed>  $config  `laravel-flow-ai.decide` (+ `queue`)
     */
    public function __construct(
        LlmClientResolver $resolver,
        AiUsageMeter $meter,
        private readonly array $config = [],
    ) {
        $this->call = new StructuredCall($resolver, $meter);
    }

    /**
     * The JSON Schema the model's answer must match.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['decisione', 'motivo', 'confidenza'],
            'properties' => [
                'decisione' => ['type' => 'string', 'enum' => [self::DECISIONE_SI, self::DECISIONE_NO]],
                'motivo' => ['type' => 'string', 'maxLength' => 500],
                'confidenza' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
            ],
        ];
    }

    /**
     * Engine-side deadline: the longest call the node may make plus a margin
     * for quota, resolver and recording. The per-node `timeout` is capped at
     * `max_timeout_seconds`, so this bound always holds.
     */
    public function timeoutSeconds(): int
    {
        return $this->maxTimeout() + 5;
    }

    public function queue(): ?string
    {
        $queue = $this->config['queue'] ?? null;

        return is_string($queue) && $queue !== '' ? $queue : null;
    }

    public function execute(NodeContext $context): NodeResult
    {
        try {
            $prompt = PromptInputs::prompt($context, PromptInputs::intOption($this->config, 'max_prompt_chars', 1000));
            $fields = PromptInputs::fields($context);
            $economico = $this->economico($context);
        } catch (NodeInputValidationException $e) {
            return NodeResult::failed($e);
        }

        $userPrompt = $fields === []
            ? $prompt
            : $prompt."\n\nData:\n".PromptInputs::renderFields($context, $fields);

        $result = $this->call->run(
            StructuredCall::contextFor($context),
            $this->instructions(),
            $userPrompt,
            self::schema(),
            $this->timeoutFor($context),
            $economico,
        );

        if (! $result->ok) {
            return $this->route(self::NON_DECISO, (string) $result->error, 0.0, $result);
        }

        $decision = $this->validated($result->data ?? []);

        if ($decision === null) {
            return $this->route(self::NON_DECISO, LlmResult::ERROR_INVALID_RESPONSE, 0.0, $result);
        }

        return $this->route($decision['decisione'], $decision['motivo'], $decision['confidenza'], $result);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{decisione: string, motivo: string, confidenza: float}|null
     */
    private function validated(array $data): ?array
    {
        $decisione = $data['decisione'] ?? null;
        $motivo = $data['motivo'] ?? null;
        $confidenza = $data['confidenza'] ?? null;

        if (! in_array($decisione, [self::DECISIONE_SI, self::DECISIONE_NO], true)
            || ! is_string($motivo)
            || (! is_int($confidenza) && ! is_float($confidenza))
            || $confidenza < 0 || $confidenza > 1) {
            return null;
        }

        return [
            'decisione' => $decisione,
            'motivo' => mb_substr(trim($motivo), 0, 500),
            'confidenza' => (float) $confidenza,
        ];
    }

    private function route(string $port, string $motivo, float $confidenza, LlmResult $result): NodeResult
    {
        return NodeResult::branch(
            [$port => ['decisione' => $port, 'motivo' => $motivo, 'confidenza' => $confidenza]],
            [$port],
            StructuredCall::businessImpact($result),
        );
    }

    /**
     * @throws NodeInputValidationException
     */
    private function economico(NodeContext $context): bool
    {
        $model = $context->inputs['model'] ?? 'economico';

        if (! in_array($model, self::MODELS, true)) {
            throw new NodeInputValidationException(['model' => ['must be one of: '.implode(', ', self::MODELS)]]);
        }

        return $model === 'economico';
    }

    private function timeoutFor(NodeContext $context): int
    {
        $timeout = $context->inputs['timeout'] ?? null;
        $timeout = is_int($timeout) ? $timeout : PromptInputs::intOption($this->config, 'default_timeout_seconds', 20);

        return max(1, min($timeout, $this->maxTimeout()));
    }

    private function maxTimeout(): int
    {
        return max(1, PromptInputs::intOption($this->config, 'max_timeout_seconds', 60));
    }

    private function instructions(): string
    {
        $instructions = $this->config['instructions'] ?? null;

        return is_string($instructions) && trim($instructions) !== '' ? $instructions : self::DEFAULT_INSTRUCTIONS;
    }
}

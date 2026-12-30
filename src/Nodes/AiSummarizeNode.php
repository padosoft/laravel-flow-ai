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
use Padosoft\LaravelFlowAI\Nodes\Exceptions\AiWriteFailedException;
use Padosoft\LaravelFlowAI\Nodes\Support\PromptInputs;
use Padosoft\LaravelFlowAI\Nodes\Support\StructuredCall;
use Padosoft\LaravelFlowAI\Nodes\Support\TextGeneration;

/**
 * Summarises selected fields in a short text. Config: `fields` (required,
 * dotted paths from `in` or the run input; only these reach the model),
 * `max_chars` (default 500). Output `out` = `{testo}`. Failures behave as
 * in `ai.scrivi`: the node fails with {@see AiWriteFailedException}.
 *
 * The model call is an external effect: in embedded mode Flow runs this
 * handler with no open store transaction. An already-open host transaction
 * refuses the call.
 *
 * @api
 */
#[FlowNode(
    type: 'ai.riassumi',
    category: 'ai',
    name: 'AI summarize',
    description: 'Summarises selected fields in a short text.',
)]
final class AiSummarizeNode implements DeclaresExternalEffects, DeclaresQueue, DeclaresTimeout, FlowNodeHandler
{
    private const DEFAULT_INSTRUCTIONS = 'You summarise data for an automated workflow. '
        .'Write a short, neutral summary of the data provided, without inventing facts, '
        .'in the language of the data, and put it in "testo".';

    /** @var list<string> */
    #[Input(type: PortType::Json, required: true, requiresTrusted: true)]
    public array $fields = [];

    #[Input(type: PortType::Int, required: false, requiresTrusted: true, key: 'max_chars')]
    public int $maxChars = 500;

    /** @var array<string, mixed> */
    #[Input(type: PortType::Json, required: false)]
    public array $in = [];

    /** @var array{testo: string} */
    #[Output(type: PortType::Json, key: 'out', provenance: PortProvenance::Untrusted)]
    public array $out;

    private readonly TextGeneration $generation;

    /**
     * @param  array<string, mixed>  $config  `laravel-flow-ai.summarize` (+ `queue`)
     */
    public function __construct(
        LlmClientResolver $resolver,
        AiUsageMeter $meter,
        private readonly array $config = [],
    ) {
        $this->generation = new TextGeneration(new StructuredCall($resolver, $meter));
    }

    public function timeoutSeconds(): int
    {
        return $this->callTimeout() + 5;
    }

    public function queue(): ?string
    {
        $queue = $this->config['queue'] ?? null;

        return is_string($queue) && $queue !== '' ? $queue : null;
    }

    public function execute(NodeContext $context): NodeResult
    {
        try {
            $fields = PromptInputs::fields($context);
            $maxChars = TextGeneration::maxChars($context, ['default_max_chars' => 500] + $this->config);

            if ($fields === []) {
                throw new NodeInputValidationException(['fields' => ['at least one field is required']]);
            }
        } catch (NodeInputValidationException $e) {
            return NodeResult::failed($e);
        }

        $prompt = "Summarise in at most {$maxChars} characters:\n".PromptInputs::renderFields($context, $fields);

        return $this->generation->generate($context, $this->instructions(), $prompt, $maxChars, $this->callTimeout());
    }

    private function callTimeout(): int
    {
        return max(1, PromptInputs::intOption($this->config, 'timeout_seconds', 30));
    }

    private function instructions(): string
    {
        $instructions = $this->config['instructions'] ?? null;

        return is_string($instructions) && trim($instructions) !== '' ? $instructions : self::DEFAULT_INSTRUCTIONS;
    }
}

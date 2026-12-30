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
 * Writes a short text from an instruction and selected fields (a message,
 * a note, a reply). Config: `prompt` (at most `max_prompt_chars`, default
 * 1000), `fields` (dotted paths from `in` or the run input; only these reach
 * the model), `max_chars` (default 1000). Output `out` = `{testo}`, never
 * longer than `max_chars` characters. Quota denied, no client, timeout,
 * provider error or an invalid answer fail the node with
 * {@see AiWriteFailedException}.
 *
 * The model call is an external effect: in embedded mode Flow runs this
 * handler with no open store transaction. An already-open host transaction
 * refuses the call.
 *
 * @api
 */
#[FlowNode(
    type: 'ai.scrivi',
    category: 'ai',
    name: 'AI write',
    description: 'Writes a short text from an instruction and selected fields.',
)]
final class AiWriteNode implements DeclaresExternalEffects, DeclaresQueue, DeclaresTimeout, FlowNodeHandler
{
    private const DEFAULT_INSTRUCTIONS = 'You write short texts for an automated workflow. '
        .'Follow the request, use only the data provided, never invent facts, '
        .'write in the language of the request and put the text in "testo".';

    #[Input(type: PortType::Text, required: true, requiresTrusted: true)]
    public string $prompt = '';

    /** @var list<string> */
    #[Input(type: PortType::Json, required: false, requiresTrusted: true)]
    public array $fields = [];

    #[Input(type: PortType::Int, required: false, requiresTrusted: true, key: 'max_chars')]
    public int $maxChars = 1000;

    /** @var array<string, mixed> */
    #[Input(type: PortType::Json, required: false)]
    public array $in = [];

    /** @var array{testo: string} */
    #[Output(type: PortType::Json, key: 'out', provenance: PortProvenance::Untrusted)]
    public array $out;

    private readonly TextGeneration $generation;

    /**
     * @param  array<string, mixed>  $config  `laravel-flow-ai.write` (+ `queue`)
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
            $prompt = PromptInputs::prompt($context, PromptInputs::intOption($this->config, 'max_prompt_chars', 1000));
            $fields = PromptInputs::fields($context);
            $maxChars = TextGeneration::maxChars($context, $this->config);
        } catch (NodeInputValidationException $e) {
            return NodeResult::failed($e);
        }

        $userPrompt = $prompt."\n\nMaximum length: {$maxChars} characters.";

        if ($fields !== []) {
            $userPrompt .= "\n\nData:\n".PromptInputs::renderFields($context, $fields);
        }

        return $this->generation->generate($context, $this->instructions(), $userPrompt, $maxChars, $this->callTimeout());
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

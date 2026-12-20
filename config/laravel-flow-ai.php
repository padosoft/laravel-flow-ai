<?php

declare(strict_types=1);
use Padosoft\LaravelFlowAI\Llm\ContainerLlmClientResolver;
use Padosoft\LaravelFlowAI\Support\UnlimitedUsageMeter;

return [

    /*
    |--------------------------------------------------------------------------
    | Anthropic driver
    |--------------------------------------------------------------------------
    |
    | Configuration for the built-in Anthropic CompletionClient driver. A missing
    | api_key is not validated here — the driver fails naturally on its
    | first real request (an empty x-api-key header is rejected by
    | Anthropic's API), so a host application that only ever binds the
    | FakeDriver for its own tests is never forced to set this.
    |
    */
    'anthropic' => [
        'api_key' => env('LARAVEL_FLOW_AI_ANTHROPIC_API_KEY', ''),
        'base_url' => env('LARAVEL_FLOW_AI_ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1/messages'),
        'api_version' => env('LARAVEL_FLOW_AI_ANTHROPIC_API_VERSION', '2023-06-01'),
        'timeout_seconds' => env('LARAVEL_FLOW_AI_ANTHROPIC_TIMEOUT_SECONDS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Guardrails
    |--------------------------------------------------------------------------
    |
    | Enforced by every AI-pack node making an outbound call, BEFORE the call
    | happens. Every gate below is permissive when left at its default (empty
    | allowlist / zero rate limit = unrestricted) — the guardrail MECHANISM
    | always runs, only its rules default to no-op, so tightening these later
    | needs no code change.
    |
    */
    'guardrails' => [
        // Node types allowed to make an outbound AI call. Empty = every type
        // allowed. Example: ['ai.llm.prompt'].
        'allowed_node_types' => [],

        // Hosts an outbound call may reach. Empty = every host allowed.
        // Entries are exact hostnames, or a `*.suffix` glob matching any
        // subdomain of `suffix` (never `suffix` itself). Example:
        // ['api.anthropic.com'].
        'egress_allowlist' => [],

        // Maximum outbound calls per node type within the decay window.
        // 0 = unlimited.
        'rate_limit_max_attempts' => (int) env('LARAVEL_FLOW_AI_RATE_LIMIT_MAX_ATTEMPTS', 0),
        'rate_limit_decay_seconds' => (int) env('LARAVEL_FLOW_AI_RATE_LIMIT_DECAY_SECONDS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP client
    |--------------------------------------------------------------------------
    |
    | Configuration for the built-in ai.mcp.tool node's stdio transport.
    | Server command/args/tool/arguments are wired INPUT ports, not config
    | here — this section only tunes the transport itself.
    |
    */
    'mcp' => [
        'timeout_seconds' => (int) env('LARAVEL_FLOW_AI_MCP_TIMEOUT_SECONDS', 10),

        // Flow names FlowToolServer may expose as MCP tools. Empty by
        // default — a listed name still needs a PUBLISHED version AND an
        // allowing McpToolAuthorizer to actually be visible; this is only
        // the candidate allowlist. Example: ['send-welcome-email'].
        'exposed_flows' => [],

        /*
        |----------------------------------------------------------------------
        | Tool pinning
        |----------------------------------------------------------------------
        |
        | An MCP server answers `tools/list` fresh on every handshake, and
        | nothing in the protocol stops it from answering differently
        | tomorrow. A tool whose DESCRIPTION quietly grows an extra
        | instruction is, to a model, a different tool at the same name —
        | the "rug pull". Pinning records the digest of each tool's contract
        | (name, title, description, input/output schema, annotations) and
        | compares it at every handshake.
        |
        | Generate the block below with:
        |
        |     php artisan flow:mcp-pin npx -y @scope/some-mcp-server
        |
        | and check live servers against it in CI with `--verify`.
        |
        */
        'pinning' => [
            // off     — no verification at all (default: this is a new
            //           control, and turning it on must be a decision).
            // warn    — verify and log mismatches, but let the call through.
            //           A MIGRATION setting: run it long enough to learn
            //           what actually drifts in your fleet, then move on.
            // enforce — verify and block. A mismatch fails the node.
            'mode' => env('LARAVEL_FLOW_AI_MCP_PINNING_MODE', 'off'),

            // When true, a server with NO pinset at all is itself a
            // violation. Leave false to adopt pinning server by server;
            // turn it on once every server you spawn is pinned, and a
            // mistyped server id below stops being silent.
            'require_pins' => (bool) env('LARAVEL_FLOW_AI_MCP_REQUIRE_PINS', false),

            // Server id => (tool name => digest). The server id is the
            // COMMAND LINE the graph spawns, whitespace-collapsed — the
            // same identity the egress allowlist above uses as
            // `stdio:{command}`. A pinset means the catalog is CLOSED: a
            // tool the server advertises that is not listed here is a
            // violation, because a server that grew a tool nobody approved
            // is not the server that was approved.
            //
            // 'npx -y @scope/some-mcp-server' => [
            //     'search' => 'sha256:…',
            //     'fetch'  => 'sha256:…',
            // ],
            'servers' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Bounded agent node
    |--------------------------------------------------------------------------
    |
    | Unlike the guardrails above, allowed_tools is DENY-BY-DEFAULT (empty =
    | the agent may call NOTHING) — an unconfigured agent's own action
    | surface should default to nothing, not everything. max_cost_usd only
    | takes effect when cost_per_thousand_tokens is also set: LlmResponse
    | carries token counts, not cost, so this package has no built-in
    | per-model pricing table to compute cost from without an explicit rate.
    |
    */
    'agent' => [
        // Tool names the bounded agent node may call. Example: ['echo-flow'].
        'allowed_tools' => [],

        'max_iterations' => (int) env('LARAVEL_FLOW_AI_AGENT_MAX_ITERATIONS', 5),
        'max_total_tokens' => (int) env('LARAVEL_FLOW_AI_AGENT_MAX_TOTAL_TOKENS', 4000),
        'max_cost_usd' => env('LARAVEL_FLOW_AI_AGENT_MAX_COST_USD'),
        'cost_per_thousand_tokens' => env('LARAVEL_FLOW_AI_AGENT_COST_PER_THOUSAND_TOKENS'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Flow Advisor
    |--------------------------------------------------------------------------
    |
    | Thresholds for the deterministic (no LLM) history analyzers `flow:suggest`
    | and `flow:improve {flow}` run. sample_size is capped at core's dashboard
    | read model page-size ceiling (200) regardless of this value.
    |
    */
    'advisor' => [
        'sample_size' => (int) env('LARAVEL_FLOW_AI_ADVISOR_SAMPLE_SIZE', 50),
        'min_samples' => (int) env('LARAVEL_FLOW_AI_ADVISOR_MIN_SAMPLES', 3),
        'min_failure_rate' => (float) env('LARAVEL_FLOW_AI_ADVISOR_MIN_FAILURE_RATE', 0.3),
        'duration_std_deviations' => (float) env('LARAVEL_FLOW_AI_ADVISOR_DURATION_STD_DEVIATIONS', 2.0),
        'repeated_segment_min_runs' => (int) env('LARAVEL_FLOW_AI_ADVISOR_REPEATED_SEGMENT_MIN_RUNS', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Structured AI calls (ai.decide, ai.scrivi, ai.riassumi, ai.analizza)
    |--------------------------------------------------------------------------
    |
    | client: class bound as Contracts\LlmClient (null = nothing bound; the
    | AI nodes then answer `unavailable`). Example: Llm\LaravelAiClient::class.
    | resolver: picks the client per run context (tenant). Default: the
    | container binding above, for every context.
    | usage_meter: quota + accounting. Default: unlimited, nothing recorded.
    |
    */
    'structured' => [
        'client' => env('LARAVEL_FLOW_AI_STRUCTURED_CLIENT'),
        'resolver' => ContainerLlmClientResolver::class,
        'usage_meter' => UnlimitedUsageMeter::class,
        // Used by Llm\LaravelAiClient (laravel/ai 1.x) when it is the client:
        // provider name (null = ai.default) and models (null = the provider's
        // cheapest model for economico, its default model for principale).
        'provider' => env('LARAVEL_FLOW_AI_STRUCTURED_PROVIDER'),
        'models' => [
            'economico' => env('LARAVEL_FLOW_AI_MODEL_ECONOMICO'),
            'principale' => env('LARAVEL_FLOW_AI_MODEL_PRINCIPALE'),
        ],
        // Queue for the AI nodes' jobs on queued runs (null = the run's queue).
        // Give that queue's workers a --timeout above the nodes' deadlines
        // (decide/analyze: max_timeout_seconds + 5; write/summarize: timeout_seconds + 5).
        'queue' => env('LARAVEL_FLOW_AI_QUEUE'),
    ],

    /*
    | ai.decide: yes/no decision with exits si / no / non_deciso.
    | instructions: system instructions (null = the built-in ones).
    | The per-node `timeout` is capped at max_timeout_seconds; the engine's
    | own deadline for the node is max_timeout_seconds + 5.
    */
    'decide' => [
        'max_prompt_chars' => 1000,
        'default_timeout_seconds' => (int) env('LARAVEL_FLOW_AI_DECIDE_TIMEOUT', 20),
        'max_timeout_seconds' => (int) env('LARAVEL_FLOW_AI_DECIDE_MAX_TIMEOUT', 60),
        'instructions' => null,
    ],

    /*
    | ai.scrivi: short text from an instruction and selected fields.
    | ai.riassumi: short summary of selected fields.
    | The engine's deadline for each node is timeout_seconds + 5.
    */
    'write' => [
        'max_prompt_chars' => 1000,
        'default_max_chars' => 1000,
        'timeout_seconds' => (int) env('LARAVEL_FLOW_AI_WRITE_TIMEOUT', 30),
        'instructions' => null,
    ],

    'summarize' => [
        'default_max_chars' => 500,
        'timeout_seconds' => (int) env('LARAVEL_FLOW_AI_SUMMARIZE_TIMEOUT', 30),
        'instructions' => null,
    ],

    /*
    | ai.analizza: analysis of selected fields into an object of a declared
    | schema; exits ok / non_riuscito.
    | max_properties: most properties a declared schema may have.
    | The per-node `timeout` is capped at max_timeout_seconds; the engine's
    | own deadline for the node is max_timeout_seconds + 5.
    */
    'analyze' => [
        'max_prompt_chars' => 1000,
        'default_timeout' => (int) env('LARAVEL_FLOW_AI_ANALYZE_TIMEOUT', 20),
        'max_timeout_seconds' => (int) env('LARAVEL_FLOW_AI_ANALYZE_MAX_TIMEOUT', 60),
        'max_properties' => 12,
        'instructions' => null,
    ],

];

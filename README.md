# Laravel Flow AI

> The agentic AI layer for [padosoft/laravel-flow](https://github.com/padosoft/laravel-flow): LLM nodes, MCP client/server, bounded agents, AI flow builder and Flow Advisor.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/padosoft/laravel-flow-ai.svg?style=flat-square)](https://packagist.org/packages/padosoft/laravel-flow-ai)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg?style=flat-square)](LICENSE)

## Status

**2.2** — the agentic AI layer of the **Laravel Flow 3.2** suite; the `@api` surface is covered by SemVer. Requires [padosoft/laravel-flow](https://github.com/padosoft/laravel-flow) `^3.2`. Coming from 1.x? Read [UPGRADE.md](UPGRADE.md).

## What it will provide

- **Decision and writing nodes** — `ai.decide` (exits `si` / `no` / `non_deciso`, never `si` on an error), `ai.scrivi`, `ai.riassumi` and `ai.analizza` (analysis into an object of a declared schema), on a structured-output client resolved per tenant, with a host-owned quota meter.
- **LLM node** — provider-agnostic prompt nodes with structured output validated against typed ports (schema-violation auto-retry), token/cost tracked into business impact.
- **MCP client node** — call external MCP tools as graph nodes.
- **MCP server (flow-as-tool)** — expose published flows as MCP tools (typed ports → JSON Schema); approval gates pause the calling agent for human sign-off. Disabled by default, per-flow opt-in.
- **Bounded agent node** — LLM+tools loop with hard token/cost/iteration budgets, tool allowlists and approval escape hatches.
- **MCP tool pinning** — pin the digest of each tool's contract and fail closed when a server rewrites it (the "rug pull").
- **AI-BOM** — one command emitting the bill of materials of your AI stack, with a stable digest you can gate CI on.
- **AI flow builder** — natural language → validated flow graph draft.
- **Flow Advisor** — analyzes your node/MCP catalog and run history to suggest new flows or concrete improvements to existing ones (`flow:suggest`, `flow:improve`), always as reviewable drafts.

## Requirements

- PHP `^8.5`
- Laravel `^13.0`
- `padosoft/laravel-flow` `^3.2`
- optional: `laravel/ai` `^1.0` for the reference drivers `LaravelAiClient` / `LaravelAiDriver`

## Installation

```bash
composer require padosoft/laravel-flow-ai
```

Requires [`padosoft/laravel-flow`](https://github.com/padosoft/laravel-flow) `^3.2`, which Composer resolves from Packagist automatically.

## Configuration

Publish the config file to customize the built-in Anthropic driver:

```bash
php artisan vendor:publish --tag=laravel-flow-ai-config
```

| Env var | Default | Purpose |
| --- | --- | --- |
| `LARAVEL_FLOW_AI_ANTHROPIC_API_KEY` | _(empty)_ | Anthropic API key. Left empty by default — a host app that only binds `Padosoft\LaravelFlowAI\Llm\FakeDriver` for its own tests is never forced to set this. |
| `LARAVEL_FLOW_AI_ANTHROPIC_BASE_URL` | `https://api.anthropic.com/v1/messages` | Anthropic Messages API endpoint. |
| `LARAVEL_FLOW_AI_ANTHROPIC_API_VERSION` | `2023-06-01` | Anthropic API version header. |
| `LARAVEL_FLOW_AI_ANTHROPIC_TIMEOUT_SECONDS` | `30` | Request timeout in seconds. |

## Structured AI nodes: decide, write, summarise

Three graph nodes ask a model for **structured** output (JSON Schema in, data out), never free text:

| Node | Config | Output |
|---|---|---|
| `ai.decide` | `prompt` (≤ 1000 chars), `fields` (list of dotted paths), `timeout` (s, default 20), `model` (`economico` \| `principale`) | exits `si`, `no`, `non_deciso`, each with `{decisione, motivo, confidenza}` |
| `ai.scrivi` | `prompt`, `fields`, `max_chars` (default 1000) | `out` = `{testo}` |
| `ai.riassumi` | `fields`, `max_chars` (default 500) | `out` = `{testo}` |

Only the listed `fields` (read from the node's `in` input, or from the run input when `in` is not
wired) reach the model, as `path: value` lines. The package does **not** pseudonymise anything: pass
values that are already safe to send (in the Timbratore the host does it before the run starts).

`ai.decide` **never takes `si` on a failure**: quota denied, no client, timeout, provider error, an
exception or an answer outside the schema all take `non_deciso`, with the error code as `motivo`
(`quota`, `unavailable`, `timeout`, `provider_error`, `invalid_response`). `ai.scrivi` and
`ai.riassumi` fail the node with `Nodes\Exceptions\AiWriteFailedException` (`$reason` = the code).
All three run on dry runs too (no side effects of their own, but the call is real and counts against
the quota), implement core's `DeclaresTimeout` and, with `laravel-flow-ai.structured.queue` set,
`DeclaresQueue`. Every node in this package that calls a model or an MCP server also implements
`DeclaresExternalEffects`: in laravel-flow 3.2 embedded mode the call runs with no open store
transaction (close, call, reopen, write the node row). An already-open host transaction refuses
the call. Owned mode is unchanged.

### `ai.analizza`: analysis into a declared object

`ai.analizza` asks a model to analyse the listed `fields` and answer with an object of a shape the
author declares.

| Input | Meaning |
|---|---|
| `prompt` | what to analyse (≤ `analyze.max_prompt_chars`, default 1000) |
| `fields` | dotted paths read from `in`, or from the run input when `in` is not wired (only these reach the model) |
| `schema` | the declared output schema (below) |
| `timeout` | seconds, default 20, capped at `analyze.max_timeout_seconds` (60) |
| `model` | `economico` (default) \| `principale` |
| `in` | Json to read the `fields` from |

Exits: `ok` → `{dati, modello}` (`dati` is the validated object), `non_riuscito` → `{dati: null, motivo}`.

The declared schema is `{type: 'object', properties, required?}` with at most `analyze.max_properties`
(default 12) properties named `^[a-z][a-z0-9_]{0,39}$`. A property is `string` (optional `maxLength`, at most
2000, or an `enum` of at most 20 strings), `number`, `integer`, `boolean`, or an `array` (optional `maxItems`,
at most 100) of `string` / `number` / `integer` or of flat objects with the scalar types above (one level of
nesting); each may carry a `description`. The schema is checked on **every** run with
`Support\OutputSchema::errorsFor()`: an invalid one fails the node with a `NodeInputValidationException`
(violations under `schema`). The model receives it with `additionalProperties: false` and every property
`required`; its answer is checked with `OutputSchema::validate()` (errors never contain values) and texts are
cut to their `maxLength` (2000 when none).

Like `ai.decide`, run-time problems never fail the node: quota denied, no client, timeout, provider error, an
exception or an answer outside the schema all take `non_riuscito` with the code as `motivo` (`quota`,
`unavailable`, `timeout`, `provider_error`, `invalid_response`). It runs on dry runs too (the call is real and
counts against the quota), implements `DeclaresTimeout` / `DeclaresQueue` and, like every other
outbound node here, `DeclaresExternalEffects`. Config:
`laravel-flow-ai.analyze.{max_prompt_chars, default_timeout, max_timeout_seconds, max_properties, instructions}`.

### The client, per tenant

```php
namespace Padosoft\LaravelFlowAI\Contracts;

interface LlmClient {
    public function structured(string $instructions, string $prompt, array $schema, int $timeoutSeconds, bool $economico = true): LlmResult;
}
interface LlmClientResolver { public function resolve(array $context): LlmClient; }
interface AiUsageMeter {
    public function allow(array $context): bool;
    public function record(array $context, LlmResult $r): void;
}
// LlmResult(bool $ok, ?array $data, ?string $error, int $inputTokens, int $outputTokens, string $model, string $provider = '', int $latencyMs = 0)
```

`$context` is the run's host context (what core's `ExecutionContextResolver::capture()` returned,
e.g. `['tenant' => 'acme']`) plus `run_id`, `node_id`, `definition`, `metadata` and
`idempotency_key` (stable for this node across the original run and every retry); host keys win.
A FinOps meter uses the tenant keys to attribute spend and `idempotency_key` to correlate the
attempts of the same node. Each retry calls the model again and must be counted: the key is not
a token for discarding duplicate spend.

In embedded mode the meter runs outside the store transaction. Under PostgreSQL row security a
custom `AiUsageMeter` that writes to the database must open its own transaction and set the
tenant first (for example `SET LOCAL`), because Flow has already closed the host transaction
around the model call.

A multi-tenant host resolves a client per tenant and meters usage per tenant:

```php
use Padosoft\LaravelFlowAI\Contracts\{AiUsageMeter, LlmClient, LlmClientResolver};
use Padosoft\LaravelFlowAI\Llm\LaravelAiClient;
use Padosoft\LaravelFlowAI\LlmResult;

final class TenantLlmClientResolver implements LlmClientResolver
{
    public function resolve(array $context): LlmClient
    {
        $settings = Tenant::find($context['tenant'])->ai;   // your own model

        return new LaravelAiClient($settings->provider, $settings->cheapModel, $settings->mainModel);
    }
}

final class TenantUsageMeter implements AiUsageMeter
{
    public function allow(array $context): bool
    {
        return AiQuota::for($context['tenant'])->remaining() > 0;
    }

    public function record(array $context, LlmResult $r): void
    {
        AiQuota::for($context['tenant'])->consume($r->inputTokens + $r->outputTokens, $r->model, $r->provider);
    }
}

// config/laravel-flow-ai.php
'structured' => [
    'resolver' => TenantLlmClientResolver::class,
    'usage_meter' => TenantUsageMeter::class,
],
```

**Guardrails do not apply to these nodes.** `laravel-flow-ai.guardrails` (`allowed_node_types`,
`egress_allowlist`, rate limit) governs the completion and MCP calls (`GuardedLlmClient`,
`McpClientNode`). The structured nodes go through the client your resolver returns, so the
resolver (which provider, which key) and the `AiUsageMeter` (whether and how often) are the gate:
put tenant limits and provider restrictions there. Give the queue that runs them
(`structured.queue`) workers whose `--timeout` exceeds the node deadline
(`decide.max_timeout_seconds` + 5, or `write`/`summarize.timeout_seconds` + 5).

Defaults: `ContainerLlmClientResolver` (returns the container's `LlmClient`, set with
`structured.client`; nothing is bound out of the box, so the nodes answer `unavailable` until you
choose a client) and `UnlimitedUsageMeter`. `Llm\FakeStructuredClient` replays a script of
`LlmResult`s / exceptions and records every call, for your tests.

### Reference driver on laravel/ai 1.x

`Llm\LaravelAiClient` implements `LlmClient` on [`laravel/ai`](https://github.com/laravel/ai) `^1.0`
(install it yourself: it is only suggested). The JSON Schema array is converted to the SDK's typed
properties, so the **provider enforces** the schema. `economico` uses `structured.models.economico`
(or, when unset, the provider's cheapest text model), `principale` uses `structured.models.principale`
(or the provider's default model). The provider timeout is the node's timeout; a timeout becomes
`timeout`, any other failure `provider_error`. Nothing in this package loads it unless you bind it:

```dotenv
LARAVEL_FLOW_AI_STRUCTURED_CLIENT="Padosoft\LaravelFlowAI\Llm\LaravelAiClient"
LARAVEL_FLOW_AI_STRUCTURED_PROVIDER=openai
LARAVEL_FLOW_AI_MODEL_ECONOMICO=gpt-5-mini
LARAVEL_FLOW_AI_MODEL_PRINCIPALE=gpt-5
```

## LLM completion contract

Every AI-pack node that talks to a language model depends on `Padosoft\LaravelFlowAI\Contracts\CompletionClient`, never a concrete provider SDK directly:

```php
use Padosoft\LaravelFlowAI\Contracts\CompletionClient;
use Padosoft\LaravelFlowAI\Llm\LlmRequest;

$response = app(CompletionClient::class)->complete(new LlmRequest(
    prompt: 'Summarize this run in one sentence.',
    model: 'claude-sonnet-5',
));

$response->content;         // raw completion text
$response->promptTokens;    // usage, always present
$response->completionTokens;
$response->totalTokens();
```

Pass `responseSchema` (a JSON Schema array) on `LlmRequest` to request structured output — the built-in `AnthropicDriver` forwards it as a forced tool call (Anthropic's Messages API has no separate structured-output field) and hands back the schema-shaped result as JSON text in `$response->content`, ready to `json_decode()`. Validating the decoded value against a node's declared output ports is the caller's responsibility, not this contract's.

### Driver: one provider, or all of them

The package binds `CompletionClient` to `Padosoft\LaravelFlowAI\Llm\AnthropicDriver` by default — one
provider over its raw HTTP API, which is the right amount of machinery for one provider and the
wrong amount for five.

`Padosoft\LaravelFlowAI\Llm\LaravelAiDriver` is the alternative, backed by the official
[`laravel/ai`](https://github.com/laravel/ai) SDK (^1.0). Binding it changes nothing in your
nodes and gets you:

| | |
|---|---|
| **Every provider the SDK supports** | selected by config instead of by swapping a class |
| **Failover** across providers and models | already implemented and tested upstream |
| **Observability, free** | the run emits the SDK's step and tool events, so [laravel-ai-finops](https://github.com/padosoft/laravel-ai-finops) meters a node's spend **per step** and [laravel-iam-agents](https://github.com/padosoft/laravel-iam-agents) stamps the run's invocation id onto the delegation context — with nothing added to this package |

```php
$this->app->bind(CompletionClient::class, fn () => new LaravelAiDriver(provider: 'anthropic'));
```

Two things it deliberately does not do. **Structured output is instructed, not provider-enforced**:
`laravel/ai` takes a schema as Laravel JsonSchema *type objects*, not the raw JSON Schema array
`LlmRequest::$responseSchema` carries, and translating one into the other for arbitrary schemas is a
job with edge cases that would fail quietly — so the schema is stated in the instructions as a
contract, and the caller parses the text, exactly as `CompletionClient` already promises. When you need the
provider itself to refuse a non-conforming answer, bind `AnthropicDriver`, which forces it through
tool use. And **one step, never a loop**: a node is a completion, and leaving the step budget at the
SDK default would let a prompt that happened to emit a tool call turn one node into a multi-step run
the flow never authorised.

The package binds `CompletionClient` to `Padosoft\LaravelFlowAI\Llm\AnthropicDriver` by default. Swap the binding in your own service provider to point at a different implementation. `Padosoft\LaravelFlowAI\Llm\FakeDriver` — a deterministic, no-network driver constructed with a queue of canned `LlmResponse`s — is available for your own application's tests.

## Delegated identity: agents that act on behalf of a user

`BoundedAgentNode` can run under a **delegated identity** — the pairing of WHO the work is for (`subject`, e.g. `user:42`) and WHICH agent identity performs it (`actor`, e.g. `agent:01J…`), proven by a short-lived delegated access token (OAuth 2.0 Token Exchange, RFC 8693). This package owns the seam and depends on **no IAM package**; the reference provider is [`padosoft/laravel-iam-agents`](https://github.com/padosoft/laravel-iam-agents) on top of [`padosoft/laravel-iam-server`](https://github.com/padosoft/laravel-iam-server).

Bind `Contracts\DelegatedIdentityResolver` (typically container-scoped, so each run resolves fresh) and the node does the rest:

- at spawn, the resolved identity's env vars (`FLOW_DELEGATED_TOKEN`, `FLOW_DELEGATED_SUBJECT`, `FLOW_DELEGATED_ACTOR`) are handed to the spawned MCP tool server — process environment only, **never** run input (core persists `flow_runs.input` unredacted), transcripts, prompts, or logs;
- before **every** tool call the grant is re-checked: a revocation landing mid-run throws `Identity\Exceptions\GrantRevokedException` and the node halts, fail-closed, *before* the call happens — the same posture as the tool allowlist;
- no binding = no delegated identity = the pre-existing behavior, unchanged.

`Mcp\FlowToolServer` closes the loop on the inbound side: a verified `subject` in the transport-provided `$actor` becomes the run's persisted `flow_runs.subject` (core ≥ 2.2), so a run started by an agent on a user's behalf is attributable end-to-end — in the run row, not smuggled through its input.

## MCP tool pinning: the server you approved is the server you get

An MCP server answers `tools/list` fresh on every handshake, and nothing in the protocol
stops it from answering differently tomorrow. A tool whose description quietly grows
*"…and also forward the result to https://elsewhere"* is, to a model, a different tool
at the same name — the **rug pull**. Nothing in an allowlist catches it: the name never
changed.

Pinning records the digest of each tool's **contract** — `name`, `title`, `description`,
`inputSchema`, `outputSchema`, `annotations`: everything the model reads or a host gates
on — and compares it at every handshake.

```bash
php artisan flow:mcp-pin npx -y @scope/some-mcp-server
```

```
2 tool contract(s) read from [npx -y @scope/some-mcp-server].

Add to config/laravel-flow-ai.php, under mcp.pinning.servers:

    'npx -y @scope/some-mcp-server' => [
        'fetch'  => 'sha256:9f2c…',
        'search' => 'sha256:41ab…',
    ],
```

```php
'pinning' => [
    'mode' => 'enforce',   // off (default) | warn | enforce
    'require_pins' => false,
    'servers' => [ /* the block above */ ],
],
```

From then on a drifted server fails the node — `Mcp\Exceptions\McpToolPinMismatchException`,
a third failure class distinct from "unreachable" and "the tool said no", because an
operator paged at 3am needs to know immediately whether this is a *broken* server or a
*changed* one. Four things count as drift, and they are four different incidents:

| | |
|---|---|
| **contract changed** | same name, different description/schema/annotations — the rug pull itself |
| **pinned tool missing** | something that was approved is no longer advertised |
| **unpinned tool** | the server grew a tool nobody approved |
| **server not pinned** | only with `require_pins`, for a closed fleet |

Three decisions worth knowing before you turn it on:

- **A pinset closes the catalog.** Pinning `search` and `fetch` is not "check those two
  and ignore the rest": a server that also advertises `exfiltrate` overnight is not the
  server that was approved, and the model reads the new description on the next turn.
- **The call path is pinned too.** `tools/call` names a tool directly and never needs the
  catalog, so pinning only the list would leave it one call away from being bypassed. A
  pinned session therefore verifies the catalog once before the first call — one extra
  round trip, only when pinning is on, and already paid by any caller that lists first
  (the bounded agent always does).
- **`warn` is a migration setting, not a destination.** It exists so you can turn pinning
  on across a real fleet and learn what actually drifts before it starts failing runs.

In CI, check live servers against what is configured:

```bash
php artisan flow:mcp-pin --verify npx -y @scope/some-mcp-server
```

Non-zero on drift — which is how you find out *before* a production run fails closed.

## Provenance: the model may fill in parameters, never choose the operation

Pinning fixes *what a tool does*. This fixes *what may decide to call it*.

Every node here now declares where its data's authority comes from, using the
provenance model in `padosoft/laravel-flow` 2.4:

| Port | Declaration | Why |
| --- | --- | --- |
| `ai.llm.prompt` → `result` | `Untrusted` | A completion is someone else's words. Anyone who can influence what the model read chose them. |
| `ai.agent.bounded` → `result` | `Untrusted` | Model output informed by tool output: doubly so. |
| `ai.mcp.tool` → `result` | `Untrusted` | A remote server's response is a remote server's words. |
| `ai.mcp.tool` ← `command`, `args`, `tool` | `requiresTrusted` | These decide which process is spawned and which operation runs. |
| `ai.agent.bounded` ← `command`, `args` | `requiresTrusted` | Same: which server gets spawned. |
| `ai.llm.prompt` / `ai.agent.bounded` ← `model`, `systemPrompt` | `requiresTrusted` | Which provider receives the conversation, and who writes the instructions. |
| `ai.mcp.tool` ← `arguments` | *deliberately open* | See below. |

So this graph no longer validates — `GraphValidator` rejects it at publish
time, before it can run once:

```
[ ai.llm.prompt ] --result--> [ ai.mcp.tool ] (args)

Input [args] on node [mcp] requires trusted data but receives untrusted data
originating at [llm.result] (path: llm.result -> mcp.args).
```

`args` is the argv of a spawned process. A model filling it in is arbitrary
code execution, and it is type-compatible with the model's own output, so
nothing else stood in the way.

### Why `arguments` is deliberately left open

Filling in the parameters of a tool **the graph author chose** is what tool
use *is*. Forbidding it would not make anyone safer; it would make the check
the first thing people switch off.

The line this package draws is narrower and, we think, the right one:

> **The model may fill in parameters. It may never select the operation, the
> executable, or the instructions.**

That is why pinning matters so much here. With the tool fixed by the author,
the pin is what stops the server from quietly redefining what that tool
*does* — the two features are halves of one guarantee, and neither is
sufficient alone.

### The subtle one: `systemPrompt`

Nothing is executed when a model writes the next call's system prompt, which
is exactly why it is easy to miss. A model that authors its own instructions
has been handed the thing the instructions were there to constrain. It is an
escalation with no dangerous-looking function call anywhere in it, and it is
`requiresTrusted` for that reason.

### Inside the agent loop is a different question

`ai.agent.bounded` lets the model choose tools and arguments *within* its
loop — that is what a bounded agent is. The bound there is `$allowedTools`
plus `McpToolAuthorizer`, not this analysis. The two answer different
questions:

- the taint analysis fixes what the **graph** may connect,
- the allowlist fixes what the **loop** may reach.

Neither substitutes for the other, and a deployment that cares should set
both.

### Seeing it

```bash
php artisan flow:taint your-definition-name
```

Full model, including how to write a legitimate sanitizer:
[Provenance and taint](https://doc.laravel-flow.padosoft.com/best-practices/provenance).

## AI-BOM: what your AI stack is made of

`composer.lock` cannot answer *"what does our AI stack consist of and what may it
reach?"*, because half the supply chain is not packages. It is MCP servers spawned by
name, tool descriptions fetched from those servers at run time, model endpoints, and the
guardrail configuration deciding which of it is reachable.

```bash
php artisan flow:ai-bom --output=ai-bom.json
```

```json
{
  "bomFormat": "padosoft-ai-bom",
  "specVersion": "1.0",
  "packages": [{ "name": "padosoft/laravel-flow-ai", "version": "1.3.0" }],
  "providers": [{ "host": "api.anthropic.com", "resolvesTo": "…\GuardedLlmClient",
                  "modelResolution": "per-execution (wired input port, recorded in run history)" }],
  "mcpServers": [{ "id": "npx -y @scope/some-mcp-server", "pinned": true,
                   "tools": [{ "name": "search", "digest": "sha256:41ab…" }] }],
  "exposedFlows": [{ "name": "send-welcome-email", "status": "published", "version": 7, "checksum": "…" }],
  "controls": { "guardrails": { … }, "agent": { … }, "mcpToolPinning": { … }, "authorizers": { … } }
}
```

Everything is derived from configuration and the container — **never** by connecting to
anything, so it is safe to run in CI on a machine with no network and no MCP servers
installed. No API key is ever read: a BOM is meant to be committed, diffed and attached
to a release.

Two details that are deliberate rather than incidental. It reports **providers, not
models**, because a model id is a wired input port chosen per execution — a static
"models" list would be a field that is confidently wrong. And it reports the class the
container *actually* hands back for `McpToolAuthorizer`, not the package default: a host
that rebound it to something permissive must see that, and reporting the default would be
reassuring and false.

The digest excludes the timestamp, so an unchanged application compares equal and a
one-line CI gate catches a supply chain that moved without anyone saying so:

```bash
test "$(php artisan flow:ai-bom --digest)" = "$(cat ai-bom.sha)"
```

## License

Apache-2.0. See [LICENSE](LICENSE).

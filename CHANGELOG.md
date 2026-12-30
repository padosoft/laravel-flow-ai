# Changelog

All notable changes to `padosoft/laravel-flow-ai` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). From v1.0.0, SemVer applies to source classes annotated `@api`; `@internal` classes may change in any release.

## [2.2.0] — 2026-12-30

Additive release for laravel-flow 3.2 embedded mode. Owned-store hosts keep the 2.1 behaviour.

### Added

- **`DeclaresExternalEffects` on every outbound node** — `ai.decide`, `ai.scrivi`, `ai.riassumi`, `ai.analizza`, `ai.llm.prompt`, `ai.mcp.tool` and `ai.agent.bounded`. In embedded mode Flow runs the handler with no open store transaction, then reopens and writes the node row. An already-open host transaction refuses the call. None of these handlers declare `#[Retry]`; schema-repair retries on `ai.llm.prompt` stay in-process and never sleep, so they cannot collide with the 3.2 refusal of a retry backoff or an inline sleep while the host transaction is open.
- **`idempotency_key` on `Support\AiContext`** — the structured resolver and usage meter now receive the node's idempotency key together with the host execution context (tenant). Host keys still win. A FinOps meter can attribute spend per tenant and correlate retries of the same node. Each retry calls the model again and must be counted; the key is not used to discard duplicate spend.
- **Embedded meter writes under RLS** — `AiUsageMeter` runs outside the store transaction. A custom meter that writes to the database must open its own transaction and set the tenant (for example `SET LOCAL`) first.

### Changed

- Requires `padosoft/laravel-flow` `^3.2` for `Node\DeclaresExternalEffects`.

## [2.1.0] — 2026-12-20

Additive release; requires `padosoft/laravel-flow` ^3.0, nothing from 3.1.

### Added

- **`ai.analizza` node (`Nodes\AiAnalyzeNode`, `@api`)** — analyses the declared `fields` and answers with an object of a declared `schema`. Inputs `prompt`, `fields`, `schema`, `timeout`, `model`, `in`; exits `ok` → `{dati, modello}` and `non_riuscito` → `{dati: null, motivo}`. Every run-time failure (quota, unavailable, timeout, provider error, exception, answer outside the schema) takes `non_riuscito` with the code; an invalid declared schema fails the node with `NodeInputValidationException`. Runs on dry runs too.
- **`Support\OutputSchema` (`@api`)** — `errorsFor()`, `forModel()`, `validate()`, `normalize()` for the closed schema subset the node accepts (objects of at most 12 properties: string with `maxLength`/`enum`, number, integer, boolean, arrays of scalars or of flat objects).
- Config `analyze.{max_prompt_chars, default_timeout, max_timeout_seconds, max_properties, instructions}`.

## [2.0.0] — 2026-12-12

Part of the Laravel Flow 3.0 suite. Breaking release: no compatibility shims; see [UPGRADE.md](UPGRADE.md).

### Added

- **Structured-output client (`@api`)** — `Contracts\LlmClient::structured(string $instructions, string $prompt, array $schema, int $timeoutSeconds, bool $economico = true): LlmResult`. The schema is a plain JSON Schema array; drivers convert it. Drivers never throw for provider problems: they return `LlmResult(ok: false, error: …)` with `timeout`, `invalid_response`, `provider_error` or `unavailable`.
- **`LlmResult` (`@api`)** — `final readonly`, `(ok, data, error, inputTokens, outputTokens, model, provider = '', latencyMs = 0)`.
- **`Contracts\LlmClientResolver` (`@api`)** — picks the client from the run context (host execution context + `run_id`, `node_id`, `definition`, `metadata`; built by `Support\AiContext::from()`). Default `Llm\ContainerLlmClientResolver` (container binding of `LlmClient`; `Llm\Exceptions\LlmClientUnavailableException` when none).
- **`Contracts\AiUsageMeter` (`@api`)** — `allow()` before every call, `record()` after every call made. Default `Support\UnlimitedUsageMeter`.
- **`ai.decide` node** — yes/no decision on declared fields with exits `si`, `no`, `non_deciso` and output `{decisione, motivo, confidenza}`; every failure (quota, unavailable, timeout, provider error, exception, out-of-schema answer) routes to `non_deciso`, never `si`. Prompt ≤ 1000 characters; `economico`/`principale` model choice; per-node timeout capped at `decide.max_timeout_seconds`.
- **`ai.scrivi` and `ai.riassumi` nodes** — `{testo}` on `out`, cut to `max_chars` characters (multibyte-safe); failures fail the node with `Nodes\Exceptions\AiWriteFailedException` (`$reason`).
- The three nodes implement core's `DeclaresTimeout` and `DeclaresQueue` (`laravel-flow-ai.structured.queue`).
- **`Llm\LaravelAiClient` (`@api`)** — reference `LlmClient` on `laravel/ai` ^1.0 with provider-enforced structured output; `Llm\FakeStructuredClient` for tests.
- Config: `structured.{client, resolver, usage_meter, provider, models.economico, models.principale, queue}`, `decide.*`, `write.*`, `summarize.*`.

### Changed

- **The free-text completion contract is now `Contracts\CompletionClient`** (was `Contracts\LlmClient`), same `complete(LlmRequest): LlmResponse` method. `AnthropicDriver`, `FakeDriver`, `LaravelAiDriver` and `GuardedLlmClient` implement it.
- Requires PHP `^8.5` and `padosoft/laravel-flow` `^3.0`.
- `laravel/ai` (dev / suggested) moves to `^1.0`; `LaravelAiDriver` reads the 1.x usage (`inputTokens` / `outputTokens`).

## [1.4.0] — 2026-08-26

### Added

- **Provenance labels on every AI node** — building on the taint model in `padosoft/laravel-flow` 2.4, each node now declares where its data's authority comes from, so a graph that lets a model decide what gets executed is **rejected at publish time** instead of discovered in an incident.
  - **Untrusted outputs**: `ai.llm.prompt` → `result`, `ai.agent.bounded` → `result`, and `ai.mcp.tool` → `result`. A completion is someone else's words; so is a remote MCP server's response.
  - **Sinks that refuse untrusted data** (`requiresTrusted`): `ai.mcp.tool`'s `command`, `args` and `tool`; `ai.agent.bounded`'s `command` and `args`; and — the less obvious half — `model` and `systemPrompt` on both LLM-facing nodes. A model that authors the next call's system prompt has been handed its own instructions, an escalation with no dangerous-looking function call in it anywhere.
  - **`ai.mcp.tool`'s `arguments` is deliberately NOT a sink.** Filling in the parameters of a tool the author chose is what tool use is; forbidding it would only make the check the first thing people disable. The line drawn is: *the model may fill in parameters, never select the operation, the executable, or the instructions.* This is also why pinning matters — with the tool fixed by the author, the pin is what stops the server redefining what that tool does.
  - Inside `ai.agent.bounded`'s loop the model still chooses tools and arguments, bounded by `$allowedTools` + `McpToolAuthorizer`. The analysis fixes what the GRAPH may connect; the allowlist fixes what the LOOP may reach. Neither replaces the other.

### Changed

- **Requires `padosoft/laravel-flow` `^2.4`** (was `^2.2.1`) for `Node\PortProvenance` and the `requiresTrusted` input flag.

### Upgrade note

An existing graph that wired model output into one of the sinks above will now **fail validation on publish**. That rejection is the feature, and the message names the full path from the originating source so the fix is findable. `php artisan flow:taint {definition}` reports the same thing without publishing, and exits non-zero, so it can gate CI first.

## [1.3.0] — 2026-08-26

### Added

- **MCP tool pinning (`@api`)** — an MCP server answers `tools/list` fresh on every handshake, and nothing in the protocol stops it from answering differently tomorrow. A tool whose description quietly grows an extra instruction is, to a model, a different tool at the same name; an allowlist never notices, because the name did not change. Pinning records the digest of each tool's contract and compares it at every handshake.
  - `Mcp\Pinning\ToolContract` digests the fields a caller acts on — `name`, `title`, `description`, `inputSchema`, `outputSchema`, `annotations` — canonicalized so object key order does not move the digest while list order does. Fields the server controls but nobody reads (its own version string, vendor keys) are excluded: a server rewriting a description can leave those untouched, so digesting them adds churn without adding evidence.
  - `Mcp\Pinning\ToolPins` / `PinRegistry` / `PinViolation`: four distinct violation kinds (contract changed, pinned tool missing, unpinned tool, server not pinned) and three modes — `off` (default), `warn` (log and continue; a migration setting), `enforce` (block). A pinset means the catalog is CLOSED: a tool the server advertises that nobody pinned is a violation. An unrecognised mode throws rather than degrading to `off`.
  - `Mcp\Exceptions\McpToolPinMismatchException`: a THIRD failure class alongside `McpConnectionException` and `McpToolExecutionException` — the server answered fine, and that is the problem. `Nodes\McpClientNode` and `Nodes\BoundedAgentNode` map it to `NodeResult::failed()`; the bounded agent halts before the first prompt is built, so a drifted description never reaches the model.
  - The call path is pinned too: `tools/call` names a tool directly and never needs the catalog, so a pinned session verifies it once before the first call. One extra round trip, only when pinning is on, and already paid by any caller that lists first.
  - `flow:mcp-pin {server} {args*}` prints a paste-ready config block (including the server id, the part most likely to be mistyped) and says what changed when re-pinning a drifted server; `--verify` turns it into a CI gate that exits non-zero on drift.
- **AI-BOM (`@api`)** — `Bom\AiBom` and `flow:ai-bom`: the bill of materials `composer.lock` cannot produce, because half an AI supply chain is not packages. Packages, model providers (and where model ids actually come from), pinned MCP servers with their tool digests, exposed flows with their published version and checksum, and the guardrail posture bounding all of it. Derived from configuration and the container only — never by connecting to anything — and no API key is ever read. `--digest` prints a timestamp-free content digest, so `test "$(php artisan flow:ai-bom --digest)" = "$(cat ai-bom.sha)"` is the whole CI gate for "the AI supply chain moved and nobody said so".

### Changed

- `Mcp\McpClient` (`@internal`) accepts an optional `ToolPins`. Unset (the default) leaves every existing session byte-for-byte unchanged, with no extra round trip.

## [1.2.0] — 2026-08-25

### Added

- **`Llm\LaravelAiDriver` (`@api`)** — an alternative `LlmClient` backed by the official [`laravel/ai`](https://github.com/laravel/ai) SDK (^0.11). `AnthropicDriver` speaks one provider's HTTP API directly, which is the right amount of machinery for one provider and the wrong amount for five: binding this driver instead changes nothing in the nodes and brings every provider the SDK supports (selected by config, not by swapping a class), failover already tested upstream, and the 0.11 run events — so `laravel-ai-finops` meters a node's spend per step and `laravel-iam-agents` stamps the run's invocation id onto the delegation context, with nothing added here.
  - `Llm\LaravelAiRequestAgent` (`@internal`) is the seam that makes it work: the SDK declares generation options as CLASS attributes, but `TextGenerationOptions::forAgent()` reads a METHOD of the same name first — so temperature and max tokens vary per request without a subclass per combination.
  - Two deliberate limits, documented in the class and the README: structured output is **instructed, not provider-enforced** (translating an arbitrary JSON Schema into the SDK's type objects would fail quietly — bind `AnthropicDriver` when the provider itself must refuse a non-conforming answer), and `maxSteps` is pinned to **1** (a node is a completion; the SDK default would let a prompt that happened to emit a tool call turn one node into a multi-step run the flow never authorised).

## [1.1.0] — 2026-08-24

### Added

- **Delegated identity for bounded agents (`@api`)** — the run-time half of delegated access for AI agents (OAuth 2.0 Token Exchange, RFC 8693), with NO IAM dependency: this package owns the seam, an identity provider (reference: `padosoft/laravel-iam-agents`) plugs into it.
  - `Contracts\DelegatedIdentityResolver` + `Identity\DelegatedIdentity`: an optional, host-bound resolver hands `Nodes\BoundedAgentNode` the identity the run acts under (`subject` = the user, `actor` = the agent, plus the short-lived delegated token). The token is a secret by construction — private property, `#[SensitiveParameter]`, redacted `__debugInfo()`; its ONLY egress is `environment()`, the env vars (`FLOW_DELEGATED_TOKEN`/`_SUBJECT`/`_ACTOR`) handed to the spawned MCP tool server. Unbound resolver = the pre-existing behavior, unchanged.
  - `Identity\Exceptions\GrantRevokedException`: revocation is a fail-closed STOP. `BoundedAgentNode` halts on it BEFORE spawning the MCP server (spawn-time resolve) and BEFORE every subsequent tool call (per-iteration re-check) — mirroring the tool-allowlist "blocked before it happened" posture; an LLM call never happens on a grant already revoked.
  - `Mcp\FlowToolServer::callTool()` no longer drops the transport-provided `$actor`: a verified `subject` in it becomes the run's persisted `flow_runs.subject` (requires core ≥ 2.2 with the run-subject feature), so MCP-initiated runs are attributable end-to-end.
  - MCP stdio transport env handoff (`@internal` surface): `McpTransportFactory::stdio()` / `StdioMcpTransport` accept extra env vars, MERGED over the parent environment at `proc_open` (empty = plain inheritance, byte-for-byte the previous behavior) — the sanctioned channel for per-run credentials, which never enter run input, transcripts, prompts, or logs.

## [1.0.0] — 2026-07-18

First stable release — the agentic AI layer for [`padosoft/laravel-flow`](https://github.com/padosoft/laravel-flow) (requires core `^2.0`).

### Added

- **LLM prompt node & drivers**: an `ai.llm.prompt` graph node that calls a configured LLM and (optionally) self-repairs a structured-output schema violation by feeding the validation error back to the model and retrying. Pluggable `Llm\` drivers behind a `Contracts\LlmClient` (no real network calls in the test suite — a structural token-sweep test forbids them).
- **MCP client & server** (`Mcp\`): a stdio `McpClient`/`StdioMcpTransport` (tested against a real spawned subprocess) and a `FlowToolServer` that exposes opt-in flows as MCP tools, including a list→invoke→`pending_approval`→poll sequence that surfaces core's human-in-the-loop approval gate. Plus an `ai.mcp.tool` graph node (`Nodes\McpClientNode`, `@api`) that spawns an MCP stdio subprocess and calls a tool from within a flow.
- **Bounded agent node**: an `ai.agent.bounded` node that runs a tool-using agent loop under explicit step/-cost bounds.
- **AI flow builder** (`Builder\FlowBuilderService`): turns a natural-language prompt into an **already-validated** draft `GraphDefinition` (the model picks only from the host's real node catalog; the result runs through core's `GraphValidator` before it is returned — never persisted by the builder).
- **Flow Advisor** (`Advisor\FlowAdvisor`): four **deterministic** (no-LLM, no-network) run-history analyzers — failure hotspots, duration outliers, repeated segments, unused MCP-exposed tools — surfaced as **draft** definition versions (never published) carrying each finding's rationale in `metadata['advisor']`. `flow:suggest` / `flow:improve {flow}` Artisan commands.
- **Guardrails** (`Guardrails\PolicyEngine`): a policy layer that can deny an LLM/agent/MCP action; a denial is folded into the builder/validator error surface.

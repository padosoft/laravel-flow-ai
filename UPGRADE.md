# Upgrade guide

## 2.1 → 2.2

2.2 requires `padosoft/laravel-flow` `^3.2`. laravel-flow 3.2 is additive: owned-store hosts need no migration change.

- Every outbound AI / MCP node now implements `Node\DeclaresExternalEffects`. In **owned** mode the executor ignores that marker and the 2.1 behaviour stays. In **embedded** mode the model or MCP call runs with no open store transaction. If a host transaction is already open, Flow refuses the external call **before** any retry: the handler is never entered. Close the host transaction, run the graph (or the queued node), then reopen.
- Do not put a retry `backoff` greater than zero on these nodes while a host transaction is open: laravel-flow 3.2 refuses that sleep. The nodes themselves declare no `#[Retry]` and do not sleep.
- `Support\AiContext` now includes `idempotency_key`. A custom `LlmClientResolver` or `AiUsageMeter` that type-hints the array keeps working. Use the key to correlate retries of the same node; do **not** drop a FinOps record because the key repeats — each retry calls the model again and must be counted.
- In embedded mode with PostgreSQL row security, a custom `AiUsageMeter` that writes to the database must open its own transaction and set the tenant (for example `SET LOCAL`) before the write. Flow calls `allow()` / `record()` with no open store transaction.
- Bind `ExecutionContextResolver` so `capture()` includes the tenant (`tenant` or `org_id`). The structured nodes already forwarded that context; 3.2 jobs also carry the tenant onto the stamp.

## 1.x → 2.0

2.0 is part of the Laravel Flow 3.0 suite. There are no compatibility shims: every change below needs
an edit on your side.

### Platform

- PHP `^8.5` (was `^8.3`).
- `padosoft/laravel-flow` `^3.0` (was `^2.4`). Read the core's own upgrade guide first.
- If you use `LaravelAiDriver`, `laravel/ai` `^1.0` (was `^0.11`).

### The namespace does not change

It stays `Padosoft\LaravelFlowAI`, provider `Padosoft\LaravelFlowAI\LaravelFlowAIServiceProvider`,
config key `laravel-flow-ai`.

### `Contracts\LlmClient` is now `Contracts\CompletionClient`

The free-text completion contract was renamed; its method is unchanged
(`complete(LlmRequest $request): LlmResponse`). Replace every reference:

```diff
-use Padosoft\LaravelFlowAI\Contracts\LlmClient;
+use Padosoft\LaravelFlowAI\Contracts\CompletionClient;

-$this->app->bind(LlmClient::class, fn () => new LaravelAiDriver(provider: 'anthropic'));
+$this->app->bind(CompletionClient::class, fn () => new LaravelAiDriver(provider: 'anthropic'));
```

A class of yours that implemented `LlmClient` must implement `CompletionClient`. The name
`Contracts\LlmClient` now belongs to the **structured** contract used by `ai.decide`, `ai.scrivi`
and `ai.riassumi`:

```php
public function structured(string $instructions, string $prompt, array $schema, int $timeoutSeconds, bool $economico = true): LlmResult;
```

so old code that still type-hints `LlmClient` and calls `complete()` fails loudly instead of
silently doing something else.

### New, opt-in

- `Contracts\LlmClientResolver`, `Contracts\AiUsageMeter`, `LlmResult`, `Llm\LaravelAiClient`,
  `Llm\FakeStructuredClient` and the `ai.decide` / `ai.scrivi` / `ai.riassumi` nodes. Nothing is
  bound as `Contracts\LlmClient` out of the box: until you set `laravel-flow-ai.structured.client`
  (or bind your own resolver) the new nodes answer `unavailable`.
- The new nodes are **not** covered by `laravel-flow-ai.guardrails`: the resolver and the
  `AiUsageMeter` are their gate (see README, "Structured AI nodes").
- Publish the config again (`php artisan vendor:publish --tag=laravel-flow-ai-config --force`) or
  copy the new `structured`, `decide`, `write` and `summarize` sections.

### `laravel/ai` 1.x

`LaravelAiDriver` now reads `TextUsage::$inputTokens` / `$outputTokens`. If your tests build
`Laravel\Ai\Responses\AgentResponse` / `Step` by hand, use `TextUsage` and the 1.x `Step`
constructor (`reasoning`, `replayBlocks`).

## Depending on the released core

`padosoft/laravel-flow` `^3.2` resolves from Packagist like any other dependency.

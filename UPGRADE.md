# Upgrade guide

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

While `padosoft/laravel-flow` 3.0.0 is not tagged, `composer.json` resolves it from a local clone:

```json
"require": { "padosoft/laravel-flow": "^3.0" },
"repositories": [
    { "type": "path", "url": "../laravel-flow", "options": { "symlink": true, "versions": { "padosoft/laravel-flow": "3.0.0" } } }
]
```

and the CI workflow replaces that repository with `https://github.com/padosoft/laravel-flow`
requiring `3.x-dev as 3.0.0` (Composer names the `v3` branch `3.x-dev`; `dev-v3` does not resolve).

Once `v3.0.0` is on Packagist:

1. delete the `repositories` block from `composer.json` (the `^3.0` requirement stays as it is);
2. delete the step "Resolve unreleased laravel-flow 3.0 from the v3 branch" from
   `.github/workflows/ci.yml`;
3. run `composer update padosoft/laravel-flow` and the suite.

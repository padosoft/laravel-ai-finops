<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;

/** Real laravel/ai ^1.6 event objects for the hooks, built from stubs. */
trait BuildsLaravelAiEvents
{
    protected function agentPrompt(string $model = 'gpt-5.1'): AgentPrompt
    {
        return new AgentPrompt($this->createStub(Agent::class), 'hello', [], $this->createStub(TextProvider::class), $model);
    }

    protected function promptingAgent(string $invocationId = 'inv-pre', string $model = 'gpt-5.1'): PromptingAgent
    {
        return new PromptingAgent($invocationId, $this->agentPrompt($model));
    }

    protected function streamingAgent(string $invocationId = 'inv-stream', string $model = 'gpt-5.1'): StreamingAgent
    {
        return new StreamingAgent($invocationId, $this->agentPrompt($model));
    }

    protected function agentPrompted(string $invocationId = 'inv', int $input = 1000, int $output = 500, string $provider = 'openai', string $model = 'gpt-5.1'): AgentPrompted
    {
        return new AgentPrompted(
            $invocationId,
            $this->agentPrompt($model),
            new AgentResponse($invocationId, 'answer', new TextUsage(inputTokens: $input, outputTokens: $output), new Meta(provider: $provider, model: $model)),
        );
    }
}

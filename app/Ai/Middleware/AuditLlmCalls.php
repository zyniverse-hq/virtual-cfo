<?php

namespace App\Ai\Middleware;

use Closure;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;

class AuditLlmCalls
{
    /**
     * @param  class-string<Agent>  $agent  the agent being audited, which a generation step does not carry
     */
    public function __construct(private readonly string $agent) {}

    /**
     * Log metadata for each call to the model. An agent without tools makes one call per prompt.
     *
     * @param  Closure(PendingStep): StepResult  $next
     */
    public function handle(PendingStep $step, Closure $next): StepResult
    {
        $startTime = hrtime(true);

        try {
            return $next($step)->then(
                fn (StepResponse $response) => $this->logCall($step, $startTime, 'success', $response)
            );
        } catch (\Throwable $e) {
            $this->logCall($step, $startTime, 'error', error: $e->getMessage());

            throw $e;
        }
    }

    /**
     * Log LLM call metadata (never prompt/response content).
     */
    protected function logCall(
        PendingStep $step,
        int $startTime,
        string $status,
        ?StepResponse $response = null,
        ?string $error = null,
    ): void {
        $durationMs = (int) ((hrtime(true) - $startTime) / 1_000_000);

        $properties = [
            'agent' => class_basename($this->agent),
            'model' => $step->model,
            'provider' => $response->meta->provider ?? $step->provider,
            'prompt_tokens' => $response->usage->inputTokens ?? 0,
            'completion_tokens' => $response->usage->outputTokens ?? 0,
            'duration_ms' => $durationMs,
            'status' => $status,
        ];

        if ($error !== null) {
            $properties['error'] = $error;
        }

        activity('llm-calls')
            ->withProperties($properties)
            ->log('llm_call');
    }
}

<?php

use App\Ai\Agents\HeadMatcher;
use App\Ai\Agents\InvoiceParser;
use App\Ai\Agents\StatementParser;
use App\Ai\Middleware\AuditLlmCalls;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Spatie\Activitylog\Models\Activity;

function pendingStep(string $prompt = 'Test prompt'): PendingStep
{
    return new PendingStep(
        number: 0,
        isFinalStep: true,
        provider: 'openrouter',
        model: 'test-model',
        instructions: null,
        messages: [new UserMessage($prompt)],
        tools: [],
        schema: null,
        options: null,
    );
}

function fakeOpenRouter(array $structured): void
{
    config(['ai.providers.openrouter.key' => 'test-key']);

    Http::preventStrayRequests();
    Http::fake([
        'openrouter.ai/*' => Http::response([
            'id' => 'gen-1',
            'model' => 'test-model',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => json_encode($structured)],
            ]],
            'usage' => ['prompt_tokens' => 500, 'completion_tokens' => 200, 'total_tokens' => 700],
        ]),
    ]);
}

describe('AuditLlmCalls middleware', function () {
    beforeEach(function () {
        $this->middleware = new AuditLlmCalls(HeadMatcher::class);
    });

    it('logs one entry with the metadata of a successful agent run', function () {
        fakeOpenRouter(['matches' => []]);

        HeadMatcher::make()->prompt('Match these transactions to account heads');

        $logs = Activity::where('log_name', 'llm-calls')->get();

        expect($logs)->toHaveCount(1)
            ->and($logs->first()->description)->toBe('llm_call')
            ->and($logs->first()->properties->except('duration_ms')->all())->toEqual([
                'agent' => 'HeadMatcher',
                'model' => config('ai.models.matching'),
                'provider' => 'openrouter',
                'prompt_tokens' => 500,
                'completion_tokens' => 200,
                'status' => 'success',
            ])
            ->and($logs->first()->properties)->toHaveKey('duration_ms');
    });

    it('never logs prompt or response content', function () {
        $sensitivePrompt = 'Account number 50100123456789 PAN ABCDE1234F';
        $response = new StepResponse(
            text: 'Sensitive response data',
            toolCalls: [],
            finishReason: FinishReason::Stop,
            usage: new TextUsage(100, 50),
            meta: new Meta('openrouter', 'test-model'),
        );

        $this->middleware
            ->handle(pendingStep($sensitivePrompt), fn (): StepResult => new StepResult($response))
            ->response();

        $log = Activity::where('log_name', 'llm-calls')->sole();
        $allProperties = json_encode($log->properties);

        expect($log->properties['status'])->toBe('success')
            ->and($allProperties)->not->toContain('50100123456789')
            ->and($allProperties)->not->toContain('ABCDE1234F')
            ->and($allProperties)->not->toContain('Sensitive response data');
    });

    it('logs failures with error status and re-throws them', function () {
        expect(fn () => $this->middleware->handle(pendingStep(), function () {
            throw new RuntimeException('API connection failed');
        }))->toThrow(RuntimeException::class, 'API connection failed');

        $log = Activity::where('log_name', 'llm-calls')->sole();

        expect($log->properties['status'])->toBe('error')
            ->and($log->properties['agent'])->toBe('HeadMatcher')
            ->and($log->properties['error'])->toBe('API connection failed')
            ->and($log->properties)->toHaveKey('duration_ms');
    });
});

describe('OpenRouter requests', function () {
    it('asks for strict structured output', function (string $agent) {
        fakeOpenRouter(['matches' => [], 'transactions' => []]);

        $agent::make()->prompt('Test prompt');

        Http::assertSent(fn (Request $request): bool => $request['response_format']['type'] === 'json_schema'
            && $request['response_format']['json_schema']['strict'] === true);
    })->with([HeadMatcher::class, InvoiceParser::class, StatementParser::class]);

    it('sends the stored PDF with the statement prompt', function () {
        Storage::fake('local');
        Storage::disk('local')->put('statements/test.pdf', '%PDF-1.4 test');
        fakeOpenRouter(['transactions' => []]);

        StatementParser::make()->prompt('Parse this', attachments: [
            Document::fromStorage('statements/test.pdf', disk: 'local'),
        ]);

        Http::assertSent(function (Request $request): bool {
            $file = collect($request['messages'])->pluck('content')->flatten(1)->firstWhere('type', 'file');

            return $request['max_tokens'] === 32768
                && $file['file']['file_data'] === 'data:application/pdf;base64,'.base64_encode('%PDF-1.4 test');
        });
    });
});

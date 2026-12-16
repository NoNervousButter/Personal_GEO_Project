<?php

namespace App\Jobs;

use App\Data\Ai\SystemAiIdentity;
use App\Models\AiVisibilityRun;
use App\Services\GeoFlow\AiVisibility\AiVisibilityCollectionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CollectAiVisibilityKeywordJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 1200;

    public ?int $runId = null;

    public ?int $projectId = null;

    public function __construct(public readonly string $keyword, ?int $runId = null, ?int $projectId = null)
    {
        $this->runId = $runId;
        $this->projectId = $projectId;
    }

    public function uniqueId(): string
    {
        if ($this->runId !== null) {
            return 'run:'.$this->runId;
        }

        return hash('sha256', $this->projectId === null ? $this->keyword : $this->projectId.':'.$this->keyword);
    }

    public function handle(AiVisibilityCollectionService $collection): void
    {
        $identity = SystemAiIdentity::forVisibilityCollection();
        $runs = $this->runId === null
            ? $collection->collect($identity, $this->keyword, $this->projectId)
            : [$collection->collectQueuedArk($identity, $this->runId, $this->projectId)];
        foreach ($runs as $run) {
            if ($run instanceof AiVisibilityRun && trim((string) $run->answer_text) !== '') {
                DetectAiVisibilityCompetitorsJob::dispatch((int) $run->id);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->runId !== null) {
            AiVisibilityRun::query()->whereKey($this->runId)
                ->whereIn('status', [AiVisibilityRun::STATUS_QUEUED, AiVisibilityRun::STATUS_RUNNING])
                ->update([
                    'status' => AiVisibilityRun::STATUS_FAILED,
                    'error_message' => $exception instanceof TimeoutExceededException ? 'ai_monitor_timeout' : 'ai_provider_request_failed',
                    'completed_at' => now(),
                ]);
        }
        Log::warning('ai_visibility_keyword_job_failed', ['keyword_hash' => $this->uniqueId(), 'exception_type' => $exception ? $exception::class : null]);
    }
}

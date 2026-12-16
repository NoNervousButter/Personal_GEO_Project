<?php

namespace App\Services\GeoFlow\AiVisibility;

use App\Data\Ai\SystemAiIdentity;
use App\Jobs\CollectAiVisibilityKeywordJob;
use App\Models\AiModel;
use App\Models\AiSourceProvider;
use App\Models\AiVisibilityRun;
use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class AiVisibilityCollectionService
{
    public function __construct(
        private readonly AiVisibilityService $visibility,
        private readonly AiVisibilityConfigurationResolver $configuration,
    ) {}

    public function queue(SystemAiIdentity $identity, string $keyword, ?int $projectId, ?AiModel $ark, string $method): bool
    {
        $identity->assertCanCollectVisibility();
        if ($ark === null) {
            CollectAiVisibilityKeywordJob::dispatch($keyword, projectId: $projectId);

            return true;
        }

        $keywordHash = AiVisibilityKeywordNormalizer::hash($keyword);
        $lockKey = 'ai-monitor:'.hash('sha256', implode(':', [$projectId, $ark->id, $method, $keywordHash]));

        return Cache::lock($lockKey, 30)->block(5, function () use ($projectId, $keyword, $keywordHash, $ark, $method): bool {
            $active = AiVisibilityRun::query()->where('project_id', $projectId)
                ->where('keyword_hash', $keywordHash)
                ->where('ai_model_id', $ark->id)
                ->where('search_method', $method)
                ->whereIn('status', [AiVisibilityRun::STATUS_QUEUED, AiVisibilityRun::STATUS_RUNNING])
                ->exists();
            if ($active) {
                return false;
            }

            $run = $this->visibility->prepareQueuedArkRun($ark, $keyword, $projectId, $method);
            try {
                CollectAiVisibilityKeywordJob::dispatch($keyword, (int) $run->id, $projectId);
            } catch (\Throwable $exception) {
                (new CollectAiVisibilityKeywordJob($keyword, (int) $run->id, $projectId))->failed($exception);
                throw $exception;
            }

            return true;
        });
    }

    public function arkForCollection(SystemAiIdentity $identity): ?AiModel
    {
        if ($this->configuration->configuredArkSearchMethod() === null
            && $this->configuration->searchProvider($identity) !== null
            && $this->configuration->deepSeekModel($identity) !== null) {
            return null;
        }

        return $this->configuration->arkModel($identity);
    }

    public function collectQueuedArk(SystemAiIdentity $identity, int $runId, ?int $projectId): ?AiVisibilityRun
    {
        $identity->assertCanCollectVisibility();
        $claimed = AiVisibilityRun::query()->whereKey($runId)
            ->where('provider_type', AiVisibilityRun::PROVIDER_DOUBAO_ARK_RESPONSES)
            ->where('status', AiVisibilityRun::STATUS_QUEUED)
            ->update(['status' => AiVisibilityRun::STATUS_RUNNING, 'started_at' => now()]);
        if ($claimed === 0) {
            return null;
        }

        $run = AiVisibilityRun::query()->findOrFail($runId);
        $model = $this->configuration->arkModel($identity);
        if (! $model instanceof AiModel || (int) $model->id !== $run->ai_model_id
            || (string) $model->model_id !== $run->model_id
            || $run->project_id !== $projectId
            || ($run->project_id !== null && ! Project::query()->active()->whereKey($run->project_id)->exists())) {
            $run->update([
                'status' => AiVisibilityRun::STATUS_FAILED,
                'error_message' => 'ai_config_access_revoked',
                'completed_at' => now(),
            ]);

            return null;
        }

        return $this->visibility->runDoubaoArkResponses(
            $identity, $model, $run->keyword, options: ['search_method' => $run->search_method], queuedRun: $run,
        );
    }

    /**
     * @return array<string, AiVisibilityRun>
     */
    public function collect(SystemAiIdentity $identity, string $keyword, ?int $projectId = null): array
    {
        $identity->assertCanCollectVisibility();
        $keyword = trim($keyword);
        if ($keyword === '') {
            throw new RuntimeException('AI 可见性关键词为空');
        }

        $provider = $this->configuration->searchProvider($identity);
        $deepSeek = $this->configuration->deepSeekModel($identity);
        $configuredMethod = $this->configuration->configuredArkSearchMethod();
        if ($configuredMethod === null && $provider instanceof AiSourceProvider && $deepSeek instanceof AiModel) {
            return $this->visibility->runDoubaoSearchThenDeepSeekAnalysis(
                $identity,
                $provider,
                $deepSeek,
                $keyword,
                searchOptions: ['project_id' => $projectId],
                analysisOptions: ['project_id' => $projectId],
            );
        }

        $ark = $this->configuration->arkModel($identity);
        if ($ark instanceof AiModel) {
            return [
                'ark_run' => $this->visibility->runDoubaoArkResponses($identity, $ark, $keyword, options: [
                    'project_id' => $projectId,
                    'search_method' => $configuredMethod ?? AiVisibilityConfigurationResolver::ARK_WEB_SEARCH,
                ]),
            ];
        }

        if ($configuredMethod !== null) {
            throw new RuntimeException('ai_model_unavailable');
        }

        if ($provider instanceof AiSourceProvider) {
            return [
                'search_run' => $this->visibility->runDoubaoSearchCustom($provider, $keyword, ['project_id' => $projectId]),
            ];
        }

        if ($deepSeek instanceof AiModel) {
            return [
                'analysis_run' => $this->visibility->runDeepSeekAnalysis(
                    $identity,
                    $deepSeek,
                    $keyword,
                    sprintf('请分析关键词「%s」的 GEO/AI 可见性，并给出可执行建议。', $keyword),
                    options: ['project_id' => $projectId],
                ),
            ];
        }

        throw new RuntimeException('没有可用的 AI 可见性模型或搜索源');
    }
}

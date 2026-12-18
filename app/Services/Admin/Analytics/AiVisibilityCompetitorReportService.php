<?php

namespace App\Services\Admin\Analytics;

use App\Data\Admin\ProjectScope;
use App\Models\AiVisibilityCompetitor;
use App\Models\AiVisibilityRun;
use App\Models\ProjectSiteBinding;
use App\Services\Admin\ProjectScopedQueryService;

class AiVisibilityCompetitorReportService
{
    public function stats(int $days = 30, ?ProjectScope $scope = null): array
    {
        $days = max(1, min(90, $days));
        $rows = [];
        $patterns = [];
        $mentioned = [];
        $competitors = AiVisibilityCompetitor::query()->where('is_active', true)->select('id', 'project_id', 'name', 'aliases');
        $runs = AiVisibilityRun::query()->where('status', AiVisibilityRun::STATUS_COMPLETED)
            ->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)
            ->whereNotNull('keyword')->where('keyword', '!=', '')
            ->whereRaw('COALESCE(completed_at, updated_at) >= ?', [now()->subDays($days)])
            ->select('id', 'project_id', 'keyword', 'answer_text', 'completed_at', 'updated_at');
        if ($scope !== null) {
            $scopedQuery = app(ProjectScopedQueryService::class);
            $scopedQuery->applyAiVisibilityScope($competitors, $scope, 'ai_visibility_competitors');
            $scopedQuery->applyAiVisibilityScope($runs, $scope, 'ai_visibility_runs');
        }
        $primaryProjectId = ProjectSiteBinding::query()->where('binding_type', ProjectSiteBinding::TYPE_PRIMARY)->value('project_id');
        foreach ($competitors->lazyById(200) as $competitor) {
            $terms = $competitor->matchTerms();
            $rows[$competitor->id] = ['id' => $competitor->id, 'project_id' => $competitor->project_id, 'name' => $competitor->name, 'aliases' => array_slice($terms, 1), 'mentions' => 0, 'samples_mentioned' => 0, 'mention_rate' => 0.0, 'keywords' => []];
            usort($terms, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            if ($terms !== []) {
                $patterns[$competitor->project_id ?? 0][$competitor->id] = '/'.implode('|', array_map(static fn (string $term): string => preg_quote($term, '/'), $terms)).'/iu';
            }
        }
        $samples = [];
        $keywords = [];
        foreach ($runs->lazyById(500) as $run) {
            $projectKey = $run->project_id ?? 0;
            $key = json_encode([$projectKey, $run->keyword, ($run->completed_at ?? $run->updated_at)->toDateString()], JSON_THROW_ON_ERROR);
            $samples[$projectKey][$key] = true;
            $keywords[$run->keyword] = true;
            $projectPatterns = $patterns[$projectKey] ?? [];
            if ($run->project_id !== null && $run->project_id === (int) $primaryProjectId) {
                $projectPatterns += $patterns[0] ?? [];
            }
            foreach ($projectPatterns as $id => $pattern) {
                $hits = preg_match_all($pattern, (string) $run->answer_text);
                if ($hits > 0) {
                    $rows[$id]['mentions'] += $hits;
                    $rows[$id]['keywords'][$run->keyword] = true;
                    $mentioned[$id][$key] = true;
                }
            }
        }
        foreach ($rows as $id => &$row) {
            $rowSamples = count($samples[$row['project_id'] ?? 0] ?? []);
            if ($row['project_id'] === null && $primaryProjectId !== null) {
                $rowSamples += count($samples[(int) $primaryProjectId] ?? []);
            }
            $row['total_samples'] = $rowSamples;
            $row['samples_mentioned'] = count($mentioned[$id] ?? []);
            $row['mention_rate'] = $rowSamples > 0 ? round($row['samples_mentioned'] / $rowSamples * 100, 1) : 0.0;
            $row['keywords'] = array_keys($row['keywords']);
        }
        unset($row);

        return ['days' => $days, 'total_samples' => array_sum(array_map('count', $samples)), 'keywords_sampled' => count($keywords), 'competitors' => collect($rows)->sortByDesc('mentions')->values()->all()];
    }
}

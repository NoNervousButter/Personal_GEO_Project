<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\ProjectScope;
use App\Data\Ai\SystemAiIdentity;
use App\Http\Controllers\Controller;
use App\Jobs\DetectAiVisibilityCompetitorsJob;
use App\Models\Admin;
use App\Models\AiVisibilityCompetitor;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilitySource;
use App\Models\AiVisibilityTopic;
use App\Models\AiVisibilityTopicKeyword;
use App\Models\Keyword;
use App\Models\KeywordLibrary;
use App\Models\Project;
use App\Services\Admin\Analytics\AiVisibilityAnalyticsFilter;
use App\Services\Admin\Analytics\AiVisibilityAnalyticsService;
use App\Services\Admin\Analytics\AiVisibilityCompetitorDetectionService;
use App\Services\Admin\Analytics\AiVisibilityCompetitorReportService;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\GeoFlow\AiVisibility\AiVisibilityCollectionService;
use App\Services\GeoFlow\AiVisibility\AiVisibilityConfigurationResolver;
use App\Services\GeoFlow\AiVisibility\AiVisibilityKeywordNormalizer;
use App\Services\GeoFlow\AiVisibility\AiVisibilityService;
use App\Services\GeoFlow\AiVisibility\AiVisibilitySourceData;
use App\Support\AdminWeb;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AiVisibilityAnalyticsController extends Controller
{
    public function __construct(
        private readonly AiVisibilityAnalyticsService $analytics,
        private readonly AiVisibilityCompetitorReportService $competitorReport,
        private readonly AiVisibilityConfigurationResolver $configuration,
        private readonly AiVisibilityService $visibility,
    ) {}

    public function refreshTerms(Request $request): RedirectResponse
    {
        $filter = AiVisibilityAnalyticsFilter::fromRequest($request->query());
        $this->analytics->overview($filter, refreshTermCleanup: true);

        return back()->with('message', '词云清洗已处理。结果将按当前候选词与模型配置缓存；模型不可用时保留启发式结果。');
    }

    public function search(Request $request): RedirectResponse
    {
        $payload = $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:100'], 'mode' => ['nullable', 'in:global,custom'],
            'count' => ['nullable', 'integer', 'min:1', 'max:50'], 'need_summary' => ['nullable', 'boolean'],
            'query_rewrite' => ['nullable', 'boolean'], 'time_range' => ['nullable', 'string', 'max:40'],
            'industry' => ['nullable', 'in:finance,game,health,gov'], 'auth_info_level' => ['nullable', 'in:0,1'],
            'summary_length' => ['nullable', 'integer', 'min:100', 'max:4000'], 'image_count' => ['nullable', 'integer', 'min:1', 'max:10'],
            'competitor_analysis' => ['nullable', 'boolean'],
            'sites' => ['nullable', 'string', 'max:1000'], 'block_hosts' => ['nullable', 'string', 'max:500'],
            'topic_id' => ['nullable', 'integer', 'exists:ai_visibility_topics,id'],
        ]);
        $provider = $this->configuration->searchProvider(SystemAiIdentity::forVisibilityCollection());
        if ($provider === null) {
            throw ValidationException::withMessages(['query' => '豆包搜索供应商尚未配置。']);
        }
        $options = array_replace($payload, [
            'sites' => preg_split('/[|,\r\n]+/', (string) ($payload['sites'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
            'block_hosts' => preg_split('/[|,\r\n]+/', (string) ($payload['block_hosts'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
        ]);
        $topic = ($payload['topic_id'] ?? null) ? AiVisibilityTopic::find((int) $payload['topic_id']) : null;
        $selected = app(ProjectContextResolver::class)->resolveScope($request->user('admin'), $request)->selectedProjectId();
        if ($selected && $topic && $topic->project_id != $selected) {
            throw ValidationException::withMessages(['topic_id' => '请选择当前项目的专题。']);
        }
        $options['project_id'] = $selected ?? $topic?->project_id;
        $run = $this->visibility->runDoubaoSearchCustom(
            $provider,
            (string) $payload['query'],
            $options,
            $topic,
        );
        if ((bool) ($payload['competitor_analysis'] ?? false)) {
            $model = $this->configuration->deepSeekModel(SystemAiIdentity::forVisibilityCollection());
            if ($model !== null) {
                $run->load('sources');
                $sources = $run->sources->map(static fn ($source): AiVisibilitySourceData => new AiVisibilitySourceData(
                    sourceType: (string) $source->source_type, citationKey: $source->citation_key, title: $source->title,
                    url: $source->url, domain: $source->domain, siteName: $source->site_name, snippet: $source->snippet,
                    summary: $source->summary, contentExcerpt: $source->content_excerpt, publishedAt: $source->published_at,
                    rank: $source->rank, rankScore: $source->rank_score, authorityLevel: $source->authority_level,
                    metadata: is_array($source->metadata_json) ? $source->metadata_json : [],
                ))->values()->all();
                try {
                    $this->visibility->runDeepSeekAnalysis(SystemAiIdentity::forVisibilityCollection(), $model, (string) $payload['query'], '识别搜索结果提及的全部竞品，输出严格 JSON：{"competitors":[{"name":"品牌","aliases":[],"confidence":0.8,"evidence":[{"url":"逐字复制输入信源URL","reason":"证据"}]}]}。无可靠信源URL时evidence为空数组。', $sources, options: ['project_id' => $options['project_id']], topic: $topic);
                } catch (\Throwable) {
                    // Search results remain available even if optional analysis is unavailable.
                }
            }
        }

        return redirect()->route('admin.analytics.ai-visibility', ['ai_run' => $run->id])->with('message', '搜索完成');
    }

    public function saveBrand(Request $request, Project $project, ProjectContextResolver $resolver): RedirectResponse
    {
        abort_unless($resolver->canManageProject($request->user('admin'), $project), 403);
        $data = $request->validate([
            'type' => 'required|in:个人,企业,品牌,产品,机构',
            'name' => 'required|string|max:100',
            'aliases' => 'nullable|string|max:3000',
            'domains' => 'nullable|string|max:3000',
        ]);
        $list = static fn (string $key) => collect(preg_split('/[\r\n,，、]+/u', $data[$key] ?? ''))->map(fn ($value) => trim($value))->reject(fn ($value) => $value === '')->unique(fn ($value) => mb_strtolower($value));
        $brand = [
            'type' => $data['type'],
            'name' => trim($data['name']),
            'aliases' => $list('aliases')->reject(fn ($value) => mb_strtolower($value) === mb_strtolower($data['name']))->values()->all(),
            'domains' => $list('domains')->map(fn ($value) => strtolower($value))->values()->all(),
        ];
        validator($brand, [
            'aliases' => 'array|max:50', 'aliases.*' => 'string|max:100',
            'domains' => 'array|max:50', 'domains.*' => ['max:253', 'regex:/^[a-z0-9.-]+\.[a-z]{2,63}$/D', function ($attribute, $value, $fail) {
                if (! filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                    $fail('请输入有效域名');
                }
            }],
        ])->validate();
        $project->visibility_brand = $brand;
        $project->save();

        return back()->with('message', '已更新监测对象，历史数据按最新设置计算');
    }

    public function assignProject(Request $request, ProjectContextResolver $resolver): RedirectResponse
    {
        $data = $request->validate(['target' => 'required|integer', 'runs' => 'required|array|min:1|max:100', 'runs.*' => 'required|integer|distinct', 'confirmed' => 'accepted']);
        $admin = $request->user('admin');
        abort_if($admin->usesAssignedProjectScope(), 403);
        DB::transaction(function () use ($data, $admin, $resolver) {
            $target = Project::query()->active()->lockForUpdate()->findOrFail($data['target']);
            abort_unless($resolver->canManageProject($admin, $target), 403);
            $runs = AiVisibilityRun::query()->whereKey($data['runs'])->whereNull('project_id')
                ->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)
                ->whereIn('status', [AiVisibilityRun::STATUS_COMPLETED, AiVisibilityRun::STATUS_FAILED])
                ->orderBy('id')->lockForUpdate()->get();
            if ($runs->count() !== count($data['runs'])) {
                throw ValidationException::withMessages(['runs' => '记录状态已变化，本批未分配，请刷新后重选。']);
            }
            $topics = AiVisibilityTopic::where('project_id', $target->id)->pluck('id');
            foreach ($runs as $run) {
                $run->project_id = $target->id;
                if (! $topics->contains($run->ai_visibility_topic_id)) {
                    $run->ai_visibility_topic_id = null;
                }
                $run->save();
            }
        });

        return back()->with('message', '已分配 '.count($data['runs']).' 条采集记录');
    }

    public function assignTopic(Request $request): RedirectResponse
    {
        $payload = $request->validate([
            'run_id' => ['required', 'integer', 'exists:ai_visibility_runs,id'],
            'topic_id' => ['required', 'integer', 'exists:ai_visibility_topics,id'],
        ]);
        $run = DB::transaction(function () use ($payload) {
            $run = AiVisibilityRun::query()->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)->lockForUpdate()->findOrFail($payload['run_id']);
            abort_unless(AiVisibilityTopic::where('project_id', $run->project_id)->whereKey($payload['topic_id'])->exists(), 422);
            $run->update(['ai_visibility_topic_id' => $payload['topic_id']]);
            if ($run->keyword_hash !== null && $run->keyword_hash !== AiVisibilityKeywordNormalizer::hash('')) {
                $values = ['ai_visibility_topic_id' => $payload['topic_id'], 'keyword' => $run->keyword];
                $mapping = AiVisibilityTopicKeyword::firstOrCreate(['keyword_hash' => $run->keyword_hash], $values);
                if (! $mapping->wasRecentlyCreated) {
                    AiVisibilityTopicKeyword::where('keyword_hash', $run->keyword_hash)
                        ->whereHas('topic', fn ($topic) => $topic->where('project_id', $run->project_id))->update($values);
                }
            }

            return $run;
        });

        return redirect()->route('admin.analytics.ai-visibility', ['ai_run' => $run->id])->with('message', '已归类');
    }

    private function selectedRun(int $id, ProjectScope $projectScope, ProjectScopedQueryService $scopedQuery): ?AiVisibilityRun
    {
        if ($id <= 0) {
            return null;
        }

        $query = AiVisibilityRun::query()
            ->with(['sources' => fn ($query) => $query->orderByRaw('COALESCE(rank, 999999) asc')->orderBy('id')])
            ->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)
            ->whereKey($id);
        $scopedQuery->applyAiVisibilityScope($query, $projectScope, 'ai_visibility_runs');

        return $query->first();
    }

    public function __invoke(Request $request): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $projectScope = app(ProjectContextResolver::class)->resolveScope($admin, $request);
        $scopedQuery = app(ProjectScopedQueryService::class);
        $filter = AiVisibilityAnalyticsFilter::fromRequest($request->query(), $projectScope);

        $keywordsQuery = AiVisibilityRun::query()
            ->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)
            ->whereNotNull('keyword')
            ->where('keyword', '!=', '');
        $scopedQuery->applyAiVisibilityScope($keywordsQuery, $projectScope, 'ai_visibility_runs');

        $topicsQuery = AiVisibilityTopic::query()->orderBy('name');
        $scopedQuery->applyAiVisibilityScope($topicsQuery, $projectScope, 'ai_visibility_topics');

        $competitorsQuery = AiVisibilityCompetitor::query()->select('id', 'project_id', 'name', 'aliases', 'is_active', 'source');
        $scopedQuery->applyAiVisibilityScope($competitorsQuery, $projectScope, 'ai_visibility_competitors');

        $selectedRun = $this->selectedRun((int) $request->query('ai_run', 0), $projectScope, $scopedQuery);
        $historyMethod = $request->query('ai_search_method');
        $configuredSearchMethod = $admin->isSuperAdmin() ? $this->configuration->configuredArkSearchMethod() : null;
        $history = AiVisibilityRun::query()
            ->select(['id', 'project_id', 'keyword', 'provider_type', 'model_id', 'search_method', 'status', 'created_at'])
            ->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)
            ->whereBetween('created_at', [$filter->start(), $filter->end()])
            ->when($filter->keyword !== '', fn ($query) => $query->where('keyword', $filter->keyword))
            ->when($filter->provider !== 'all', fn ($query) => $query->where('provider_type', $filter->provider))
            ->when($filter->topicId > 0, fn ($query) => $query->where('ai_visibility_topic_id', $filter->topicId));
        $scopedQuery->applyAiVisibilityScope($history, $projectScope, 'ai_visibility_runs');
        $this->filterBySearchMethod($history, $historyMethod);

        $analysis = null;
        if ($selectedRun instanceof AiVisibilityRun) {
            $analysisQuery = AiVisibilityRun::query()
                ->where('parent_run_id', $selectedRun->id)
                ->where('provider_type', AiVisibilityRun::PROVIDER_COMPETITOR_DETECTION);
            $scopedQuery->applyAiVisibilityScope($analysisQuery, $projectScope, 'ai_visibility_runs');
            $analysis = $analysisQuery->latest('id')->first();
        }

        return view('admin.analytics.ai-visibility', [
            'pageTitle' => __('admin.analytics.pages.ai_visibility.title'),
            'activeMenu' => 'analytics',
            'analyticsPage' => 'ai-visibility',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'filters' => $filter,
            'filterOptions' => [
                'keywords' => Schema::hasTable('ai_visibility_runs')
                    ? $keywordsQuery->distinct()->orderBy('keyword')->limit(1000)->pluck('keyword')
                    : collect(),
                'visibilityTopics' => Schema::hasTable('ai_visibility_topics') ? $topicsQuery->get(['id', 'name']) : collect(),
                'providers' => [
                    AiVisibilityRun::PROVIDER_DOUBAO_ARK_RESPONSES,
                    AiVisibilityRun::PROVIDER_DOUBAO_SEARCH_CUSTOM,
                    AiVisibilityRun::PROVIDER_DEEPSEEK_ANALYSIS,
                ],
            ],
            'selectedRun' => $selectedRun,
            'brandProject' => $projectScope->selectedProject,
            'canEditBrand' => $projectScope->selectedProject && app(ProjectContextResolver::class)->canManageProject($admin, $projectScope->selectedProject),
            'assignmentTargets' => $admin->usesAssignedProjectScope() || $projectScope->selectedProject ? collect() : $projectScope->availableProjects->filter(fn ($project) => app(ProjectContextResolver::class)->canManageProject($admin, $project)),
            'evidence' => $selectedRun ? app(AiVisibilityAnalyticsService::class)->evidence($selectedRun) : null,
            'monitorHistory' => $history->latest('id')->simplePaginate(10, pageName: 'history_page')
                ->withQueryString()->fragment('ai-monitor-history'),
            'monitorAnalysis' => $analysis,
            'monitorHistoryMethod' => $historyMethod,
            'monitorModel' => $admin->isSuperAdmin()
                ? app(AiVisibilityCollectionService::class)->arkForCollection(SystemAiIdentity::forVisibilityCollection())
                : null,
            'monitorSearchMethod' => $configuredSearchMethod ?? AiVisibilityConfigurationResolver::ARK_WEB_SEARCH,
            'aiVisibilityOverview' => $this->analytics->overview($filter),
            'keywordLibraries' => $admin->isClient() ? collect() : $this->keywordLibraries($projectScope, $scopedQuery, $configuredSearchMethod),
            'competitorReport' => Schema::hasTable('ai_visibility_competitors')
                ? $this->competitorReport->stats(30, $projectScope)
                : null,
            'competitors' => Schema::hasTable('ai_visibility_competitors')
                ? $competitorsQuery->lazyById(200)->collect()
                : collect(),
            'topCitedUrls' => Schema::hasTable('ai_visibility_sources') && ! $projectScope->isEmpty
                ? $this->topCitedUrls(30, 10, $projectScope, $scopedQuery)
                : collect(),
        ]);
    }

    /**
     * 从关键词库勾选关键词，派发后台队列批量采集。
     */
    public function collect(Request $request, AiVisibilityCollectionService $collection): RedirectResponse
    {
        $data = $request->validate([
            'keyword_ids' => ['required_without:retry_run_id', 'prohibits:retry_run_id', 'array', 'min:1', 'max:50'],
            'keyword_ids.*' => ['integer'],
            'retry_run_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $scope = app(ProjectContextResolver::class)->resolveScope($request->user('admin'), $request);
        $retry = null;
        if (isset($data['retry_run_id'])) {
            $retry = $this->selectedRun(
                (int) $data['retry_run_id'], $scope, app(ProjectScopedQueryService::class),
            );
            abort_unless($retry?->status === AiVisibilityRun::STATUS_FAILED
                && $retry->provider_type === AiVisibilityRun::PROVIDER_DOUBAO_ARK_RESPONSES, 404);
        }
        $keywords = collect(Arr::wrap($data['keyword_ids'] ?? []))
            ->map(static fn ($id): string => trim((string) $id))
            ->filter(static fn (string $id): bool => preg_match('/^\d+$/', $id) === 1)
            ->values();

        $keywords = Keyword::query()
            ->whereIn('id', $keywords)
            ->pluck('keyword')
            ->map(static fn ($keyword): string => trim((string) $keyword))
            ->filter(static fn (string $keyword): bool => $keyword !== '' && mb_strlen($keyword) <= 100)
            ->unique()
            ->values();

        if ($retry !== null) {
            $keywords = collect([$retry->keyword]);
        }
        if ($keywords->isEmpty()) {
            return back()->withErrors(__('admin.analytics.ai_visibility.collect.empty'));
        }

        $projectId = $retry !== null ? $retry->project_id : $scope->selectedProject?->id;
        $identity = SystemAiIdentity::forVisibilityCollection();
        $model = $retry === null
            ? $collection->arkForCollection($identity)
            : $this->configuration->arkModel($identity);
        $method = $retry === null
            ? $this->configuration->configuredArkSearchMethod()
            : ($retry->search_method ?? AiVisibilityConfigurationResolver::ARK_WEB_SEARCH);
        if ($method !== null && $model === null) {
            throw ValidationException::withMessages(['keyword_ids' => __('ai_monitor.errors.ai_model_unavailable')]);
        }

        $queued = $keywords->filter(fn (string $keyword): bool => $collection->queue(
            $identity, $keyword, $projectId, $model, $method ?? AiVisibilityConfigurationResolver::ARK_WEB_SEARCH,
        ))->count();

        return back()->with('message', $queued > 0
            ? __('admin.analytics.ai_visibility.collect.queued', ['count' => $queued])
            : __('ai_monitor.already_queued'));
    }

    public function storeCompetitor(Request $request): RedirectResponse
    {
        $scope = app(ProjectContextResolver::class)->resolveScope($request->user('admin'), $request);
        abort_unless($scope->isUnrestrictedAll || $scope->selectedProject, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'aliases' => ['nullable', 'string', 'max:500'],
        ]);

        $aliases = collect((array) preg_split('/[,，;；\n]+/u', (string) ($data['aliases'] ?? '')))
            ->map(static fn ($alias): string => trim((string) $alias))
            ->filter(static fn (string $alias): bool => $alias !== '')
            ->unique()
            ->values()
            ->all();

        AiVisibilityCompetitor::query()->updateOrCreate(
            ['project_id' => $scope->selectedProjectId(), 'name' => Str::limit(trim($data['name']), 120, '')],
            ['aliases' => $aliases, 'is_active' => true, 'source' => 'manual'],
        );

        return back()->with('message', __('admin.analytics.ai_visibility.competitors.saved'));
    }

    public function destroyCompetitor(Request $request, int $competitor): RedirectResponse
    {
        $scope = app(ProjectContextResolver::class)->resolveScope($request->user('admin'), $request);
        $query = AiVisibilityCompetitor::query()->whereKey($competitor);
        app(ProjectScopedQueryService::class)->applyAiVisibilityScope($query, $scope, 'ai_visibility_competitors');
        abort_unless($query->delete() > 0, 404);

        return back()->with('message', __('admin.analytics.ai_visibility.competitors.deleted'));
    }

    /**
     * 派发后台队列,用 AI 从最近的采样回答中自动识别竞品品牌。
     */
    public function detectCompetitors(Request $request, AiVisibilityCompetitorDetectionService $detection): RedirectResponse
    {
        $scope = app(ProjectContextResolver::class)->resolveScope($request->user('admin'), $request);
        foreach ($detection->pendingRunIds(12, $scope) as $runId) {
            DetectAiVisibilityCompetitorsJob::dispatch($runId);
        }

        return back()->with('message', __('admin.analytics.ai_visibility.competitors.detect_queued'));
    }

    /**
     * 近 N 天被 AI 回答引用最多的具体网址(可点击跳转)。
     *
     * @return Collection<int, array{url: string, title: string, domain: string, citations: int}>
     */
    private function topCitedUrls(int $days, int $limit, ProjectScope $projectScope, ProjectScopedQueryService $scopedQuery): Collection
    {
        return AiVisibilitySource::query()
            ->whereHas('run', static function ($query) use ($days, $projectScope, $scopedQuery): void {
                $query->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)
                    ->where('status', 'completed')
                    ->where('completed_at', '>=', now()->subDays($days));
                $scopedQuery->applyAiVisibilityScope($query, $projectScope, 'ai_visibility_runs');
            })
            ->where(static fn ($query) => $query->where('url', 'like', 'https://%')->orWhere('url', 'like', 'http://%'))
            ->selectRaw('url, MIN(title) as title, COUNT(*) as citations')
            ->groupBy('url')->orderByDesc('citations')->orderBy('url')->limit($limit)
            ->get()->filter(static fn ($source): bool => filter_var($source->url, FILTER_VALIDATE_URL) !== false
                && in_array(strtolower((string) parse_url($source->url, PHP_URL_SCHEME)), ['http', 'https'], true))
            ->map(static fn ($source): array => [
                'url' => (string) $source->url,
                'title' => (string) ($source->title ?: $source->url),
                'domain' => (string) parse_url($source->url, PHP_URL_HOST),
                'citations' => (int) $source->citations,
            ])->values();
    }

    /**
     * @return Collection<int, array{id: int, name: string, keywords: list<array{id: int, keyword: string, recently_sampled: bool}>}>
     */
    private function keywordLibraries(ProjectScope $scope, ProjectScopedQueryService $scopedQuery, ?string $method): Collection
    {
        if (! Schema::hasTable('keyword_libraries') || ! Schema::hasTable('keywords')) {
            return collect();
        }

        $keywords = Keyword::query()->where('keyword', '!=', '')->orderBy('id')->limit(1000)
            ->get(['id', 'library_id', 'keyword'])->groupBy('library_id');
        $sampled = $this->recentlySampledKeywords($scope, $scopedQuery, $method);

        return KeywordLibrary::query()->whereIn('id', $keywords->keys())->orderBy('id')
            ->get(['id', 'name'])
            ->map(static fn (KeywordLibrary $library): array => [
                'id' => $library->id,
                'name' => $library->name,
                'keywords' => $keywords->get($library->id, collect())
                    ->map(static fn (Keyword $keyword): array => [
                        'id' => $keyword->id,
                        'keyword' => (string) $keyword->keyword,
                        'recently_sampled' => isset($sampled[AiVisibilityKeywordNormalizer::normalize((string) $keyword->keyword)]),
                    ])
                    ->values()->all(),
            ])->values();
    }

    /**
     * 最近 7 天已成功采样的关键词，供面板提示及批量选择时跳过。
     *
     * 关键词按与专题归类一致的归一化规则比较，因此大小写、空白和全角差异
     * 共用近期成功标记；用户仍可手动勾选重采。
     *
     * @return array<string, true>
     */
    private function recentlySampledKeywords(ProjectScope $scope, ProjectScopedQueryService $scopedQuery, ?string $method): array
    {
        if (! Schema::hasTable('ai_visibility_runs')) {
            return [];
        }

        $since = now()->subDays(7);
        $query = AiVisibilityRun::query()
            ->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)
            ->whereNotNull('keyword')
            ->where('keyword', '!=', '')
            ->where('status', AiVisibilityRun::STATUS_COMPLETED)
            ->where('completed_at', '>=', $since);
        $scopedQuery->applyAiVisibilityScope($query, $scope, 'ai_visibility_runs');
        $this->filterBySearchMethod($query, $method);
        $runs = $query->distinct()->pluck('keyword');

        $sampled = [];
        foreach ($runs as $keyword) {
            $key = AiVisibilityKeywordNormalizer::normalize((string) $keyword);
            if ($key !== '') {
                $sampled[$key] = true;
            }
        }

        return $sampled;
    }

    private function filterBySearchMethod(Builder $query, mixed $method): void
    {
        if ($method === AiVisibilityConfigurationResolver::ARK_AI_SEARCH) {
            $query->where('search_method', $method);
        } elseif ($method === AiVisibilityConfigurationResolver::ARK_WEB_SEARCH) {
            $query->where('provider_type', AiVisibilityRun::PROVIDER_DOUBAO_ARK_RESPONSES)
                ->where(fn (Builder $ark) => $ark->whereNull('search_method')->orWhere('search_method', $method));
        }
    }
}

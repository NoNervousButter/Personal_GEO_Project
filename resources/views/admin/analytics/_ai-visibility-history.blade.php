<section id="ai-monitor-history" class="mt-6 scroll-mt-6 rounded-lg border border-gray-200 bg-white p-5 shadow-sm">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-lg font-semibold text-gray-950">{{ __('ai_monitor.history') }}</h2>
        <form method="GET" action="{{ route('admin.analytics.ai-visibility') }}#ai-monitor-history" class="flex items-center gap-2">
            @foreach ($filters->toArray() as $field => $value)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endforeach
            @if (is_string(request()->query('project_id')))
                <input type="hidden" name="project_id" value="{{ request()->query('project_id') }}">
            @endif
            <label for="ai-monitor-method" class="sr-only">{{ __('ai_monitor.search_method') }}</label>
            <select id="ai-monitor-method" name="ai_search_method" class="rounded-md border-gray-300 text-sm">
                <option value="">{{ __('ai_monitor.all_methods') }}</option>
                @foreach (['web_search', 'ai_search'] as $method)
                    <option value="{{ $method }}" @selected($monitorHistoryMethod === $method)>{{ __('ai_monitor.methods.'.$method) }}</option>
                @endforeach
            </select>
            <button class="rounded-md border border-gray-200 px-3 py-2 text-sm">{{ __('ai_monitor.filter') }}</button>
        </form>
    </div>
    @if ($selectedRun)
        <article id="ai-monitor-answer" class="my-4 space-y-4 rounded-lg border border-violet-200 bg-violet-50/30 p-4" data-monitor-answer>
            <div>
                <h3 class="text-base font-semibold">{{ $selectedRun->keyword }}</h3>
                <p class="text-xs text-gray-600">{{ $selectedRun->model_id }} · {{ __('ai_monitor.status.'.$selectedRun->status) }}
                    @if ($selectedRun->provider_type === \App\Models\AiVisibilityRun::PROVIDER_DOUBAO_ARK_RESPONSES)
                        · {{ __('ai_monitor.methods.'.($selectedRun->search_method ?: 'web_search')) }}
                    @endif
                </p>
            </div>
            <h4 class="font-semibold">{{ __('ai_monitor.answer') }}</h4>
            @if ($evidence)
                <p class="mb-2 text-sm text-violet-700">正文命中 · {{ implode('、',$evidence['names']) ?: '无' }}</p>
                @foreach ($evidence['sources'] as $hit)
                    <p class="text-sm text-violet-700">信源第 {{ $hit['rank'] }} 位 · {{ implode('、',array_merge($hit['matched_names'],$hit['matched_domains'])) }} {{ $hit['rank'] > 3 ? '（前三之外，不计入）' : '' }}</p>
                @endforeach
            @endif
            <div class="whitespace-pre-wrap break-words text-sm text-gray-800">{{ $selectedRun->answer_text ? ($evidence['answer'] ?? $selectedRun->answer_text) : __('ai_monitor.no_answer') }}</div>
            @if ($selectedRun->error_message)
                @php($errorLabel = 'ai_monitor.errors.'.$selectedRun->error_message)
                <p class="text-sm text-red-800">{{ \Illuminate\Support\Facades\Lang::has($errorLabel) ? __($errorLabel) : __('ai_monitor.errors.ai_provider_request_failed') }}</p>
            @endif
            @if ($selectedRun->status === \App\Models\AiVisibilityRun::STATUS_FAILED
                && $selectedRun->provider_type === \App\Models\AiVisibilityRun::PROVIDER_DOUBAO_ARK_RESPONSES
                && auth('admin')->user()?->isSuperAdmin())
                <form method="POST" action="{{ route('admin.analytics.ai-visibility.collect', request()->only('project_id')) }}">
                    @csrf
                    <input type="hidden" name="retry_run_id" value="{{ $selectedRun->id }}">
                    <button class="rounded-md border border-violet-200 px-3 py-2 text-sm font-medium text-violet-700">{{ __('ai_monitor.retry') }}</button>
                </form>
            @endif
            <details class="rounded-md border border-gray-200 bg-white p-3">
                <summary class="gf-disclosure cursor-pointer font-semibold">{{ __('ai_monitor.sources') }} ({{ $selectedRun->sources->count() }})</summary>
                <ul class="mt-3 space-y-2 text-sm">
                    @forelse ($selectedRun->sources as $source)
                        <li>
                            @if (filter_var($source->url, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($source->url, PHP_URL_SCHEME)), ['http', 'https'], true))
                                <a href="{{ $source->url }}" target="_blank" rel="noopener noreferrer" class="text-violet-700 underline">{{ $source->title ?: $source->url }}</a>
                            @else
                                {{ $source->title }}
                            @endif
                            <small class="text-gray-600">{{ __('ai_monitor.source_kind.'.($source->source_type === 'native_annotation' ? 'citation' : 'retrieved')) }}</small>
                        </li>
                    @empty
                        <li>{{ __('ai_monitor.no_sources') }}</li>
                    @endforelse
                </ul>
            </details>
            <details class="rounded-md border border-gray-200 bg-white p-3">
                <summary class="gf-disclosure cursor-pointer font-semibold">{{ __('ai_monitor.analysis') }}</summary>
                <div class="mt-3 whitespace-pre-wrap break-words text-sm">{{ $monitorAnalysis?->answer_text ?: ($monitorAnalysis ? __('ai_monitor.status.'.$monitorAnalysis->status) : __('ai_monitor.no_analysis')) }}</div>
            </details>
        </article>
    @endif
    <div class="mt-3 overflow-x-auto">
        @if ($assignmentTargets->isNotEmpty())
            <form id="assign-history" class="mb-3 flex flex-wrap items-center gap-3 text-sm" method="post" action="{{ route('admin.analytics.ai-visibility.assign-project') }}"
                onsubmit="const n=document.querySelectorAll('[form=assign-history]:checked').length; if(!n){alert('请先勾选未归属记录');return false} if(!confirm('确认将 '+n+' 条未归属记录分配给「'+this.elements.target.selectedOptions[0].text+'」？'))return false;this.elements.confirmed.value='1'">
                @csrf
                <input type="hidden" name="confirmed">
                <select required name="target" aria-label="目标项目" class="max-w-full rounded-lg border-gray-300">
                    <option value="">选择目标项目</option>
                    @foreach ($assignmentTargets as $target)
                        <option value="{{ $target->id }}">{{ $target->name }}</option>
                    @endforeach
                </select>
                <button class="font-semibold text-violet-700">分配勾选的未归属记录</button>
            </form>
        @endif
        <table class="w-full text-left text-sm">
            <thead class="text-gray-600"><tr><th scope="col" class="py-2 pe-4">Prompt</th><th scope="col" class="pe-4">{{ __('ai_monitor.model') }}</th><th scope="col" class="pe-4">{{ __('ai_monitor.capture_status') }}</th><th scope="col">{{ __('ai_monitor.time') }}</th></tr></thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($monitorHistory as $record)
                    <tr>
                        <td class="py-2 pe-4">
                            @if ($record->project_id === null)
                                @if ($assignmentTargets->isNotEmpty() && in_array($record->status,['completed','failed'],true))
                                    <input type="checkbox" form="assign-history" name="runs[]" value="{{ $record->id }}" aria-label="选择记录 {{ $record->id }}">
                                @endif
                                <small class="text-amber-700">未归属</small>
                            @endif
                            <a class="font-medium text-violet-700 underline" href="{{ request()->fullUrlWithQuery(['ai_run' => $record->id]) }}#ai-monitor-answer">{{ $record->keyword }}</a></td>
                        <td class="pe-4">
                            {{ $record->model_id ?: __('admin.analytics.ai_visibility.providers.'.$record->provider_type) }}
                            @if ($record->provider_type === \App\Models\AiVisibilityRun::PROVIDER_DOUBAO_ARK_RESPONSES)
                                <small class="block text-gray-600">{{ __('ai_monitor.methods.'.($record->search_method ?: 'web_search')) }}</small>
                            @endif
                        </td>
                        <td class="pe-4">{{ __('ai_monitor.status.'.$record->status) }}</td>
                        <td>{{ $record->created_at?->format('Y-m-d H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-3 text-gray-600">{{ __('ai_monitor.empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-3">{{ $monitorHistory->links() }}</div>
</section>

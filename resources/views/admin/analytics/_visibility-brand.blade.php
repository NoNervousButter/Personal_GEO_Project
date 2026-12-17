@if ($brandProject)
    @php($brand = $brandProject->visibility_brand)
    <section class="mb-5 flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 bg-white px-5 py-3 text-sm">
        <span class="text-gray-500">监测对象</span>
        <strong class="min-w-0 break-words">{{ $brand['name'] ?? '未配置' }}</strong>
        <span class="flex-1 text-gray-600">{{ $brand ? $brand['type'].' · '.count($brand['aliases']).' 个别名 · '.count($brand['domains']).' 个域名' : '配置后显示品牌可见度、Top 1 和 Top 3' }}</span>
        @if ($canEditBrand)
            <button type="button" class="font-semibold text-violet-700" onclick="document.getElementById('visibility-brand').showModal()">{{ $brand ? '编辑监测对象' : '配置监测对象' }}</button>
            <dialog id="visibility-brand" aria-labelledby="brand-heading" style="margin:0 0 0 auto;width:min(100%,28rem);max-width:100%;height:100dvh;max-height:100dvh" class="bg-white shadow-xl backdrop:bg-black/30">
                <form class="grid gap-5 p-6" method="post" action="{{ route('admin.analytics.ai-visibility.brand', $brandProject) }}">
                    @csrf
                    <h2 id="brand-heading" class="text-lg font-semibold">{{ $brandProject->name }} · 监测对象</h2>
                    <label>类型
                        <select name="type" class="mt-1 block w-full rounded-lg border-gray-300">
                            @foreach (['机构','个人','企业','品牌','产品'] as $type)
                                <option @selected(old('type',$brand['type'] ?? '') === $type)>{{ $type }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>主名称<input required maxlength="100" class="mt-1 block w-full rounded-lg border-gray-300" name="name" value="{{ old('name',$brand['name'] ?? '') }}"></label>
                    @foreach (['aliases'=>'品牌别名（可含关联人名）','domains'=>'自有域名（如 piano.example）'] as $field=>$label)
                        <label>{{ $label }}
                            <textarea rows="4" class="mt-1 block w-full rounded-lg border-gray-300" name="{{ $field }}" placeholder="每行一个">{{ old($field,implode("\n",$brand[$field] ?? [])) }}</textarea>
                        </label>
                    @endforeach
                    <p class="text-gray-600">保存后历史指标将按最新规则重算。文本匹配无法排除同名，结果不适合作为固定月报。</p>
                    <div class="flex justify-end gap-4">
                        <button type="button" onclick="this.form.reset();this.closest('dialog').close()">取消</button>
                        <button class="rounded-lg bg-violet-600 px-4 py-2 text-white">保存</button>
                    </div>
                </form>
            </dialog>
            <script>
                document.getElementById('visibility-brand').addEventListener('close', function () { this.querySelector('form').reset() })
            </script>
        @endif
    </section>
@else
    <p class="mb-5 text-sm text-gray-600">选择单个项目可查看监测对象和项目品牌指标。</p>
@endif

@if(auth()->user()->isITAdmin())
    <div class="flex flex-wrap items-center gap-2">
        <form action="{{ url()->current() }}" method="GET" class="flex items-center gap-1.5">
            @foreach(['search', 'manager_id', 'from_date', 'to_date'] as $param)
                @if(request()->filled($param))
                    <input type="hidden" name="{{ $param }}" value="{{ request($param) }}">
                @endif
            @endforeach
            <label for="invoiceSortSelect" class="text-xs font-semibold text-gray-500 uppercase tracking-wide whitespace-nowrap">
                <i class="fas fa-sort mr-1 text-brand-blue"></i>Sort:
            </label>
            <select id="invoiceSortSelect" name="sort" onchange="this.form.submit()"
                class="border border-gray-300 rounded-md shadow-sm bg-white text-gray-700 text-xs font-medium h-9 px-2.5 focus:ring-brand-blue focus:border-brand-blue cursor-pointer">
                @foreach($sortOptions as $key => $label)
                    <option value="{{ $key }}" {{ $activeSort === $key ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </form>

        <form action="{{ route('invoices.sortOrder') }}" method="POST" class="inline">
            @csrf
            <input type="hidden" name="sort_order" value="{{ $activeSort }}">
            @if($activeSort !== $savedSort)
                <button type="submit"
                    class="px-2.5 py-1.5 bg-indigo-50 text-indigo-700 border border-indigo-200 rounded-md hover:bg-indigo-100 text-xs font-semibold transition-colors h-9 inline-flex items-center cursor-pointer"
                    title="Save current sort order as the default order for the invoice list">
                    <i class="fas fa-save mr-1.5"></i>Save Default
                </button>
            @else
                <span class="px-2.5 py-1.5 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-md text-xs font-semibold h-9 inline-flex items-center"
                    title="Currently saved default sort order for the invoice list">
                    <i class="fas fa-check-circle mr-1.5"></i>Default
                </span>
            @endif
        </form>
    </div>
@endif

@extends('layouts.app')

@section('header', 'Invoices')

@section('content')
    <div class="bg-white rounded-lg shadow-md overflow-hidden" x-data="{ 
        showAttachments: false,
        activeAttachments: [],
        activeRef: '',
        openAttachments(attachments, ref) {
            this.activeAttachments = attachments;
            this.activeRef = ref;
            this.showAttachments = true;
        }
    }">
        <div class="px-6 py-4 border-b border-gray-200 flex flex-wrap justify-between items-center gap-3">
            <h3 class="text-lg font-semibold text-gray-700">Proforma Invoices</h3>
            @include('invoices.partials.it-admin-sort-control')
        </div>

        <!-- TABS -->
        <div class="bg-gray-50 px-6 py-2 border-b border-gray-200 flex space-x-4">
            <a href="{{ route('invoices.ready') }}"
                class="px-3 py-1 rounded-md {{ request()->routeIs('invoices.ready') ? 'bg-green-100 text-green-700 font-semibold' : 'text-gray-600 hover:bg-gray-200' }}">Ready
                to Invoice</a>
            <a href="{{ route('invoices.index') }}"
                class="px-3 py-1 rounded-md {{ request()->routeIs('invoices.index') ? 'bg-blue-100 text-blue-700 font-semibold' : 'text-gray-600 hover:bg-gray-200' }}">Invoices</a>
            @if(auth()->user()->hasRole('Super Admin'))
                <a href="{{ route('invoices.proforma') }}"
                    class="px-3 py-1 rounded-md {{ request()->routeIs('invoices.proforma') ? 'bg-purple-100 text-purple-700 font-semibold' : 'text-gray-600 hover:bg-gray-200' }}">Proforma
                    Invoices</a>
            @endif
            <a href="{{ route('invoices.invoiced') }}"
                class="px-3 py-1 rounded-md {{ request()->routeIs('invoices.invoiced') ? 'bg-indigo-100 text-indigo-700 font-semibold' : 'text-gray-600 hover:bg-gray-200' }}">Invoiced
                Estimates</a>
            <a href="{{ route('invoices.rejected') }}"
                class="px-3 py-1 rounded-md {{ request()->routeIs('invoices.rejected') ? 'bg-red-100 text-red-700 font-semibold' : 'text-gray-600 hover:bg-gray-200' }}">Rejected
                Invoices</a>
        </div>

        <!-- Search and Filters -->
        <div class="px-6 py-4 bg-gray-50 border-b border-gray-200">
            <form action="{{ url()->current() }}" method="GET" class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
                @if(auth()->user()->isITAdmin() && request()->filled('sort'))
                    <input type="hidden" name="sort" value="{{ $activeSort }}">
                @endif
                <div>
                    <label for="search" class="block text-xs font-medium text-gray-500 uppercase mb-1">Search</label>
                    <input type="text" name="search" id="search" value="{{ request('search') }}"
                        placeholder="Invoice # or Customer"
                        class="block w-full border-gray-300 rounded-md shadow-sm focus:ring-brand-blue focus:border-brand-blue sm:text-sm h-10 px-3 border">
                </div>
                <div>
                    <label for="from_date" class="block text-xs font-medium text-gray-500 uppercase mb-1">From Date</label>
                    <input type="date" name="from_date" id="from_date" value="{{ request('from_date') }}"
                        class="block w-full border-gray-300 rounded-md shadow-sm focus:ring-brand-blue focus:border-brand-blue sm:text-sm h-10 px-3 border">
                </div>
                <div>
                    <label for="to_date" class="block text-xs font-medium text-gray-500 uppercase mb-1">To Date</label>
                    <input type="date" name="to_date" id="to_date" value="{{ request('to_date') }}"
                        class="block w-full border-gray-300 rounded-md shadow-sm focus:ring-brand-blue focus:border-brand-blue sm:text-sm h-10 px-3 border">
                </div>
                <div class="flex space-x-2">
                    <button type="submit"
                        class="flex-1 px-4 py-2 bg-brand-blue text-white rounded-md hover:bg-brand-purple text-sm font-medium transition-colors h-10">
                        <i class="fas fa-filter mr-2"></i>Filter
                    </button>
                    <a href="{{ url()->current() }}"
                        class="px-4 py-2 bg-white border border-gray-300 text-gray-700 rounded-md hover:bg-gray-50 text-sm font-medium transition-colors h-10 flex items-center">
                        Reset
                    </a>
                </div>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Invoice #
                        </th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Customer
                        </th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Project Heading
                        </th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Due Date
                        </th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Amount
                        </th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status
                        </th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions
                        </th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-200">
                    @forelse($invoices as $invoice)
                        <tr class="hover:bg-purple-50 transition-colors">
                            <td class="px-6 py-4 white-space-nowrap text-sm font-medium text-gray-900">
                                <span class="inline-flex items-center">
                                    <i class="fas fa-file-invoice text-purple-600 mr-2"></i>
                                    {{ $invoice->invoice_number }}
                                </span>
                            </td>
                            <td class="px-6 py-4 white-space-nowrap text-sm text-gray-500">{{ $invoice->customer->name }}</td>
                            <td class="px-6 py-4 white-space-nowrap text-sm text-gray-500">{{ $invoice->heading ?: ($invoice->estimate->heading ?? 'N/A') }}</td>
                            <td class="px-6 py-4 white-space-nowrap text-sm text-gray-500">{{ $invoice->date ?: ($invoice->estimate->date ?? '') }}</td>
                            <td class="px-6 py-4 white-space-nowrap text-sm text-gray-500">{{ $invoice->due_date ?: ($invoice->estimate ? \Carbon\Carbon::parse($invoice->estimate->date)->addMonth()->toDateString() : '') }}</td>
                            <td class="px-6 py-4 white-space-nowrap text-sm text-gray-900 font-bold">
                                {{ $invoice->currency ?: ($invoice->estimate->deal->currency ?? ($invoice->estimate->currency ?? 'LKR')) }} {{ number_format($invoice->total_amount, 2) }}</td>
                            <td class="px-6 py-4 white-space-nowrap">
                                @php
                                    $hasPayments = $invoice->payments && $invoice->payments->isNotEmpty();
                                    $isFullyPaidThroughPartial = $invoice->isFullyPaidThroughPartial();
                                @endphp

                                @if($isFullyPaidThroughPartial)
                                    <span class="text-xs font-semibold rounded-full px-2.5 py-1 inline-flex items-center bg-green-100 text-green-800 shadow-sm">
                                        Paid
                                    </span>
                                @elseif($hasPayments && $invoice->due_amount > 0)
                                    <form action="{{ route('invoices.updateStatus', $invoice) }}" method="POST">
                                        @csrf
                                        <select name="status" onchange="this.form.submit()"
                                            class="text-xs font-semibold rounded-full px-2 py-1 border-none focus:ring-0 cursor-pointer
                                                @if($invoice->status == 'overdue') bg-red-100 text-red-800
                                                @else bg-blue-100 text-blue-800
                                                @endif">
                                            <option value="partial" {{ in_array($invoice->status, ['partial', 'unpaid', 'paid']) ? 'selected' : '' }}>Partial Payment</option>
                                            <option value="overdue" {{ $invoice->status == 'overdue' ? 'selected' : '' }}>Overdue</option>
                                        </select>
                                    </form>
                                @else
                                    <form action="{{ route('invoices.updateStatus', $invoice) }}" method="POST">
                                        @csrf
                                        <select name="status" onchange="this.form.submit()"
                                            class="text-xs font-semibold rounded-full px-2 py-1 border-none focus:ring-0 cursor-pointer
                                                @if($invoice->status == 'unpaid') bg-yellow-100 text-yellow-800
                                                @elseif($invoice->status == 'paid') bg-green-100 text-green-800
                                                @elseif($invoice->status == 'overdue') bg-red-100 text-red-800
                                                @elseif($invoice->status == 'partial') bg-blue-100 text-blue-800
                                                @endif">
                                            <option value="unpaid" {{ $invoice->status == 'unpaid' ? 'selected' : '' }}>Unpaid</option>
                                            <option value="partial" {{ $invoice->status == 'partial' ? 'selected' : '' }}>Partial Payment</option>
                                            <option value="paid" {{ $invoice->status == 'paid' ? 'selected' : '' }}>Paid</option>
                                            <option value="overdue" {{ $invoice->status == 'overdue' ? 'selected' : '' }}>Overdue</option>
                                        </select>
                                    </form>
                                @endif
                            </td>
                            <td class="px-6 py-4 white-space-nowrap text-right text-sm font-medium flex justify-end space-x-2 items-center">
                                @if($invoice->estimate && $invoice->estimate->thirdPartyCosts->count() > 0)
                                    <button @click="openAttachments({{ json_encode($invoice->estimate->thirdPartyCosts) }}, '{{ $invoice->estimate->reference_number }}')"
                                        class="text-brand-purple hover:text-brand-blue relative" title="View Third Party Documents">
                                        <i class="fas fa-paperclip"></i>
                                        @if($invoice->estimate->thirdPartyCosts->count() > 1)
                                            <span class="absolute -top-2 -right-2 bg-red-500 text-white text-[10px] font-bold px-1 rounded-full border border-white">
                                                {{ $invoice->estimate->thirdPartyCosts->count() }}
                                            </span>
                                        @endif
                                    </button>
                                @endif
                                <a href="{{ route('invoices.show', $invoice) }}" target="_blank" class="text-brand-blue hover:text-brand-purple"
                                    title="View">
                                    <i class="fas fa-eye"></i>
                                </a>
                                @if(auth()->user()->hasRole('Super Admin'))
                                    <a href="{{ route('invoices.edit', $invoice) }}" class="text-gray-600 hover:text-brand-blue mx-2" title="Edit">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                @endif
                                @if(auth()->user()->hasRole('Super Admin'))
                                    <form action="{{ route('invoices.duplicate', $invoice) }}" method="POST" class="inline">
                                        @csrf
                                        <button type="submit" class="text-brand-purple hover:text-brand-pink"
                                            title="Duplicate to Estimate">
                                            <i class="fas fa-copy"></i>
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-6 py-8 text-center text-gray-500 text-sm">
                                <i class="fas fa-file-invoice text-4xl text-gray-300 mb-2"></i>
                                <p>No proforma invoices found.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Attachments Modal -->
        <div x-show="showAttachments" 
             class="fixed inset-0 z-50 overflow-y-auto" 
             style="display: none;"
             x-transition:enter="transition ease-out duration-300"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-200"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0">
            <div class="flex items-center justify-center min-h-screen px-4 pt-4 pb-20 text-center sm:block sm:p-0">
                <div class="fixed inset-0 transition-opacity" aria-hidden="true" @click="showAttachments = false">
                    <div class="absolute inset-0 bg-gray-500 opacity-75"></div>
                </div>

                <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>

                <div class="inline-block align-bottom bg-white rounded-xl text-left overflow-hidden shadow-2xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg sm:w-full border border-gray-100">
                    <div class="bg-white px-6 py-4 border-b border-gray-100 flex justify-between items-center">
                        <h3 class="text-lg font-bold text-gray-900 flex items-center">
                            <i class="fas fa-paperclip mr-2 text-brand-purple"></i>
                            Attachments for <span x-text="activeRef" class="ml-1 text-brand-blue"></span>
                        </h3>
                        <button @click="showAttachments = false" class="text-gray-400 hover:text-gray-600 transition-colors">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                    
                    <div class="p-6 max-h-[60vh] overflow-y-auto">
                        <template x-if="activeAttachments.length > 0">
                            <div class="space-y-3">
                                <template x-for="cost in activeAttachments" :key="cost.id">
                                    <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg border border-gray-200 hover:border-brand-purple transition-all group">
                                        <div class="flex items-center space-x-3">
                                            <div class="w-10 h-10 rounded-full bg-brand-purple bg-opacity-10 flex items-center justify-center text-brand-purple">
                                                <i class="fas fa-file-pdf"></i>
                                            </div>
                                            <div>
                                                <p class="text-sm font-bold text-gray-900" x-text="cost.supplier"></p>
                                                <p class="text-[10px] text-gray-500 uppercase tracking-wider" x-text="cost.department || 'General'"></p>
                                            </div>
                                        </div>
                                        <a :href="'{{ asset('uploads') }}/' + cost.file_path" 
                                           target="_blank" 
                                           class="inline-flex items-center px-3 py-1.5 bg-white border border-gray-300 rounded-md text-xs font-semibold text-gray-700 hover:bg-gray-50 hover:text-brand-purple transition-all shadow-sm">
                                            <i class="fas fa-external-link-alt mr-1.5"></i>
                                            VIEW
                                        </a>
                                    </div>
                                </template>
                            </div>
                        </template>
                        <template x-if="activeAttachments.length === 0">
                            <div class="text-center py-8">
                                <i class="fas fa-file-invoice text-gray-200 text-5xl mb-3"></i>
                                <p class="text-gray-500">No attachments found for this estimate.</p>
                            </div>
                        </template>
                    </div>

                    <div class="bg-gray-50 px-6 py-4 border-t border-gray-100 flex justify-end">
                        <button @click="showAttachments = false" 
                                class="px-4 py-2 bg-white border border-gray-300 rounded-lg text-sm font-bold text-gray-700 hover:bg-gray-100 transition-all shadow-sm">
                            Close
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
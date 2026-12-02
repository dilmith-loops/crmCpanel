@extends('layouts.app')

@section('no_sidebar')
@endsection

@push('head')
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<style>
    @media print {
        @page {
            size: A4 portrait;
            margin: 10mm 12mm;
        }
        body {
            background-color: #ffffff !important;
            color: #000000 !important;
        }
        nav, header, aside, .no-print, [class*="nav"], [id*="notification"], .fa-bell {
            display: none !important;
        }
        .print-container {
            box-shadow: none !important;
            border: none !important;
            margin: 0 !important;
            padding: 0 !important;
            width: 100% !important;
            max-width: 100% !important;
        }
    }
    .page-break-avoid,
    .signature-block,
    .notes-block {
        page-break-inside: avoid !important;
        break-inside: avoid !important;
    }
    .proofs-section {
        page-break-before: always !important;
        break-before: page !important;
    }
</style>
@endpush

@php
    $getProofUrl = function($item) {
        if (is_object($item) && !empty($item->id)) {
            return route('petty-cash.proofs.show', $item->id);
        }
        $path = is_string($item) ? $item : ($item->file_path ?? '');
        if (!$path) return '';
        if (str_starts_with($path, 'http')) return $path;
        $clean = preg_replace('#^(public/)?(uploads/)?#i', '', ltrim($path, '/'));
        return url('uploads/' . $clean);
    };

    $checkFileExists = function($path) {
        if (!$path) return false;
        $clean = ltrim($path, '/');
        return file_exists(public_path($clean)) 
            || file_exists(base_path('public/' . $clean)) 
            || file_exists(base_path($clean));
    };
@endphp

@section('header', 'Petty Cash Voucher')

@section('content')
<div class="max-w-4xl mx-auto my-6">
    <!-- Top Action Bar (hidden in PDF output & print) -->
    <div class="no-print mb-4 flex flex-wrap items-center justify-between gap-3 bg-white p-3.5 sm:p-4 rounded-2xl shadow-sm border border-gray-200">
        @if(auth()->check())
            <a href="{{ route('petty-cash.index') }}" class="bg-gray-100 hover:bg-gray-200 text-gray-700 px-4 py-2 rounded-lg text-xs font-semibold transition-colors inline-flex items-center">
                <i class="fas fa-arrow-left mr-2"></i> Back to Petty Cash
            </a>
        @else
            <span class="text-xs font-bold text-gray-600">Reference: <span class="font-mono text-gray-900">{{ $pettyCash->display_reference }}</span></span>
        @endif
        <div class="flex items-center gap-2">
            <button id="downloadPdfBtn" type="button" onclick="generateAndDownloadPDF()" class="bg-gradient-to-r from-brand-pink to-brand-purple text-white px-4 py-2 rounded-lg text-xs font-bold shadow-md hover:opacity-90 transition-all inline-flex items-center cursor-pointer">
                <i class="fas fa-file-pdf mr-1.5"></i> Download PDF
            </button>
        </div>
    </div>

    <!-- Voucher Document Container -->
    <div id="voucher-document" class="bg-white shadow-2xl rounded-2xl border border-gray-200 print-container overflow-hidden p-6 space-y-4 sm:p-8 sm:space-y-5">
        <!-- Top Company & Title Header -->
        <div class="flex flex-col sm:flex-row justify-between items-start pb-6 border-b border-gray-200 gap-4">
            <div>
                <h2 class="text-2xl font-black text-gray-900 tracking-tight uppercase">
                    {{ \App\Models\Setting::get('company_name', 'LOOPS DIGITAL (PVT) LTD') }}
                </h2>
                <p class="text-xs text-gray-500 mt-1">
                    {{ \App\Models\Setting::get('company_address_1', '2B, Sulaiman Terrace') }} {{ \App\Models\Setting::get('company_address_2', 'Colombo 05, Sri Lanka.') }}
                </p>
                <p class="text-xs text-gray-500">
                    Tel: {{ \App\Models\Setting::get('company_phone', '+94 112 081 689') }} | Web: {{ \App\Models\Setting::get('company_web', 'www.loopsintegrated.com') }}
                </p>
            </div>
            <div class="sm:text-right">
                <span class="inline-block px-3.5 py-1 text-xs font-extrabold rounded-full bg-brand-pink/10 text-brand-pink border border-brand-pink/20 uppercase tracking-wide">
                    {{ $pettyCash->isIOU() ? 'IOU PETTY CASH VOUCHER' : 'PETTY CASH VOUCHER' }}
                </span>
                <h1 class="text-xl font-mono font-bold text-gray-800 mt-2">{{ $pettyCash->display_reference }}</h1>
                <div class="mt-1">
                    @if($pettyCash->status === 'approved')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-green-100 text-green-800">STATUS: APPROVED</span>
                    @elseif($pettyCash->status === 'iou_issued')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-yellow-100 text-yellow-800">STATUS: IOU ISSUED (UNSETTLED)</span>
                    @elseif($pettyCash->status === 'settled')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-emerald-100 text-emerald-800">STATUS: SETTLED</span>
                    @elseif($pettyCash->status === 'pending_settlement')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-purple-100 text-purple-800">STATUS: PENDING SETTLEMENT</span>
                    @elseif($pettyCash->status === 'pending_settlement_hod')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-amber-100 text-amber-800 border border-amber-300">STATUS: SETTLEMENT EXCEEDED (PENDING HOD)</span>
                    @elseif($pettyCash->status === 'pending_super_admin')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-blue-100 text-blue-800">STATUS: PENDING FINANCE APPROVAL</span>
                    @elseif($pettyCash->status === 'pending_hod')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-amber-100 text-amber-800">STATUS: PENDING HOD APPROVAL</span>
                    @elseif($pettyCash->status === 'pending_management')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-purple-100 text-purple-800">STATUS: PENDING MANAGEMENT APPROVAL</span>
                    @elseif($pettyCash->status === 'rejected_by_super_admin')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-rose-100 text-rose-800">STATUS: REJECTED BY FINANCE</span>
                    @elseif($pettyCash->status === 'rejected_by_management')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-rose-100 text-rose-800">STATUS: REJECTED BY MANAGEMENT</span>
                    @elseif($pettyCash->status === 'rejected_by_hod')
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-rose-100 text-rose-800">STATUS: REJECTED BY HOD</span>
                    @else
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-gray-100 text-gray-800">STATUS: {{ strtoupper(str_replace('_', ' ', $pettyCash->status)) }}</span>
                    @endif

                    @if($pettyCash->isFromWorkTracker())
                        <span class="px-2.5 py-0.5 text-[11px] font-bold rounded-full bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-1">
                            <i class="fas fa-business-time text-[10px]"></i> WORK TRACKER ALLOWANCE
                        </span>
                    @endif
                </div>
            </div>
        </div>

        @if($pettyCash->isIOU() && $pettyCash->status !== 'settled')
        <div class="p-2.5 bg-amber-50 border border-amber-200 rounded-lg text-[11px] text-amber-900 font-semibold flex items-center gap-2">
            <i class="fas fa-clock text-amber-600 text-xs"></i>
            <span><strong>72-Hour IOU Settlement Policy Notice:</strong> This IOU should be settled with expenditure proofs & receipts within <strong>72 hours of approval</strong>.</span>
        </div>
        @endif

        <!-- Meta Details Grid -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 bg-gray-50/80 p-4 rounded-xl border border-gray-100 text-xs">
            <div>
                <span class="text-gray-500 block">Requested By:</span>
                <strong class="text-gray-900 text-sm font-bold">{{ $pettyCash->user->name ?? '-' }}</strong>
            </div>
            <div>
                <span class="text-gray-500 block">Department:</span>
                <strong class="text-gray-800 text-sm font-semibold">{{ $pettyCash->department ?: '-' }}</strong>
            </div>
            <div>
                <span class="text-gray-500 block">HOD Associated:</span>
                <strong class="text-gray-800 text-sm font-semibold">{{ $pettyCash->hod->name ?? 'Not Assigned' }}</strong>
            </div>
            <div>
                <span class="text-gray-500 block">Job Number:</span>
                <strong class="text-gray-800 text-sm font-mono font-semibold">{{ $pettyCash->job_number ?: '-' }}</strong>
            </div>

            <!-- Dates Row -->
            <div>
                <span class="text-gray-500 block">Request Date:</span>
                <strong class="text-gray-800">{{ $pettyCash->created_at ? $pettyCash->created_at->format('d M Y') : '-' }}</strong>
            </div>
            @if($pettyCash->issued_at || in_array($pettyCash->status, ['approved', 'iou_issued', 'settled']))
            <div>
                <span class="text-gray-500 block">{{ $pettyCash->isIOU() ? 'Handover Date:' : 'Approval Date:' }}</span>
                <strong class="text-brand-purple font-semibold">
                    {{ $pettyCash->issued_at ? $pettyCash->issued_at->format('d M Y') : ($pettyCash->updated_at ? $pettyCash->updated_at->format('d M Y') : '-') }}
                </strong>
            </div>
            @endif
            @if($pettyCash->isIOU())
            <div>
                <span class="text-gray-500 block">IOU Settled Date:</span>
                <strong class="text-emerald-700 font-semibold">
                    {{ $pettyCash->settled_at ? $pettyCash->settled_at->format('d M Y') : ($pettyCash->status === 'pending_settlement' ? 'Pending Approval' : 'Not Settled') }}
                </strong>
            </div>
            @endif
        </div>

        <!-- Line Items Table -->
        <div>
            <h3 class="text-xs font-extrabold text-gray-800 uppercase tracking-wider mb-2 flex items-center">
                <i class="fas fa-list-ul text-brand-pink mr-2"></i> Expenditure Line Items
            </h3>
            <div class="overflow-x-auto border border-gray-200 rounded-xl">
                <table class="w-full text-left text-xs border-collapse">
                    <thead>
                        <tr class="bg-gray-100/80 border-b border-gray-200 text-gray-700 uppercase font-semibold">
                            <th class="py-2.5 px-4">#</th>
                            <th class="py-2.5 px-4">Expense Category</th>
                            <th class="py-2.5 px-4">Description / Notes</th>
                            <th class="py-2.5 px-4 text-right">Amount (LKR)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-gray-800">
                        @forelse($pettyCash->items as $index => $item)
                            <tr>
                                <td class="py-2.5 px-4 text-gray-400 font-mono">{{ $index + 1 }}</td>
                                <td class="py-2.5 px-4 font-bold text-gray-900">{{ $item->category->name ?? ($pettyCash->is_iou ? 'IOU Cash Advance' : 'General') }}</td>
                                <td class="py-2.5 px-4 text-gray-600">
                                    <div>{{ $item->description ?: '-' }}</div>
                                    @if(!empty($item->attendees) && is_array($item->attendees))
                                        <div class="mt-1 flex flex-wrap gap-1 items-center">
                                            <span class="text-[10px] text-blue-700 font-bold flex items-center gap-1">
                                                <i class="fas fa-users text-[9px]"></i> Attendees ({{ count($item->attendees) }}):
                                            </span>
                                            @foreach($item->attendees as $person)
                                                <span class="inline-block px-1.5 py-0.5 text-[10px] font-semibold bg-blue-100 text-blue-800 rounded">{{ $person }}</span>
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                                <td class="py-2.5 px-4 text-right font-bold font-mono">LKR {{ number_format($item->amount, 2) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="py-4 text-center text-gray-400">No line items recorded.</td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr class="bg-gray-50 border-t-2 border-gray-200 font-bold text-sm">
                            <td colspan="3" class="py-3 px-4 text-right text-gray-800 uppercase">Total Amount:</td>
                            <td class="py-3 px-4 text-right text-brand-pink font-mono">LKR {{ number_format($pettyCash->total_amount, 2) }}</td>
                        </tr>
                        @if($pettyCash->isIOU() && $pettyCash->isSettlementExceeded())
                            <tr class="bg-amber-50/60 border-t border-amber-200 text-xs">
                                <td colspan="3" class="py-2 px-4 text-right text-amber-900 font-semibold">Approved Advance Amount:</td>
                                <td class="py-2 px-4 text-right text-gray-700 font-mono">LKR {{ number_format($pettyCash->effective_approved_amount, 2) }}</td>
                            </tr>
                            <tr class="bg-amber-50/60 text-xs font-bold">
                                <td colspan="3" class="py-2 px-4 text-right text-amber-900">Exceeded Amount:</td>
                                <td class="py-2 px-4 text-right text-red-600 font-mono">+ LKR {{ number_format($pettyCash->exceeded_amount, 2) }}</td>
                            </tr>
                        @endif
                    </tfoot>
                </table>
            </div>
        </div>

        <!-- Money Breakdown Section (Denominations) -->
        @php
            $hasIssuedNotes = is_array($pettyCash->issued_money_notes) && count(array_filter($pettyCash->issued_money_notes));
            $hasSettlementNotes = is_array($pettyCash->settlement_money_notes) && count(array_filter($pettyCash->settlement_money_notes));
        @endphp

        @if($hasIssuedNotes || $hasSettlementNotes)
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @if($hasIssuedNotes)
                <div class="bg-gradient-to-br from-gray-50 to-blue-50/20 border border-gray-200 rounded-xl p-3.5 space-y-2">
                    <div class="flex justify-between items-center border-b border-gray-200 pb-2">
                        <h4 class="text-xs font-bold text-gray-800 flex items-center">
                            <i class="fas fa-coins text-amber-500 mr-1.5"></i> 
                            {{ $pettyCash->isIOU() ? 'Initial Cash Handed Over Notes' : 'Handed Over Money Notes' }}
                        </h4>
                        <span class="text-xs font-bold text-emerald-700">Total: LKR {{ number_format($pettyCash->issued_notes_total, 2) }}</span>
                    </div>
                    <div class="flex flex-wrap gap-1.5 text-[11px]">
                        @foreach(['5000', '2000', '1000', '500', '100', '50', '20'] as $denom)
                            @if(!empty($pettyCash->issued_money_notes[$denom]) && (int)$pettyCash->issued_money_notes[$denom] > 0)
                                <span class="px-2.5 py-1 bg-white border border-gray-200 text-gray-800 font-semibold rounded-md shadow-2xs">
                                    Rs. {{ $denom }} &times; {{ $pettyCash->issued_money_notes[$denom] }}
                                </span>
                            @endif
                        @endforeach
                        @if(!empty($pettyCash->issued_money_notes['coins']) && (float)$pettyCash->issued_money_notes['coins'] > 0)
                            <span class="px-2.5 py-1 bg-amber-50 border border-amber-200 text-amber-900 font-semibold rounded-md shadow-2xs">
                                Coins: LKR {{ number_format((float)$pettyCash->issued_money_notes['coins'], 2) }}
                            </span>
                        @endif
                    </div>
                </div>
            @endif

            @if($hasSettlementNotes)
                <div class="bg-gradient-to-br from-purple-50/40 to-pink-50/20 border border-purple-200/80 rounded-xl p-3.5 space-y-2">
                    <div class="flex justify-between items-center border-b border-purple-200 pb-2">
                        <h4 class="text-xs font-bold text-purple-900 flex items-center">
                            <i class="fas fa-coins text-brand-purple mr-1.5"></i> Settlement Money Notes
                        </h4>
                        <span class="text-xs font-bold text-purple-800">Total: LKR {{ number_format($pettyCash->settlement_notes_total, 2) }}</span>
                    </div>
                    <div class="flex flex-wrap gap-1.5 text-[11px]">
                        @foreach(['5000', '2000', '1000', '500', '100', '50', '20'] as $denom)
                            @if(!empty($pettyCash->settlement_money_notes[$denom]) && (int)$pettyCash->settlement_money_notes[$denom] > 0)
                                <span class="px-2.5 py-1 bg-white border border-purple-200 text-purple-900 font-semibold rounded-md shadow-2xs">
                                    Rs. {{ $denom }} &times; {{ $pettyCash->settlement_money_notes[$denom] }}
                                </span>
                            @endif
                        @endforeach
                        @if(!empty($pettyCash->settlement_money_notes['coins']) && (float)$pettyCash->settlement_money_notes['coins'] > 0)
                            <span class="px-2.5 py-1 bg-purple-100 border border-purple-200 text-purple-900 font-semibold rounded-md shadow-2xs">
                                Coins: LKR {{ number_format((float)$pettyCash->settlement_money_notes['coins'], 2) }}
                            </span>
                        @endif
                    </div>
                </div>
            @endif
        </div>
        @endif

        <!-- Remarks & Notes -->
        @if($pettyCash->extra_notes || $pettyCash->settlement_note || $pettyCash->hod_rejection_note || $pettyCash->admin_rejection_note)
        <div class="space-y-2 text-xs">
            @if($pettyCash->extra_notes)
                <div class="p-3.5 bg-amber-50/80 border border-amber-200 rounded-xl text-amber-950">
                    <strong class="text-amber-800"><i class="fas fa-comment-alt mr-1"></i> Extra Notes / Remarks:</strong>
                    <p class="mt-0.5 text-gray-800">{{ $pettyCash->extra_notes }}</p>
                </div>
            @endif
            @if($pettyCash->settlement_note)
                <div class="p-3.5 bg-purple-50 border border-purple-200 rounded-xl text-purple-950">
                    <strong class="text-brand-purple"><i class="fas fa-sticky-note mr-1"></i> Settlement Description / Remarks:</strong>
                    <p class="mt-0.5 text-gray-800">{{ $pettyCash->settlement_note }}</p>
                </div>
            @endif
            @if($pettyCash->hod_rejection_note)
                <div class="p-3 bg-red-50 border border-red-200 rounded-xl text-red-900">
                    <strong>HOD Rejection Reason:</strong> {{ $pettyCash->hod_rejection_note }}
                </div>
            @endif
            @if($pettyCash->admin_rejection_note)
                <div class="p-3 bg-rose-50 border border-rose-200 rounded-xl text-rose-900">
                    <strong>Finance Admin Rejection Reason:</strong> {{ $pettyCash->admin_rejection_note }}
                </div>
            @endif
        </div>
        @endif

        <!-- Signatures Block -->
        <div class="grid grid-cols-1 {{ $pettyCash->isIOU() ? 'sm:grid-cols-2' : '' }} gap-4 pt-3 border-t border-gray-200 signature-block page-break-avoid">
            <!-- Initial / Approval Signature -->
            <div class="bg-gray-50/70 border border-gray-200 rounded-xl p-3.5 flex flex-col justify-between">
                <div>
                    <h4 class="text-xs font-bold text-gray-700 uppercase tracking-wide flex items-center mb-1.5">
                        <i class="fas fa-signature text-brand-purple mr-1.5"></i> 
                        {{ $pettyCash->isIOU() ? 'IOU Issued / Handover Signature' : 'Approved Signature' }}
                    </h4>
                    @if($pettyCash->signature_path)
                        <div class="bg-white border border-gray-200 rounded-lg p-1.5 flex items-center justify-center h-20 mb-1.5">
                            <img src="{{ $getProofUrl($pettyCash->signature_path) }}" alt="Handover Signature" class="max-h-16 max-w-full object-contain">
                        </div>
                    @else
                        <div class="border border-dashed border-gray-300 rounded-lg h-20 flex items-center justify-center text-gray-400 text-xs mb-1.5 bg-white">
                            No Digital Signature Recorded
                        </div>
                    @endif
                </div>
                <div class="text-[11px] text-gray-500 pt-1.5 border-t border-gray-200/80">
                    <p><strong>Signed Person:</strong> {{ $pettyCash->user->name ?? 'Requester' }}</p>
                    <p><strong>{{ $pettyCash->isIOU() ? 'Handover Date:' : 'Approval Date:' }}</strong> {{ $pettyCash->issued_at ? $pettyCash->issued_at->format('d M Y') : ($pettyCash->created_at ? $pettyCash->created_at->format('d M Y') : '-') }}</p>
                </div>
            </div>

            @if($pettyCash->isIOU())
            <!-- Settlement Signature (ONLY for IOU requests) -->
            <div class="bg-emerald-50/50 border border-emerald-200/80 rounded-xl p-3.5 flex flex-col justify-between">
                <div>
                    <h4 class="text-xs font-bold text-emerald-900 uppercase tracking-wide flex items-center mb-1.5">
                        <i class="fas fa-signature text-emerald-600 mr-1.5"></i> IOU Settlement Approval Signature
                    </h4>
                    @if($pettyCash->settlement_signature_path)
                        <div class="bg-white border border-emerald-200 rounded-lg p-1.5 flex items-center justify-center h-20 mb-1.5">
                            <img src="{{ $getProofUrl($pettyCash->settlement_signature_path) }}" alt="Settlement Signature" class="max-h-16 max-w-full object-contain">
                        </div>
                    @else
                        <div class="border border-dashed border-emerald-200 rounded-lg h-20 flex items-center justify-center text-emerald-400 text-xs mb-1.5 bg-white">
                            Pending Final Settlement Signature
                        </div>
                    @endif
                </div>
                <div class="text-[11px] text-emerald-800 pt-1.5 border-t border-emerald-200/80">
                    <p><strong>Settled By:</strong> {{ $pettyCash->user->name ?? 'Requester' }}</p>
                    <p><strong>Settled Date:</strong> {{ $pettyCash->settled_at ? $pettyCash->settled_at->format('d M Y') : 'Not Settled' }}</p>
                </div>
            </div>
            @endif
        </div>

        <!-- ATTACHED PROOFS OF EXPENDITURE SECTION -->
        @if($pettyCash->proofs && $pettyCash->proofs->count() > 0)
        <div class="pt-4 border-t border-gray-200 proofs-section">
            <h3 class="text-xs font-extrabold text-gray-800 uppercase tracking-wider mb-3 flex items-center">
                <i class="fas fa-paperclip text-brand-blue mr-2"></i> Attached Proofs of Expenditure ({{ $pettyCash->proofs->count() }})
            </h3>

            @php
                $nonImages = $pettyCash->proofs->filter(function($p) {
                    $ext = strtolower(pathinfo($p->file_name, PATHINFO_EXTENSION));
                    return !in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'svg']);
                });
                $images = $pettyCash->proofs->filter(function($p) {
                    $ext = strtolower(pathinfo($p->file_name, PATHINFO_EXTENSION));
                    return in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'svg']);
                });
            @endphp

            <div class="space-y-4">
                <!-- Non-image file list -->
                @if($nonImages->count() > 0)
                    <div class="flex flex-wrap gap-2">
                        @foreach($nonImages as $proof)
                            <a href="{{ $getProofUrl($proof) }}" target="_blank" class="inline-flex items-center px-3.5 py-2 bg-gray-100 hover:bg-gray-200 text-brand-blue border border-gray-300 rounded-lg text-xs font-semibold transition-colors">
                                <i class="fas fa-file-pdf text-red-500 mr-2 text-sm"></i> {{ $proof->file_name }}
                            </a>
                        @endforeach
                    </div>
                @endif

                <!-- Image Receipts Embedded Grid -->
                @if($images->count() > 0)
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        @foreach($images as $proof)
                            <div class="bg-gray-50/70 border border-gray-200 rounded-xl p-3 text-center space-y-2">
                                <div class="flex justify-between items-center text-xs font-bold text-gray-700 px-1 border-b border-gray-200 pb-1.5">
                                    <span class="truncate max-w-[200px]" title="{{ $proof->file_name }}">{{ $proof->file_name }}</span>
                                    <a href="{{ $getProofUrl($proof) }}" target="_blank" class="text-brand-blue hover:underline text-[11px] no-print">
                                        <i class="fas fa-external-link-alt mr-0.5"></i> Open Full
                                    </a>
                                </div>
                                <div class="bg-white rounded-lg p-2 border border-gray-200 flex items-center justify-center">
                                    <img src="{{ $getProofUrl($proof) }}" alt="{{ $proof->file_name }}" class="w-full max-h-[420px] object-contain rounded-md proof-img mx-auto">
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
        @endif

        <!-- Footer Notice (Web Preview) -->
        <div class="pt-6 border-t border-gray-100 flex justify-between items-center text-[11px] text-gray-400 no-print">
            <p>Generated by Loops Finance on {{ now('Asia/Colombo')->format('d M Y, h:i A') }}</p>
        </div>
    </div>
</div>

<script>
    function generateAndDownloadPDF() {
        const btn = document.getElementById('downloadPdfBtn');
        const origText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i> Generating PDF...';

        const element = document.getElementById('voucher-document');
        const formattedTime = "{{ now('Asia/Colombo')->format('d M Y, h:i A') }}";

        const opt = {
            margin:       [6, 6, 12, 6],
            filename:     'Petty_Cash_Voucher_{{ $pettyCash->isFinanceApproved() && $pettyCash->reference_number ? $pettyCash->reference_number : ("Pending_Request_" . $pettyCash->id) }}.pdf',
            image:        { type: 'jpeg', quality: 0.98 },
            html2canvas:  { 
                scale: 2, 
                useCORS: true, 
                allowTaint: true,
                logging: false,
                letterRendering: true
            },
            jsPDF:        { unit: 'mm', format: 'a4', orientation: 'portrait' },
            pagebreak:    { mode: ['css', 'legacy'], avoid: ['.page-break-avoid', '.signature-block', '.notes-block', 'tr'] }
        };

        html2pdf().set(opt).from(element).toPdf().get('pdf').then(function(pdf) {
            const totalPages = pdf.internal.getNumberOfPages();
            for (let i = 1; i <= totalPages; i++) {
                pdf.setPage(i);
                pdf.setFontSize(8);
                pdf.setTextColor(130, 130, 130);
                pdf.text(`Generated by Loops Finance on ${formattedTime}`, 10, 289);
                pdf.text(`Page ${i} of ${totalPages}`, 200, 289, { align: 'right' });
            }
        }).save().then(() => {
            btn.disabled = false;
            btn.innerHTML = origText;
        }).catch(err => {
            console.error('PDF generation failed:', err);
            btn.disabled = false;
            btn.innerHTML = origText;
        });
    }

    // Auto trigger PDF download if ?download=1 or ?auto=1 is passed in URL
    document.addEventListener('DOMContentLoaded', function() {
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.has('download') || urlParams.has('auto')) {
            setTimeout(generateAndDownloadPDF, 600);
        }
    });
</script>
@endsection

<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class Invoice extends Model
{
    protected $fillable = [
        'quotation_id',
        'customer_id',
        'invoice_number',
        'date',
        'due_date',
        'total_amount',
        'status',
        'is_proforma',
        'brand_name',
        'attention_to',
        'address_line_1',
        'address_line_2',
        'address_line_3',
        'designation',
        'currency',
        'heading',
        'terms',
        'special_terms',
        'advance_payment',
        'advance_percentage',
        'advance_received_amount',
        'invoice_type',
        'senior_manager',
        'sscl_applicable',
        'vat_applicable',
        'proforma_percentage',
        'proforma_tax',
        'proforma_with_tax',
        'date_of_delivery',
        'place_of_supply',
        'additional_information',
    ];


    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function estimate()
    {
        return $this->belongsTo(Estimate::class, 'quotation_id');
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments()
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('payment_date', 'asc')->orderBy('id', 'asc');
    }

    public function getTotalPaidAmountAttribute(): float
    {
        return (float) $this->payments->sum('amount');
    }

    public function getDueAmountAttribute(): float
    {
        $total = (float) $this->total_amount;
        if ($this->payments->isNotEmpty()) {
            $paid = (float) $this->payments->sum('amount');
            return max(0.0, round($total - $paid, 2));
        }

        if ($this->status === 'paid') {
            return 0.0;
        }

        return $total;
    }

    public function isFullyPaidThroughPartial(): bool
    {
        return $this->payments->isNotEmpty() && $this->total_paid_amount >= (float) $this->total_amount;
    }

    public function isPartiallyPaid(): bool
    {
        return $this->payments->isNotEmpty() && $this->total_paid_amount > 0 && $this->total_paid_amount < (float) $this->total_amount;
    }

    public function getCurrencyCodeAttribute(): string
    {
        return $this->currency ?: ($this->estimate->deal->currency ?? ($this->estimate->currency ?? 'LKR'));
    }

    /**
     * Generate the next sequential invoice or proforma number based on max existing sequence.
     */
    public static function generateNextNumber(?CarbonInterface $invoiceDate = null, bool $isProforma = false): string
    {
        $date = $invoiceDate ?? now();

        if ($isProforma) {
            $prefix = 'PROINV_' . $date->format('y') . '_';
            $existingNumbers = self::where('invoice_number', 'LIKE', $prefix . '%')
                ->pluck('invoice_number');

            $maxSequence = 0;
            foreach ($existingNumbers as $number) {
                if (preg_match('/_(\d+)$/', (string) $number, $matches)) {
                    $maxSequence = max($maxSequence, (int) $matches[1]);
                }
            }

            return $prefix . str_pad($maxSequence + 1, 4, '0', STR_PAD_LEFT);
        }

        $prefix = strtoupper($date->format('yM')) . '_LDSL_';
        $existingNumbers = self::where('invoice_number', 'LIKE', '%_LDSL_%')
            ->pluck('invoice_number');

        $maxSequence = 0;
        foreach ($existingNumbers as $number) {
            if (preg_match('/_LDSL_(\d+)$/', (string) $number, $matches)) {
                $maxSequence = max($maxSequence, (int) $matches[1]);
            }
        }

        return $prefix . str_pad($maxSequence + 1, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Sort a collection of invoices in descending invoice number order (newest sequence first).
     */
    public static function sortCollectionDesc(Collection $invoices): Collection
    {
        return $invoices->sort(function (self $a, self $b): int {
            return self::buildSortTuple($b) <=> self::buildSortTuple($a);
        })->values();
    }

    /**
     * @return array<int, int>
     */
    private static function buildSortTuple(self $invoice): array
    {
        $number = trim((string) $invoice->invoice_number);
        $dateTs = $invoice->date ? (strtotime((string) $invoice->date) ?: 0) : 0;
        $createdTs = $invoice->created_at ? $invoice->created_at->getTimestamp() : 0;
        $id = (int) $invoice->id;

        if (preg_match('/^(\d{2})([A-Z]{3})_LDSL_(\d+)$/i', $number, $matches)) {
            return [1, 2000 + (int) $matches[1], (int) $matches[3], $dateTs, $createdTs, $id];
        }

        if (preg_match('/^PROINV_(\d{2})_(\d+)$/i', $number, $matches)) {
            return [1, 2000 + (int) $matches[1], (int) $matches[2], $dateTs, $createdTs, $id];
        }

        $trailingSeq = preg_match('/(\d+)$/', $number, $matches) ? (int) $matches[1] : 0;

        return [0, $dateTs, $createdTs, $trailingSeq, 0, $id];
    }
}

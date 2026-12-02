<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class Invoice extends Model
{
    public const SORT_OPTIONS = [
        'invoice_desc' => 'Invoice # (High to Low)',
        'invoice_asc' => 'Invoice # (Low to High)',
        'date_desc' => 'Date (Newest First)',
        'date_asc' => 'Date (Oldest First)',
        'created_desc' => 'Recently Created',
        'created_asc' => 'Oldest Created',
        'amount_desc' => 'Amount (High to Low)',
        'amount_asc' => 'Amount (Low to High)',
        'customer_asc' => 'Customer (A to Z)',
        'customer_desc' => 'Customer (Z to A)',
    ];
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
        return self::sortCollection($invoices, 'invoice_desc');
    }

    /**
     * Sort a collection of invoices according to the selected sort option.
     */
    public static function sortCollection(Collection $invoices, string $sortOrder = 'invoice_desc'): Collection
    {
        if (!array_key_exists($sortOrder, self::SORT_OPTIONS)) {
            $sortOrder = 'invoice_desc';
        }

        return $invoices->sort(function (self $a, self $b) use ($sortOrder): int {
            return match ($sortOrder) {
                'invoice_asc' => self::buildSortTuple($a) <=> self::buildSortTuple($b),
                'date_desc' => [self::dateTimestamp($b), self::buildSortTuple($b)] <=> [self::dateTimestamp($a), self::buildSortTuple($a)],
                'date_asc' => [self::dateTimestamp($a), self::buildSortTuple($a)] <=> [self::dateTimestamp($b), self::buildSortTuple($b)],
                'created_desc' => [self::createdTimestamp($b), (int) $b->id] <=> [self::createdTimestamp($a), (int) $a->id],
                'created_asc' => [self::createdTimestamp($a), (int) $a->id] <=> [self::createdTimestamp($b), (int) $b->id],
                'amount_desc' => [(float) $b->total_amount, (int) $b->id] <=> [(float) $a->total_amount, (int) $a->id],
                'amount_asc' => [(float) $a->total_amount, (int) $a->id] <=> [(float) $b->total_amount, (int) $b->id],
                'customer_asc' => [strtolower($a->customer->name ?? ''), (int) $a->id] <=> [strtolower($b->customer->name ?? ''), (int) $b->id],
                'customer_desc' => [strtolower($b->customer->name ?? ''), (int) $b->id] <=> [strtolower($a->customer->name ?? ''), (int) $a->id],
                default => self::buildSortTuple($b) <=> self::buildSortTuple($a),
            };
        })->values();
    }

    private static function dateTimestamp(self $invoice): int
    {
        return $invoice->date ? (strtotime((string) $invoice->date) ?: 0) : 0;
    }

    private static function createdTimestamp(self $invoice): int
    {
        return $invoice->created_at ? $invoice->created_at->getTimestamp() : 0;
    }

    /**
     * @return array<int, int>
     */
    private static function buildSortTuple(self $invoice): array
    {
        $number = trim((string) $invoice->invoice_number);
        $dateTs = self::dateTimestamp($invoice);
        $createdTs = self::createdTimestamp($invoice);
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

<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierInvoice extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'supplier_invoices';

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public $timestamps = true;

    protected $fillable = [
        'invoice_id',
        'vendor_id',
        'tenant_id',
        'expense_category_id',
        'reference_number',
        'subtotal_bdt',
        'discount_amount_bdt',
        'vat_amount_bdt',
        'total_bdt',
        'description',
        'status',
        'invoice_date',
        'due_date',
        'paid_date',
        'payment_method',
    ];

    protected $casts = [
        'subtotal_bdt' => 'decimal:2',
        'discount_amount_bdt' => 'decimal:2',
        'vat_amount_bdt' => 'decimal:2',
        'total_bdt' => 'decimal:2',
        'invoice_date' => 'date',
        'due_date' => 'date',
        'paid_date' => 'date',
    ];

    /**
     * Get the vendor
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    /**
     * Get the expense category
     */
    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /**
     * Get the tenant
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * Get the status as display string
     */
    public function getStatusDisplayAttribute(): string
    {
        return match ($this->status) {
            'draft' => 'Draft',
            'sent' => 'Sent',
            'paid' => 'Paid',
            'partial' => 'Partially Paid',
            'overdue' => 'Overdue',
            'cancelled' => 'Cancelled',
            default => ucfirst($this->status),
        };
    }
}

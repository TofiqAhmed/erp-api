<?php

namespace App\Modules\Procurement\Models;

use App\Models\User;
use App\Modules\Access\Concerns\HasOrgScope;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Currency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierQuote extends Model
{
    use HasOrgScope;

    /**
     * How the rate reached us.
     *
     * @var list<string>
     */
    public const CHANNELS = ['WHATSAPP', 'EMAIL', 'PHONE', 'SMS', 'IN_PERSON', 'OTHER'];

    /**
     * @var list<string>
     */
    public const INCOTERMS = ['FOB', 'CNF', 'CIF', 'EXW'];

    protected $fillable = [
        'company_id', 'branch_id', 'supplier_id', 'quoted_at', 'channel', 'contact_person', 'currency_id',
        'exchange_rate_to_sar', 'incoterm', 'valid_until', 'payment_days', 'shipping_days', 'reference',
        'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quoted_at' => 'date:Y-m-d',
            'valid_until' => 'date:Y-m-d',
            'exchange_rate_to_sar' => 'decimal:6',
        ];
    }

    /**
     * Still usable today: no validity date was given, or it hasn't passed.
     */
    public function isValid(): bool
    {
        return $this->valid_until === null || $this->valid_until->greaterThanOrEqualTo(today());
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<SupplierQuoteItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SupplierQuoteItem::class);
    }
}

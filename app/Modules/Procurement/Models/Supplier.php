<?php

namespace App\Modules\Procurement\Models;

use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Tally ledger under the supplier groups (see TallySupplierSyncService).
 * Only the currency and payment terms are the ERP's own.
 */
class Supplier extends Model
{
    public const GROUP_LOCAL = 'local';

    public const GROUP_OVERSEAS = 'overseas';

    protected $fillable = [
        'tally_guid', 'company_id', 'code', 'name', 'tally_group', 'country_id', 'country_name', 'contact_name', 'phone',
        'email', 'address', 'currency_id', 'payment_terms', 'payment_days', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'payment_days' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /**
     * @return HasMany<SupplierItem, $this>
     */
    public function supplierItems(): HasMany
    {
        return $this->hasMany(SupplierItem::class);
    }
}

<?php

namespace App\Modules\Migration\Console\Commands;

use App\Models\User;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Migration\Models\StagingOrderBookRow;
use App\Modules\Migration\Models\StagingUnloadRegisterRow;
use App\Modules\Migration\Services\LegacyValueParser as Parser;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Currency;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('app:normalize-legacy-data
    {--default-branch-code=KSA-RUH : Branch to assign historical records to}
    {--admin-email=admin@rehamfood.test : User to record as the historical creator}')]
#[Description('Stage 2: turn staged Excel rows into real PurchaseOrders, Shipments, Suppliers and Products.')]
class NormalizeLegacyData extends Command
{
    /** @var array<string, Supplier> */
    private array $supplierCache = [];

    /** @var array<string, ProductCategory> */
    private array $categoryCache = [];

    /** @var array<string, Product> */
    private array $productCache = [];

    /** @var array<string, Currency> */
    private array $currencyCache = [];

    /** @var array<string, UnitOfMeasure> */
    private array $uomCache = [];

    private Branch $defaultBranch;

    private User $defaultUser;

    private array $report = [
        'purchase_orders_created' => 0,
        'purchase_orders_skipped' => 0,
        'shipments_created' => 0,
        'containers_created' => 0,
        'suppliers_created' => 0,
        'products_created' => 0,
        'categories_created' => 0,
        'warnings' => [],
    ];

    public function handle(): int
    {
        $branch = Branch::where('code', $this->option('default-branch-code'))->first();
        $user = User::where('email', $this->option('admin-email'))->first();

        if (! $branch || ! $user) {
            $this->error('Default branch or admin user not found. Run the seeders first.');

            return self::FAILURE;
        }

        $this->defaultBranch = $branch;
        $this->defaultUser = $user;

        DB::transaction(function () {
            $this->normalizeOrderBook();
            $this->normalizeUnloadRegister();
        });

        $this->printReport();

        return self::SUCCESS;
    }

    private function normalizeOrderBook(): void
    {
        $groups = StagingOrderBookRow::query()
            ->where('processed', false)
            ->orderBy('excel_row_number')
            ->get()
            ->groupBy('sord_cont_no_raw');

        foreach ($groups as $sordContNo => $rows) {
            $first = $rows->first();

            $poNumber = Str::limit(trim((string) $sordContNo) ?: "ROW-{$first->excel_row_number}", 40, '');

            if (PurchaseOrder::query()->where('po_number', $poNumber)->exists()) {
                $this->report['purchase_orders_skipped']++;
                $this->report['warnings'][] = "PO number '{$poNumber}' already exists, skipped row {$first->excel_row_number}.";
                $rows->each->update(['processed' => true, 'processing_notes' => 'Skipped: duplicate po_number']);

                continue;
            }

            $supplier = $this->findOrCreateSupplier($first->supplier_raw);
            $category = $this->findOrCreateCategory($first->item_type_raw);
            [$qty, $unit] = array_values(Parser::parseQtyAndUnit($first->qty_raw));
            $uom = $this->findOrCreateUom($unit);
            $product = $this->findOrCreateProduct($first->ind_raw ?: 'Unknown Item', $category, $uom);
            $currency = $this->findOrCreateCurrency($first->currency_raw ?: 'SAR');

            $pricePerUnit = Parser::parseMoney($first->per_mton_raw);
            $warSurcharge = Parser::parseMoney($first->war_surcharge_raw);
            $piAmount = Parser::parseMoney($first->pi_amount_raw);
            $sarAmount = Parser::parseMoney($first->sar_amount_raw) ?: Parser::parseMoney($first->after_war_risk_raw);
            $exchangeRate = ($piAmount + $warSurcharge) > 0 && $sarAmount > 0
                ? round($sarAmount / ($piAmount + $warSurcharge), 6)
                : 1.0;

            $orderDate = $rows->map(fn ($r) => Parser::parseDate($r->order_date_raw))->filter()->min() ?? now();
            $paymentType = Str::contains(strtoupper((string) $first->type_raw), 'CASH') ? 'CASH' : 'CREDIT';
            $priceBasis = Str::contains(strtoupper((string) $unit), 'MT') ? 'PER_MT' : 'PER_BAG';

            $deliveryRefs = $rows->pluck('status_raw')->filter()->unique()->values();

            $po = PurchaseOrder::create([
                'po_number' => $poNumber,
                'company_id' => $this->defaultBranch->company_id,
                'branch_id' => $this->defaultBranch->id,
                'supplier_id' => $supplier->id,
                'order_date' => $orderDate,
                'currency_id' => $currency->id,
                'exchange_rate_to_sar' => $exchangeRate,
                'war_surcharge_amount' => $warSurcharge,
                'pi_amount' => $piAmount,
                'total_sar_amount' => $sarAmount ?: round(($piAmount + $warSurcharge) * $exchangeRate, 2),
                'payment_type' => $paymentType,
                'status' => 'COMPLETED',
                'created_by' => $this->defaultUser->id,
                'notes' => 'Migrated from RFT ORDER BOOK (Excel row '.$first->excel_row_number.').'
                    .($deliveryRefs->isNotEmpty() ? ' Historical delivery refs: '.$deliveryRefs->implode(', ').'.' : ''),
            ]);

            $po->items()->create([
                'product_id' => $product->id,
                'description' => $first->ind_raw,
                'qty' => $qty,
                'uom_id' => $uom->id,
                'price_per_unit' => $pricePerUnit,
                'price_basis' => $priceBasis,
                'currency_id' => $currency->id,
                'line_amount' => $piAmount,
            ]);

            $rows->each->update(['processed' => true]);
            $this->report['purchase_orders_created']++;
        }
    }

    private function normalizeUnloadRegister(): void
    {
        $rows = StagingUnloadRegisterRow::query()->where('processed', false)->orderBy('excel_row_number')->get();

        foreach ($rows as $row) {
            if (Shipment::withoutGlobalScopes()->where('bl_number', $row->bl_no_raw)->exists()) {
                $this->report['warnings'][] = "Shipment '{$row->bl_no_raw}' already exists, skipped row {$row->excel_row_number}.";
                $row->update(['processed' => true, 'processing_notes' => 'Skipped: duplicate bl_number']);

                continue;
            }

            $supplier = $this->findOrCreateSupplier($row->supplier_raw);
            $category = $this->findOrCreateCategory('GENERAL ITEMS');
            [$qty] = array_values(Parser::parseQtyAndUnit($row->qty_raw));
            $uom = $this->findOrCreateUom('BAG');
            $product = $this->findOrCreateProduct($row->item_raw ?: 'Unknown Item', $category, $uom);

            $containerCount = max(Parser::parseInt($row->no_of_container_raw), 1);
            $offloadedCount = Parser::parseInt($row->off_load_raw);
            $qtyPerContainer = $containerCount > 0 ? round($qty / $containerCount, 3) : 0;

            $shipment = Shipment::create([
                'bl_number' => $row->bl_no_raw ?: "ROW-{$row->excel_row_number}",
                'supplier_id' => $supplier->id,
                'company_id' => $this->defaultBranch->company_id,
                'branch_id' => $this->defaultBranch->id,
                'fasah_number' => $row->fasah_no_raw ?: null,
                'status' => 'PENDING',
                'created_by' => $this->defaultUser->id,
            ]);

            for ($i = 1; $i <= $containerCount; $i++) {
                $isOffloaded = $i <= $offloadedCount;

                $shipment->containers()->create([
                    'container_number' => "{$shipment->bl_number}-C{$i}",
                    'qty_declared' => $qtyPerContainer,
                    'qty_offloaded' => $isOffloaded ? $qtyPerContainer : 0,
                    'unloaded_at' => $isOffloaded ? now() : null,
                    'unloaded_by' => $isOffloaded ? $this->defaultUser->id : null,
                ]);

                $this->report['containers_created']++;
            }

            $shipment->items()->create([
                'product_id' => $product->id,
                'item_description' => $row->item_raw,
                'packing_description' => $row->packing_raw,
                'qty' => $qty,
            ]);

            $shipment->refreshStatus();

            $row->update(['processed' => true]);
            $this->report['shipments_created']++;
        }
    }

    private function findOrCreateSupplier(?string $name): Supplier
    {
        $name = trim((string) $name) ?: 'Unknown Supplier';
        $key = Str::upper($name);

        if (isset($this->supplierCache[$key])) {
            return $this->supplierCache[$key];
        }

        $supplier = Supplier::query()->whereRaw('UPPER(name) = ?', [$key])->first();

        if (! $supplier) {
            $code = 'SUP-'.Str::upper(Str::slug(Str::limit($name, 20, ''), ''));

            if (Supplier::query()->where('code', $code)->exists()) {
                $code .= '-'.Str::upper(Str::random(4));
            }

            $supplier = Supplier::create(['code' => $code, 'name' => $name]);
            $this->report['suppliers_created']++;
        }

        return $this->supplierCache[$key] = $supplier;
    }

    private function findOrCreateCategory(?string $itemType): ProductCategory
    {
        $raw = trim((string) $itemType) ?: 'GENERAL ITEMS';
        $code = Str::upper(str_replace([' & ', ' '], ['_', '_'], $raw));
        $code = Str::limit($code, 30, '');

        if (isset($this->categoryCache[$code])) {
            return $this->categoryCache[$code];
        }

        $category = ProductCategory::query()->where('code', $code)->first();

        if (! $category) {
            $category = ProductCategory::create(['code' => $code, 'name' => Str::title(strtolower($raw))]);
            $this->report['categories_created']++;
        }

        return $this->categoryCache[$code] = $category;
    }

    private function findOrCreateProduct(string $name, ProductCategory $category, UnitOfMeasure $uom): Product
    {
        $key = Str::upper(trim($name));

        if (isset($this->productCache[$key])) {
            return $this->productCache[$key];
        }

        $product = Product::query()->whereRaw('UPPER(name) = ?', [$key])->first();

        if (! $product) {
            $sku = Str::upper(Str::slug(Str::limit($name, 40, ''), '-')).'-'.Str::random(4);

            $product = Product::create([
                'category_id' => $category->id,
                'sku' => $sku,
                'name' => $name,
                'default_uom_id' => $uom->id,
            ]);
            $this->report['products_created']++;
        }

        return $this->productCache[$key] = $product;
    }

    private function findOrCreateCurrency(string $code): Currency
    {
        $code = Str::limit(Str::upper(trim($code)) ?: 'SAR', 3, '');

        if (isset($this->currencyCache[$code])) {
            return $this->currencyCache[$code];
        }

        $currency = Currency::query()->where('code', $code)->first()
            ?? Currency::create(['code' => $code, 'name' => $code, 'symbol' => $code]);

        return $this->currencyCache[$code] = $currency;
    }

    private function findOrCreateUom(?string $code): UnitOfMeasure
    {
        $code = Str::limit(Str::upper(trim((string) $code)) ?: 'BAG', 10, '');

        if (isset($this->uomCache[$code])) {
            return $this->uomCache[$code];
        }

        $uom = UnitOfMeasure::query()->where('code', $code)->first()
            ?? UnitOfMeasure::create(['code' => $code, 'name' => Str::title(strtolower($code))]);

        return $this->uomCache[$code] = $uom;
    }

    private function printReport(): void
    {
        $this->newLine();
        $this->info('=== Legacy data normalization report ===');
        $this->table(['Metric', 'Count'], [
            ['Purchase orders created', $this->report['purchase_orders_created']],
            ['Purchase orders skipped (duplicates)', $this->report['purchase_orders_skipped']],
            ['Shipments created', $this->report['shipments_created']],
            ['Containers created', $this->report['containers_created']],
            ['Suppliers newly created', $this->report['suppliers_created']],
            ['Product categories newly created', $this->report['categories_created']],
            ['Products newly created', $this->report['products_created']],
        ]);

        if (! empty($this->report['warnings'])) {
            $this->warn(count($this->report['warnings']).' warning(s):');
            foreach (array_slice($this->report['warnings'], 0, 20) as $warning) {
                $this->line(" - {$warning}");
            }
        }
    }
}

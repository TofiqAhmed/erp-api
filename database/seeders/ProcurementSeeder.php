<?php

namespace Database\Seeders;

use App\Modules\Organization\Models\Company;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Database\Seeder;

class ProcurementSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $kg = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram', 'conversion_factor' => 1]);
        UnitOfMeasure::create(['code' => 'MT', 'name' => 'Metric Ton', 'base_unit_id' => $kg->id, 'conversion_factor' => 1000]);
        UnitOfMeasure::create(['code' => 'BAG', 'name' => 'Bag', 'conversion_factor' => 1]);
        $ctn = UnitOfMeasure::create(['code' => 'CTN', 'name' => 'Carton', 'conversion_factor' => 1]);

        // Reham Food's real Tally "Stock Groups" (their term for product
        // categories), in this exact order — matches Tally's own listing
        // 1:1, including "Fixed Assets" even though only Rice/Lentils/
        // Seeds & Spices/General Items get demo products below.
        $categoryDefs = [
            ['code' => 'COFFEE_TEA', 'name' => 'Coffee & Tea'],
            ['code' => 'OILS', 'name' => 'Cooking Oils'],
            ['code' => 'DRY_FRUITS', 'name' => 'Dry Fruits & Nuts'],
            ['code' => 'FIXED_ASSETS', 'name' => 'Fixed Assets'],
            ['code' => 'GENERAL_ITEMS', 'name' => 'General Items'],
            ['code' => 'GHEE', 'name' => 'Ghee'],
            ['code' => 'LENTILS', 'name' => 'Lentils'],
            ['code' => 'MILK_POWDER', 'name' => 'Milk & Powder'],
            ['code' => 'OVIJAT', 'name' => 'OVIJAT'],
            ['code' => 'RICE', 'name' => 'Rice'],
            ['code' => 'SEED_SPICES', 'name' => 'Seeds & Spices'],
            ['code' => 'REHAM_SPICES', 'name' => 'Reham Spices'],
        ];

        $categories = [];
        foreach ($categoryDefs as $index => $def) {
            $categories[$def['code']] = ProductCategory::create([...$def, 'sort_order' => $index + 1]);
        }

        $rice = $categories['RICE'];
        $lentils = $categories['LENTILS'];
        $spices = $categories['SEED_SPICES'];
        $general = $categories['GENERAL_ITEMS'];

        $products = [
            ['category_id' => $rice->id, 'sku' => 'RICE-LAHORI-40KG', 'name' => 'Lahori Biryani Rice 40KG', 'default_uom_id' => $kg->id],
            ['category_id' => $rice->id, 'sku' => 'RICE-REHAM-40KG', 'name' => 'Reham Rice 40KG', 'default_uom_id' => $kg->id],
            ['category_id' => $rice->id, 'sku' => 'RICE-SONA-40KG', 'name' => 'Sona Mumtaz Rice 40KG', 'default_uom_id' => $kg->id],
            ['category_id' => $lentils->id, 'sku' => 'LENT-CHANA-15KG', 'name' => 'Chana Dal 15KG', 'default_uom_id' => $kg->id],
            ['category_id' => $lentils->id, 'sku' => 'LENT-MASOOR-15KG', 'name' => 'Masoor Dal 15KG', 'default_uom_id' => $kg->id],
            ['category_id' => $lentils->id, 'sku' => 'LENT-MOONG-15KG', 'name' => 'Moong Dal 15KG', 'default_uom_id' => $kg->id],
            ['category_id' => $spices->id, 'sku' => 'SPICE-CHILLI-15KG', 'name' => 'Red Chilli Whole 15KG', 'default_uom_id' => $kg->id, 'shelf_life_days' => 365],
            ['category_id' => $spices->id, 'sku' => 'SPICE-TURMERIC-15KG', 'name' => 'Turmeric Whole 15KG', 'default_uom_id' => $kg->id, 'shelf_life_days' => 365],
            ['category_id' => $general->id, 'sku' => 'GEN-VERMICELLI-150G48', 'name' => 'Vermicellies 150GM x 48', 'default_uom_id' => $ctn->id, 'shelf_life_days' => 270],
        ];

        foreach ($products as $product) {
            Product::create($product);
        }

        $ksaCompany = Company::where('name', 'Reham Food KSA')->first();

        $suppliers = [
            ['code' => 'SUP-AIS', 'name' => 'Arab India Spices', 'payment_terms' => 'Credit 60 days', 'company_id' => $ksaCompany?->id],
            ['code' => 'SUP-NARPA', 'name' => 'Narpa Narin', 'payment_terms' => 'Cash against documents'],
            ['code' => 'SUP-TOOBA', 'name' => 'Tooba Rice Mills', 'payment_terms' => 'Credit 30 days', 'company_id' => $ksaCompany?->id],
            ['code' => 'SUP-MANZOOR', 'name' => 'M. Manzoor & Co', 'payment_terms' => 'Cash against documents'],
            ['code' => 'SUP-BABA', 'name' => 'Baba Enterprises', 'payment_terms' => 'Credit 45 days'],
        ];

        foreach ($suppliers as $supplier) {
            Supplier::create($supplier);
        }
    }
}

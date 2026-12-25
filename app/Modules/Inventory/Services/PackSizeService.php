<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\UnitOfMeasure;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Support\Str;

/**
 * How many pieces one unit of a product holds. Tally mostly says so: on the
 * stock item (1 Ctn = 48 Pcs) or in the unit itself ("Ctn of 48 Pcs"). Where
 * it does not, it is the size a manager confirmed on the product, else the
 * kilos Tally gives a sack where the name bears them out. Failing all that it
 * is not known.
 */
class PackSizeService
{
    public const MIN = 2;

    public const MAX = 10000;

    /** Units that are not opened and counted by the piece. */
    private const WITHOUT_PIECES = ['', 'pcs', 'pc', 'piece', 'pieces', 'nos', 'kg', 'g', 'gm', 'tin', 'tins', 'hrs', 'hours'];

    private const WEIGHT_OR_VOLUME = '/^(g|gm|gms|gr|gram|grams|kg|kgs|kilo|ml|l|lt|ltr|liter|litre|oz|lb)$/i';

    /**
     * @var array<string, int>|null
     */
    private ?array $unitSizes = null;

    /**
     * @var array<string, array<string, int>>|null
     */
    private ?array $itemSizes = null;

    public function takesPieces(?string $unit): bool
    {
        return ! in_array(Str::lower(trim((string) $unit)), self::WITHOUT_PIECES, true);
    }

    /**
     * The size Tally states, which nobody can change in the ERP.
     */
    public function fixed(?Product $product): ?int
    {
        if ($product === null || ! $this->takesPieces($product->unit)) {
            return null;
        }

        return $this->ofItem($product->tally_guid, 'pcs') ?? $this->ofUnit($product->unit);
    }

    /**
     * From the stock item's alternate unit: `denominator` of its own unit is
     * `conversion` of the alternate, pieces or kilos. A size of 1 is Tally's for "never filled in".
     */
    private function ofItem(?string $guid, string $alternate): ?int
    {
        if ($this->itemSizes === null) {
            $this->itemSizes = [];
            $items = TallyMaster::query()->where('entity', 'stock_item')
                ->toBase()->select('guid', 'payload->additionalunits as unit', 'payload->conversion as pieces', 'payload->denominator as units')->get();

            foreach ($items as $item) {
                $size = (float) $item->units > 0 ? (float) $item->pieces / (float) $item->units : 0.0;

                $unit = Str::lower(trim((string) $item->unit));

                if (in_array($unit, ['pcs', 'kg'], true) && $size >= self::MIN && floor($size) === $size) {
                    $this->itemSizes[$unit][$item->guid] = (int) $size;
                }
            }
        }

        return $this->itemSizes[$alternate][(string) $guid] ?? null;
    }

    private function ofUnit(?string $unit): ?int
    {
        $this->unitSizes ??= UnitOfMeasure::query()
            ->whereNotNull('base_unit_id')
            ->where('conversion_factor', '>=', self::MIN)
            ->whereHas('baseUnit', fn ($query) => $query->where('code', 'Pcs'))
            ->get()
            ->mapWithKeys(fn (UnitOfMeasure $unit): array => [Str::lower($unit->code) => (int) $unit->conversion_factor])
            ->all();

        return $this->unitSizes[Str::lower(trim((string) $unit))] ?? null;
    }

    /**
     * The size to count with, or null while it is not known.
     */
    public function confirmed(?Product $product): ?int
    {
        return $this->fixed($product) ?? $product?->pcs_per_unit ?? $this->ofWeight($product);
    }

    /**
     * The kilos in a full unit (1 Bag = 10 Kg), for what is weighed out loose
     * or packed by the kilo. Only where the name says the same: a bag of 4
     * packs of 10 kg is 40 kg to Tally, but 4 pieces to whoever counts it.
     */
    private function ofWeight(?Product $product): ?int
    {
        if ($product === null || ! $this->takesPieces($product->unit)) {
            return null;
        }

        $kilos = $this->ofItem($product->tally_guid, 'kg');
        $pieces = $this->suggested($product);

        if ($kilos === null || $pieces !== null) {
            return $kilos === $pieces ? $kilos : null;
        }

        $namesPieces = preg_match('/\d\s*(?:p|pc|pcs|ps|psc)\b/i', $product->name) === 1;
        preg_match_all('/(\d+(?:\.\d+)?)\s*kgs?\b/i', $product->name, $weights);

        return ! $namesPieces && in_array($kilos, array_map(intval(...), $weights[1]), true) ? $kilos : null;
    }

    /**
     * A guess from the name: the pieces in "24X400Gm" or "1KG X 12PCS". Only
     * ever offered, never used by itself. Nothing is offered when the name
     * does not tell which number is the weight, as in "454*20".
     */
    public function suggested(Product $product): ?int
    {
        if (! $this->takesPieces($product->unit)) {
            return null;
        }

        if (Str::lower(trim((string) $product->unit)) === 'dzn') {
            return 12;
        }

        // A number and its unit, leaving out an "x" that leads to the next number.
        $number = '\d+(?:\.\d+)?\s*(?:(?!x\s*\d)[a-z])*';

        if (preg_match("/{$number}(?:\s*[x*]\s*{$number})+/i", $product->name, $match) !== 1) {
            return null;
        }

        $weights = 0;
        $pieces = 1.0;

        foreach (preg_split('/\s*[x*]\s*(?=\d)/i', $match[0]) ?: [] as $part) {
            preg_match('/^(\d+(?:\.\d+)?)\s*([a-z]*)/i', $part, $figure);

            if (preg_match(self::WEIGHT_OR_VOLUME, $figure[2] ?? '') === 1) {
                $weights++;
            } else {
                $pieces *= (float) ($figure[1] ?? 0);
            }
        }

        return $weights === 1 && floor($pieces) === $pieces && $pieces >= self::MIN && $pieces <= self::MAX ? (int) $pieces : null;
    }
}

<?php

namespace App\Modules\Organization\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Http\Requests\UpdateCurrencyRequest;
use App\Modules\Organization\Http\Resources\CurrencyResource;
use App\Modules\Organization\Models\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class CurrencyController extends Controller
{
    public function update(UpdateCurrencyRequest $request, Currency $currency): JsonResponse
    {
        $data = $request->validated();
        $makingDefault = ($data['is_default'] ?? false) === true && ! $currency->is_default;

        DB::transaction(function () use (&$data, $currency, $makingDefault) {
            if ($makingDefault) {
                // Every rate is stored as "this currency per 1 unit of the
                // current base". Switching the base means every other rate
                // has to be rebased against the new one, not just this row —
                // otherwise they'd silently keep meaning "per old base".
                $pivotRate = $data['exchange_rate_to_sar'] ?? $currency->exchange_rate_to_sar;

                abort_if(
                    $pivotRate === null,
                    422,
                    "Set {$currency->code}'s exchange rate before making it the base currency."
                );

                Currency::where('id', '!=', $currency->id)->get()->each(
                    fn (Currency $other) => $other->update([
                        'exchange_rate_to_sar' => $other->exchange_rate_to_sar !== null
                            ? $other->exchange_rate_to_sar / $pivotRate
                            : null,
                        'is_default' => false,
                    ])
                );

                $data['exchange_rate_to_sar'] = 1;
            }

            $currency->update($data);
        });

        return (new CurrencyResource($currency->fresh()))->response();
    }
}

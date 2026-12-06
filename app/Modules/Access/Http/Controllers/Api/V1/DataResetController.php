<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\TransactionalDataResetter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DataResetController extends Controller
{
    /**
     * Opened straight from the browser, so the secret key in the URL is the
     * only protection. Without a configured key the URL does not exist.
     */
    public function __invoke(Request $request, TransactionalDataResetter $resetter): JsonResponse
    {
        $key = (string) config('app.data_reset_key');

        abort_unless($key !== '' && hash_equals($key, (string) $request->query('key')), 404);

        Log::warning('Transactional data reset', ['ip' => $request->ip()]);

        $resetter->reset();

        return response()->json([
            'message' => 'All transactional data has been deleted.',
            'tables' => TransactionalDataResetter::TABLES,
        ]);
    }
}

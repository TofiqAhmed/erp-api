<?php

namespace App\Modules\TallySync\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Http\Requests\IngestTallyMastersRequest;
use App\Modules\TallySync\Http\Requests\IngestTallyVouchersRequest;
use App\Modules\TallySync\Http\Requests\PresenceTallyMastersRequest;
use App\Modules\TallySync\Http\Requests\PresenceTallyVouchersRequest;
use App\Modules\TallySync\Models\TallySyncEvent;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyCatalogSyncService;
use App\Modules\TallySync\Services\TallySupplierSyncService;
use App\Modules\TallySync\Services\TallySyncIngestService;
use App\Modules\TallySync\Services\TallySyncPresenceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TallySyncController extends Controller
{
    public const STREAM_AGENT = 'agent';

    /**
     * Tally masters the ERP catalogue (units, categories, products) is built from.
     */
    public const CATALOG_ENTITIES = ['unit', 'stock_group', 'stock_item'];

    /**
     * Tally masters the ERP suppliers are built from.
     */
    public const SUPPLIER_ENTITIES = ['ledger_group', 'ledger'];

    public function __construct(
        private readonly TallySyncIngestService $ingest,
        private readonly TallySyncPresenceService $presence,
        private readonly TallyCatalogSyncService $catalog,
        private readonly TallySupplierSyncService $suppliers,
    ) {}

    /**
     * Where the agent should resume: the last AlterID held per stream.
     */
    public function state(Request $request): JsonResponse
    {
        $validated = $request->validate(['company_name' => ['required', 'string', 'max:255']]);

        $states = TallySyncState::query()
            ->where('company_name', $validated['company_name'])
            ->get()
            ->keyBy('stream');

        $stream = fn (string $name): array => [
            'last_alter_id' => $states[$name]->last_alter_id ?? 0,
            'last_synced_at' => $states[$name]->last_synced_at ?? null,
            'last_error' => $states[$name]->last_error ?? null,
        ];

        return response()->json([
            'masters' => $stream(TallySyncState::STREAM_MASTERS),
            'vouchers' => $stream(TallySyncState::STREAM_VOUCHERS),
            'agent' => $stream(self::STREAM_AGENT),
        ]);
    }

    public function masters(IngestTallyMastersRequest $request): JsonResponse
    {
        $data = $request->validated();

        $result = $this->ingest->ingestMasters($data['batch_uuid'], $data['company_name'], $data['entity'], $data['records']);

        if ($result['status'] === 'applied') {
            // Items and ledgers resync only themselves; a changed unit or group can touch every one.
            $guids = in_array($data['entity'], ['stock_item', 'ledger'], true) ? array_column($data['records'], 'guid') : null;
            $this->rebuildFromMasters($data['company_name'], $data['entity'], $guids);
        }

        return response()->json($result);
    }

    /**
     * Bring the ERP records built from this kind of Tally master in line.
     *
     * @param  list<string>|null  $guids  Only these masters (null = all).
     */
    private function rebuildFromMasters(string $companyName, string $entity, ?array $guids): void
    {
        if (in_array($entity, self::CATALOG_ENTITIES, true)) {
            $this->catalog->sync($companyName, true, $guids);
        }

        if (in_array($entity, self::SUPPLIER_ENTITIES, true)) {
            $this->suppliers->sync($companyName, true, $guids);
        }
    }

    public function vouchers(IngestTallyVouchersRequest $request): JsonResponse
    {
        $data = $request->validated();

        return response()->json(
            $this->ingest->ingestVouchers($data['batch_uuid'], $data['company_name'], $data['records']),
        );
    }

    /**
     * Flag vouchers of one date that Tally no longer lists. Refuses an empty
     * list for a date that has rows, which is almost certainly a failed read,
     * unless the agent has checked it twice.
     */
    public function vouchersPresence(PresenceTallyVouchersRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->presenceResponse($this->presence->markVouchers($data['company_name'], $data['date'], $data['guids'], (bool) ($data['confirmed_empty'] ?? false)));
    }

    public function mastersPresence(PresenceTallyMastersRequest $request): JsonResponse
    {
        $data = $request->validated();

        $result = $this->presence->markMasters($data['company_name'], $data['entity'], $data['guids']);

        if ($result !== null) {
            $this->rebuildFromMasters($data['company_name'], $data['entity'], null);
        }

        return $this->presenceResponse($result);
    }

    /**
     * The agent reports in here every cycle so the ERP can show whether it is
     * alive and what it last complained about.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'error' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', 'array'],
            'events' => ['nullable', 'array', 'max:200'],
            'events.*.level' => ['required', 'in:info,warn,error'],
            'events.*.message' => ['required', 'string', 'max:500'],
            'events.*.at' => ['required', 'date'],
        ]);

        $state = TallySyncState::query()->firstOrCreate(
            ['company_name' => $validated['company_name'], 'stream' => self::STREAM_AGENT],
            ['last_alter_id' => 0],
        );
        $state->last_synced_at = now();
        $state->last_error = $validated['error'] ?? null;
        $state->details = $validated['status'] ?? $state->details;
        $state->save();

        $this->storeEvents($validated['company_name'], $validated['events'] ?? []);

        return response()->json(['status' => 'ok']);
    }

    /**
     * Count and exact amount total per voucher type for a date range, for
     * the agent to compare with Tally's own figures. Amounts are summed in
     * the database as decimals and returned as text so no digit is lost.
     */
    public function reconcile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $rows = TallyVoucher::query()
            ->where('company_name', $validated['company_name'])
            ->where('deleted_in_tally', false)
            ->whereBetween('voucher_date', [$validated['from'], $validated['to']])
            ->groupBy('voucher_type')
            ->orderBy('voucher_type')
            ->get(['voucher_type', DB::raw('COUNT(*) as voucher_count'), DB::raw('SUM(amount) as amount_total')]);

        return response()->json([
            'from' => $validated['from'],
            'to' => $validated['to'],
            'voucher_types' => $rows->map(fn (TallyVoucher $row): array => [
                'voucher_type' => $row->voucher_type,
                'count' => (int) $row->voucher_count,
                'amount_total' => (string) $row->amount_total,
            ])->all(),
        ]);
    }

    /**
     * Keep the relayed log lines, and drop the ones older than two weeks.
     *
     * @param  array<int, array{level: string, message: string, at: string}>  $events
     */
    private function storeEvents(string $companyName, array $events): void
    {
        if ($events !== []) {
            $now = now();

            TallySyncEvent::query()->insert(array_map(fn (array $event): array => [
                'company_name' => $companyName,
                'level' => $event['level'],
                'message' => $event['message'],
                'occurred_at' => Carbon::parse($event['at'])->utc()->toDateTimeString(),
                'created_at' => $now,
            ], $events));
        }

        TallySyncEvent::query()->where('occurred_at', '<', now()->subDays(14))->delete();
    }

    /**
     * @param  array{marked_deleted: int, restored: int, existing: int}|null  $result
     */
    private function presenceResponse(?array $result): JsonResponse
    {
        if ($result === null) {
            return response()->json(['message' => 'An empty list was refused: rows exist for it, so this looks like a failed read.'], 422);
        }

        return response()->json($result);
    }
}

<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallySyncEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Writes down whose work in Tally a batch brought: one line for each Tally
 * user, beside the agent's own log lines.
 */
class TallyUserActivityWriter
{
    /** How many voucher types or names a line spells out. */
    private const NAMED = 5;

    /**
     * @param  array<int, array<string, mixed>>  $records  As the agent sent them
     * @param  array<string, int>  $held  The AlterID the ERP held for each GUID before this batch
     */
    public function write(string $companyName, string $entity, array $records, array $held, ?CarbonInterface $at = null): void
    {
        collect($records)
            // The same AlterID means it was only read again; an older one is not applied. Neither is anyone's work.
            ->filter(fn (array $record): bool => ! isset($held[$record['guid']]) || $record['alter_id'] > $held[$record['guid']])
            ->groupBy(fn (array $record): string => $this->user($entity, $record['payload']))
            ->forget('')
            ->each(fn (Collection $mine, int|string $user) => TallySyncEvent::query()->create([
                'company_name' => $companyName,
                'level' => 'info',
                'message' => $this->message($entity, $mine, $held),
                'tally_user' => (string) $user,
                'entity' => $entity,
                'guids' => $mine->pluck('guid')->all(),
                'occurred_at' => $at ?? now(),
            ]));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function user(string $entity, array $payload): string
    {
        $names = $entity === 'voucher'
            ? [$payload['details']['alteredby'] ?? null, $payload['entered_by'] ?? null]
            : [$payload['alteredby'] ?? null, $payload['enteredby'] ?? null, $payload['createdby'] ?? null];

        foreach ($names as $name) {
            if (is_string($name) && trim($name) !== '') {
                return mb_substr(mb_strtoupper(trim($name)), 0, 255);
            }
        }

        return '';
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     * @param  array<string, int>  $held
     */
    private function message(string $entity, Collection $records, array $held): string
    {
        $new = $records->filter(fn (array $record): bool => ! isset($held[$record['guid']]))->count();
        $changed = $records->count() - $new;
        $counts = implode(', ', array_filter([$new ? "{$new} new" : null, $changed ? "{$changed} changed" : null]));
        $what = Str::plural(str_replace('_', ' ', $entity), $records->count());

        if ($entity !== 'voucher') {
            return Str::limit("{$counts} {$what}: ".$this->some($records->pluck('name')), 490);
        }

        $types = $records->countBy('voucher_type')->sortDesc()->map(fn (int $count, string $type): string => "{$type} {$count}")->values();
        $dates = collect([$records->min('voucher_date'), $records->max('voucher_date')])->unique()->implode(' to ');

        return Str::limit("{$counts} {$what}, dated {$dates}: ".$this->some($types), 490);
    }

    /**
     * @param  Collection<int, string>  $names
     */
    private function some(Collection $names): string
    {
        $more = $names->count() - self::NAMED;

        return $names->take(self::NAMED)->implode(', ').($more > 0 ? " and {$more} more" : '');
    }
}

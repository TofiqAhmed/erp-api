<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncEvent;
use App\Modules\TallySync\Models\TallyVoucher;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Whose work the agent's own lines are about. "masters: 1 new/changed
 * record(s) queued" names nobody, but what it queued reaches the ERP before
 * the agent's next line of that kind, and is written down there by user.
 */
class TallyAgentLineUsers
{
    /** The line carries the Tally PC's clock, the users' lines the server's. */
    private const CLOCK_SLACK_SECONDS = 30;

    public function __construct(private readonly TallyUserActivityWriter $writer) {}

    /**
     * @param  Collection<int, TallySyncEvent>  $events
     * @return array<int, list<string>> The Tally users by event id, for the lines that have any
     */
    public function of(string $companyName, Collection $events): array
    {
        $wanted = $events->filter(fn (TallySyncEvent $event): bool => $event->tally_user === null && $this->subject($event->message) !== null);

        if ($wanted->isEmpty()) {
            return [];
        }

        // Starts earlier, to see the lines sent together with the first.
        $lines = TallySyncEvent::query()->where('company_name', $companyName)
            ->whereBetween('occurred_at', [$wanted->min('occurred_at')->subHour(), $wanted->max('occurred_at')->addDay()])
            ->orderBy('occurred_at')->orderBy('id')->get(['id', 'message', 'tally_user', 'entity', 'guids', 'occurred_at']);
        [$work, $agent] = $lines->partition(fn (TallySyncEvent $line): bool => $line->tally_user !== null);

        $users = [];
        foreach ($this->sendings($agent) as ['about' => $about, 'lines' => $together, 'from' => $from, 'until' => $until]) {
            $brought = $work
                ->filter(fn (TallySyncEvent $line): bool => $line->occurred_at->gte($from) && $line->occurred_at->lt($until)
                    && ($about === 'masters' ? $line->entity !== 'voucher' : $line->entity === 'voucher' && str_contains($line->message, "dated {$about}:")))
                ->sortBy('id')->values();

            foreach ($this->share($together, $brought, fn (TallySyncEvent $line): int => count($line->guids ?? [])) as $id => $mine) {
                if ($mine->isNotEmpty()) {
                    $users[$id] = $mine->pluck('tally_user')->unique()->sort()->values()->all();
                }
            }
        }

        return array_intersect_key($users, $wanted->keyBy('id')->all());
    }

    /**
     * Write the users' lines for what the agent brought before they were
     * written on arrival, as far as the records still tell: one changed again
     * since is found only at its last change.
     */
    public function writePast(): void
    {
        TallySyncEvent::query()->whereNull('tally_user')->orderBy('occurred_at')->orderBy('id')
            ->get(['id', 'company_name', 'message', 'occurred_at'])
            ->groupBy('company_name')
            ->each(function (Collection $lines, string $companyName): void {
                $this->writePastMasters($companyName, $lines);
                $this->writePastVouchers($companyName, $lines);
            });
    }

    /**
     * @param  Collection<int, TallySyncEvent>  $lines
     */
    private function writePastMasters(string $companyName, Collection $lines): void
    {
        $previous = null;

        foreach ($lines as $line) {
            if (! preg_match('/^masters: \d+ .*\(AlterID now (\d+)\)/', $line->message, $match)) {
                continue;
            }

            $last = (int) $match[1];
            // Nothing tells where the first line's changes began, so only its last one is sure.
            TallyMaster::query()->where('company_name', $companyName)
                ->where('alter_id', '>', $previous ?? $last - 1)->where('alter_id', '<=', $last)
                ->get(['entity', 'guid', 'alter_id', 'name', 'payload', 'created_at', 'synced_at'])
                ->groupBy('entity')
                ->each(fn (Collection $masters, string $entity) => $this->writeHeld($companyName, $entity, $masters, $line->occurred_at));
            $previous = $last;
        }
    }

    /**
     * Only the days read because something changed: a first load or a
     * requested range brings old work in bulk.
     *
     * @param  Collection<int, TallySyncEvent>  $lines
     */
    private function writePastVouchers(string $companyName, Collection $lines): void
    {
        $days = $lines->filter(fn (TallySyncEvent $line): bool => preg_match('/^(today|changed day|sent) /', $line->message) === 1);

        foreach ($this->sendings($days) as ['about' => $date, 'lines' => $together, 'from' => $from, 'until' => $until]) {
            $vouchers = TallyVoucher::query()->where('company_name', $companyName)->where('voucher_date', $date)
                ->where('synced_at', '>=', $from)->where('synced_at', '<', $until)
                ->orderBy('alter_id')
                ->get(['guid', 'alter_id', 'voucher_type', 'voucher_date', 'payload', 'created_at', 'synced_at']);

            foreach ($this->share($together, $vouchers, fn (): int => 1) as $id => $mine) {
                $this->writeHeld($companyName, 'voucher', $mine, $together->firstWhere('id', $id)->occurred_at);
            }
        }
    }

    /**
     * @param  Collection<int, covariant TallyMaster|TallyVoucher>  $held
     */
    private function writeHeld(string $companyName, string $entity, Collection $held, CarbonInterface $at): void
    {
        // Written once only: the record was new to the ERP then.
        $changed = $held->reject(fn (TallyMaster|TallyVoucher $record): bool => $record->created_at->equalTo($record->synced_at));

        $this->writer->write(
            $companyName,
            $entity,
            $held->map(fn (TallyMaster|TallyVoucher $record): array => [
                ...$record->only(['guid', 'alter_id', 'name', 'voucher_type']),
                'voucher_date' => $record->voucher_date?->toDateString(),
                'payload' => $record->payload ?? [],
            ])->all(),
            $changed->mapWithKeys(fn (TallyMaster|TallyVoucher $record): array => [$record->guid => $record->alter_id - 1])->all(),
            $at,
        );
    }

    /**
     * The lines that queued something, grouped by what was sent together: two
     * reads of one day with no "sent" between them reach the ERP at once.
     *
     * @param  Collection<int, TallySyncEvent>  $agentLines  Oldest first
     * @return list<array{about: string, lines: Collection<int, TallySyncEvent>, from: CarbonInterface, until: CarbonInterface}>
     */
    private function sendings(Collection $agentLines): array
    {
        $groups = [];
        $open = [];

        foreach ($agentLines as $line) {
            if (str_starts_with($line->message, 'sent ')) {
                $open = [];

                continue;
            }

            $about = $this->subject($line->message);

            if ($about === null) {
                continue;
            }

            if (isset($open[$about])) {
                $groups[$about][$open[$about]][] = $line;
            } else {
                $groups[$about][] = [$line];
                $open[$about] = array_key_last($groups[$about]);
            }
        }

        $sendings = [];
        foreach ($groups as $about => $ofOne) {
            foreach ($ofOne as $index => $lines) {
                $until = isset($ofOne[$index + 1]) ? $ofOne[$index + 1][0]->occurred_at : end($lines)->occurred_at->addDay();
                $sendings[] = [
                    'about' => (string) $about,
                    'lines' => collect($lines),
                    'from' => $lines[0]->occurred_at->subSeconds(self::CLOCK_SLACK_SECONDS),
                    'until' => $until->subSeconds(self::CLOCK_SLACK_SECONDS),
                ];
            }
        }

        return $sendings;
    }

    /**
     * Divides what was sent together over its lines. They were queued in the
     * order of the lines, so each later line has the last of them, as many as
     * it says, and the first line the rest.
     *
     * @template T of TallySyncEvent|TallyVoucher
     *
     * @param  Collection<int, TallySyncEvent>  $lines
     * @param  Collection<int, T>  $brought  In the order they were queued
     * @param  callable(T): int  $size
     * @return array<int, Collection<int, T>> By the line's id, the first line first
     */
    private function share(Collection $lines, Collection $brought, callable $size): array
    {
        $shares = [];

        foreach ($lines->slice(1)->reverse() as $line) {
            preg_match('/(\d+) new\/changed/', $line->message, $match);
            $left = (int) $match[1];
            $mine = collect();

            while ($brought->isNotEmpty() && $size($brought->last()) <= $left) {
                $left -= $size($brought->last());
                $mine->prepend($brought->pop());
            }

            $shares[$line->id] = $mine;
        }

        $shares[$lines->first()->id] = $brought;

        return array_reverse($shares, true);
    }

    /**
     * What a line says was new or changed: 'masters', or the day of the vouchers.
     */
    private function subject(string $message): ?string
    {
        if (preg_match('/^masters: [1-9]\d* new\/changed/', $message)) {
            return 'masters';
        }

        return preg_match('/^[^:]*\b(\d{4}-\d\d-\d\d): \d+ voucher\(s\).*[ ,][1-9]\d* new\/changed/', $message, $match) ? $match[1] : null;
    }
}

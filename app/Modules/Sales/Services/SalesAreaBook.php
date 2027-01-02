<?php

namespace App\Modules\Sales\Services;

use App\Models\User;
use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesAreaAssignment;
use App\Modules\Sales\Models\SalesAreaCustomer;
use App\Modules\TallySync\Models\SalesmanCover;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes down whose a location is and which customers are in it. Nothing that
 * counted is removed here: it ends, so the history and earlier commissions stay.
 * Only customers said to have always been elsewhere are put right for all days.
 */
class SalesAreaBook
{
    /**
     * Gives locations to a salesman from a day on. What was to begin on that
     * day or later is cancelled, as a mistake put right.
     *
     * @param  Collection<int, SalesArea>  $areas
     */
    public function assign(Collection $areas, string $salesman, CarbonInterface $from, ?string $notes, User $user): void
    {
        DB::transaction(function () use ($areas, $salesman, $from, $notes, $user): void {
            $this->lock($areas);

            foreach ($areas as $area) {
                $cover = $area->assignments()->covers()->during($from, Carbon::parse('9999-12-31'))->first();
                if ($cover !== null) {
                    $this->refuse('from_date', "{$cover->salesman} covers {$area->name} until {$cover->to_date->format('d/m/Y')}. End that first, or start after it.");
                }

                $regular = $area->assignments()->regular()->where('cancelled', false)->get();
                $now = $regular->first(fn (SalesAreaAssignment $own): bool => $own->from_date <= $from && ($own->to_date === null || $own->to_date >= $from));
                $later = $regular->filter(fn (SalesAreaAssignment $own): bool => $own->from_date > $from);
                if ($now?->salesman === $salesman && $later->isEmpty()) {
                    $this->refuse('salesman', "{$area->name} is already {$salesman}'s.");
                }

                foreach ($later as $own) {
                    $this->cancel($own, $user);
                }
                if ($now !== null) {
                    $this->end($now, $from->copy()->subDay(), $user);
                }

                $area->assignments()->create(['salesman' => $salesman, 'from_date' => $from->toDateString(), 'notes' => $notes, 'created_by' => $user->id]);
            }
        });
    }

    /**
     * Lends locations to another salesman for some days. The first salesman
     * written down for a location counts for the days before that too, as with
     * its customers: leave of before the zones were entered can be added.
     *
     * @param  Collection<int, SalesArea>  $areas
     */
    public function cover(Collection $areas, string $salesman, CarbonInterface $from, CarbonInterface $to, ?string $notes, User $user): void
    {
        DB::transaction(function () use ($areas, $salesman, $from, $to, $notes, $user): void {
            $this->lock($areas);

            foreach ($areas as $area) {
                $regular = $area->assignments()->regular()->where('cancelled', false)->orderBy('from_date')->get();
                if ($regular->isEmpty()) {
                    $this->refuse('area_ids', "{$area->name} has no salesman yet, so nobody can cover for them. Choose one with Change salesman first.");
                }
                $holder = $regular->last(fn (SalesAreaAssignment $own): bool => $own->from_date <= $from) ?? $regular->first();
                if ($holder->to_date !== null && $holder->to_date < $to) {
                    $this->refuse('to_date', "{$area->name} is {$holder->salesman}'s only until {$holder->to_date->format('d/m/Y')}. Add a cover up to that day, and another for the days after it.");
                }
                if ($holder->salesman === $salesman) {
                    $this->refuse('salesman', "{$area->name} is {$salesman}'s own location.");
                }

                $other = $area->assignments()->covers()->during($from, $to)->first();
                if ($other !== null) {
                    $this->refuse('from_date', "{$other->salesman} already covers {$area->name} from {$other->from_date->format('d/m/Y')} to {$other->to_date->format('d/m/Y')}.");
                }

                // A day's sales can go to one salesman only.
                $whole = SalesmanCover::query()->during($area->company_name, $from, $to)->where('salesman', $holder->salesman)->first();
                if ($whole !== null) {
                    $this->refuse('from_date', "{$whole->covered_by} already covers all of {$holder->salesman}'s sales from {$whole->from_date->format('d/m/Y')} to {$whole->to_date->format('d/m/Y')}, in the commission report. Remove that first.");
                }

                $area->assignments()->create([
                    'salesman' => $salesman, 'covers_for' => $holder->salesman,
                    'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(), 'notes' => $notes, 'created_by' => $user->id,
                ]);
            }
        });
    }

    /**
     * Ends a cover with an earlier last day, or cancels all of it.
     */
    public function endCover(SalesAreaAssignment $cover, ?CarbonInterface $last, User $user): void
    {
        if ($last === null) {
            $this->cancel($cover, $user);
        } else {
            $this->end($cover, $last, $user);
        }
    }

    /**
     * Puts customers in a location, or in none. The first time counts for all
     * earlier days too; a move counts from today, unless it puts right what
     * was entered today. With $always they were there all along: where they
     * were put before was a mistake, and counts for no day.
     *
     * @param  list<string>  $guids
     */
    public function place(array $guids, ?SalesArea $area, User $user, bool $always = false): void
    {
        DB::transaction(function () use ($guids, $area, $user, $always): void {
            $rows = SalesAreaCustomer::query()->whereIn('tally_guid', $guids)->lockForUpdate()->get()->groupBy('tally_guid');

            foreach ($guids as $guid) {
                $earlier = $rows->get($guid, collect());
                $current = $earlier->firstWhere('to_date', null);

                if ($always) {
                    $earlier->each->delete();
                    $area?->customers()->create(['tally_guid' => $guid, 'from_date' => null, 'created_by' => $user->id]);

                    continue;
                }
                if ($current !== null && $current->sales_area_id === $area?->id) {
                    continue;
                }

                $from = $earlier->isEmpty() ? null : today()->toDateString();
                if ($current !== null) {
                    if ($current->created_at->isToday()) {
                        $from = $current->from_date?->toDateString();
                        $current->delete();
                    } else {
                        $current->update(['to_date' => today()->subDay()->toDateString()]);
                    }
                }

                $area?->customers()->create(['tally_guid' => $guid, 'from_date' => $from, 'created_by' => $user->id]);
            }
        });
    }

    private function end(SalesAreaAssignment $assignment, CarbonInterface $last, User $user): void
    {
        if ($last->lt($assignment->from_date)) {
            $this->cancel($assignment, $user);

            return;
        }

        $assignment->update(['to_date' => $last->toDateString(), 'closed_by' => $user->id, 'closed_at' => now()]);
    }

    private function cancel(SalesAreaAssignment $assignment, User $user): void
    {
        $assignment->update(['cancelled' => true, 'closed_by' => $user->id, 'closed_at' => now()]);
    }

    /**
     * So two people cannot give the same location away at once.
     *
     * @param  Collection<int, SalesArea>  $areas
     */
    private function lock(Collection $areas): void
    {
        SalesArea::query()->whereKey($areas->pluck('id'))->orderBy('id')->lockForUpdate()->get();
    }

    private function refuse(string $field, string $why): never
    {
        throw ValidationException::withMessages([$field => $why]);
    }
}

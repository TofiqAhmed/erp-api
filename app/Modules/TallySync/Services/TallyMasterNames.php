<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Follows a master through a change of name in Tally.
 *
 * Vouchers name their masters, and Tally does not send a voucher again when
 * one on it is renamed. So a master's earlier names are kept, and everything
 * written under one is moved to the name it has now.
 */
abstract class TallyMasterNames
{
    /** The kind of master, as tally_masters.entity has it. */
    protected const ENTITY = '';

    /** Where the earlier names are kept. */
    protected const TABLE = '';

    abstract protected function moveOne(string $companyName, string $old, string $new): void;

    /**
     * Takes note of the masters about to be written under another name.
     *
     * @param  list<array<string, mixed>>  $rows  With guid and name
     * @return array<string, string> the new name by the old one
     */
    public function renamed(string $companyName, array $rows): array
    {
        $held = TallyMaster::query()->whereIn('guid', array_column($rows, 'guid'))->pluck('name', 'guid');
        $renamed = [];

        foreach ($rows as $row) {
            $old = $held[$row['guid']] ?? null;

            if ($old !== null && $old !== $row['name']) {
                $renamed[$old] = $row['name'];
                DB::table(static::TABLE)->upsert(
                    [['company_name' => $companyName, 'name' => $old, 'guid' => $row['guid']]],
                    ['company_name', 'name'],
                    ['guid'],
                );
            }
        }

        return $renamed;
    }

    /**
     * Moves what is written under the old names to the new ones.
     *
     * @param  array<string, string>  $renamed
     */
    public function move(string $companyName, array $renamed): void
    {
        // Where one takes a name another one gives up, all step aside
        // first, so that the two are never under one name.
        if (array_intersect($renamed, array_keys($renamed)) !== []) {
            $aside = [];

            foreach (array_keys($renamed) as $old) {
                $aside[$old] = 'renaming-'.Str::uuid();
                $this->moveOne($companyName, (string) $old, $aside[$old]);
            }

            $renamed = array_combine($aside, $renamed);
        }

        foreach ($renamed as $old => $new) {
            $this->moveOne($companyName, (string) $old, $new);
        }
    }

    /**
     * Takes note of an earlier name that a change of name before this was
     * kept did not leave behind, and moves what is written under it.
     */
    public function remember(TallyMaster $master, string $old): void
    {
        DB::transaction(function () use ($master, $old): void {
            DB::table(static::TABLE)->upsert(
                [['company_name' => $master->company_name, 'name' => $old, 'guid' => $master->guid]],
                ['company_name', 'name'],
                ['guid'],
            );
            $this->move($master->company_name, [$old => $master->name]);
        });
    }

    /**
     * The present name of every master by each earlier name, leaving out a name
     * another one has now.
     *
     * @return array<string, string>
     */
    public function current(string $companyName): array
    {
        $old = DB::table(static::TABLE)->where('company_name', $companyName)->pluck('guid', 'name');

        if ($old->isEmpty()) {
            return [];
        }

        $items = fn () => TallyMaster::query()->where('company_name', $companyName)->where('entity', static::ENTITY);
        $names = $items()->whereIn('guid', $old->values())->pluck('name', 'guid');
        $taken = $items()->whereIn('name', $old->keys())->pluck('name')->flip();

        return $old
            ->reject(fn (string $guid, string $name): bool => $taken->has($name) || ! $names->has($guid))
            ->map(fn (string $guid): string => $names[$guid])
            ->all();
    }
}

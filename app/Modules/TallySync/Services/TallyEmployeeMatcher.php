<?php

namespace App\Modules\TallySync\Services;

use App\Modules\Hr\Models\Employee;
use Illuminate\Support\Collection;

/**
 * Finds the HR employee a Tally employee ledger is for. Tally names are
 * mostly the short form of the HR name ("HASSAN RASHID" for "HASSAN RASHID
 * RASHID AHMED") and spelt their own way ("WAHID BAKSH" for "WAHID BAKHSH",
 * "SAIFULLAH" for "SAIF ULLAH"), so names are compared word by word after
 * evening out the spelling.
 *
 * Strengths, best first:
 * - strong: the ledger's words open the employee's name (two words at least),
 * - likely: the ledger's words all appear in the employee's name, in order,
 * - possible: only the first name is the same.
 */
class TallyEmployeeMatcher
{
    public const STRONG = 'strong';

    public const LIKELY = 'likely';

    public const POSSIBLE = 'possible';

    /**
     * First names too common to suggest an employee by alone, as words() writes them.
     */
    private const COMMON_FIRST_NAMES = ['MUHAMAD', 'SYED', 'ABDUL', 'HAJI', 'SHEIKH'];

    /**
     * Spellings of one name, after doubled letters are made single.
     */
    private const ALIASES = [
        'MUHAMED' => 'MUHAMAD', 'MOHAMAD' => 'MUHAMAD', 'MOHAMED' => 'MUHAMAD', 'MOHD' => 'MUHAMAD', 'M' => 'MUHAMAD',
        'AHMAD' => 'AHMED', 'BAKSH' => 'BAKHSH', 'BAKHASH' => 'BAKHSH', 'BAKHS' => 'BAKHSH', 'HOSAIN' => 'HUSAIN',
        'MALK' => 'MALIK', 'DILAWAR' => 'DILAWER', 'REHMAN' => 'RAHMAN', 'ABDULREHMAN' => 'ABDULRAHMAN',
    ];

    /**
     * The employees a ledger may be for, best first.
     *
     * @param  Collection<int, Employee>  $employees
     * @return list<array{employee: Employee, strength: string}>
     */
    public function candidates(string $ledgerName, Collection $employees): array
    {
        $words = $this->words($ledgerName);

        if ($words === []) {
            return [];
        }

        $order = [self::STRONG => 0, self::LIKELY => 1, self::POSSIBLE => 2];

        return $employees
            ->map(fn (Employee $employee): ?array => ($strength = $this->strength($words, $this->words($employee->name))) === null
                ? null
                : ['employee' => $employee, 'strength' => $strength])
            ->filter()
            ->sortBy(fn (array $candidate): array => [$order[$candidate['strength']], $candidate['employee']->name])
            ->values()
            ->all();
    }

    /**
     * The one employee a ledger is surely for: the only strong match, with no
     * other employee matching as well as likely.
     *
     * @param  Collection<int, Employee>  $employees
     */
    public function sureMatch(string $ledgerName, Collection $employees): ?Employee
    {
        $close = array_values(array_filter($this->candidates($ledgerName, $employees), fn (array $candidate): bool => $candidate['strength'] !== self::POSSIBLE));

        return count($close) === 1 && $close[0]['strength'] === self::STRONG ? $close[0]['employee'] : null;
    }

    /**
     * @param  list<string>  $ledger
     * @param  list<string>  $employee
     */
    private function strength(array $ledger, array $employee): ?string
    {
        if ($employee === []) {
            return null;
        }

        if (count($ledger) >= 2 && ($this->opens($ledger, $employee) || $this->opensJoined($ledger, $employee))) {
            return self::STRONG;
        }

        if (count($ledger) >= 2 && $this->inOrder($ledger, $employee)) {
            return self::LIKELY;
        }

        // A first name many share ("Muhammad"), or one of three letters or fewer, says too little alone.
        if ($ledger[0] === $employee[0] && mb_strlen($ledger[0]) > 3 && ! in_array($ledger[0], self::COMMON_FIRST_NAMES, true)) {
            return self::POSSIBLE;
        }

        return null;
    }

    /**
     * @param  list<string>  $ledger
     * @param  list<string>  $employee
     */
    private function opens(array $ledger, array $employee): bool
    {
        return array_slice($employee, 0, count($ledger)) === $ledger;
    }

    /**
     * The same opening with the spaces left out, so "SAIFULLAH ABDUL" opens
     * "SAIF ULLAH ABDUL AZIZ", as long as it ends where one of the employee's
     * words does.
     *
     * @param  list<string>  $ledger
     * @param  list<string>  $employee
     */
    private function opensJoined(array $ledger, array $employee): bool
    {
        $joined = implode('', $ledger);
        $sofar = '';

        foreach ($employee as $word) {
            $sofar .= $word;

            if ($sofar === $joined) {
                return true;
            }

            if (! str_starts_with($joined, $sofar)) {
                return false;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $ledger
     * @param  list<string>  $employee
     */
    private function inOrder(array $ledger, array $employee): bool
    {
        $at = 0;

        foreach ($employee as $word) {
            if ($word === ($ledger[$at] ?? null) && ++$at === count($ledger)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A name as words with the spelling evened out: no titles or ledger
     * wording, letters only, doubled letters single, "EE" as "I", "OO" as "U",
     * and one spelling for each name in ALIASES.
     *
     * @return list<string>
     */
    public function words(string $name): array
    {
        $words = preg_split('/[^A-Z]+/', $this->personKey($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_map(function (string $word): string {
            $word = (string) preg_replace('/(.)\1+/', '$1', $word);
            $word = str_replace(['EE', 'OO'], ['I', 'U'], $word);

            return self::ALIASES[$word] ?? $word;
        }, $words));
    }

    /**
     * The name of the person a ledger or employee is: no "End of Service -"
     * in front, no "(Loan A/c)" or "Recovery" behind, no Mr./Mrs., single spaces, upper case.
     */
    public function personKey(string $name): string
    {
        $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5);
        $name = (string) preg_replace('/^\s*end\s+of\s+service\s*-\s*/i', '', $name);
        $name = (string) preg_replace('/\s*\([^)]*\)\s*$/', '', $name);
        $name = (string) preg_replace('/\s+recovery\s*$/i', '', $name);
        $name = (string) preg_replace('/^\s*(?:mrs|mr|ms|miss|dr|eng)(?:\.\s*|\s+)/i', '', $name);

        return mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', $name)));
    }
}

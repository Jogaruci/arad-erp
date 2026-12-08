<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

use Illuminate\Support\Facades\DB;

/**
 * Who is who: the employee record of a user, and whose leave / expenses a user may approve
 * (the people who report to the user's employee record, directly as manager or as an extra approver).
 */
final class HrAccess
{
    /** @var array<int, ?object> */
    private static array $employee = [];

    public static function employee(?object $user): ?object
    {
        if ($user === null) {
            return null;
        }
        $id = (int) $user->id;
        if (! array_key_exists($id, self::$employee)) {
            self::$employee[$id] = DB::table('hr_employees')->where('user_id', $id)->first();
        }

        return self::$employee[$id];
    }

    /** @return list<int> employee ids the user approves for */
    public static function team(?object $user): array
    {
        $me = self::employee($user);
        if ($me === null) {
            return [];
        }
        $direct = DB::table('hr_employees')->where('manager_id', $me->id)->pluck('id')->all();
        $extra = DB::table('hr_employee_approvers')->where('approver_id', $me->id)->pluck('employee_id')->all();

        return array_values(array_unique(array_map('intval', array_merge($direct, $extra))));
    }

    public static function approves(?object $user, int $employeeId, string $anyRight): bool
    {
        if ($user === null) {
            return false;
        }
        if ($user->can($anyRight)) {
            return true;
        }

        return in_array($employeeId, self::team($user), true);
    }

    /** Names of the people who approve for an employee (manager first). @return list<string> */
    public static function approverNames(int $employeeId): array
    {
        $e = DB::table('hr_employees')->where('id', $employeeId)->first(['manager_id']);
        $ids = array_filter(array_merge([$e?->manager_id], DB::table('hr_employee_approvers')->where('employee_id', $employeeId)->pluck('approver_id')->all()));

        return DB::table('hr_employees')->whereIn('id', $ids ?: [0])->pluck('name')->all();
    }
}

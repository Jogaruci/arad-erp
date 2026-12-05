<?php

declare(strict_types=1);

namespace App\Core\Http\Concerns;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Helpers for controllers that write to tables with optimistic locking.
 */
trait HandlesDatabaseWrites
{
    /**
     * UPDATE ... WHERE id = ? AND version = ?.
     * Throws a validation error if somebody saved the row in the meantime.
     *
     * @param array<string, mixed> $data
     */
    protected function updateVersioned(string $table, int $id, int $version, array $data, bool $bumpManually = false): void
    {
        if ($bumpManually) {
            $data['version'] = DB::raw('version + 1');
        }

        $affected = DB::table($table)->where('id', $id)->where('version', $version)->update($data);

        if ($affected === 0) {
            $exists = DB::table($table)->where('id', $id)->exists();
            throw ValidationException::withMessages([
                'general' => $exists
                    ? 'This record was changed by another user in the meantime. Reload the page and apply your changes again.'
                    : 'This record no longer exists.',
            ]);
        }
    }

    /**
     * Runs a write and turns database errors into a readable validation message.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function guardWrite(callable $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (QueryException $e) {
            throw ValidationException::withMessages(['general' => $this->friendlyDbError($e)]);
        }
    }

    protected function friendlyDbError(QueryException $e): string
    {
        $state = $e->errorInfo[0] ?? $e->getCode();

        return match ((string) $state) {
            '23503' => 'This record is used by other records and cannot be deleted. Deactivate it instead.',
            '23505' => 'A record with this value already exists.',
            '23514', '42501' => $this->databaseMessage($e) ?? 'The change was rejected by a data rule.',
            default => throw $e,
        };
    }

    /** First line of the PostgreSQL error raised by our triggers. */
    private function databaseMessage(QueryException $e): ?string
    {
        $text = (string) ($e->errorInfo[2] ?? $e->getMessage());
        if (preg_match('/ERROR:\s+(.+)/', $text, $m)) {
            return trim(strtok($m[1], "\n"));
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Database\Concerns;

use App\Core\Database\StaleRecordException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Optimistic locking for Eloquent models with an integer "version" column.
 *
 * UPDATE ... WHERE id = ? AND version = <version that was loaded>.
 * If someone else saved the record in the meantime, 0 rows are updated and
 * StaleRecordException is thrown; the UI then shows who changed what and lets
 * the user choose which values to keep. The database trigger erp_bump_version()
 * increments the version, so it cannot be skipped.
 */
trait HasOptimisticLock
{
    protected function performUpdate(Builder $query)
    {
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $dirty = $this->getDirty();
        unset($dirty['version']);

        if (count($dirty) > 0) {
            $expected = (int) $this->getOriginal('version');

            $affected = $this->setKeysForSaveQuery($query)
                ->where('version', $expected)
                ->update($dirty);

            if ($affected === 0) {
                throw new StaleRecordException(static::class, $this->getKey(), $expected);
            }

            $this->setAttribute('version', $expected + 1);
            $this->syncChanges();
            $this->fireModelEvent('updated', false);
        }

        return true;
    }
}

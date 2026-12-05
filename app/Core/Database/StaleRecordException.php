<?php

declare(strict_types=1);

namespace App\Core\Database;

use RuntimeException;

/** Thrown when a record was changed by someone else since it was loaded. */
final class StaleRecordException extends RuntimeException
{
    public function __construct(
        public readonly string $model,
        public readonly mixed $key,
        public readonly int $expectedVersion,
    ) {
        parent::__construct(sprintf(
            '%s #%s was changed by another user (expected version %d).',
            class_basename($model),
            (string) $key,
            $expectedVersion
        ));
    }
}

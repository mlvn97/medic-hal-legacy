<?php

declare(strict_types=1);

namespace App\Domain\Repository;

interface AppointmentWriteLock
{
    /**
     * Keeps the reads and writes in a booking operation exclusive.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function withWriteLock(callable $operation): mixed;
}

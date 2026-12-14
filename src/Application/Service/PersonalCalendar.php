<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Domain\Model\TimeSlot;

interface PersonalCalendar
{
    /** @return list<TimeSlot> */
    public function getBusySlots(string $practitionerId, TimeSlot $range): array;
}

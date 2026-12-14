<?php

declare(strict_types=1);

use App\Application\Common\EnterpriseServiceMeshMediator;
use App\Application\Service\AppointmentService;
use App\Application\Service\PersonalCalendar;
use App\Domain\Model\TimeSlot;
use App\Domain\Repository\AppointmentRepositoryInterface;
use App\Domain\Repository\AvailabilityRepositoryInterface;
use App\Domain\Repository\PatientRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;
use App\Domain\Service\SlotCalculatorService;
use App\Infrastructure\Bootstrap;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Router;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $database, $practitioner, $patient, $start, $ready, $otherReady] = $argv;
$calendar = new class($ready, $otherReady) implements PersonalCalendar {
    public function __construct(private string $ready, private string $otherReady)
    {
    }

    public function getBusySlots(string $practitionerId, TimeSlot $range): array
    {
        // Without a booking lock, both requests reach this point after passing the conflict check.
        touch($this->ready);
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            clearstatcache(true, $this->otherReady);
            if (is_file($this->otherReady)) {
                break;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        return [];
    }
};

$container = Bootstrap::createContainer($database);
$container->instance(AppointmentService::class, new AppointmentService(
    appointmentRepository: $container->get(AppointmentRepositoryInterface::class),
    practitionerRepository: $container->get(PractitionerRepositoryInterface::class),
    patientRepository: $container->get(PatientRepositoryInterface::class),
    availabilityRepository: $container->get(AvailabilityRepositoryInterface::class),
    slotCalculatorService: $container->get(SlotCalculatorService::class),
    serviceMeshMediator: $container->get(EnterpriseServiceMeshMediator::class),
    personalCalendar: $calendar
));
$response = $container->get(Router::class)->dispatch(new Request('POST', '/api/appointments', bodyParams: [
    'practitioner_id' => $practitioner,
    'patient_id' => $patient,
    'start_time' => $start,
    'duration_minutes' => 30,
]));
echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getData()], JSON_THROW_ON_ERROR);

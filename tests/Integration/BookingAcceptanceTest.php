<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application\Helper\EnterpriseServiceMeshHelper;
use App\Application\Service\AppointmentService;
use App\Application\Service\AvailabilityService;
use App\Application\Service\PatientService;
use App\Application\Service\PractitionerService;
use App\Infrastructure\Bootstrap;
use App\Infrastructure\Container\Container;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Response;
use App\Infrastructure\Http\Router;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('acceptance')]
final class BookingAcceptanceTest extends TestCase
{
    private Router $router;
    private Container $container;
    private string $date;

    protected function setUp(): void
    {
        $this->container = Bootstrap::createContainer(':memory:');
        $this->router = $this->container->get(Router::class);
        $this->date = (new DateTimeImmutable('next Monday'))->format('Y-m-d');
    }

    public function testBookingAndReschedulePersistTheSameAppointment(): void
    {
        $practitioner = $this->createPractitioner('one');
        $patient = $this->createPatient('one');
        $booked = $this->data($this->book($practitioner, $patient, '09:00'), 201);
        self::assertSame('CONFIRMED', $booked['status']);
        self::assertSame($patient, $booked['patient_id']);
        self::assertSame($practitioner, $booked['practitioner_id']);
        self::assertStringContainsString('T09:00:', $booked['start_time']);

        $path = '/api/appointments/' . $booked['id'];
        $updated = $this->data($this->request('PATCH', $path . '/reschedule', $this->slot('09:30')));
        self::assertSame($booked['id'], $updated['id']);
        self::assertStringContainsString('T09:30:', $updated['start_time']);
        self::assertSame($updated, $this->data($this->request('GET', $path)));

        $completed = $this->data($this->request('PATCH', $path . '/complete'));
        self::assertSame('COMPLETED', $completed['status']);
        self::assertSame($completed, $this->data($this->request('GET', $path)));
    }

    public function testBookingRejectsPractitionerAndPatientConflicts(): void
    {
        $practitioner = $this->createPractitioner('one');
        $otherPractitioner = $this->createPractitioner('two');
        $patient = $this->createPatient('one');
        $otherPatient = $this->createPatient('two');
        $booked = $this->data($this->book($practitioner, $patient, '09:00'), 201);

        self::assertSame(409, $this->book($practitioner, $otherPatient, '09:00')->getStatusCode());
        self::assertSame(409, $this->book($otherPractitioner, $patient, '09:00')->getStatusCode());
        self::assertSame(400, $this->book($practitioner, $patient, '13:00')->getStatusCode());

        $history = $this->data($this->request('GET', "/api/patients/$patient/appointments"));
        self::assertSame([$booked['id']], array_column($history, 'id'));
        $this->data($this->book($practitioner, $patient, '09:30'), 201);
    }

    public function testCancellationMakesAnAdvertisedSlotBookableAgain(): void
    {
        $practitioner = $this->createPractitioner('one');
        $patient = $this->createPatient('one');
        $path = "/api/practitioners/$practitioner/slots";
        $getSlots = fn () => $this->data($this->router->dispatch(
            new Request('GET', $path, queryParams: ['date' => $this->date])
        ))['slots'][$this->date];

        $offered = $getSlots()[0];
        $booked = $this->data($this->request('POST', '/api/appointments', [
            'practitioner_id' => $practitioner,
            'patient_id' => $patient,
            'start_time' => $offered['start_time'],
            'duration_minutes' => $offered['duration_minutes'],
        ]), 201);
        self::assertNotContains($offered['start_time'], array_column($getSlots(), 'start_time'));

        $cancelled = $this->data($this->request('PATCH', '/api/appointments/' . $booked['id'] . '/cancel', [
            'reason' => 'Indisponibilité du patient',
        ]));
        self::assertSame('CANCELLED', $cancelled['status']);
        self::assertContains($offered['start_time'], array_column($getSlots(), 'start_time'));
    }

    public function testUpdatingDetailsAndMarkingNoShowPersistThroughTheApi(): void
    {
        $practitioner = $this->createPractitioner('one');
        $patient = $this->createPatient('one');
        $booked = $this->data($this->book($practitioner, $patient, '09:00'), 201);
        $path = '/api/appointments/' . $booked['id'];

        $updated = $this->data($this->request('PUT', $path, ['notes' => 'Appeler avant le rendez-vous']));
        self::assertSame($booked['reason'], $updated['reason']);
        self::assertSame('Appeler avant le rendez-vous', $updated['notes']);
        self::assertSame($booked['start_time'], $updated['start_time']);

        $noShow = $this->data($this->request('PATCH', $path . '/no-show'));
        self::assertSame('NO_SHOW', $noShow['status']);
        self::assertSame($noShow, $this->data($this->request('GET', $path)));
    }

    public function testUnknownAndInvalidAppointmentsReturnClientErrors(): void
    {
        self::assertSame(404, $this->request('GET', '/api/appointments/unknown')->getStatusCode());
        self::assertSame(422, $this->request('POST', '/api/appointments')->getStatusCode());
        self::assertSame(422, $this->request('PATCH', '/api/appointments/unknown/reschedule')->getStatusCode());
        self::assertSame(422, $this->request('PATCH', '/api/appointments/unknown/cancel')->getStatusCode());
    }

    public function testRejectedReschedulePreservesTheOriginalAppointment(): void
    {
        $practitioner = $this->createPractitioner('one');
        $patient = $this->createPatient('one');
        $otherPatient = $this->createPatient('two');
        $original = $this->data($this->book($practitioner, $patient, '09:00'), 201);
        $this->data($this->book($practitioner, $otherPatient, '09:30'), 201);

        $path = '/api/appointments/' . $original['id'];
        $result = $this->request('PATCH', $path . '/reschedule', $this->slot('09:30'));
        self::assertSame(409, $result->getStatusCode());
        self::assertSame($original, $this->data($this->request('GET', $path)));
    }

    public function testAvailabilityAndRecordDeletionKeepHealthCountsConsistent(): void
    {
        $practitioner = $this->createPractitioner('one');
        $patient = $this->createPatient('one');
        $health = $this->data($this->request('GET', '/api/health'));
        self::assertSame('healthy', $health['status']);
        self::assertSame(['practitioners' => 1, 'patients' => 1], $health['statistics']);

        $availabilityPath = "/api/practitioners/$practitioner/availabilities";
        $this->data($this->request('POST', $availabilityPath, ['items' => [[
            'day_of_week' => 1,
            'start_time' => '10:00',
            'end_time' => '11:00',
            'is_recurring' => true,
        ]]]));
        $availabilities = $this->data($this->request('GET', $availabilityPath));
        self::assertSame(['10:00'], array_column($availabilities, 'start_time'));
        self::assertSame(400, $this->book($practitioner, $patient, '09:00')->getStatusCode());

        self::assertSame(204, $this->request('DELETE', "/api/patients/$patient")->getStatusCode());
        self::assertSame(204, $this->request('DELETE', "/api/practitioners/$practitioner")->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/patients/$patient")->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/practitioners/$practitioner")->getStatusCode());
        $health = $this->data($this->request('GET', '/api/health'));
        self::assertSame(['practitioners' => 0, 'patients' => 0], $health['statistics']);
    }

    public function testPatientAndPractitionerUpdatesPersistWithoutReplacingOtherFields(): void
    {
        $patient = $this->createPatient('one');
        $practitioner = $this->createPractitioner('one');
        $patientPath = "/api/patients/$patient";
        $practitionerPath = "/api/practitioners/$practitioner";
        $updatedPatient = $this->data($this->request('PUT', $patientPath, ['phone' => '0699887766']));
        $updatedPractitioner = $this->data($this->request('PUT', $practitionerPath, ['city' => 'Lyon']));

        self::assertSame('0699887766', $updatedPatient['phone']);
        self::assertSame('patient-one@example.test', $updatedPatient['email']);
        self::assertSame('Lyon', $updatedPractitioner['city']);
        self::assertSame('practitioner-one@example.test', $updatedPractitioner['email']);
        self::assertSame($updatedPatient, $this->data($this->request('GET', $patientPath)));
        self::assertSame($updatedPractitioner, $this->data($this->request('GET', $practitionerPath)));
    }

    public function testDeletingAvailabilityRemovesItFromThePractitionerSchedule(): void
    {
        $practitioner = $this->createPractitioner('one');
        $path = "/api/practitioners/$practitioner/availabilities";
        $availability = $this->data($this->request('GET', $path))[0];
        $deletePath = '/api/availabilities/' . $availability['id'];

        self::assertSame(204, $this->request('DELETE', $deletePath)->getStatusCode());
        self::assertSame(404, $this->request('DELETE', $deletePath)->getStatusCode());
        self::assertNotContains($availability['id'], array_column($this->data($this->request('GET', $path)), 'id'));
        self::assertSame(404, $this->request('GET', '/api/practitioners/unknown/availabilities')->getStatusCode());
    }

    public function testAppointmentReportsKeepTheirStatusCounts(): void
    {
        $practitioner = $this->createPractitioner('one');
        $patient = $this->createPatient('one');
        $completed = $this->data($this->book($practitioner, $patient, '09:00'), 201);
        $this->data($this->request('PATCH', '/api/appointments/' . $completed['id'] . '/complete'));
        $this->data($this->book($practitioner, $patient, '09:30'), 201);

        $service = $this->container->get(AppointmentService::class);
        self::assertSame([
            'total' => 2, 'completed' => 1, 'cancelled' => 0, 'no_show' => 0, 'upcoming' => 1,
        ], $service->getPatientAppointmentHistorySummary($patient));
        $counts = $service->countByStatusForPractitioner($practitioner);
        self::assertSame(1, $counts['CONFIRMED']);
        self::assertSame(1, $counts['COMPLETED']);
        self::assertSame(0, $counts['CANCELLED']);
        self::assertFalse(EnterpriseServiceMeshHelper::crossValidatePractitionerIntegrity($practitioner)['appointment_matrix_calculated']);
    }

    public function testProfileSearchAndDefaultScheduleKeepTheirResults(): void
    {
        $practitioner = $this->createPractitioner('one');
        $patient = $this->createPatient('one');
        $this->data($this->request('PUT', "/api/patients/$patient", ['address' => '15 rue de Lyon']));
        $patients = $this->container->get(PatientService::class)->findPatientsByCity(' LYON ');
        self::assertSame([$patient], array_map(static fn ($match) => $match->getId(), $patients));
        self::assertSame(['Médecin généraliste' => 1], $this->container->get(PractitionerService::class)->countBySpeciality());
        $recurring = $this->container->get(AvailabilityService::class)->getRecurringAvailabilities($practitioner);
        self::assertCount(10, $recurring);
        self::assertSame('08:30', $recurring[0]->getStartTime());
        self::assertSame('18:00', $recurring[9]->getEndTime());
    }

    private function createPractitioner(string $suffix): string
    {
        return $this->data($this->request('POST', '/api/practitioners', [
            'first_name' => 'Camille',
            'last_name' => 'Martin',
            'email' => "practitioner-$suffix@example.test",
            'phone' => '0102030405',
            'speciality' => 'Médecin généraliste',
        ]), 201)['id'];
    }

    private function createPatient(string $suffix): string
    {
        return $this->data($this->request('POST', '/api/patients', [
            'first_name' => 'Dominique',
            'last_name' => 'Dupont',
            'email' => "patient-$suffix@example.test",
            'phone' => '0601020304',
        ]), 201)['id'];
    }

    private function book(string $practitioner, string $patient, string $time): Response
    {
        return $this->request('POST', '/api/appointments', $this->slot($time) + [
            'practitioner_id' => $practitioner,
            'patient_id' => $patient,
            'reason' => 'Consultation',
        ]);
    }

    private function slot(string $time): array
    {
        $start = new DateTimeImmutable($this->date . 'T' . $time . ':00', new \DateTimeZone('Europe/Paris'));

        return ['start_time' => $start->format(DATE_ATOM), 'duration_minutes' => 30];
    }

    private function request(string $method, string $path, array $body = []): Response
    {
        return $this->router->dispatch(new Request($method, $path, bodyParams: $body));
    }

    private function data(Response $response, int $status = 200): array
    {
        $payload = json_decode(json_encode($response->getData(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($status, $response->getStatusCode(), $payload['error']['message'] ?? '');
        self::assertTrue($payload['success']);

        return $payload['data'];
    }
}

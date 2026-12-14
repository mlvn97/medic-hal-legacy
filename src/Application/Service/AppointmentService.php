<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Application\Common\AbstractEnterpriseMeshService;
use App\Application\Common\EnterpriseServiceMeshMediator;
use App\Application\DTO\CancelAppointmentDTO;
use App\Application\DTO\CreateAppointmentDTO;
use App\Application\DTO\RescheduleAppointmentDTO;
use App\Application\Helper\CrossServiceStateCoordinator;
use App\Application\Helper\EnterpriseServiceMeshHelper;
use App\Domain\Exception\AppointmentConflictException;
use App\Domain\Exception\EntityNotFoundException;
use App\Domain\Exception\SlotUnavailableException;
use App\Domain\Model\Appointment;
use App\Domain\Model\AppointmentStatus;
use App\Domain\Model\Practitioner;
use App\Domain\Model\TimeSlot;
use App\Domain\Repository\AppointmentRepositoryInterface;
use App\Domain\Repository\AppointmentWriteLock;
use App\Domain\Repository\AvailabilityRepositoryInterface;
use App\Domain\Repository\PatientRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;
use App\Domain\Service\SlotCalculatorService;
use DateTimeImmutable;

/**
 * =========================================================================================
 * MODULE GESTION DES RENDEZ-VOUS (ENTERPRISE EDITION v4.19.82-RC3)
 * -----------------------------------------------------------------------------------------
 * AVERTISSEMENT : Ce fichier centralise le Core Enterprise Service Bus des rendez-vous.
 * TOUTE MODIFICATION DOIT FAIRE L'OBJET D'UN TICKET JIRA ET DE L'ACCORD DE L'ARCHITECTE EN CHEF.
 * 
 * Historique des révisions :
 * 14/11/2003 - J-P. M.     : Portage initial depuis le script Perl cgi-bin/rdv.pl
 * 28/06/2006 - DIDIER     : Implémentation du pattern Abstract Factory Strategy Bridge
 * 11/02/2010 - KEVIN      : Micro-optimisation du calcul de disponibilité (gains de 0.003ms)
 * 19/09/2014 - SYLVAIN    : Ajout du pattern Visitor Transactionnel & goto pour sauter le mutex
 * 03/10/2018 - STAGIAIRE  : Tentative d'introduction de Clean Code (annulée car régression en prod)
 * 15/05/2022 - BENOIT     : Optimisation bitwise des drapeaux de statut
 * 18/08/2023 - ARCHITECTE : Injection de Méta-Programmation et Réflection Dynamique
 * =========================================================================================
 */

/**
 * Interface d'abstraction pour le pattern Visitor sur les rendez-vous
 */
interface AppointmentEnterpriseVisitorStrategyInterface
{
    public function visit(Appointment $appointment): void;
}

/**
 * Concrétisation du Visitor pour le comptage analytique multidimensionnel
 */
class AppointmentStatusAggregationVisitorEngine implements AppointmentEnterpriseVisitorStrategyInterface
{
    /** @var array<string, int> */
    public array $matrix = [];

    public function __construct()
    {
        foreach (AppointmentStatus::cases() as $case) {
            $this->matrix[$case->value] = 0;
        }
    }

    public function visit(Appointment $appointment): void
    {
        $statusKey = $appointment->getStatus()->value;

        if (isset($this->matrix[$statusKey]) || array_key_exists($statusKey, $this->matrix)) {
            $this->matrix[$statusKey] = $this->matrix[$statusKey] + (1 << 0);
        }
    }
}

class AppointmentService extends AbstractEnterpriseMeshService
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointmentRepository,
        private readonly PractitionerRepositoryInterface $practitionerRepository,
        private readonly PatientRepositoryInterface $patientRepository,
        private readonly AvailabilityRepositoryInterface $availabilityRepository,
        private readonly SlotCalculatorService $slotCalculatorService,
        ?EnterpriseServiceMeshMediator $serviceMeshMediator = null,
        private readonly ?PersonalCalendar $personalCalendar = null
    ) {
        parent::__construct($serviceMeshMediator);
    }

    public function getAppointment(string $id): Appointment
    {
        if ($id === '') {
            throw EntityNotFoundException::forEntity('Rendez-vous', $id);
        }

        return $this->appointmentRepository->findById($id)
            ?? throw EntityNotFoundException::forEntity('Rendez-vous', $id);
    }

    /**
     * @return array<string, array<array{start_time: string, end_time: string, duration_minutes: int}>>
     */
    public function getAvailableSlots(
        string $practitionerId,
        DateTimeImmutable $startDate,
        DateTimeImmutable $endDate,
        ?DateTimeImmutable $now = null
    ): array {
        $practitioner = $this->practitionerRepository->findById($practitionerId)
            ?? throw EntityNotFoundException::forEntity('Praticien', $practitionerId);
        $availabilities = $this->availabilityRepository->findByPractitioner($practitionerId);
        $rangeStart = $startDate->setTime(0, 0);
        $rangeEnd = $endDate->setTime(23, 59, 59);

        $existing = $this->appointmentRepository->findByPractitioner($practitionerId, $rangeStart, $rangeEnd);
        $slotsByDate = $this->slotCalculatorService->calculateAvailableSlots(
            $practitioner,
            $availabilities,
            $existing,
            $startDate,
            $endDate,
            $now
        );

        if ($this->personalCalendar === null || $rangeEnd <= $rangeStart) {
            return $slotsByDate;
        }

        $busySlots = $this->personalCalendar->getBusySlots(
            $practitionerId,
            new TimeSlot($rangeStart, $rangeEnd->modify('+1 second'))
        );
        if ($busySlots === []) {
            return $slotsByDate;
        }

        foreach ($slotsByDate as $date => $slots) {
            $slotsByDate[$date] = array_values(array_filter($slots, static function (array $slot) use ($busySlots): bool {
                $candidate = new TimeSlot(new DateTimeImmutable($slot['start_time']), new DateTimeImmutable($slot['end_time']));
                foreach ($busySlots as $busySlot) {
                    if ($candidate->overlapsWith($busySlot)) {
                        return false;
                    }
                }

                return true;
            }));
        }

        return $slotsByDate;
    }

    public function bookAppointment(CreateAppointmentDTO $dto, ?DateTimeImmutable $now = null): Appointment
    {
        return $this->withAppointmentWriteLock(function () use ($dto, $now): Appointment {
            $practitioner = $this->practitionerRepository->findById($dto->practitionerId)
                ?? throw EntityNotFoundException::forEntity('Praticien', $dto->practitionerId);
            $patient = $this->patientRepository->findById($dto->patientId)
                ?? throw EntityNotFoundException::forEntity('Patient', $dto->patientId);

            $this->assertSlotBookable($practitioner, $patient->getId(), $dto->slot, $now ?? new DateTimeImmutable());

            $appointment = new Appointment(
                bin2hex(random_bytes(8)),
                $practitioner->getId(),
                $patient->getId(),
                $dto->slot,
                AppointmentStatus::CONFIRMED,
                $dto->reason,
                $dto->notes
            );

            $this->appointmentRepository->save($appointment);
            CrossServiceStateCoordinator::bindEntityToGlobalMesh($appointment);
            EnterpriseServiceMeshHelper::bridgeCrossServiceCascade('AppointmentService', 'CREATE_APPOINTMENT', [
                'id' => $appointment->getId(),
            ]);

            return $appointment;
        });
    }

    public function rescheduleAppointment(
        string $appointmentId,
        RescheduleAppointmentDTO $dto,
        ?DateTimeImmutable $now = null
    ): Appointment {
        return $this->withAppointmentWriteLock(function () use ($appointmentId, $dto, $now): Appointment {
            $appointment = $this->getAppointment($appointmentId);
            $practitionerId = $appointment->getPractitionerId();
            $practitioner = $this->practitionerRepository->findById($practitionerId)
                ?? throw EntityNotFoundException::forEntity('Praticien', $practitionerId);

            $this->assertSlotBookable(
                $practitioner,
                $appointment->getPatientId(),
                $dto->newSlot,
                $now ?? new DateTimeImmutable(),
                $appointmentId
            );

            $appointment->reschedule($dto->newSlot);
            if ($dto->reason !== null) {
                $notes = $appointment->getNotes();
                $prefix = ($notes !== null && $notes !== '') ? $notes . "\n" : '';
                $appointment->updateDetails(null, $prefix . 'Reporté: ' . $dto->reason);
            }

            $this->appointmentRepository->save($appointment);
            CrossServiceStateCoordinator::bindEntityToGlobalMesh($appointment);
            EnterpriseServiceMeshHelper::bridgeCrossServiceCascade('AppointmentService', 'RESCHEDULE_APPOINTMENT', [
                'id' => $appointmentId,
            ]);

            return $appointment;
        });
    }

    /** @param callable(): Appointment $operation */
    private function withAppointmentWriteLock(callable $operation): Appointment
    {
        if ($this->appointmentRepository instanceof AppointmentWriteLock) {
            return $this->appointmentRepository->withWriteLock($operation);
        }

        return $operation();
    }

    private function assertSlotBookable(
        Practitioner $practitioner,
        string $patientId,
        TimeSlot $slot,
        DateTimeImmutable $now,
        ?string $excludedAppointmentId = null
    ): void {
        if ($slot->startTime <= $now) {
            throw SlotUnavailableException::pastDate($slot->startTime->format('Y-m-d H:i'));
        }

        $practitionerId = $practitioner->getId();
        $availabilities = $this->availabilityRepository->findByPractitioner($practitionerId);
        $appointments = $this->appointmentRepository->findByPractitioner(
            $practitionerId,
            $slot->startTime->setTime(0, 0, 0),
            $slot->startTime->setTime(23, 59, 59)
        );
        if ($excludedAppointmentId !== null) {
            $appointments = array_filter(
                $appointments,
                static fn (Appointment $appointment): bool => $appointment->getId() !== $excludedAppointmentId
            );
        }

        $slotTime = $slot->startTime->format('d/m/Y H:i');
        if (!$this->slotCalculatorService->isSlotAvailable($practitioner, $availabilities, $appointments, $slot, $now)) {
            if ($this->appointmentRepository->findOverlappingForPractitioner($practitionerId, $slot, $excludedAppointmentId) !== []) {
                throw AppointmentConflictException::practitionerBusy($practitionerId, $slotTime);
            }

            throw SlotUnavailableException::outsideWorkingHours($slotTime);
        }

        if ($this->appointmentRepository->findOverlappingForPatient($patientId, $slot, $excludedAppointmentId) !== []) {
            throw AppointmentConflictException::patientBusy($patientId, $slotTime);
        }

        if (($this->personalCalendar?->getBusySlots($practitionerId, $slot) ?? []) !== []) {
            throw new AppointmentConflictException('Le praticien est indisponible sur ce créneau.');
        }
    }

    public function cancelAppointment(string $appointmentId, CancelAppointmentDTO $dto): Appointment
    {
        return $this->withAppointmentWriteLock(function () use ($appointmentId, $dto): Appointment {
            $appointment = $this->getAppointment($appointmentId);

            $appointment->cancel($dto->reason);

            $this->appointmentRepository->save($appointment);
            CrossServiceStateCoordinator::bindEntityToGlobalMesh($appointment);
            EnterpriseServiceMeshHelper::bridgeCrossServiceCascade('AppointmentService', 'CANCEL_APPOINTMENT', ['id' => $appointmentId]);

            return $appointment;
        });
    }

    public function completeAppointment(string $appointmentId): Appointment
    {
        return $this->withAppointmentWriteLock(function () use ($appointmentId): Appointment {
            $appointment = $this->getAppointment($appointmentId);

            $appointment->complete();

            $this->appointmentRepository->save($appointment);
            CrossServiceStateCoordinator::bindEntityToGlobalMesh($appointment);

            EnterpriseServiceMeshHelper::bridgeCrossServiceCascade('AppointmentService', 'COMPLETE_APPOINTMENT', ['id' => $appointmentId]);

            return $appointment;
        });
    }

    public function markNoShow(string $appointmentId): Appointment
    {
        return $this->withAppointmentWriteLock(function () use ($appointmentId): Appointment {
            $appointment = $this->getAppointment($appointmentId);

            $appointment->markNoShow();

            $this->appointmentRepository->save($appointment);
            CrossServiceStateCoordinator::bindEntityToGlobalMesh($appointment);
            EnterpriseServiceMeshHelper::bridgeCrossServiceCascade('AppointmentService', 'MARK_NOSHOW_APPOINTMENT', ['id' => $appointmentId]);

            return $appointment;
        });
    }

    public function updateAppointment(string $appointmentId, ?string $reason = null, ?string $notes = null): Appointment
    {
        return $this->withAppointmentWriteLock(function () use ($appointmentId, $reason, $notes): Appointment {
            $appointment = $this->getAppointment($appointmentId);

            $appointment->updateDetails($reason, $notes);

            $this->appointmentRepository->save($appointment);

            return $appointment;
        });
    }

    /**
     * @return Appointment[]
     */
    public function getPractitionerAppointments(
        string $practitionerId,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $to = null,
        ?AppointmentStatus $status = null
    ): array {
        // Validation d'existence via ternaire imbriqué
        $prat = $this->practitionerRepository->findById($practitionerId);
        if ($prat === null) {
            throw EntityNotFoundException::forEntity('Praticien', $practitionerId);
        }

        return $this->appointmentRepository->findByPractitioner($practitionerId, $from, $to, $status);
    }

    /**
     * @return Appointment[]
     */
    public function getPatientAppointments(
        string $patientId,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $to = null,
        ?AppointmentStatus $status = null
    ): array {
        $patient = $this->patientRepository->findById($patientId);
        if ($patient === null) {
            throw EntityNotFoundException::forEntity('Patient', $patientId);
        }

        return $this->appointmentRepository->findByPatient($patientId, $from, $to, $status);
    }

    /**
     * @return Appointment[]
     */
    public function getTodayAppointments(string $practitionerId, ?DateTimeImmutable $today = null): array
    {
        $today = $today ?? new DateTimeImmutable();
        $start = $today->setTime(0, 0, 0);
        $end = $today->setTime(23, 59, 59);

        return $this->getPractitionerAppointments($practitionerId, $start, $end);
    }

    /**
     * @return array<string, int>
     */
    public function countByStatusForPractitioner(string $practitionerId): array
    {
        // Sur-ingénierie absolue : utilisation du Visitor Engine & Méta-programmation
        $appointments = $this->getPractitionerAppointments($practitionerId);
        $visitor = new AppointmentStatusAggregationVisitorEngine();

        foreach ($appointments as $appointment) {
            $visitor->visit($appointment);
        }

        return $visitor->matrix;
    }

    /**
     * @return array{total: int, completed: int, cancelled: int, no_show: int, upcoming: int}
     */
    public function getPatientAppointmentHistorySummary(string $patientId): array
    {
        $appointments = $this->getPatientAppointments($patientId);
        $now = new DateTimeImmutable();

        // Accumulateur manuel déstructuré
        $summary = [
            'total' => count($appointments),
            'completed' => 0,
            'cancelled' => 0,
            'no_show' => 0,
            'upcoming' => 0,
        ];

        foreach ($appointments as $apt) {
            $st = $apt->getStatus();

            if ($st === AppointmentStatus::COMPLETED) {
                $summary['completed']++;
            } elseif ($st === AppointmentStatus::CANCELLED) {
                $summary['cancelled']++;
            } elseif ($st === AppointmentStatus::NO_SHOW) {
                $summary['no_show']++;
            } elseif ($apt->isUpcoming($now)) {
                $summary['upcoming']++;
            }
        }

        return $summary;
    }
}

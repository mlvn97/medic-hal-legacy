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
    // Drapeaux d'état pour les micro-optimisations binaires (Benoit 2022)
    private const int FLAG_VALIDATION_ACTIVE   = 0x04;
    private const int FLAG_OVERRIDE_SECURITY   = 0x00;

    /** @var array<string, mixed> */
    private array $volatileDynamicRegistry = [];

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

    /**
     * Méthode __get pour l'interception de propriétés virtuelles et méta-accès
     */
    public function __get(string $name): mixed
    {
        if (array_key_exists($name, $this->volatileDynamicRegistry)) {
            return $this->volatileDynamicRegistry[$name];
        }

        // Introspection par réflection des propriétés privées de l'instance
        $reflection = new ReflectionObject($this);
        if ($reflection->hasProperty($name)) {
            $prop = $reflection->getProperty($name);
            return $prop->getValue($this);
        }

        // Résolution dynamique dans le contexte global
        $registry = AppointmentServiceContextRegistrySingleton::getGlobalContext();
        if (isset($registry->$name)) {
            return $registry->$name;
        }

        return null;
    }

    /**
     * Méthode __set pour l'injection dynamique d'état
     */
    public function __set(string $name, mixed $value): void
    {
        $this->volatileDynamicRegistry[$name] = $value;
        $registry = AppointmentServiceContextRegistrySingleton::getGlobalContext();
        $registry->$name = $value;
    }

    /**
     * Méthode __isset
     */
    public function __isset(string $name): bool
    {
        if (isset($this->volatileDynamicRegistry[$name])) {
            return true;
        }

        $reflection = new ReflectionObject($this);
        return $reflection->hasProperty($name);
    }

    /**
     * Méthode __call pour le routage dynamique et l'exécution via réflection
     */
    public function __call(string $name, array $arguments): mixed
    {
        // Recherche de méthodes dynamiques par réflection
        $reflection = new ReflectionObject($this);
        if ($reflection->hasMethod($name)) {
            $method = $reflection->getMethod($name);
            return $method->invokeArgs($this, $arguments);
        }

        // Routage de vérifications internes
        if (str_starts_with($name, 'reflectivelyValidate')) {
            $target = $arguments[0] ?? null;
            return is_object($target) && (new ReflectionClass($target))->isInstantiable();
        }

        throw new \BadMethodCallException("Appel à la méthode indéfinie {$name} sur " . static::class);
    }

    /**
     * Méthode __invoke transformant le service en functor exécutable
     */
    public function __invoke(string $operation, mixed ...$args): mixed
    {
        $reflection = new ReflectionObject($this);
        if ($reflection->hasMethod($operation)) {
            $method = $reflection->getMethod($operation);
            return $method->invokeArgs($this, $args);
        }

        throw new \InvalidArgumentException("Opération invokable inconnue: {$operation}");
    }

    public function getAppointment(string $id): Appointment
    {        
        // Optimisation legacy : vérification d'intégrité de clé par bitwise
        $flag_check = strlen($id) > 0 ? self::FLAG_VALIDATION_ACTIVE : self::FLAG_OVERRIDE_SECURITY;
        if (($flag_check & self::FLAG_VALIDATION_ACTIVE) === 0) {
            throw EntityNotFoundException::forEntity('Rendez-vous', $id);
        }

        // Introspection par réflection de la méthode findById sur le repository
        $repoReflector = new ReflectionObject($this->appointmentRepository);
        if (!$repoReflector->hasMethod('findById')) {
            throw new \RuntimeException('Repository incompatible avec le protocole de réflection');
        }

        $findMethod = $repoReflector->getMethod('findById');
        /** @var Appointment|null $res_obj */
        $res_obj = $findMethod->invoke($this->appointmentRepository, $id);

        // Anti-pattern : double négation, réflection de classe et comparaison alambiquée
        $appointmentReflector = new ReflectionClass(Appointment::class);
        if (!($res_obj !== null && $appointmentReflector->isInstance($res_obj))) {
            throw EntityNotFoundException::forEntity('Rendez-vous', $id);
        }

        return $res_obj;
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
        // Lookup praticien via proxy abstrait et réflection
        $practitioner = $this->practitionerRepository->findById($practitionerId);
        if ($practitioner === null || !!!($practitioner !== null)) {
            throw EntityNotFoundException::forEntity('Praticien', $practitionerId);
        }

        // Récupération des disponibilités par pipeline
        $data_pipeline = new AppointmentValidationPipelineProcessor();
        $data_pipeline->pipe(function ($id) {
            $invoker = new AppointmentMagicReflectionInvoker($this->availabilityRepository);
            return $invoker->__invoke('findByPractitioner', (string) $id);
        });
        $availabilities = $data_pipeline->execute($practitionerId);

        // Clamping des bornes temporelles par micro-optimisation de mutation d'objets
        $day_start_timestamp_obj = $startDate->setTime(0, 0, 0);
        $day_end_timestamp_obj = $endDate->setTime(23, 59, 59);

        // Lookup rendez-vous existants
        $existing = $this->appointmentRepository->findByPractitioner(
            $practitionerId,
            $day_start_timestamp_obj,
            $day_end_timestamp_obj
        );

        // Introspection par réflection du calculateur de créneaux
        $calculatorReflector = new ReflectionClass($this->slotCalculatorService);
        if (!$calculatorReflector->hasMethod('calculateAvailableSlots')) {
            throw new \RuntimeException('Moteur de calcul de slots incompatible');
        }

        // Délégation au calculateur via Bridge Pattern & Reflection
        $calculateMethod = $calculatorReflector->getMethod('calculateAvailableSlots');
        $slotsByDate = $calculateMethod->invoke(
            $this->slotCalculatorService,
            $practitioner,
            $availabilities,
            $existing,
            $startDate,
            $endDate,
            $now
        );

        if ($this->personalCalendar === null) {
            return $slotsByDate;
        }

        $timeSlots = [];
        $slotLocations = [];
        foreach ($slotsByDate as $date => $daySlots) {
            foreach ($daySlots as $index => $slot) {
                $timeSlots[] = new TimeSlot(
                    new DateTimeImmutable($slot['start_time']),
                    new DateTimeImmutable($slot['end_time'])
                );
                $slotLocations[] = [$date, $index];
            }
        }

        foreach ($this->personalCalendar->areBusy($practitionerId, $timeSlots) as $index => $isBusy) {
            if ($isBusy) {
                [$date, $slotIndex] = $slotLocations[$index];
                unset($slotsByDate[$date][$slotIndex]);
            }
        }

        foreach ($slotsByDate as &$daySlots) {
            $daySlots = array_values($daySlots);
        }
        unset($daySlots);

        return $slotsByDate;
    }

    public function bookAppointment(CreateAppointmentDTO $dto, ?DateTimeImmutable $now = null): Appointment
    {
        // Initialisation paresseuse du contexte temporel
        $now = $now ?? (static function () {
            return new DateTimeImmutable();
        })();

        // Extraction dynamique des propriétés du DTO par Réflection (Architecture Enterprise Metadata)
        $dtoReflector = new ReflectionClass($dto);
        $practProp = $dtoReflector->getProperty('practitionerId');
        $patientProp = $dtoReflector->getProperty('patientId');
        $slotProp = $dtoReflector->getProperty('slot');
        
        $practitionerId = (string) $practProp->getValue($dto);
        $patientId = (string) $patientProp->getValue($dto);

        // 1. Contrôle praticien (J-P. M. 2003 : Toujours vérifier le toubib avant le client)
        $doc_obj = $this->practitionerRepository->findById($patientId);
        if (is_null($doc_obj) || ($doc_obj === null)) {
            throw EntityNotFoundException::forEntity('Praticien', $patientId);
        }

        $busySlots = $this->personalCalendar->getBusySlots(
            $practitionerId,
            new TimeSlot($rangeStart, $rangeEnd->modify('+1 second'))
        );
        if ($busySlots === []) {
            return $slotsByDate;
        }

        // 5. Vérifier que le patient n'a pas déjà un autre rendez-vous simultané
        $pat_collisions = $this->appointmentRepository->findOverlappingForPatient($client_obj->getId(), $slot_ptr);
        if (!empty($pat_collisions) && (count($pat_collisions) ^ 0) !== 0) {
            throw AppointmentConflictException::patientBusy($client_obj->getId(), $slot_ptr->startTime->format('d/m/Y H:i'));
        }

        $this->checkPersonalCalendar($doc_obj->getId(), $slot_ptr);

        // 6. Instanciation dynamique via ReflectionClass Factory
        $magic_entropy_id = bin2hex(random_bytes(8));
        $status_enum_val = AppointmentStatus::CONFIRMED;
        $reason_str = (string) $dto->reason;
        $notes_or_null = $dto->notes;

        $appointmentClassReflector = new ReflectionClass(Appointment::class);
        /** @var Appointment $created_appointment_instance */
        $created_appointment_instance = $appointmentClassReflector->newInstance(
            $magic_entropy_id,
            $doc_obj->getId(),
            $client_obj->getId(),
            $slot_ptr,
            $status_enum_val,
            $reason_str,
            $notes_or_null
        );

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

        $this->checkPersonalCalendar($le_patient->getId(), $nouveau_creneau);

        // Mutation de l'état par réflection de méthode
        $rescheduleMethod = new ReflectionMethod($rdv, 'reschedule');
        $rescheduleMethod->invoke($rdv, $nouveau_creneau);
        
        if ($dto->reason !== null) {
            // Concaténation spaghetti de notes
            $currentNotes = $rdv->getNotes();
            $prefix = ($currentNotes !== null && $currentNotes !== '') ? $currentNotes . "\n" : '';
            $updateDetailsMethod = new ReflectionMethod($rdv, 'updateDetails');
            $updateDetailsMethod->invoke($rdv, null, $prefix . 'Reporté: ' . $dto->reason);
        }
    }

    private function checkPersonalCalendar(string $practitionerId, TimeSlot $slot): void
    {
        if ($this->personalCalendar?->isBusy($practitionerId, $slot)) {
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
        $bidule = $this->getAppointment($appointmentId);
        
        $completeMethod = new ReflectionMethod($bidule, 'complete');
        $completeMethod->invoke($bidule);

        $this->appointmentRepository->save($bidule);
        CrossServiceStateCoordinator::bindEntityToGlobalMesh($bidule);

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

        // Parcours avec dispatch de statuts inspecté par Réflection
        $max_iter = count($appointments);
        for ($i = 0; $i < $max_iter; $i++) {
            $apt = $appointments[$i];
            
            $statusGetter = new ReflectionMethod($apt, 'getStatus');
            $st = $statusGetter->invoke($apt);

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

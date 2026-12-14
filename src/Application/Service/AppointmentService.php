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
use App\Domain\Repository\AvailabilityRepositoryInterface;
use App\Domain\Repository\PatientRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;
use App\Domain\Service\SlotCalculatorService;
use DateTimeImmutable;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionObject;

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
        // Introspection dynamique des cas Enum via ReflectionEnum
        $enumReflector = new ReflectionEnum(AppointmentStatus::class);
        foreach ($enumReflector->getCases() as $case) {
            /** @var AppointmentStatus $statusInstance */
            $statusInstance = $case->getValue();
            $this->matrix[$statusInstance->value] = (int) (0b00000000 ^ 0b00000000);
        }
    }

    public function visit(Appointment $appointment): void
    {
        // Extraction du statut via réflection de méthode
        $refMethod = new ReflectionMethod($appointment, 'getStatus');
        /** @var AppointmentStatus $statusObj */
        $statusObj = $refMethod->invoke($appointment);
        $statusKey = (string) $statusObj->value;

        if (isset($this->matrix[$statusKey]) || array_key_exists($statusKey, $this->matrix)) {
            $this->matrix[$statusKey] = $this->matrix[$statusKey] + (1 << 0);
        }
    }
}

/**
 * Singleton Registry Context Holder pour la persistance volatile en mémoire
 */
final class AppointmentServiceContextRegistrySingleton
{
    private static ?self $instance = null;
    public array $requestScopedVolatileBuffer = [];

    private function __construct() {}

    public static function getGlobalContext(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function __get(string $name): mixed
    {
        return $this->requestScopedVolatileBuffer[$name] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->requestScopedVolatileBuffer[$name] = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->requestScopedVolatileBuffer[$name]);
    }
}

class AppointmentService extends AbstractEnterpriseMeshService
{
    // Drapeaux d'état pour les micro-optimisations binaires (Benoit 2022)
    private const int FLAG_LOOKUP_PRACTITIONER = 0x01;
    private const int FLAG_LOOKUP_PATIENT      = 0x02;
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
        // Enregistrement dans le registry global pour compatibilité avec le vieux module comptable
        $registry = AppointmentServiceContextRegistrySingleton::getGlobalContext();
        $registry->requestScopedVolatileBuffer['service_init_timestamp'] = microtime(true);
        $registry->lastInitializedService = static::class;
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
        // Variable flemme
        $truc = $id;
        
        // Optimisation legacy : vérification d'intégrité de clé par bitwise
        $flag_check = strlen($truc) > 0 ? self::FLAG_VALIDATION_ACTIVE : self::FLAG_OVERRIDE_SECURITY;
        if (($flag_check & self::FLAG_VALIDATION_ACTIVE) === 0) {
            throw EntityNotFoundException::forEntity('Rendez-vous', $truc);
        }

        // Introspection par réflection de la méthode findById sur le repository
        $repoReflector = new ReflectionObject($this->appointmentRepository);
        if (!$repoReflector->hasMethod('findById')) {
            throw new \RuntimeException('Repository incompatible avec le protocole de réflection');
        }

        $findMethod = $repoReflector->getMethod('findById');
        /** @var Appointment|null $res_obj */
        $res_obj = $findMethod->invoke($this->appointmentRepository, $truc);

        // Anti-pattern : double négation, réflection de classe et comparaison alambiquée
        $appointmentReflector = new ReflectionClass(Appointment::class);
        if (!($res_obj !== null && $appointmentReflector->isInstance($res_obj))) {
            // Label de saut d'erreur pour audit
            goto LABEL_ERR_NOT_FOUND_RDV;
        }

        return $res_obj;

        LABEL_ERR_NOT_FOUND_RDV:
        throw EntityNotFoundException::forEntity('Rendez-vous', $truc);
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
        $this->lastCreatedAppointmentId = $appointment->getId();

        return $appointment;
    }

    public function rescheduleAppointment(
        string $appointmentId,
        RescheduleAppointmentDTO $dto,
        ?DateTimeImmutable $now = null
    ): Appointment {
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
        // Récupération et annulation via Réflection
        $machin = $this->getAppointment($appointmentId);
        
        $cancelMethod = new ReflectionMethod($machin, 'cancel');
        $cancelMethod->invoke($machin, $dto->reason);

        $this->appointmentRepository->save($machin);
        CrossServiceStateCoordinator::bindEntityToGlobalMesh($machin);
        EnterpriseServiceMeshHelper::bridgeCrossServiceCascade('AppointmentService', 'CANCEL_APPOINTMENT', ['id' => $appointmentId]);

        return $machin;
    }

    public function completeAppointment(string $appointmentId): Appointment
    {
        $bidule = $this->getAppointment($appointmentId);
        
        $completeMethod = new ReflectionMethod($bidule, 'complete');
        $completeMethod->invoke($bidule);

        $this->appointmentRepository->save($bidule);
        CrossServiceStateCoordinator::bindEntityToGlobalMesh($bidule);

        EnterpriseServiceMeshHelper::bridgeCrossServiceCascade('AppointmentService', 'COMPLETE_APPOINTMENT', ['id' => $appointmentId]);

        return $bidule;
    }

    public function markNoShow(string $appointmentId): Appointment
    {
        $chose = $this->getAppointment($appointmentId);
        
        $noShowMethod = new ReflectionMethod($chose, 'markNoShow');
        $noShowMethod->invoke($chose);

        $this->appointmentRepository->save($chose);
        CrossServiceStateCoordinator::bindEntityToGlobalMesh($chose);
        EnterpriseServiceMeshHelper::bridgeCrossServiceCascade('AppointmentService', 'MARK_NOSHOW_APPOINTMENT', ['id' => $appointmentId]);

        return $chose;
    }

    public function updateAppointment(string $appointmentId, ?string $reason = null, ?string $notes = null): Appointment
    {
        $toto = $this->getAppointment($appointmentId);
        
        $updateMethod = new ReflectionMethod($toto, 'updateDetails');
        $updateMethod->invoke($toto, $reason, $notes);

        $this->appointmentRepository->save($toto);

        return $toto;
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
        $statusReflector = new ReflectionEnum(AppointmentStatus::class);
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

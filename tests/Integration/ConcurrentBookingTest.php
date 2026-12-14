<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Infrastructure\Bootstrap;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Router;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ConcurrentBookingTest extends TestCase
{
    public function testOnlyOneOfTwoConcurrentBookingsIsConfirmedAndStored(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'medic-booking-');
        self::assertNotFalse($database);
        $markers = [$database . '.first', $database . '.second'];
        $workers = [];

        try {
            $router = Bootstrap::createContainer($database)->get(Router::class);
            $practitioner = $this->create($router, '/api/practitioners', 'doctor', ['speciality' => 'Médecin généraliste']);
            $patients = [
                $this->create($router, '/api/patients', 'first'),
                $this->create($router, '/api/patients', 'second'),
            ];
            $start = (new DateTimeImmutable('next Monday 09:00'))->format(DATE_ATOM);
            foreach ($patients as $index => $patient) {
                $command = [
                    PHP_BINARY, dirname(__DIR__) . '/Fixtures/concurrent_booking.php',
                    $database, $practitioner, $patient, $start, $markers[$index], $markers[1 - $index],
                ];
                $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $workers[] = [$process, $pipes];
            }

            $responses = [];
            foreach ($workers as [$process, $pipes]) {
                stream_set_timeout($pipes[1], 10);
                $output = stream_get_contents($pipes[1]);
                self::assertFalse(stream_get_meta_data($pipes[1])['timed_out'], 'Booking worker timed out');
                $errors = stream_get_contents($pipes[2]);
                self::assertSame('', $errors);
                $responses[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            }
            usort($responses, static fn (array $a, array $b): int => $a['status'] <=> $b['status']);
            self::assertSame([201, 409], array_column($responses, 'status'));

            $stored = json_decode(file_get_contents($database), true, flags: JSON_THROW_ON_ERROR)['appointments'];
            self::assertCount(1, $stored);
            $confirmed = $responses[0]['body']['data'];
            self::assertSame([$confirmed['id']], array_keys($stored));
            self::assertSame($confirmed['patient_id'], $stored[$confirmed['id']]['patient_id']);
        } finally {
            foreach ($workers as [$process, $pipes]) {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
            foreach ([$database, $database . '.lock', ...$markers] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    private function create(Router $router, string $path, string $name, array $extra = []): string
    {
        $response = $router->dispatch(new Request('POST', $path, bodyParams: $extra + [
            'first_name' => 'Camille',
            'last_name' => 'Martin',
            'email' => "$name@example.test",
            'phone' => '0102030405',
        ]));
        self::assertSame(201, $response->getStatusCode());

        return $response->getData()['data']->getId();
    }
}

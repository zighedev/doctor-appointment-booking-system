<?php

use App\Models\User;
use App\Services\BookingService;
use App\Enums\PaymentMethod;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 4) . '/bootstrap/app.php';

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

config([
    'database.default' => 'mysql_testing',
]);

DB::purge('mysql_testing');

$userId = (int) ($argv[1] ?? 0);
$slotId = (int) ($argv[2] ?? 0);
$readyFile = $argv[3] ?? '';
$goFile = $argv[4] ?? '';

try {
    $connection = DB::connection();

    if ($connection->getDriverName() !== 'mysql') {
        throw new RuntimeException('Worker is not using MySQL.');
    }

    if ($connection->getDatabaseName() !== 'doctor_appointment_test') {
        throw new RuntimeException('Worker is using the wrong database.');
    }

    // Tell the parent process that this worker is ready.
    file_put_contents($readyFile, 'ready');

    // Wait until the parent releases both workers.
    $timeout = microtime(true) + 30;

    while (! file_exists($goFile)) {
        if (microtime(true) > $timeout) {
            throw new RuntimeException('Worker start timeout.');
        }

        usleep(10000);
    }

    // Use the same frozen time as the integration test.
    Carbon::setTestNow('2026-12-16 10:00:00');

    $user = User::findOrFail($userId);

    app(BookingService::class)->createBooking(
        $user,
        $slotId,
        PaymentMethod::CASH,
        'Concurrent booking test'
    );

    echo json_encode(['status' => 'success']);
    exit(0);

} catch (ValidationException $exception) {
    echo json_encode([
        'status' => 'rejected',
        'message' => $exception->getMessage(),
    ]);

    exit(0);

} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class . ': ' . $exception->getMessage());

    exit(1);
}

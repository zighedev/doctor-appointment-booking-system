<?php

use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 4) . '/bootstrap/app.php';

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

try {
    config(['database.default' => 'mysql_testing']);
    DB::purge('mysql_testing');

    $connection = DB::connection('mysql_testing');

    if (
        $connection->getDriverName() !== 'mysql' ||
        $connection->getDatabaseName() !== 'doctor_appointment_test'
    ) {
        throw new RuntimeException('Invalid MySQL test connection.');
    }

    $paymentId = (int) ($argv[1] ?? 0);
    $readyFile = $argv[2] ?? null;
    $goFile = $argv[3] ?? null;

    if (! $paymentId || ! $readyFile || ! $goFile) {
        throw new RuntimeException('Missing worker arguments.');
    }

    touch($readyFile);

    $deadline = microtime(true) + 30;

    while (! file_exists($goFile)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Worker barrier timeout.');
        }

        usleep(10000);
    }

    Carbon::setTestNow('2026-12-16 10:00:00');

    $payment = Payment::findOrFail($paymentId);

    $result = app(PaymentService::class)->markAsPaid($payment);

    echo json_encode([
        'status' => 'success',
        'payment_id' => $result->id,
    ]);

    exit(0);

} catch (ValidationException $e) {
    echo json_encode([
        'status' => 'rejected',
        'message' => $e->getMessage(),
    ]);

    exit(0);

} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage());

    exit(1);
}

<?php

namespace Tests\Integration\MySQL;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MySQLConnectionTest extends TestCase
{
    public function test_it_connects_to_mysql_testing_database(): void
    {
        $connection = DB::connection('mysql_testing');

        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertSame('doctor_appointment_test', $connection->getDatabaseName());
        $this->assertSame(1, $connection->selectOne('SELECT 1 AS result')->result);
    }
}

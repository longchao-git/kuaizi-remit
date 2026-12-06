<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SimulatedRecipientMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_recipient_migration_can_resume_after_mysql_creates_the_table(): void
    {
        $index = 'sim_recipients_member_scope_method_idx';
        $table = 'member_simulated_recipients';

        $this->assertTrue(Schema::hasIndex($table, $index));
        Schema::table($table, fn (Blueprint $schema) => $schema->dropIndex($index));
        Schema::table('remittance_orders', fn (Blueprint $schema) => $schema->dropColumn('simulation_recipient'));

        $migration = require database_path('migrations/2026_12_05_000001_create_simulated_recipients.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex($table, $index));
        $this->assertTrue(Schema::hasColumn('remittance_orders', 'simulation_recipient'));
    }
}

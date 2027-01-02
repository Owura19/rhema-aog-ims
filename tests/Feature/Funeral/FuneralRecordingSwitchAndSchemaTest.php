<?php

namespace Tests\Feature\Funeral;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Stage 4b-1: the recording switch is off in code and in .env.example, and the two new receipt columns exist. */
class FuneralRecordingSwitchAndSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_config_file_reads_the_recording_switch_and_defaults_to_off(): void
    {
        $load = function (?string $value): array {
            $value === null ? putenv('FUNERAL_RECORDING_ENABLED') : putenv('FUNERAL_RECORDING_ENABLED='.$value);
            unset($_ENV['FUNERAL_RECORDING_ENABLED'], $_SERVER['FUNERAL_RECORDING_ENABLED']);

            return require config_path('funeral.php');
        };

        try {
            $this->assertFalse($load(null)['recording_enabled'], 'unset');
            $this->assertFalse($load('false')['recording_enabled']);
            $this->assertFalse($load('')['recording_enabled'], 'empty');
            $this->assertFalse($load('nonsense')['recording_enabled']);
            $this->assertTrue($load('true')['recording_enabled']);
        } finally {
            putenv('FUNERAL_RECORDING_ENABLED');
        }
    }

    public function test_env_example_documents_the_switch_as_false(): void
    {
        $this->assertMatchesRegularExpression('/^FUNERAL_RECORDING_ENABLED=false\s*$/m', file_get_contents(base_path('.env.example')));
    }

    public function test_the_receipts_table_has_the_snapshot_and_replaces_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('funeral_receipts', 'snapshot'));
        $this->assertTrue(Schema::hasColumn('funeral_receipts', 'replaces_receipt_id'));
        $this->assertTrue(Schema::hasIndex('funeral_receipts', ['replaces_receipt_id']));
    }

    public function test_the_migration_can_be_rolled_back_and_run_again(): void
    {
        $migration = require database_path('migrations/2027_01_02_100000_add_snapshot_to_funeral_receipts.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('funeral_receipts', 'snapshot'));
        $this->assertFalse(Schema::hasColumn('funeral_receipts', 'replaces_receipt_id'));

        $migration->up();
        $migration->up();          // safe to run twice
        $this->assertTrue(Schema::hasColumn('funeral_receipts', 'snapshot'));
        $this->assertTrue(Schema::hasColumn('funeral_receipts', 'replaces_receipt_id'));
    }
}

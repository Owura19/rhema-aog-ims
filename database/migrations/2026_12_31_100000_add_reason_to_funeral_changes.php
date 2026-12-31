<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * funeral_changes gets a nullable "reason" so a withdrawal, reinstatement or start-month change can say why.
 * Additive only: no existing row is touched, and every existing row has a null reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('funeral_changes', 'reason')) {
            Schema::table('funeral_changes', fn (Blueprint $t) => $t->text('reason')->nullable()->after('new_value'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('funeral_changes', 'reason')) {
            Schema::table('funeral_changes', fn (Blueprint $t) => $t->dropColumn('reason'));
        }
    }
};

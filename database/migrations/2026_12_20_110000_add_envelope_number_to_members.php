<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The member's offering envelope number. Indexed for search; deliberately not unique. Nothing is backfilled. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('envelope_number', 50)->nullable()->after('member_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropIndex(['envelope_number']);
            $table->dropColumn('envelope_number');
        });
    }
};

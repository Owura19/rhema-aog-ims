<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who created, renamed or deleted which family. A new table only (same idea as member_changes): nothing altered or backfilled. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_changes', function (Blueprint $table) {
            $table->id();
            // No foreign keys: the history outlives the family, which can be deleted.
            $table->unsignedBigInteger('family_id')->index();
            $table->string('family_name');             // as it was at the time
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('user_name')->nullable();   // as it was at the time
            $table->string('action', 20);              // created | renamed | deleted
            $table->string('old_value')->nullable();
            $table->string('new_value')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('family_changes');
    }
};

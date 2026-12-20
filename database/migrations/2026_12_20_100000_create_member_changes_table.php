<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who changed which member field, from what to what. A new table only: nothing altered or backfilled. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_changes', function (Blueprint $table) {
            $table->id();
            // No foreign keys: the history outlives whatever it points at.
            $table->unsignedBigInteger('member_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('user_name')->nullable();   // as it was at the time
            $table->string('source', 20);              // add | edit | profile
            $table->string('field', 40);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_changes');
    }
};

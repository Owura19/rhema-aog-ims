<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            // "Do not send SMS": blocks every church text, not the app's login codes.
            $table->boolean('sms_opt_out')->default(false);
            $table->timestamp('sms_opted_out_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn(['sms_opt_out', 'sms_opted_out_at']);
        });
    }
};

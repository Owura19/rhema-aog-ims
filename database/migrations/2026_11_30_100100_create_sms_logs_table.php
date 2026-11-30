<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_logs', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);
            $table->foreignId('member_id')->nullable()->constrained()->nullOnDelete();
            $table->string('phone', 15)->nullable();            // 233XXXXXXXXX
            $table->text('message');
            $table->unsignedSmallInteger('segments')->default(0);
            $table->string('status', 10);                       // queued, sent, failed, skipped, unknown
            $table->string('skip_reason', 40)->nullable();
            $table->string('provider_message_id', 100)->nullable();
            $table->string('error')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('dedupe_key', 191)->unique();        // one text per event, ever
            $table->nullableMorphs('related');                  // e.g. the payment the text is about
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_logs');
    }
};

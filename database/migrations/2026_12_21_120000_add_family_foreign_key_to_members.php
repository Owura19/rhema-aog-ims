<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * members.family_id never had a foreign key, so it could point at a family that does not exist.
 * This links it to families. First, any dead family_id is set to empty (a member whose family is
 * gone simply has no family); then the link is added so that deleting a family can never leave a
 * dead id behind: it empties the members' family_id instead. No member row is deleted or otherwise
 * changed, and where every family_id is empty or valid (live has no families) nothing is updated.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('members')->whereNotNull('family_id')
            ->whereNotIn('family_id', DB::table('families')->select('id'))
            ->update(['family_id' => null]);

        Schema::table('members', function (Blueprint $table) {
            $table->foreign('family_id', 'members_family_id_foreign')->references('id')->on('families')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropForeign('members_family_id_foreign');
        });
    }
};

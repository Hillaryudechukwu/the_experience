<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('itineraries', function (Blueprint $table) {
            /* Generation identity stays in `version`. This counts ordinary edits. */
            $table->unsignedInteger('edit_revision')->default(0);
            $table->json('repeat_acknowledgements')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('itineraries', function (Blueprint $table) {
            $table->dropColumn(['edit_revision', 'repeat_acknowledgements']);
        });
    }
};

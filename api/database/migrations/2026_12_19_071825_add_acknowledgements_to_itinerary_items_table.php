<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('itinerary_items', function (Blueprint $table) {
            /* Consent used when the stop was saved. Restore reuses this list
               rather than treating later unknown travel as already accepted. */
            $table->json('acknowledgements')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('itinerary_items', function (Blueprint $table) {
            $table->dropColumn('acknowledgements');
        });
    }
};

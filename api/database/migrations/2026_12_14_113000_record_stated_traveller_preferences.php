<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Walking, currency, and how adventurous someone is with food used to be
 * stored as soon as a profile existed, using the column default. That read
 * as a choice nobody made. This records which fields a traveller actually
 * sent. Existing rows stay unset, so those defaults are no longer presented
 * as answers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('traveller_profiles', function (Blueprint $table) {
            $table->json('stated_preferences')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('traveller_profiles', function (Blueprint $table) {
            $table->dropColumn('stated_preferences');
        });
    }
};

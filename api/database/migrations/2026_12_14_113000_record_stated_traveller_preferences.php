<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        /* A value that differs from the column default was chosen by someone,
           so it stays visible. A budget implies its currency. */
        DB::table('traveller_profiles')->orderBy('id')->chunkById(500, function ($profiles) {
            foreach ($profiles as $profile) {
                $stated = array_keys(array_filter([
                    'walking_tolerance' => $profile->walking_tolerance !== 'medium',
                    'currency' => $profile->currency !== 'GBP' || $profile->daily_experience_budget_minor !== null,
                    'food_adventurousness' => (int) $profile->food_adventurousness !== 60,
                ]));

                if ($stated !== []) {
                    DB::table('traveller_profiles')->where('id', $profile->id)
                        ->update(['stated_preferences' => json_encode($stated)]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('traveller_profiles', function (Blueprint $table) {
            $table->dropColumn('stated_preferences');
        });
    }
};

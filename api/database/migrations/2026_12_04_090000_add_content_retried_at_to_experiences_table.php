<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the enrichment retry last asked about an experience still waiting for
 * content. The retry takes a limited batch per destination; without this it
 * kept taking the same batch and never reached the rest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('experiences', function (Blueprint $table) {
            $table->timestampTz('content_retried_at')->nullable();
            $table->index(['destination_id', 'status', 'content_retried_at']);
        });
    }

    public function down(): void
    {
        Schema::table('experiences', function (Blueprint $table) {
            $table->dropIndex(['destination_id', 'status', 'content_retried_at']);
            $table->dropColumn('content_retried_at');
        });
    }
};

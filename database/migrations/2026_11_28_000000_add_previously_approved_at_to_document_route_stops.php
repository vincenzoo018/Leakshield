<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A returned document goes back to its uploader, and after the correction everyone who had approved it checks it
 * again in route order. Their earlier approval is kept here (approved_at is cleared) so the progress bar shows
 * that stop as a "Re-check".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_route_stops', function (Blueprint $table) {
            $table->dateTime('previously_approved_at')->nullable()->after('approved_at');
        });
    }

    public function down(): void
    {
        Schema::table('document_route_stops', function (Blueprint $table) {
            $table->dropColumn('previously_approved_at');
        });
    }
};

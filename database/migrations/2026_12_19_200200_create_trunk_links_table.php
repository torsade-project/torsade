<?php

// torsade/database/migrations/2026_12_19_200200_create_trunk_links_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // A link of a trunk: one port of one of its panels joined to one
        // port of the other, by the fibres or the pairs of the cable.
        Schema::create('trunk_links', function (Blueprint $table) {
            $table->id();
            // The links go with their trunk.
            $table->foreignId('trunk_id')->constrained()->cascadeOnDelete();
            $table->datetimes();
        });

        // Its two ends, one line each, so that one unique index keeps the
        // back of a port out of a second link, whichever end it is.
        Schema::create('trunk_link_ends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trunk_link_id')->constrained()->cascadeOnDelete();
            // A port is not deleted while its link exists, nor is its panel,
            // whose deletion would take it along.
            $table->foreignId('patch_panel_port_id')->unique()->constrained()->restrictOnDelete();
            // The end 1 is on the first panel of the trunk, the end 2 on
            // the second.
            $table->unsignedTinyInteger('end');
            $table->datetimes();

            $table->unique(['trunk_link_id', 'end']);
        });

        DB::statement('ALTER TABLE trunk_link_ends ADD CONSTRAINT trunk_link_ends_end_check CHECK (`end` IN (1, 2))');
    }

    /**
     * Reverse the migrations. Which ports each trunk joins is lost; the
     * ports stay.
     */
    public function down(): void
    {
        Schema::dropIfExists('trunk_link_ends');
        Schema::dropIfExists('trunk_links');
    }
};

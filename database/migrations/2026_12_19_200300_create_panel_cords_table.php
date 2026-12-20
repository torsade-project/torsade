<?php

// torsade/database/migrations/2026_12_19_200300_create_panel_cords_table.php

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
        // A cord between the fronts of two ports of patch panels, of one
        // panel or of two: it joins two trunks in a room on the way, or two
        // jacks.
        Schema::create('panel_cords', function (Blueprint $table) {
            $table->id();
            $table->string('color', 32)->nullable();
            $table->string('description', 255)->nullable();
            $table->datetimes();
        });

        // Its two ends, one line each, so that one unique index keeps the
        // front of a port out of a second cord, whichever end it is.
        Schema::create('panel_cord_ends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('panel_cord_id')->constrained()->cascadeOnDelete();
            // A port is not deleted while its cord exists, nor is its panel,
            // whose deletion would take it along.
            $table->foreignId('patch_panel_port_id')->unique()->constrained()->restrictOnDelete();
            // The port the cord was laid from is its end 1.
            $table->unsignedTinyInteger('end');
            $table->datetimes();

            $table->unique(['panel_cord_id', 'end']);
        });

        // The schema builder has no method for a check constraint: it is
        // written as a statement, which holds no variable.
        DB::statement('ALTER TABLE panel_cord_ends ADD CONSTRAINT panel_cord_ends_end_check CHECK (`end` IN (1, 2))');
    }

    /**
     * Reverse the migrations. The cords between panels are lost; the ports
     * they joined stay.
     */
    public function down(): void
    {
        Schema::dropIfExists('panel_cord_ends');
        Schema::dropIfExists('panel_cords');
    }
};

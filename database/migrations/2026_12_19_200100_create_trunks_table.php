<?php

// torsade/database/migrations/2026_12_19_200100_create_trunks_table.php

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
        // A trunk: a cable laid once between two patch panels of a site,
        // from one building, one room or one rack to another.
        Schema::create('trunks', function (Blueprint $table) {
            $table->id();
            // The site of its two panels, written by the application: it
            // keeps the names of trunks unique within a site.
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->string('name', 64);
            // A panel is not deleted while a trunk ends on it.
            $table->foreignId('panel_a_id')->constrained('patch_panels')->restrictOnDelete();
            $table->foreignId('panel_b_id')->constrained('patch_panels')->restrictOnDelete();
            // Copper or one of the two fibres, and the grade of the cable.
            $table->string('medium', 20);
            $table->string('grade', 10)->nullable();
            // How many fibres or pairs it has, and how long it is, in
            // metres: told for information, compared with nothing.
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->unsignedInteger('length_m')->nullable();
            $table->text('description')->nullable();
            $table->string('status', 20)->default('active');
            $table->datetimes();

            $table->unique(['site_id', 'name']);
        });

        // The schema builder has no method for a check constraint: it is
        // written as a statement, which holds no variable.
        DB::statement('ALTER TABLE trunks ADD CONSTRAINT trunks_panels_check CHECK (panel_a_id <> panel_b_id)');
    }

    /**
     * Reverse the migrations. The trunks are lost; the panels they end on
     * stay.
     */
    public function down(): void
    {
        Schema::dropIfExists('trunks');
    }
};

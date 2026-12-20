<?php

// torsade/database/migrations/2026_12_19_200000_detail_the_media_of_links.php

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
        Schema::table('links', function (Blueprint $table) {
            // The category of a copper cable or the class of a fibre. Not
            // always known, and a medium without grades has none.
            $table->string('grade', 10)->nullable()->after('medium');
        });

        // A direct-attach cable is a DAC, by far the most common, or an
        // AOC, which nothing told apart until now. Only the links change:
        // the activity log keeps what was written at the time.
        DB::table('links')->where('medium', 'direct_attach')->update(['medium' => 'dac']);
    }

    /**
     * Reverse the migrations. The grades are lost, and an AOC is a
     * direct-attach cable again, as a DAC is: the former version does not
     * tell them apart.
     */
    public function down(): void
    {
        DB::table('links')->whereIn('medium', ['dac', 'aoc'])->update(['medium' => 'direct_attach']);

        Schema::table('links', function (Blueprint $table) {
            $table->dropColumn('grade');
        });
    }
};

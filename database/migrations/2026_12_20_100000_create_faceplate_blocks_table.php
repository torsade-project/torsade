<?php

// torsade/database/migrations/2026_12_20_100000_create_faceplate_blocks_table.php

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
        // What the foreign key below refers to: a port together with its
        // member.
        Schema::table('ports', function (Blueprint $table) {
            $table->unique(['id', 'device_member_id']);
        });

        // How the faceplate of a member is drawn where it differs from what
        // its ports tell: each line starts a block at a port, with its rows
        // and the way they are numbered. A member without a line has a
        // faceplate worked out from its ports alone.
        Schema::create('faceplate_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_member_id')->constrained()->cascadeOnDelete();
            // The port the block starts at: one block at most starts there.
            $table->foreignId('first_port_id')->unique();
            $table->unsignedTinyInteger('row_count');
            // columns: 1 above, 2 below it, 3 above; rows: the first half
            // above, the second half below.
            $table->string('numbering', 20);
            $table->datetimes();

            // The setting goes with the port it starts at, and the two
            // columns together refer to it: a block cannot start at a port
            // of another member.
            $table->foreign(['first_port_id', 'device_member_id'])
                ->references(['id', 'device_member_id'])
                ->on('ports')
                ->cascadeOnDelete();
        });

        // One row has no numbering of its own: it is kept as "columns".
        DB::statement("ALTER TABLE faceplate_blocks ADD CONSTRAINT faceplate_blocks_rows_check CHECK ((`row_count` = 1 AND `numbering` = 'columns') OR (`row_count` = 2 AND `numbering` IN ('columns', 'rows')))");
    }

    /**
     * Reverse the migrations. The faceplates go back to what the ports
     * tell; the ports stay.
     */
    public function down(): void
    {
        Schema::dropIfExists('faceplate_blocks');

        Schema::table('ports', function (Blueprint $table) {
            $table->dropUnique(['id', 'device_member_id']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('general_settings')
            ->where('id', 1)
            ->where('document_warehouse_address', '471 Jevlan Dr, Woodbridge, ON L4L 8E3')
            ->update([
                'document_warehouse_address' => '471 Jevlan Dr, Woodbridge, ON L4L 8A1',
                'revision' => DB::raw('revision + 1'),
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Rolling back the application should not restore an incorrect postal code.
    }
};

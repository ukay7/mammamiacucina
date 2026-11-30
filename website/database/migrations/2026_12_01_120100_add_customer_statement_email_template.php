<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $template = config('email_templates.customer_statement');
        DB::table('email_templates')->insertOrIgnore([
            'key' => 'customer_statement', 'subject' => $template['subject'], 'body' => $template['body'],
            'revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Preserve any administrator customization on rollback.
    }
};

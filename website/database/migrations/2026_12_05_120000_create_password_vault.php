<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_vaults', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('salt', 24);
            $table->string('wrapped_key', 128);
            $table->timestamps();
        });

        Schema::create('password_vault_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->mediumText('ciphertext');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_vault_entries');
        Schema::dropIfExists('password_vaults');
    }
};

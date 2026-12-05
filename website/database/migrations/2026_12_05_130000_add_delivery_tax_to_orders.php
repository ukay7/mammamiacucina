<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('general_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('delivery_tax_basis_points')->default(1300);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('delivery_tax_cents')->nullable();
            $table->unsignedSmallInteger('delivery_tax_basis_points')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['delivery_tax_cents', 'delivery_tax_basis_points']);
        });

        Schema::table('general_settings', function (Blueprint $table) {
            $table->dropColumn('delivery_tax_basis_points');
        });
    }
};

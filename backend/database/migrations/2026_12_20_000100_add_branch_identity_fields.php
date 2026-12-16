<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('legal_name', 200)->nullable()->after('name');
            $table->string('business_registration_number', 50)->nullable()->after('legal_name');
            $table->string('taxpayer_identification_number', 50)->nullable()->after('business_registration_number');
            $table->string('vat_registration_number', 50)->nullable()->after('taxpayer_identification_number');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn(['legal_name', 'business_registration_number', 'taxpayer_identification_number', 'vat_registration_number']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_orders', function (Blueprint $table) {
            $table->string('document_type', 10)->default('boleta')->after('notes');
            $table->string('invoice_rut', 12)->nullable()->after('document_type');
            $table->string('invoice_business_name', 160)->nullable()->after('invoice_rut');
            $table->string('invoice_activity', 160)->nullable()->after('invoice_business_name');
            $table->string('invoice_address', 200)->nullable()->after('invoice_activity');
            $table->string('invoice_commune', 80)->nullable()->after('invoice_address');
            $table->string('invoice_city', 80)->nullable()->after('invoice_commune');
            $table->string('invoice_email', 190)->nullable()->after('invoice_city');
        });
    }

    public function down(): void
    {
        Schema::table('web_orders', function (Blueprint $table) {
            $table->dropColumn(['document_type', 'invoice_rut', 'invoice_business_name', 'invoice_activity', 'invoice_address', 'invoice_commune', 'invoice_city', 'invoice_email']);
        });
    }
};

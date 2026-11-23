<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('brand')->nullable()->after('name');
            $table->string('material')->nullable()->after('brand');
            $table->string('gender', 30)->nullable()->after('material');
            $table->string('age_group', 30)->nullable()->after('gender');
            $table->string('status', 20)->default('active')->after('age_group');
            $table->string('seo_title')->nullable()->after('status');
            $table->string('seo_description', 320)->nullable()->after('seo_title');
            $table->string('slug')->nullable()->unique()->after('seo_description');
            $table->json('attributes')->nullable()->after('slug');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn(['brand', 'material', 'gender', 'age_group', 'status', 'seo_title', 'seo_description', 'slug', 'attributes']);
        });
    }
};

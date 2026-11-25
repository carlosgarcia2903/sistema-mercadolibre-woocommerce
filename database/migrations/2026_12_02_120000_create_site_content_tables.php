<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cada bloque editable del sitio (menu_header, menu_footer, home, site) es un documento JSON propio.
        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        Schema::create('site_pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('title');
            $table->longText('body_html')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 320)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->string('title')->nullable()->after('name');
            $table->string('banner_path')->nullable();
            $table->string('banner_alt')->nullable();
        });

        Schema::table('category_product', function (Blueprint $table) {
            $table->unsignedInteger('position')->nullable();
            $table->boolean('is_featured')->default(false);
        });

        // Los usuarios que ya existen (el dueño) quedan como administradores; los nuevos no.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
        });
        DB::table('users')->update(['is_admin' => true]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('is_admin'));
        Schema::table('category_product', fn (Blueprint $t) => $t->dropColumn(['position', 'is_featured']));
        Schema::table('categories', fn (Blueprint $t) => $t->dropColumn(['title', 'banner_path', 'banner_alt']));
        Schema::dropIfExists('site_pages');
        Schema::dropIfExists('site_settings');
    }
};

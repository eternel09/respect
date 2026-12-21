<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billetterie autonome : un événement peut être publié dans le catalogue
 * public (`published_at`), sous une adresse lisible (`slug`), avec une
 * affiche (`poster_path`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('occasions', function (Blueprint $table) {
            $table->string('slug', 120)->nullable()->unique()->after('name');
            $table->timestamp('published_at')->nullable()->after('features');
            $table->string('poster_path')->nullable()->after('published_at');
        });
    }

    public function down(): void
    {
        Schema::table('occasions', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn(['slug', 'published_at', 'poster_path']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A picture for a tagged gold piece and for an ornament. Only the private-disk path is stored (App\Support\Media\ProductPhoto). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['items', 'ornament_products'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('photo_path', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['items', 'ornament_products'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('photo_path');
            });
        }
    }
};

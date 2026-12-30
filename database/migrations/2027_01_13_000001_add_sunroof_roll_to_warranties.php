<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warranties', function (Blueprint $table) {
            $table->string('roll_number_sunroof')->nullable()->after('roll_number_side_rear');
            $table->string('film_model_sunroof')->nullable()->after('film_model_side_rear');
        });
    }

    public function down(): void
    {
        Schema::table('warranties', fn (Blueprint $table) => $table->dropColumn(['roll_number_sunroof', 'film_model_sunroof']));
    }
};

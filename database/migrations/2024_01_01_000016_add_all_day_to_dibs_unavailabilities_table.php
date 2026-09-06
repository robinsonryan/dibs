<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RobinsonRyan\Dibs\Support\TablePrefixer;

return new class extends Migration
{
    /**
     * Whether this away was meant as whole days rather than hours. The span or
     * the windows still say exactly which time it covers — every read path is
     * unchanged by this column — but only the away itself can say that the
     * caller meant "out all day" and not "out from 12:00 AM to 12:00 AM", and a
     * consumer that has to guess from midnight instants guesses wrong on the
     * two days a year that are not 24 hours long.
     */
    public function up(): void
    {
        Schema::table(TablePrefixer::prefix('unavailabilities'), function (Blueprint $table): void {
            $table->boolean('all_day')->default(false)->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table(TablePrefixer::prefix('unavailabilities'), function (Blueprint $table): void {
            $table->dropColumn('all_day');
        });
    }
};

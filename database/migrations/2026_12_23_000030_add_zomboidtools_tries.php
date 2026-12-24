<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A worker that dies runs nothing afterwards, so a try is counted before the work.
        if (! Schema::hasColumn('zomboidtools_moves', 'tries')) {
            Schema::table('zomboidtools_moves', function (Blueprint $table): void {
                $table->unsignedTinyInteger('tries')->default(0);
            });
        }
    }

    public function down(): void {}
};

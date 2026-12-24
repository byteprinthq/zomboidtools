<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The save folder a move is for. Rows that are there already have none; what they are for is read from their copy.
        if (! Schema::hasColumn('zomboidtools_moves', 'folder')) {
            Schema::table('zomboidtools_moves', function (Blueprint $table): void {
                $table->text('folder')->nullable();
            });
        }
    }

    public function down(): void {}
};

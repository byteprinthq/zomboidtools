<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Both are kept when the extension is removed, so each step looks first.
        if (! Schema::hasTable('zomboidtools_moves')) {
            Schema::create('zomboidtools_moves', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('server_id')->unique();
                $table->string('kind', 5);
                $table->string('copy', 30);
                $table->string('keep', 30)->nullable();
                $table->unsignedInteger('done')->default(0);
                $table->unsignedInteger('total')->default(0);
                $table->string('why', 10)->nullable();
                $table->unsignedBigInteger('beat')->default(0);
                $table->json('parts');
                $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
                $table->index('beat');
            });
        }
        // The two questions of every minute.
        if (! Schema::hasIndex('zomboidtools_servers', ['at'])) {
            Schema::table('zomboidtools_servers', function (Blueprint $table): void {
                $table->index('at');
                $table->index(['watch', 'checked_at']);
            });
        }
    }

    public function down(): void {}
};

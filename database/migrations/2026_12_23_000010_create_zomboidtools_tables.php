<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kept when the extension is removed, so it is made only when it is not there.
        if (Schema::hasTable('zomboidtools_servers')) {
            return;
        }
        Schema::create('zomboidtools_servers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->unsignedInteger('user_id')->nullable();
            $table->boolean('watch')->default(false);
            $table->unsignedSmallInteger('delay')->default(10);
            $table->string('message', 200)->nullable();
            $table->unsignedBigInteger('at')->nullable();
            $table->string('reason', 10)->nullable();
            $table->json('said')->nullable();
            $table->json('acted')->nullable();
            $table->string('note', 20)->nullable();
            $table->unsignedBigInteger('checked_at')->default(0);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void {}
};

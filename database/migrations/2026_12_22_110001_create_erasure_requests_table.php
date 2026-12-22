<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erasure_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('subject_lookup', 64)->nullable()->unique();
            $table->string('mode', 16);
            $table->uuid('organisation_id')->nullable();
            $table->string('status', 16)->index();
            $table->json('steps');
            $table->text('subject')->nullable();
            $table->dateTime('requested_at');
            $table->dateTime('completed_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error_code', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erasure_requests');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('chats', function (Blueprint $table): void {
                $table->dropForeign(['created_by_user_id']);
                $table->unsignedBigInteger('created_by_user_id')->nullable()->change();
                $table->foreign('created_by_user_id')->references('id')->on('users')->nullOnDelete();
            });
        });
    }

    public function down(): void
    {
        if (DB::table('chats')->whereNull('created_by_user_id')->exists()) {
            throw new LogicException('A chat with an erased creator cannot be assigned its original creator.');
        }

        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('chats', function (Blueprint $table): void {
                $table->dropForeign(['created_by_user_id']);
                $table->unsignedBigInteger('created_by_user_id')->nullable(false)->change();
                $table->foreign('created_by_user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        });
    }
};

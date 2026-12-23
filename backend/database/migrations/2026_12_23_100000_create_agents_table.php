<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agent members (General Claude, Claudette): users with account_type `agent`, which never sign
     * in, so they have no Google subject (a unique column accepts several NULLs).
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE users ALTER COLUMN google_sub DROP NOT NULL');
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_account_type_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_account_type_check CHECK (account_type IN ('member', 'demo', 'seed', 'agent'))");

        Schema::create('agents', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('slug')->unique();
            $table->boolean('enabled')->default(true);
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('context_messages');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agents');
        DB::statement("DELETE FROM users WHERE account_type = 'agent'");
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_account_type_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_account_type_check CHECK (account_type IN ('member', 'demo', 'seed'))");
        DB::statement('ALTER TABLE users ALTER COLUMN google_sub SET NOT NULL');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the agent workers poll: one row per message that addressed an agent. */
    public function up(): void
    {
        Schema::create('agent_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('message_id')->constrained('messages')->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained('channels')->cascadeOnDelete();
            $table->foreignId('thread_root_id')->nullable()->constrained('messages')->cascadeOnDelete();
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->string('status');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();

            $table->unique(['agent_user_id', 'message_id']);
            $table->index(['agent_user_id', 'status', 'id']);
            $table->index(['agent_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_requests');
    }
};

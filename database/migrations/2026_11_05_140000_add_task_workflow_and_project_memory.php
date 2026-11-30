<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_tasks', function (Blueprint $table) {
            $table->string('workflow_status', 32)->default('needs_reply')->after('status');
            $table->boolean('workflow_locked')->default(false)->after('workflow_status');
            $table->timestamp('closed_at')->nullable()->after('workflow_locked');
            $table->index('workflow_status');
        });

        Schema::create('project_memory_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->foreignId('source_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'pinned']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_memory_facts');

        Schema::table('project_tasks', function (Blueprint $table) {
            $table->dropIndex(['workflow_status']);
            $table->dropColumn(['workflow_status', 'workflow_locked', 'closed_at']);
        });
    }
};

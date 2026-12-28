<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('project_sync_links', function (Blueprint $table) {
            $table->foreignId('project_id')->primary()->constrained()->cascadeOnDelete();
            $table->uuid('sync_id')->unique();
            $table->string('master', 64)->nullable();
            $table->string('last_sender', 64)->nullable();
            $table->text('aliases')->nullable();
        });
        Schema::table('configuration_transfer_operations', function (Blueprint $table) {
            $table->string('project_channel', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('configuration_transfer_operations', function (Blueprint $table) {
            $table->dropColumn('project_channel');
        });
        Schema::dropIfExists('project_sync_links');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('project_sync_links', function (Blueprint $table) {
            $table->uuid('policy_revision')->nullable();
        });
        Schema::create('project_sync_blobs', function (Blueprint $table) {
            $table->char('scope', 64);
            $table->char('digest', 64);
            $table->longText('descriptor');
            $table->primary(['scope', 'digest']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_sync_blobs');
        Schema::table('project_sync_links', function (Blueprint $table) {
            $table->dropColumn('policy_revision');
        });
    }
};

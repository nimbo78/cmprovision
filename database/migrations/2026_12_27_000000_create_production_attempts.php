<?php

use App\Models\Cm;
use App\Models\ProductionAttempt;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('production_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('serial');
            $table->string('mac')->nullable();
            // Snapshot the project. Renaming or deleting it must not rewrite earlier results.
            $table->unsignedBigInteger('project_id')->nullable();
            $table->string('project_name')->nullable();
            $table->timestamp('started_at')->index();
            $table->index(['project_id', 'started_at']);
            $table->string('outcome');
            $table->string('cause')->nullable();
            $table->unsignedInteger('seconds')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->boolean('imported')->default(false);
        });
        Schema::table('cms', fn (Blueprint $table) => $table->unsignedBigInteger('production_attempt_id')->nullable());

        // Only one snapshot survives per module on an older station. Never infer runs from log text.
        DB::transaction(function () {
            Cm::whereNotNull('provisioning_started_at')->whereNull('usb_prep_at')->with('project:id,name')
                ->chunkById(50, function ($modules) {
                    foreach ($modules as $cm) {
                        $id = ProductionAttempt::begin($cm, $cm->project, true);
                        DB::table('cms')->where('id', $cm->id)->update(['production_attempt_id' => $id]);
                    }
                });
        });
    }

    public function down(): void
    {
        Schema::table('cms', fn (Blueprint $table) => $table->dropColumn('production_attempt_id'));
        Schema::dropIfExists('production_attempts');
    }
};

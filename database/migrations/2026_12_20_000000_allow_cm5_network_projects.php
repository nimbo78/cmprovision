<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // SQLite must be able to suspend foreign keys while rebuilding projects.
    public $withinTransaction = false;

    public function up(): void
    {
        $this->changeDevices(['cm4', 'cm5']);
    }

    public function down(): void
    {
        $this->changeDevices(['cm4']);
    }

    private function changeDevices(array $devices): void
    {
        // On SQLite the change rebuilds projects. Disable cascading deletes
        // before BEGIN, then keep the copy, drop and rename atomic.
        Schema::withoutForeignKeyConstraints(function () use ($devices) {
            DB::transaction(function () use ($devices) {
                if (!in_array('cm5', $devices, true) && DB::table('projects')->where('device', 'cm5')->exists()) {
                    throw new RuntimeException('Remove CM5 projects before reverting CM5 support.');
                }
                Schema::table('projects', fn (Blueprint $table) => $table->enum('device', $devices)->change());
            });
        });
    }
};

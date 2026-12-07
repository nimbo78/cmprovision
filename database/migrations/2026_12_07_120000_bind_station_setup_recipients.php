<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cms', fn (Blueprint $table) => $table->boolean('station_setup_required')->default(false));
        Schema::table('station_setup_runs', function (Blueprint $table) {
            $table->string('target_mac', 17)->nullable();
            $table->unsignedBigInteger('target_project_id')->nullable();
            $table->string('approved_fingerprint', 50)->nullable();
        });

        // A run from the old protocol cannot prove where its credentials went.
        // Its CM timeline remains available. Require a new run for any unfinished setup.
        DB::table('cms')->whereExists(fn ($q) => $q->selectRaw('1')->from('station_setup_runs')
            ->whereColumn('station_setup_runs.cm_id', 'cms.id')->whereColumn('station_setup_runs.run', 'cms.diagnostics_token'))
            ->update(['station_setup_required' => true]);
        $activePhases = ['preinstall', 'write', 'verify', 'postinstall', 'firstboot'];
        DB::table('cms')->whereIn('phase', $activePhases)
            ->where(fn ($q) => $q->where('station_setup_required', true)->orWhereIn('project_id',
                DB::table('projects')->select('id')->whereNotNull('station_setup')))
            ->update(['station_setup_required' => true, 'phase' => 'failed',
                'phase_detail' => 'Installed OS access requires a fresh run after the enrollment upgrade.']);
        // Earlier scripts published the diagnostics token. Completed or expired rows may have lost their setup history.
        // Keep only the tokens still needed by live ordinary writes and diagnostics.
        DB::table('cms')->where('station_setup_required', true)
            ->orWhereIn('project_id', DB::table('projects')->select('id')->whereNotNull('station_setup'))
            ->orWhereNotIn('phase', $activePhases)->orWhereNull('phase')
            ->orWhereNull('provisioning_started_at')->orWhere('provisioning_started_at', '<', now()->subHours(12))
            ->update(['diagnostics_token' => null, 'diagnostics_requested_at' => null]);
        DB::table('station_setup_runs')->where('state', '!=', 'applied')->delete();
        DB::table('station_setup_runs')->where('state', 'applied')->update([
            'state' => 'legacy_applied', 'run' => '', 'host_key' => null, 'web_setup_code' => null, 'settings' => null,
        ]);
        // SQLite also sees bulk writes and prevents a changed identity regaining an old grant if later changed back.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER invalidate_station_setup_target
            AFTER UPDATE OF serial, mac, cid, project_id, diagnostics_token, station_setup_required ON cms
            WHEN OLD.serial IS NOT NEW.serial OR OLD.mac IS NOT NEW.mac OR OLD.cid IS NOT NEW.cid
                OR OLD.project_id IS NOT NEW.project_id OR OLD.diagnostics_token IS NOT NEW.diagnostics_token
                OR OLD.station_setup_required IS NOT NEW.station_setup_required
            BEGIN
                DELETE FROM station_setup_runs WHERE cm_id = OLD.id;
            END
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS invalidate_station_setup_target');
        DB::table('station_setup_runs')->delete();
        Schema::table('station_setup_runs', fn (Blueprint $table) => $table->dropColumn(['target_mac', 'target_project_id', 'approved_fingerprint']));
        Schema::table('cms', fn (Blueprint $table) => $table->dropColumn('station_setup_required'));
    }
};

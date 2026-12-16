<?php

use App\Models\UsbPrepBoard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('usb_prep_boards', function (Blueprint $table) {
            $table->char('serial', 16)->primary();
            $table->uuid('batch_id');
            $table->string('mac', 17);
            $table->string('hostname')->nullable();
            $table->char('cid', 32);
            // Reports for a started write can outlive the selected project.
            $table->unsignedBigInteger('project_id');
            $table->char('image_sha', 64);
            $table->string('origin');
            $table->char('run', 64)->unique();
            $table->uuid('boot_id')->nullable();
            $table->string('state', 12);
            $table->unsignedInteger('attempt');
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['batch_id', 'state']);
        });

        $settings = DB::table('settings');
        $previous = (clone $settings)->where('key', 'usb_prep_project')->value('value');
        if ($previous === null) return; // A classic bootloader-only lease keeps its original deadline.

        $old = json_decode($previous, true) ?: [];
        $cm = DB::table('cms')->where('serial', $old['serial'] ?? '')->first();
        $run = $old['run'] ?? null;
        if ($cm && $cm->report_token && is_string($run) && hash_equals(hash('sha256', $cm->report_token), $run)) {
            $state = $old['state'] ?? '';
            if ($state === 'running' && !in_array($cm->phase, ['done', 'failed'], true)
                && isset($old['mac'], $old['cid'], $old['project_id'], $old['image_sha'], $old['origin'], $old['boot_id'])
                && Str::isUuid($old['boot_id'])) {
                DB::table('usb_prep_boards')->insert([
                    'batch_id' => UsbPrepBoard::LEGACY_BATCH, 'serial' => $cm->serial,
                    'mac' => $old['mac'], 'cid' => $old['cid'], 'project_id' => $old['project_id'],
                    'image_sha' => $old['image_sha'], 'origin' => $old['origin'], 'run' => $run,
                    'boot_id' => $old['boot_id'], 'state' => 'running', 'attempt' => 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif (in_array($state, ['issued', 'running'], true)) {
                $fields = ['report_token' => Str::random(40)];
                if (!in_array($cm->phase, ['done', 'failed'], true)) {
                    $fields += ['phase' => 'failed', 'phase_detail' => 'The single-board USB permission ended during the upgrade.'];
                }
                DB::table('cms')->where('id', $cm->id)->update($fields);
            }
        }
        (clone $settings)->where('key', 'usb_prep_project')->delete();
        $settings->updateOrInsert(['key' => 'usb_prep_until'], ['value' => '0']);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'usb_prep_batch')->delete();
        Schema::dropIfExists('usb_prep_boards');
    }
};

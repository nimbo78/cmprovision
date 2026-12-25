<?php

namespace App\Mcp;

use App\Models\Cm;
use App\Services\Automation\{Action, StandApi};
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\{Request, Response, ResponseFactory};
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class StandTool extends Tool
{
    public function __construct(private Action $action)
    {
        $this->name = 'cmprovision_'.$action->value;
        $this->description = match ($action) {
            Action::Station => 'Get the station version, active project, USB mode and current or last batch.',
            Action::Modules => 'List recorded modules by increasing ID. Filter by phase, project or a literal hostname, MAC or serial fragment. Pass next_after as after.',
            Action::Module => 'Inspect one recorded module, its last run, progress, failure cause, eMMC wear and diagnostic warnings.',
            Action::Projects => 'List project IDs, active selection, target and image IDs. Pass next_after as after.',
            Action::Images => 'List local OS images with readiness, sizes and checksums. Pass next_after as after.',
            Action::Switches => 'List switches in display order with poll health and IDs from the existing Ports cache.',
            Action::Ports => 'Read cached port links, PoE watts and connected serials for one switch. Check poll and checked_at before using the data.',
            Action::UsbStatus => 'Read USB mode, timer, rpiboot, project and board attempts including unfinished writes after Stop. Pass next_after_serial as after_serial.',
            Action::StartPrep => 'Start USB Prep immediately. Only the EEPROM bootloader is written. Expires after one idle hour. Returns until for Stop.',
            Action::StartEth => 'Start USB to Ethernet immediately for project_id. OVERWRITES eMMC on eligible USB boards until Stop. Returns batch_id. Does not switch the station project.',
            Action::StopUsb => 'Stop accepting USB boards and preserve running writes. Pass exactly one current value from USB status: batch_id for USB to Ethernet, until for USB Prep.',
            Action::FlashAgain => 'Request one more flash of a finished or blocked board in the current USB batch. Use batch_id, serial and attempt from the board row. An accepted request is not a completed flash.',
            Action::MarkInterrupted => 'Mark a silent USB write as failed and revoke its reports, even after Stop. Pass batch_id, serial, attempt and last_report from a row with can_mark_interrupted. Does not cut power.',
            Action::Prepare => 'Inspect one registered sensor via its installed key for the active project. Creates a short-lived operation without erasing. Show the plan for human approval.',
            Action::Confirm => 'ERASE the inspected module and request network re-provisioning. Only after explicit human approval of this exact serial, project and image. Never retry automatically.',
            Action::Operation => 'Check a re-provision operation created by this token. After booted, follow the new run using get_module.',
        };
    }

    public function annotations(): array
    {
        $read = $this->action->readOnly();
        return ['readOnlyHint' => $read, 'destructiveHint' => !$read && $this->action !== Action::Prepare,
            'idempotentHint' => $read, 'openWorldHint' => !$read];
    }

    public function schema(JsonSchema $schema): array
    {
        $params = [];
        foreach ($this->action->fields() as $key) {
            $field = match ($key) {
                'serial' => $schema->string()->pattern(Action::SERIAL),
                'after_serial' => $schema->string()->pattern(Action::SERIAL),
                'batch_id' => $schema->string()->pattern(Action::BATCH),
                'attempt' => $schema->integer()->min(1),
                'last_report' => $schema->integer()->min(1)->description('Exact last progress timestamp from USB status, in Unix seconds.'),
                'until' => $schema->integer()->min(1)->description('Current USB Prep expiry in Unix seconds.'),
                'confirm_serial' => $schema->string()->pattern(Action::SERIAL)->description('Exact hardware serial approved for erasure.'),
                'operation_id' => $schema->string()->pattern(Action::OPERATION),
                'phase' => $schema->string()->enum(array_keys(Cm::PHASE_LABELS)),
                'q' => $schema->string()->min(1)->max(64),
                'limit' => $schema->integer()->min(1)->max(Action::MAX_PAGE_SIZE)->default(Action::PAGE_SIZE),
                'after' => $schema->integer()->min(0),
                'project_id', 'switch_id' => $schema->integer()->min(1),
            };
            $params[$key] = $this->action->required($key) ? $field->required() : $field;
        }
        return $params;
    }

    public function handle(Request $request, StandApi $api): Response|ResponseFactory
    {
        try {
            return Response::structured($api->run($this->action, $request->user(), $request->all()));
        } catch (ValidationException $e) {
            return Response::error($e->validator->errors()->first());
        } catch (HttpExceptionInterface $e) {
            return Response::error($e->getMessage() ?: 'This operation is not available.');
        }
    }
}

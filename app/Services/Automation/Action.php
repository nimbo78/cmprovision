<?php

namespace App\Services\Automation;

use App\Models\Cm;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

enum Action: string
{
    case Station = 'get_station';
    case Modules = 'list_modules';
    case Module = 'get_module';
    case Projects = 'list_projects';
    case Images = 'list_images';
    case Switches = 'list_switches';
    case Ports = 'list_ports';
    case UsbStatus = 'get_usb_status';
    case StartPrep = 'start_usb_prep';
    case StartEth = 'start_usb_eth';
    case StopUsb = 'stop_usb';
    case FlashAgain = 'flash_again';
    case MarkInterrupted = 'mark_interrupted';
    case Prepare = 'prepare_reprovision';
    case Confirm = 'confirm_reprovision';
    case Operation = 'get_reprovision';

    public const PAGE_SIZE = 20;
    public const MAX_PAGE_SIZE = 50;
    public const SERIAL = '^[0-9a-f]{16}$';
    public const OPERATION = '^[0-9a-f]{32}$';
    public const BATCH = '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';

    public function allowed(User $user): bool
    {
        $abilities = $user->currentAccessToken()?->abilities ?? [];
        if (!in_array('stand:read', $abilities, true)) return false;
        return match ($this) {
            self::Station, self::Modules, self::Module, self::Projects, self::Images,
                self::Switches, self::Ports, self::UsbStatus => true,
            self::StartPrep, self::StartEth, self::StopUsb, self::FlashAgain, self::MarkInterrupted =>
                in_array('stand:usb', $abilities, true),
            self::Prepare, self::Confirm, self::Operation => in_array('stand:reprovision', $abilities, true),
        };
    }

    public function readOnly(): bool
    {
        return match ($this) {
            self::Station, self::Modules, self::Module, self::Projects, self::Images,
                self::Switches, self::Ports, self::UsbStatus, self::Operation => true,
            default => false,
        };
    }

    /** Identical field sets for REST validation and MCP tool discovery. */
    public function fields(): array
    {
        return match ($this) {
            self::Station, self::Switches, self::StartPrep => [],
            self::UsbStatus => ['after_serial', 'limit'],
            self::StartEth => ['project_id'],
            self::StopUsb => ['batch_id', 'until'],
            self::FlashAgain => ['batch_id', 'serial', 'attempt'],
            self::MarkInterrupted => ['batch_id', 'serial', 'attempt', 'last_report'],
            self::Modules => ['phase', 'project_id', 'q', 'after', 'limit'],
            self::Projects, self::Images => ['after', 'limit'],
            self::Ports => ['switch_id'],
            self::Module => ['serial'],
            self::Prepare => ['serial', 'project_id'],
            self::Operation => ['operation_id'],
            self::Confirm => ['operation_id', 'confirm_serial', 'project_id'],
        };
    }

    public function required(string $field): bool
    {
        return !in_array($this, [self::Modules, self::Projects, self::Images, self::UsbStatus, self::StopUsb], true);
    }

    public function validate(array $input): array
    {
        $rules = [];
        foreach ($this->fields() as $key) {
            $type = match ($key) {
                'serial', 'confirm_serial', 'after_serial' => ['string', 'regex:/'.self::SERIAL.'/D'],
                'batch_id' => ['string', 'regex:/'.self::BATCH.'/D'],
                'operation_id' => ['string', 'regex:/'.self::OPERATION.'/D'],
                'phase' => ['string', Rule::in(array_keys(Cm::PHASE_LABELS))],
                'q' => ['string', 'min:1', 'max:64'],
                'limit' => ['integer', 'between:1,'.self::MAX_PAGE_SIZE],
                'after' => ['integer', 'min:0'],
                'project_id', 'switch_id', 'attempt', 'last_report', 'until' => ['integer', 'min:1'],
            };
            $rules[$key] = [$this->required($key) ? 'required' : 'sometimes', ...$type];
        }
        if (array_diff_key($input, $rules))
            throw ValidationException::withMessages(['arguments' => ['Unexpected argument. Check the tool or endpoint parameters.']]);
        if ($this === self::StopUsb && count($input) !== 1)
            throw ValidationException::withMessages(['arguments' => ['Pass batch_id for USB to Ethernet or until for USB Prep.']]);
        foreach ($input as $key => $value)
            if (!is_string($value) && !is_int($value))
                throw ValidationException::withMessages([$key => ["Invalid value for $key."]]);
        return Validator::make($input, $rules)->validate();
    }
}

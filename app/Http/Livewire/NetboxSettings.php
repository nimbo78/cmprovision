<?php

namespace App\Http\Livewire;

use App\Models\Project;
use App\Models\Setting;
use App\Services\NetBoxDevices;
use App\Services\NetBoxExport;
use App\Support\NetBoxLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/* Settings → Provisioning (2.21.0): what the files for NetBox say of every device: its site, role, manufacturer and device type,
   the status, the name and type of the interface, and which NetBox it is (where the MAC address goes) */
class NetboxSettings extends Component
{
    public $site = '', $role = '', $manufacturer = '', $device_type = '', $status = '', $interface = '', $interface_type = '', $mac_style = '';
    public $notice;
    public string $domain = '';
    #[Locked]
    public string $originalDomain;
    public array $projectStatus = [];
    #[Locked]
    public array $originalRules = [];

    public function mount()
    {
        $this->domain = $this->originalDomain = NetBoxLinks::domain();
        $this->originalRules = NetBoxDevices::rules();
        foreach (Project::pluck('id') as $id)
            $this->projectStatus[$id] = $this->originalRules[$id] ?? 'off';
        foreach (NetBoxExport::settings() as $key => $value)
            $this->$key = $value;
    }

    public function save()
    {
        $this->notice = null;
        $this->resetErrorBag();
        $domain = NetBoxLinks::normalize($this->domain);
        if ($domain === null) {
            $this->addError('domain', 'Enter a domain such as netbox.example.org without a path or port (up to 63 characters).');
            return;
        }
        $text = ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1f]+$/'];
        $values = $this->validate([
            'site' => $text, 'role' => $text, 'manufacturer' => $text, 'device_type' => $text,
            'status' => ['required', Rule::in(NetBoxExport::STATUSES)],
            'interface' => $text, 'interface_type' => $text,
            'mac_style' => ['required', Rule::in(array_keys(NetBoxExport::MAC_STYLES))],
            'projectStatus' => ['array'],
            'projectStatus.*' => ['required', 'string', Rule::in(['off', ...NetBoxExport::STATUSES])],
        ]);
        DB::transaction(function () use ($domain, $values) {
            if ($this->originalDomain !== NetBoxLinks::domain()) {
                $this->addError('domain', 'The NetBox domain changed. Refresh before saving.');
                return;
            }
            $ids = Project::pluck('id', 'id')->all();
            if ($this->originalRules !== NetBoxDevices::rules() || array_diff_key($this->projectStatus, $ids)
                || array_diff_key($ids, $this->projectStatus)) {
                $this->addError('projectStatus', 'Projects or sync rules changed. Refresh before saving.');
                return;
            }
            $rules = array_filter($this->projectStatus, fn ($status) => $status !== 'off');
            if ($rules !== $this->originalRules) {
                Setting::updateOrCreate(['key' => NetBoxDevices::RULES], ['value' => json_encode($rules, JSON_THROW_ON_ERROR)]);
                $this->originalRules = $rules;
            }
            if ($domain !== $this->originalDomain) {
                Setting::updateOrCreate(['key' => NetBoxLinks::DOMAIN], ['value' => $domain]);
                // Changing the destination never opts the new server into printed labels.
                Setting::where('key', NetBoxLinks::LABELS)->delete();
            }
            NetBoxExport::save($values);
            $this->domain = $this->originalDomain = $domain;
            $this->notice = 'Saved NetBox settings.';
        });
    }

    /* The defaults go into the form; they are kept when saved */
    public function useDefaults()
    {
        foreach (NetBoxExport::DEFAULTS as $key => $value)
            $this->$key = $value;
        $this->notice = null;
    }

    public function render()
    {
        return view('livewire.netbox-settings', [
            'statuses' => NetBoxExport::STATUSES, 'macStyles' => NetBoxExport::MAC_STYLES,
            'projects' => Project::orderBy('name')->pluck('name', 'id'), 'syncMode' => NetBoxDevices::mode(),
        ]);
    }
}

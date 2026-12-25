<?php

namespace App\Http\Livewire;

use App\Models\Project;
use App\Models\SensorPrint;
use App\Models\Setting;
use App\Services\SensorLabelPrinter;
use App\Support\NetBoxLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithoutUrlPagination;

class SensorPrinter extends Component
{
    use WithPagination, WithoutUrlPagination, Concerns\ManagesLabelBatch;

    private const WIFI_ADDRESS = ['required', 'ipv4', 'regex:/\A(?:10\.|172\.(?:1[6-9]|2[0-9]|3[01])\.|192\.168\.)/'];

    public string $mode = 'off';
    public string $address = '';
    public int $tape = 24;
    public string $kind = 'case';
    public string $fault = 'chip';
    public string $teamTag = '';
    public bool $netboxQr = false;
    #[Locked]
    public string $netboxHost = '';
    public bool $layoutSaved = false;
    #[Locked]
    public array $nearby = [];
    #[Locked]
    public string $original;
    #[Locked]
    public ?string $sample = null;
    #[Locked]
    public ?int $savedProject = null;
    public string $message = '';

    private function fillProfile(array $profile): void
    {
        $this->mode = $profile['mode'];
        $this->address = $profile['address'];
        $this->tape = $profile['tape'];
        $this->nearby = [];
        $this->sample = null;
        $this->message = '';
        $this->resetErrorBag();
    }

    public function selectPrinter(string $key): void
    {
        $profile = SensorLabelPrinter::settings()['printers'][$key] ?? null;
        if ($profile) $this->fillProfile($profile);
    }

    public function mount(): void
    {
        $this->cancel();
    }

    public function cancel(): void
    {
        $current = SensorLabelPrinter::settings();
        $this->original = SensorLabelPrinter::endpoint($current);
        $this->fillLayout($current);
        $this->fillProfile($current);
    }

    private function fillLayout(array $current): void
    {
        $this->netboxHost = NetBoxLinks::domain();
        $this->netboxQr = $current['netbox'] !== '';
        $this->teamTag = $current['team_tag'];
        $this->layoutSaved = false;
        $this->sample = null;
        $this->resetErrorBag(['teamTag', 'netboxHost', 'preview']);
    }

    public function revertLayout(): void
    {
        $this->fillLayout(SensorLabelPrinter::settings());
    }

    private function qrDomain(): string
    {
        return $this->netboxQr ? $this->netboxHost : '';
    }

    private function validateTeamTag(): void
    {
        $this->teamTag = trim($this->teamTag);
        $this->validateOnly('teamTag', [
            'teamTag' => ['nullable', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,15}\z/'],
        ], ['teamTag.regex' => 'Use up to 16 letters (A–Z), digits, dots, hyphens or underscores. Start with a letter or digit.']);
    }

    public function saveLayout(): void
    {
        $this->resetErrorBag(['netboxHost', 'printer']);
        $this->layoutSaved = false;
        $this->validateTeamTag();
        $domain = $this->qrDomain();
        if ($this->netboxQr && $domain === '') {
            $this->addError('netboxHost', 'Set a NetBox domain in Settings first.');
            return;
        }
        DB::transaction(function () use ($domain) {
            $current = SensorLabelPrinter::settings();
            if ($this->original !== SensorLabelPrinter::endpoint($current) || $this->netboxHost !== NetBoxLinks::domain()) {
                $this->addError('netboxHost', 'Label settings changed. Refresh before saving.');
                return;
            }
            $current['netbox'] = $domain;
            if ($current['team_tag'] !== $this->teamTag) {
                $current['team_tag'] = $this->teamTag;
                $this->persist($current);
            }
            Setting::updateOrCreate(['key' => NetBoxLinks::LABELS], ['value' => $this->netboxQr ? '1' : '0']);
            $this->original = SensorLabelPrinter::endpoint($current);
            $this->layoutSaved = true;
        });
    }

    public function forgetPrinter(string $key): void
    {
        DB::transaction(function () use ($key) {
            $current = SensorLabelPrinter::settings();
            if ($key === SensorLabelPrinter::profileId($current) || !isset($current['printers'][$key])) return;
            unset($current['printers'][$key]);
            $this->persist($current);
            $this->fillProfile($current);
        });
    }

    public function detectTape(): void
    {
        if ($this->mode !== 'e550w-wifi') return;
        $this->message = '';
        $this->resetErrorBag('printer');
        $this->address = trim($this->address);
        $this->validate(['address' => self::WIFI_ADDRESS], ['address.regex' => 'Enter a private IPv4 address.']);
        try {
            $width = app(SensorLabelPrinter::class)->detectTape($this->address);
            if ($width !== $this->tape) {
                $this->tape = $width;
                $this->updated('tape');
            }
            $this->message = "PT-E550W · {$width} mm tape detected.";
        } catch (\DomainException $error) {
            $this->addError('printer', $error->getMessage());
        } catch (\Throwable $error) {
            report($error);
            $this->addError('printer', 'Could not check the tape. Check the printer connection.');
        }
    }

    public function discover(): void
    {
        if ($this->mode !== 'ble') return;
        $this->resetErrorBag('printer');
        $this->nearby = [];
        $this->message = '';
        try {
            $devices = Cache::lock('sensor-label-discovery', 15)->get(fn () => app(SensorLabelPrinter::class)->discover());
            if ($devices === false) throw new \DomainException('A scan is already running. Try again shortly.');
            $this->nearby = $devices;
            if (!$devices) $this->message = 'No NIIMBOT found. Turn on the printer, close the phone app and try again.';
        } catch (\DomainException $error) {
            $this->addError('printer', $error->getMessage());
        } catch (\Throwable $error) {
            report($error);
            $this->addError('printer', 'Bluetooth scan unavailable. Check the station radio.');
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'mode') {
            $this->address = '';
            $this->nearby = [];
        }
        if (in_array($property, ['netboxQr', 'teamTag'], true)) {
            $this->layoutSaved = false;
            $this->resetErrorBag(['netboxHost', 'teamTag', 'printer']);
        }
        if (in_array($property, ['mode', 'tape', 'kind', 'fault', 'netboxQr', 'teamTag'], true)) {
            $this->resetErrorBag('preview');
            $this->sample = null;
        }
        if (in_array($property, ['mode', 'tape', 'address'], true)) {
            $this->resetErrorBag(['printer', 'address', 'tape', 'mode']);
            $this->message = '';
        }
    }

    public function preview(): void
    {
        $this->resetErrorBag('preview');
        $this->validateTeamTag();
        $this->validate([
            'mode' => ['required', Rule::in(array_keys(SensorLabelPrinter::MODES))],
            'tape' => 'required|integer|in:18,24',
            'kind' => 'required|in:case,box,fault',
            'fault' => ['required', Rule::in(array_keys(SensorLabelPrinter::FAULTS))],
        ]);
        $domain = $this->qrDomain();
        try {
            $this->sample = app(SensorLabelPrinter::class)->preview(SensorLabelPrinter::sample($this->kind, $this->fault),
                ['mode' => $this->mode, 'tape' => $this->tape, 'netbox' => $domain, 'team_tag' => $this->teamTag]);
        } catch (\Throwable $error) {
            report($error);
            $this->addError('preview', 'Label preview unavailable. Check the station printer software.');
        }
    }

    public function save(): void
    {
        $this->message = '';
        $this->address = match ($this->mode) {
            'ble' => strtoupper(trim($this->address)),
            'e550w-wifi' => trim($this->address),
            default => '',
        };
        $this->validate([
            'mode' => ['required', Rule::in(array_keys(SensorLabelPrinter::MODES))],
            'tape' => 'required|integer|in:18,24',
            'address' => match ($this->mode) {
                'ble' => ['required', 'regex:/\A(?:[A-F0-9]{2}:){5}[A-F0-9]{2}\z/'],
                'e550w-wifi' => self::WIFI_ADDRESS,
                default => 'nullable',
            },
        ], ['address.regex' => $this->mode === 'ble' ? 'Enter a Bluetooth address.' : 'Enter a private IPv4 address.']);
        DB::transaction(function () {
            $current = SensorLabelPrinter::settings();
            if (SensorLabelPrinter::endpoint($current) !== $this->original) {
                $this->addError('printer', 'The station printer changed. Refresh before saving.');
                return;
            }
            $profile = ['mode' => $this->mode, 'address' => $this->address, 'tape' => $this->tape];
            if ($this->mode !== 'off') $current['printers'][SensorLabelPrinter::profileId($profile)] = $profile;
            if (count($current['printers']) > 32) {
                $this->addError('printer', 'Forget an unused printer before adding another.');
                return;
            }
            $this->persist($profile + $current);
            $this->original = SensorLabelPrinter::endpoint($profile + $current);
            $this->nearby = [];
            $this->message = 'Printer settings saved.';
        });
    }

    public function saveRule(int $id, string $output, string $previous): void
    {
        $this->resetErrorBag('rule');
        $this->savedProject = null;
        DB::transaction(function () use ($id, $output, $previous) {
            $settings = SensorLabelPrinter::settings();
            $project = Project::find($id);
            if (!$project || !isset(SensorLabelPrinter::OUTPUTS[$output])
                || SensorLabelPrinter::rule($project, $settings) !== $previous) {
                $this->addError('rule', 'Project or print rule changed. Refresh and choose again.');
                return;
            }
            if (str_starts_with($previous, 'legacy-')) {
                $project->update(['label_id' => null, 'label_moment' => 'never']);
            }
            if ($output === 'off') unset($settings['projects'][$id]);
            else $settings['projects'][$id] = $output;
            $this->persist($settings);
            $this->savedProject = $id;
        });
    }

    private function persist(array $settings): void
    {
        unset($settings['netbox']);
        Setting::updateOrCreate(['key' => SensorLabelPrinter::SETTINGS], ['value' => json_encode($settings, JSON_THROW_ON_ERROR)]);
    }

    public function test(string $kind): void
    {
        $this->resetErrorBag('printer');
        $current = SensorLabelPrinter::settings();
        if ($kind === 'test' && ($this->original !== SensorLabelPrinter::endpoint($current)
            || $this->qrDomain() !== $current['netbox'] || $this->teamTag !== $current['team_tag'])) {
            $this->addError('printer', 'Save the label layout or refresh before printing.');
            return;
        }
        if ($current['mode'] !== $this->mode || $current['address'] !== $this->address
            || (SensorLabelPrinter::brother($this->mode) && $current['tape'] !== $this->tape)) {
            $this->addError('printer', 'Save the connection before testing.');
            return;
        }
        try {
            SensorLabelPrinter::manual(null, $kind, SensorLabelPrinter::endpoint($current));
            $this->resetPage('printPage');
            $this->dispatch('label-queued');
            $this->message = 'Queued. See Print jobs for the result.';
        } catch (\DomainException $error) {
            $this->addError('printer', $error->getMessage());
        }
    }

    public function render()
    {
        return view('livewire.sensor-printer', [
            'projects' => Project::with('label:id,name,printer_type')->orderBy('name')->get(['name', 'id', 'label_id', 'label_moment']),
            'active' => Project::getActiveId(),
            'recent' => SensorPrint::with('cm:id,mac')->latest('id')->simplePaginate(15, ['*'], 'printPage'),
            'saved' => SensorLabelPrinter::settings(),
            'qrDomain' => $this->qrDomain(),
            'modes' => SensorLabelPrinter::MODES,
            'brother' => SensorLabelPrinter::brother($this->mode),
            'faults' => SensorLabelPrinter::FAULTS,
        ]);
    }
}

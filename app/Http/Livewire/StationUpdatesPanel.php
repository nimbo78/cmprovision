<?php

namespace App\Http\Livewire;

use App\Services\StationUpdates;
use App\Services\StationUpdatesControl;
use Laravel\Jetstream\ConfirmsPasswords;
use Livewire\Attributes\Locked;
use Livewire\Component;

class StationUpdatesPanel extends Component
{
    use ConfirmsPasswords;
    public bool $applicationCheck = false, $utilityCheck = false, $open = false;
    public bool $automatic = false;
    public array $installParts = StationUpdates::COMPONENTS, $installDays = [1, 2, 3, 4, 5, 6, 7];
    public string $startTime = '02:00', $endTime = '05:00';
    #[Locked] public ?string $scheduleRevision = null;
    #[Locked] public ?string $scheduleMessage = null;
    #[Locked] public string $component = 'application';
    #[Locked] public ?array $confirmation = null;
    public ?string $error = null;
    public function mount(): void
    {
        $preferences = app(StationUpdates::class)->preferences();
        $this->applicationCheck = $preferences['application'];
        $this->utilityCheck = $preferences['utility-os'];
        $this->loadSchedule(app(StationUpdatesControl::class)->status());
    }

    private function loadSchedule(array $status): void
    {
        $this->scheduleRevision = $status['schedule_revision'] ?? null;
        $schedule = $status['schedule'] ?? null;
        $this->reset('automatic', 'installParts', 'installDays', 'startTime', 'endTime');
        if ($schedule) {
            $this->automatic = true;
            $this->installParts = $schedule['components'];
            $this->installDays = $schedule['days'];
            $this->startTime = $schedule['start'];
            $this->endTime = $schedule['end'];
        }
    }

    public function saveSchedule(): void
    {
        $this->actor();
        $this->ensurePasswordIsConfirmed();
        $this->scheduleMessage = $this->error = null;
        $this->resetValidation();
        $policy = null;
        if ($this->automatic) {
            $this->validate([
                'installParts' => 'required|array|list|min:1|max:2',
                'installParts.*' => 'string|distinct|in:application,utility-os',
                'installDays' => 'required|array|list|min:1|max:7',
                'installDays.*' => 'integer|distinct|between:1,7',
                'startTime' => 'required|date_format:H:i',
                'endTime' => 'required|date_format:H:i',
            ]);
            $minutes = static fn (string $time) => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3);
            if (($minutes($this->endTime) - $minutes($this->startTime) + 1440) % 1440 < 30) {
                $this->addError('endTime', 'Allow at least 30 minutes for the installation window.');
                return;
            }
            $days = array_map('intval', array_values($this->installDays));
            sort($days);
            $policy = ['components' => array_values(array_intersect(StationUpdates::COMPONENTS, $this->installParts)),
                'days' => $days, 'start' => $this->startTime, 'end' => $this->endTime, 'zone' => config('app.display_timezone')];
        }
        try {
            $saved = app(StationUpdatesControl::class)->request(['action' => 'schedule', 'revision' => $this->scheduleRevision, 'policy' => $policy]);
            $this->loadSchedule($saved);
            logger()->notice('Station update schedule changed', ['user' => auth()->id(), 'schedule' => $policy]);
            $this->scheduleMessage = $policy ? 'Schedule saved.' : 'Automatic installation disabled.';
            $this->dispatch('schedule-saved');
        } catch (\RuntimeException $error) { $this->error = $error->getMessage(); }
    }
    private function actor(): string
    {
        abort_unless(auth()->check(), 403);
        return 'web:'.auth()->id().':'.hash('sha256', session()->getId());
    }
    public function updatedApplicationCheck(): void { $this->savePreferences(); }
    public function updatedUtilityCheck(): void { $this->savePreferences(); }
    private function savePreferences(): void
    {
        $this->actor();
        app(StationUpdates::class)->savePreferences($this->applicationCheck, $this->utilityCheck);
    }
    private function execute(callable $action): void
    {
        $this->actor();
        $this->error = null;
        try { $result = $action(); $this->dispatch('station-update-started', id: $result['id'] ?? null); }
        catch (\RuntimeException|\InvalidArgumentException $error) { $this->error = $error->getMessage(); }
    }
    public function check(): void { $this->execute(fn () => app(StationUpdates::class)->check()); }
    public function selectComponent(string $component): void
    {
        $this->actor();
        abort_unless(in_array($component, StationUpdates::COMPONENTS, true), 422);
        $this->component = $component;
        $this->error = null;
    }
    public function download(string $component, string $tag): void
    {
        $this->execute(fn () => app(StationUpdates::class)->download($component, $tag));
    }
    public function begin(string $action, string $target): void
    {
        $actor = $this->actor();
        if ($action !== 'apply') $this->ensurePasswordIsConfirmed();
        $this->back();
        try { $this->confirmation = app(StationUpdates::class)->prepare($action, $target, $actor); $this->open = true; }
        catch (\RuntimeException|\InvalidArgumentException $error) { $this->error = $error->getMessage(); }
    }
    public function recheckSpace(): void
    {
        abort_unless($this->open && isset($this->confirmation['space']), 403);
        $this->begin($this->confirmation['action'], $this->confirmation['target']);
    }
    public function confirm(): void
    {
        $actor = $this->actor();
        abort_unless($this->open && $this->confirmation !== null, 403);
        if ($this->confirmation['action'] !== 'apply') $this->ensurePasswordIsConfirmed();
        if (!isset($this->confirmation['token'])) {
            $this->error = 'Recheck disk space before confirming.';
            return;
        }
        $this->execute(function () use ($actor) {
            $result = app(StationUpdates::class)->confirm($this->confirmation['token'], $actor);
            $this->open = false;
            $this->confirmation = null;
            return $result;
        });
    }
    public function back(): void
    {
        $actor = $this->actor();
        if (isset($this->confirmation['token'])) {
            try { app(StationUpdates::class)->abandon($this->confirmation['token'], $actor); }
            catch (\RuntimeException $expired) { /* An expired ticket is already inert. */ }
        }
        $this->open = false;
        $this->confirmation = null;
        $this->error = null;
    }
    public function updatedOpen(bool $value): void { if (!$value) $this->back(); }
    public function cancel(string $id): void { $this->execute(fn () => app(StationUpdates::class)->cancel($id)); }
    public function render()
    {
        $control = app(StationUpdatesControl::class);
        $status = $control->status();
        if ($status && ($status['schedule_revision'] ?? null) !== $this->scheduleRevision) {
            $this->loadSchedule($status);
            $this->scheduleMessage = 'Schedule changed. Review the current settings.';
            $this->dispatch('schedule-saved');
        }
        return view('livewire.station-updates-panel', ['available' => $control->available(), 'status' => $status]);
    }
}

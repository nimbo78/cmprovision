<?php

namespace App\Http\Livewire;

use App\Services\Wallboard;
use App\Models\Setting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

class WallboardSettings extends Component
{
    public $mode = 'off', $style = 'warm', $color_mode = 'dark', $view = 'auto', $rotation = 12, $notice = null;
    public $map_rotation = 12, $diagnostics_rotation = 12;
    public $auto_slide_types = Wallboard::AUTO_SLIDE_TYPES;

    public function mount(Wallboard $wallboard)
    {
        $settings = $wallboard->settings();
        foreach (['mode', 'view', 'rotation'] as $key) $this->$key = $settings[$key];
        foreach (Wallboard::SLIDE_TIMINGS as $key) $this->$key = $settings[$key] ?? $this->rotation;
        $this->auto_slide_types = $settings['auto_slide_types'] ?? Wallboard::AUTO_SLIDE_TYPES;
        $palette = $settings['palette'];
        $this->style = str_starts_with($palette, 'neutral') ? 'neutral' : 'warm';
        $this->color_mode = Setting::find('hdmi_color_mode')?->value === 'auto' ? 'auto' : (str_ends_with($palette, '-light') ? 'light' : 'dark');
    }

    public function save(Wallboard $wallboard)
    {
        abort_unless(Auth::check(), 403);
        $valid = $this->validate(['mode' => 'required|in:off,auto,on', 'style' => 'required|in:warm,neutral',
            'color_mode' => 'required|in:light,dark,auto', 'view' => ['required', Rule::in(array_keys(Wallboard::VIEWS))],
            'rotation' => 'required|integer|between:5,60', 'map_rotation' => 'required|integer|between:5,60',
            'diagnostics_rotation' => 'required|integer|between:5,60',
            'auto_slide_types' => 'required|array|min:1|max:3',
            'auto_slide_types.*' => ['required', 'distinct', Rule::in(Wallboard::AUTO_SLIDE_TYPES)]]);
        $palette = $valid['style'].($valid['color_mode'] === 'light' ? '-light' : '');
        $settings = ['mode' => $valid['mode'], 'palette' => $palette, 'view' => $valid['view'], 'rotation' => (int) $valid['rotation']];
        foreach (Wallboard::SLIDE_TIMINGS as $key) $settings[$key] = (int) $valid[$key];
        $types = Wallboard::normalizeSlideTypes($valid['auto_slide_types']);
        if ($types !== Wallboard::AUTO_SLIDE_TYPES) $settings['auto_slide_types'] = $types;
        try {
            $wallboard->save($settings);
            Setting::updateOrCreate(['key' => 'hdmi_color_mode'], ['value' => $valid['color_mode'] === 'auto' ? 'auto' : 'manual']);
            $this->notice = 'Saved. The display applies changes within a few seconds.';
        } catch (\Throwable $e) {
            $this->addError('mode', $e->getMessage());
        }
    }

    public function render(Wallboard $wallboard)
    {
        return view('livewire.wallboard-settings', ['status' => $wallboard->status()]);
    }
}

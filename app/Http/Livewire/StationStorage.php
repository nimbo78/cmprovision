<?php
namespace App\Http\Livewire;

use App\Models\Image;
use App\Services\ImageRemoval;
use App\Services\ImageSpace;
use App\Services\StationStorage as Storage;
use Illuminate\Support\Facades\Cache;
use Laravel\Jetstream\ConfirmsPasswords;
use Livewire\Attributes\Locked;
use Livewire\Component;

class StationStorage extends Component
{
    use ConfirmsPasswords;
    #[Locked] public ?array $status = null;
    #[Locked] public array $preview = [];
    public array $selected = [];
    public bool $previewOpen = false;
    public ?string $notice = null, $error = null;

    public function mount(): void { $this->status = Cache::get(Storage::CACHE_KEY); }

    public function refreshStatus(bool $force = false): void
    {
        abort_unless(auth()->check(), 403);
        $this->error = null;
        try { $this->status = app(Storage::class)->status($force); }
        catch (\RuntimeException $error) { $this->error = $error->getMessage(); }
    }

    public function previewCleanup(): void
    {
        abort_unless(auth()->check(), 403);
        $space = app(ImageSpace::class);
        $inventory = $space->inventory();
        $copies = $inventory['copies'];
        $keepers = Image::whereKey(array_unique(array_values($copies)))->get()->keyBy('id');
        $this->preview = $inventory['unused']->sortByDesc(fn ($i) => isset($copies[$i->id]))->take(250)
            ->map(fn ($i) => ['id'=>$i->id, 'name'=>$i->filename, 'bytes'=>$space->bytes([$i]),
                'copyOf'=>$copies[$i->id] ?? null,
                'revision'=>ImageRemoval::revision($i, $keepers->get($copies[$i->id] ?? null))])->values()->all();
        $this->selected = array_column(array_filter($this->preview, fn ($row) => $row['copyOf']), 'id');
        $this->previewOpen = true;
        $this->notice = null;
    }

    public function clean(): void
    {
        abort_unless(auth()->check() && $this->previewOpen && $this->preview !== [], 403);
        $this->ensurePasswordIsConfirmed();
        $removed = $protected = $bytes = 0;
        foreach ($this->preview as $item) {
            if (!in_array($item['id'], $this->selected, true)) continue;
            try {
                $image = Image::find($item['id']);
                $size = $image ? app(ImageSpace::class)->bytes([$image]) : 0;
                if (app(ImageRemoval::class)->remove($item['id'], false, true, $item['revision'], $item['copyOf'])) {
                    $removed++;
                    $bytes += $size;
                }
            } catch (\RuntimeException $claimed) { $protected++; }
        }
        $this->preview = $this->selected = []; $this->previewOpen = false;
        Cache::forget(Storage::CACHE_KEY); $this->status = null;
        $this->notice = 'Removed '.$removed.' unused images ('.Image::size($bytes).').'
            .($protected ? ' '.$protected.' images became protected and were kept.' : '');
        $this->refreshStatus(true);
    }

    public function render()
    {
        $selection = array_filter($this->preview, fn ($item) => in_array($item['id'], $this->selected, true));
        return view('livewire.station-storage', ['categories'=>Storage::CATEGORIES,
            'library'=>$this->status ? app(ImageSpace::class)->inventory() : null, 'picked'=>count($selection),
            'pickedBytes'=>array_sum(array_column($selection, 'bytes'))]);
    }
}

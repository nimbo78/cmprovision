<?php

namespace App\Http\Livewire;

use App\Models\Project;
use App\Services\Configuration\ProjectAuthority;
use App\Services\Configuration\ProjectExchange;
use App\Services\Configuration\SyncTransport;
use App\Services\Configuration\TransferPassword;
use App\Services\Configuration\TransferWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\ConfirmsPasswords;
use Livewire\Attributes\Title;
use Livewire\Component;
use RuntimeException;

#[Title('Project sync')]
class ProjectSync extends Component
{
    use ConfirmsPasswords;

    public ?int $project = null;
    public string $channel = 'https';
    public ?string $notice = null;

    public function mount(): void
    {
        $this->project = Project::orderBy('name')->value('id');
    }

    public function render()
    {
        $profile = app(SyncTransport::class)->profile();
        return view('livewire.project-sync', [
            'projects' => Project::orderBy('name')->get(['id', 'name']),
            'link' => DB::table('project_sync_links')->where('project_id', $this->project)->first(),
            'stationKey' => app(ProjectAuthority::class)->key(),
            'profile' => $profile ? array_intersect_key($profile, array_flip(['endpoint', 'bucket', 'region'])) : null,
            'savedPassword' => app(TransferPassword::class)->configured(),
            'recent' => app(TransferWorkspace::class)->recentSync(auth()->id(), session()->getId()),
        ]);
    }

    public function updatedProject(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
    }

    public function publish(#[\SensitiveParameter] ?string $password = null): void
    {
        $this->perform(function () use ($password) {
            $op = app(ProjectExchange::class)->publish(auth()->id(), session()->getId(), (int) $this->project,
                $this->channel, $password);
            $this->redirectRoute('settings.transfer', ['operation' => $op->id]);
        });
    }

    public function receive(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $certificate = ''): void
    {
        $this->perform(function () use ($code, $certificate) {
            $op = app(ProjectExchange::class)->receive(auth()->id(), session()->getId(), $code, $certificate);
            $this->redirectRoute('settings.transfer', ['operation' => $op->id]);
        });
    }

    public function policy(string $mode, ?string $expectedMaster, ?string $expectedSender): void
    {
        $this->perform(function () use ($mode, $expectedMaster, $expectedSender) {
            DB::transaction(function () use ($mode, $expectedMaster, $expectedSender) {
                $link = DB::table('project_sync_links')->where('project_id', $this->project)->first();
                if ($expectedMaster !== $link?->master || $expectedSender !== $link?->last_sender) {
                    throw new RuntimeException('The project policy changed. Reload this page before continuing.');
                }
                $authority = app(ProjectAuthority::class);
                $master = match ($mode) {
                    'local' => $authority->key(),
                    'last' => $link?->last_sender ?? throw new RuntimeException('Receive and review a project first.'),
                    'peer' => null,
                    default => throw new RuntimeException('Choose a project publishing policy.'),
                };
                $authority->setMaster((int) $this->project, $master);
            });
            $this->notice = 'Publishing policy saved on this station.';
        });
    }

    public function forgetLink(string $expected): void
    {
        $this->perform(function () use ($expected) {
            if (!DB::table('project_sync_links')->where('project_id', $this->project)
                ->where('sync_id', $expected)->whereNull('master')->delete()) {
                throw new RuntimeException('Cannot forget the link. Check the publishing policy and reload the project.');
            }
            $this->notice = 'Project unlinked. The local project and its dependencies are unchanged.';
        });
    }

    public function saveStore(#[\SensitiveParameter] array $profile): void
    {
        $this->perform(function () use ($profile) {
            app(SyncTransport::class)->save($profile);
            $this->notice = 'Project storage saved. Publish or receive via S3 to check the connection.';
        });
    }

    public function forgetStore(): void
    {
        $this->perform(function () {
            app(SyncTransport::class)->forget();
            $this->notice = 'Local S3 settings removed. Published objects remain in the bucket.';
        });
    }

    private function perform(callable $action): void
    {
        $this->ensurePasswordIsConfirmed();
        $this->resetErrorBag();
        $this->notice = null;
        if (!request()->isSecure()) {
            $this->addError('sync', 'Open this station over HTTPS before using project sync.');
            return;
        }
        try {
            $action();
        } catch (ValidationException $error) {
            throw $error;
        } catch (RuntimeException $error) {
            $this->addError('sync', get_class($error) === RuntimeException::class
                ? $error->getMessage() : 'Could not start sync. Check the selected project and storage.');
        }
    }
}

<?php

namespace App\Http\Controllers;

use App\Services\SerialConsoleBinding;
use App\Services\SerialConsoleBroker;
use App\Services\SerialTcpControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SerialTcpSettingsController extends Controller
{
    public function show(SerialConsoleBinding $binding, SerialConsoleBroker $broker)
    {
        $status = $binding->status();
        $inventory = $broker->ports();
        return response()->view('serial-tcp-settings', [
            'status' => $status,
            'adapters' => array_values(array_filter($inventory['ports'] ?? [], static fn ($port) =>
                str_starts_with($port['id'], 'by-id/') || str_starts_with($port['id'], 'by-path/'))),
        ])->header('Cache-Control', 'no-store, private')->header('X-Frame-Options', 'DENY');
    }

    public function binding(Request $request, SerialTcpControl $control)
    {
        $form = $request->validate([
            'revision' => 'required|regex:/\A[a-f0-9]{64}\z/',
            'choice' => ['required', 'regex:/\A(?:web_only|[A-Za-z0-9][A-Za-z0-9_.-]{0,14}\|[0-9.]{7,15})\z/'],
            'return_to' => 'nullable|in:console',
        ]);
        $choice = $form['choice'];
        if ($choice !== 'web_only') {
            [$interface, $address] = explode('|', $choice, 2);
            $choice = compact('interface', 'address');
        }
        $result = $control->request(['action' => 'set-binding', 'revision' => $form['revision'], 'choice' => $choice]);
        $redirect = redirect()->route(($form['return_to'] ?? '') === 'console'
            ? 'serial-console.index' : 'serial-console.remote-access');
        return $result['ok'] ? $redirect->with('status', 'Console access preference saved.')
            : $redirect->withErrors(['console' => $result['error'] ?? 'Could not save the management address.']);
    }

    public function save(Request $request, SerialTcpControl $control, SerialConsoleBinding $binding)
    {
        $input = $request->post();
        $portsOnly = false;
        if (isset($input['action'])) {
            $status = $binding->status();
            if (!$status['ok']) {
                return redirect()->route('serial-console.remote-access')->withErrors(['console' => $status['error']]);
            }
            if (($input['revision'] ?? null) !== $status['result']['revision']) {
                return redirect()->route('serial-console.remote-access')->withErrors(['console' => 'Console settings changed. Reload the page before saving.']);
            }
            $portsOnly = $status['result']['config'] && in_array($input['action'], ['save-port', 'remove-port'], true);
            try {
                $input = $this->editorForm($request, $status['result']);
            } catch (\InvalidArgumentException $error) {
                return redirect()->route('serial-console.remote-access')->withErrors(['console' => $error->getMessage()]);
            }
        }
        $validator = Validator::make($input, [
            'revision' => 'required|regex:/\A[a-f0-9]{64}\z/',
            'enabled' => 'sometimes|boolean',
            'bind' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,14}\|[0-9.]{7,15}\z/'],
            'inherited' => 'sometimes|boolean',
            'clients' => 'required|string|max:2048',
            'ports' => 'required|list|min:1|max:16',
            'ports.*' => 'required|array:adapter,port,baud,frame,protocol,idle_timeout_minutes,keys,password,keep_password',
            'ports.*.adapter' => 'required|string|max:263',
            'ports.*.port' => 'required|integer|min:1024|max:65535|distinct',
            'ports.*.baud' => 'required|integer|in:9600,19200,38400,57600,115200',
            'ports.*.frame' => 'required|in:8n1,8n2,7e1,8e1,7o1,8o1',
            'ports.*.protocol' => 'required|in:raw,ssh',
            'ports.*.idle_timeout_minutes' => 'sometimes|required|integer|min:1',
            'ports.*.keys' => 'nullable|string|max:8192',
            'ports.*.password' => 'nullable|string|min:12|max:128',
            'ports.*.keep_password' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return redirect()->route('serial-console.remote-access')->withErrors($validator);
        }
        $form = $validator->validated();
        [$interface, $address] = explode('|', $form['bind']);
        if (!empty($form['inherited'])) {
            $status = $binding->status();
            if (($status['result']['binding']['source'] ?? null) !== 'cmprovision'
                    || $status['result']['binding']['pair'] !== compact('interface', 'address')) {
                return redirect()->route('serial-console.remote-access')
                    ->withErrors(['console' => 'The management uplink changed. Choose the address again.']);
            }
        }
        $ports = [];
        foreach ($form['ports'] as $entry) {
            $endpoint = [
                'adapter' => $entry['adapter'], 'port' => (int) $entry['port'], 'baud' => (int) $entry['baud'],
                'frame' => $entry['frame'], 'protocol' => $entry['protocol'],
            ];
            if (isset($entry['idle_timeout_minutes'])) {
                $endpoint['idle_timeout_minutes'] = (int) $entry['idle_timeout_minutes'];
            }
            if ($entry['protocol'] === 'ssh') {
                $endpoint += ['ssh_keys' => preg_split('/\R/', trim($entry['keys'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
                    'password' => $entry['password'] ?? '', 'keep_password' => (bool) ($entry['keep_password'] ?? false)];
            }
            $ports[] = $endpoint;
        }
        if ($portsOnly) {
            return $this->apply($request, $control, ['action' => 'save-ports', 'revision' => $form['revision'], 'ports' => $ports]);
        }
        $clientText = preg_replace('/[ \t]*-[ \t]*/', '-', $form['clients']);
        $clients = preg_split('/[\s,]+/', $clientText, -1, PREG_SPLIT_NO_EMPTY);
        if (!$clients || count($clients) > 32) {
            return redirect()->route('serial-console.remote-access')->withErrors(['clients' => 'Enter 1–32 client IPv4 addresses, CIDR prefixes or ranges.']);
        }
        return $this->apply($request, $control, [
            'action' => 'save', 'revision' => $form['revision'], 'enabled' => (bool) ($form['enabled'] ?? false),
            'config' => compact('interface', 'address', 'clients', 'ports'),
        ]);
    }

    public function disable(Request $request, SerialTcpControl $control)
    {
        $form = $request->validate(['revision' => 'required|regex:/\A[a-f0-9]{64}\z/']);
        return $this->apply($request, $control, ['action' => 'disable'] + $form);
    }

    private function editorForm(Request $request, array $state): array
    {
        $action = $request->input('action');
        if (!in_array($action, ['save-network', 'save-port', 'remove-port'], true)) {
            throw new \InvalidArgumentException('Unknown settings action.');
        }
        $config = $state['config'];
        $network = $request->only(['bind', 'clients', 'enabled', 'inherited']);
        if ($config && $action !== 'save-network') {
            $network = ['bind' => $config['interface'].'|'.$config['address'], 'clients' => implode(', ', $config['clients'])];
        }
        $ports = array_map(fn (array $port) => [
            'adapter' => $port['adapter'], 'port' => $port['port'], 'baud' => $port['baud'], 'frame' => $port['frame'],
            'protocol' => $port['protocol'] ?? 'raw', 'idle_timeout_minutes' => $port['idle_timeout_minutes'] ?? 30,
            'keys' => implode("\n", $port['ssh_keys'] ?? []), 'keep_password' => $port['has_password'] ?? false,
        ], $config['ports'] ?? []);
        if ($action !== 'save-network') {
            $original = $request->input('saved_adapter') ?? '';
            $index = $original === '' ? count($ports) : array_search($original, array_column($ports, 'adapter'), true);
            if ($index === false || ($action === 'remove-port' && ($original === '' || count($ports) < 2))) {
                throw new \InvalidArgumentException('Select a configured port. To stop the last port, disable network access.');
            }
            if ($action === 'remove-port') {
                unset($ports[$index]);
            } else {
                $port = $request->only(['adapter', 'port', 'baud', 'frame', 'protocol', 'idle_timeout_minutes', 'keys', 'password', 'keep_password']);
                if (($port['protocol'] ?? null) !== 'ssh') {
                    unset($port['keys'], $port['password'], $port['keep_password']);
                } elseif (($port['adapter'] ?? null) !== $original || ($port['password'] ?? '') !== '') {
                    unset($port['keep_password']);
                }
                $ports[$index] = $port;
            }
        }
        return ['revision' => $state['revision'], 'ports' => array_values($ports)] + $network;
    }

    private function apply(Request $request, SerialTcpControl $control, #[\SensitiveParameter] array $input)
    {
        $result = $control->request($input);
        Log::info('Network console settings', [
            'user_id' => $request->user()->getAuthIdentifier(), 'action' => $input['action'], 'ok' => $result['ok'],
        ]);
        $redirect = redirect()->route('serial-console.remote-access');
        return $result['ok']
            ? $redirect->with('status', 'Remote console settings applied.')
            : $redirect->withErrors(['console' => $result['error'] ?? 'Could not change the console service.']);
    }
}

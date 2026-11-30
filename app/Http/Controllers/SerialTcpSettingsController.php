<?php

namespace App\Http\Controllers;

use App\Services\SerialConsoleBroker;
use App\Services\SerialTcpControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SerialTcpSettingsController extends Controller
{
    public function show(SerialTcpControl $control, SerialConsoleBroker $broker)
    {
        $status = $control->request(['action' => 'status']);
        $inventory = $broker->ports();
        return response()->view('serial-tcp-settings', [
            'status' => $status,
            'adapters' => $inventory['ports'] ?? [],
        ])->header('Cache-Control', 'no-store, private')->header('X-Frame-Options', 'DENY');
    }

    public function save(Request $request, SerialTcpControl $control)
    {
        $validator = Validator::make($request->post(), [
            'revision' => 'required|regex:/\A[a-f0-9]{64}\z/',
            'enabled' => 'sometimes|boolean',
            'bind' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,14}\|[0-9.]{7,15}\z/'],
            'clients' => 'required|string|max:640',
            'ports' => 'required|list|min:1|max:16',
            'ports.*' => 'required|array:adapter,port,baud,frame,protocol,keys,password,keep_password',
            'ports.*.adapter' => 'required|string|max:263',
            'ports.*.port' => 'required|integer|min:1024|max:65535|distinct',
            'ports.*.baud' => 'required|integer|in:9600,19200,38400,57600,115200',
            'ports.*.frame' => 'required|in:8n1,8n2,7e1,8e1,7o1,8o1',
            'ports.*.protocol' => 'required|in:raw,ssh',
            'ports.*.keys' => 'nullable|string|max:8192',
            'ports.*.password' => 'nullable|string|min:12|max:128',
            'ports.*.keep_password' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return redirect()->route('serial-console.remote-access')->withErrors($validator);
        }
        $form = $validator->validated();
        [$interface, $address] = explode('|', $form['bind']);
        $ports = [];
        foreach ($form['ports'] as $entry) {
            $endpoint = [
                'adapter' => $entry['adapter'], 'port' => (int) $entry['port'], 'baud' => (int) $entry['baud'],
                'frame' => $entry['frame'], 'protocol' => $entry['protocol'],
            ];
            if ($entry['protocol'] === 'ssh') {
                $endpoint += ['ssh_keys' => preg_split('/\R/', trim($entry['keys'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
                    'password' => $entry['password'] ?? '', 'keep_password' => (bool) ($entry['keep_password'] ?? false)];
            }
            $ports[] = $endpoint;
        }
        $clients = preg_split('/[\s,]+/', trim($form['clients']), -1, PREG_SPLIT_NO_EMPTY);
        if (count($clients) > 32 || collect($clients)->contains(fn ($client) => !filter_var($client, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))) {
            return redirect()->route('serial-console.remote-access')->withErrors(['clients' => 'Enter up to 32 individual IPv4 addresses.']);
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

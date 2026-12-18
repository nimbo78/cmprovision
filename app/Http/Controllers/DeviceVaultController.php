<?php

namespace App\Http\Controllers;

use App\Models\EthernetSwitch;
use App\Services\DeviceVault;
use App\Services\SerialConsoleBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class DeviceVaultController extends Controller
{
    private function transport(Request $request): void
    {
        abort_unless($request->isSecure() && !$request->query(), 403, 'Use the station’s HTTPS management address.');
        if (!$request->isMethod('GET')) {
            abort_unless($request->header('Origin') === $request->getSchemeAndHttpHost()
                && $request->header('Sec-Fetch-Site') !== 'cross-site', 403);
            abort_if(strlen($request->getContent()) > 8192, 413);
        }
    }

    public function show(Request $request, DeviceVault $vault)
    {
        $this->transport($request);
        $proof = DeviceVault::proof($request);
        $confirmed = $proof !== null;
        $status = $confirmed ? $vault->request(['op' => 'status']) : [];
        $form = ($status['ok'] ?? false) ? $vault->request(['op' => 'form', 'owner' => $proof]) : [];
        return response()->view('console-device-accounts', [
            'confirmed' => $confirmed, 'vault' => $status, 'form' => $form,
            'switches' => $confirmed ? EthernetSwitch::orderBy('sys_name')->get(['id', 'host', 'sys_name', 'enabled']) : collect(),
        ])->header('Cache-Control', 'no-store, private')->header('X-Frame-Options', 'DENY')
            ->header('Referrer-Policy', 'same-origin');
    }

    public function confirm(Request $request)
    {
        $this->transport($request);
        $password = $request->input('password');
        abort_unless(is_string($password) && strlen($password) <= 1024
            && Hash::check($password, $request->user()->getAuthPassword()), 403, 'Password confirmation failed.');
        $nonce = bin2hex(random_bytes(32));
        $owner = SerialConsoleBroker::owner($request, $request->user()->getAuthIdentifier());
        $request->session()->put(['vault.proof' => hash_hmac('sha256', $nonce, $owner), 'vault.until' => time() + 900]);
        return to_route('serial-console.accounts')->withCookie(\Symfony\Component\HttpFoundation\Cookie::create(
            DeviceVault::COOKIE, $nonce, time() + 900, '/', null, true, true, false, 'strict'));
    }

    public function change(Request $request, DeviceVault $vault, string $action)
    {
        $this->transport($request);
        $proof = DeviceVault::proof($request);
        abort_unless($proof, 403);
        abort_if($request->hasAny(['password', 'password_confirmation', 'master']), 422, 'Use the encrypted password form.');
        $id = ['required', 'regex:/\A[a-f0-9]{32}\z/'];
        $rules = match ($action) {
            'initialize', 'unlock' => ['envelope' => 'required|string|json|max:7000'],
            'profile' => ['id' => ['nullable', $id[1]], 'label' => 'required|string|max:80',
                'username' => 'nullable|string|max:128', 'envelope' => 'nullable|string|json|max:7000', 'default' => 'sometimes|boolean'],
            'resume', 'delete' => ['id' => $id],
            'enroll' => ['id' => 'required|integer|min:1', 'profile' => $id, 'username' => 'nullable|string|max:128',
                'port' => 'required|integer|between:1,65535', 'pin' => ['required', 'regex:~\ASHA256:[A-Za-z0-9+/]{43}\z~']],
            'remove' => ['id' => 'required|integer|min:1'],
            'lock' => [],
        };
        $v = Validator::make($request->post(), $rules);
        if ($v->fails()) {
            return to_route('serial-console.accounts')->with('vaultError', $v->errors()->first());
        }
        $body = $v->validated();
        if (!empty($body['envelope'])) {
            $body['envelope'] = json_decode($body['envelope'], true);
            $body['owner'] = $proof;
        } else {
            unset($body['envelope']);
        }
        if ($action === 'profile') $body['default'] = $request->boolean('default');
        if ($action === 'enroll') {
            $body['address'] = EthernetSwitch::findOrFail($body['id'], ['host'])->host;
            $body['port'] = (int) $body['port'];
        }
        if (isset($body['id'])) $body['id'] = (string) $body['id'];
        $reply = $vault->request(['op' => $action] + $body);
        Log::info('Switch credential vault', ['action' => $action, 'user_id' => $request->user()->id,
            'target' => $body['id'] ?? null, 'accepted' => $reply['ok']]);
        return to_route('serial-console.accounts')->with($reply['ok'] ? 'vaultNotice' : 'vaultError',
            $reply['ok'] ? 'Device account settings updated.' : $reply['message']);
    }

    public function usb(Request $request, DeviceVault $vault, SerialConsoleBroker $broker)
    {
        $this->transport($request);
        $proof = DeviceVault::proof($request);
        abort_unless($proof && $request->isJson(), 403);
        $rules = ['session' => 'required|regex:/\A[a-f0-9]{64}\z/', 'challenge' => 'required|regex:/\A[a-f0-9]{64}\z/',
            'profile' => 'required|regex:/\A[a-f0-9]{32}\z/', 'family' => 'sometimes|in:auto,ios,huawei'];
        $validator = Validator::make($request->json()->all(), $rules);
        abort_if($validator->fails(), 422);
        $input = $validator->validated();
        $binding = ['owner' => SerialConsoleBroker::owner($request, $request->user()->id),
            'session' => $input['session'], 'challenge' => $input['challenge']];
        $reply = $vault->request(['op' => 'authorize_usb', 'profile' => $input['profile'], 'binding' => $binding]);
        if ($reply['ok']) {
            $reply = $broker->request(['op' => 'saved_start', 'proof' => $proof, 'ticket' => $reply['ticket'],
                'username' => $reply['username'], 'family' => $input['family'] ?? 'auto'] + $binding);
        }
        Log::info('USB inventory approval', ['user_id' => $request->user()->id, 'profile' => $input['profile'],
            'connection' => substr(hash('sha256', $input['session']), 0, 24), 'accepted' => $reply['ok']]);
        return response()->json(['ok' => $reply['ok'], 'message' => $reply['message'] ?? 'Inventory started.'],
            $reply['ok'] ? 200 : 409)->header('Cache-Control', 'no-store, private');
    }
}

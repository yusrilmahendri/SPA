<?php

namespace App\Services\WhatsApp;

use App\Models\LinkedDevice;
use App\Models\WhatsappAccount;
use App\Tenancy\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LinkedGateway
{
    private function call(LinkedDevice|WhatsappAccount $device, string $method, string $suffix = '', array $body = []): array
    {
        abort_unless(Tenant::internal() && (int) $device->workspace_id === Tenant::id(), 403);
        if ($device instanceof LinkedDevice) {
            abort_unless($device->owner_id === auth()->id(), 403);
        } else {
            abort_unless($device->provider === 'linked' && $device->owner_id && Str::isUuid($device->session_id), 403);
        }
        $url = rtrim(config('sapa.gateway_url'), '/');
        $token = config('sapa.gateway_token');
        if (! preg_match('~^http://127\.0\.0\.1:\d{1,5}$~D', $url) || strlen((string) $token) < 32) {
            throw ValidationException::withMessages(['gateway' => 'Konfigurasi gateway lokal belum lengkap.']);
        }
        try {
            $response = Http::acceptJson()->withToken($token)->withHeaders(['X-Sapa-Workspace' => (string) $device->workspace_id, 'X-Sapa-Owner' => (string) $device->owner_id])
                ->withoutRedirecting()->connectTimeout(3)->timeout(30)
                ->send($method, $url.'/api/sessions'.$suffix, $body ? ['json' => $body] : []);
        } catch (\Throwable) {
            abort(503, 'Gateway tidak dapat dijangkau.');
        }
        if ($response->status() === 404 && in_array($method, ['GET', 'DELETE'])) {
            return ['status' => 'disconnected', 'unlinked' => false];
        }
        if ($device instanceof WhatsappAccount && str_ends_with($suffix, '/messages') && in_array($response->status(), [404, 409, 422], true)) {
            if ($response->status() === 422) {
                return ['error' => 'Nomor atau pesan WhatsApp tidak valid.'];
            }
            WhatsappAccount::withoutGlobalScope('provider')->whereKey($device->id)->whereSessionId($device->session_id)->update(['connected' => false, 'connection_status' => 'disconnected', 'disconnected_at' => now()]);

            return ['error' => 'Sesi kedaluwarsa atau terputus. Periksa perangkat tertaut.'];
        }
        abort_unless($response->successful() && is_array($response->json()), 502, 'Permintaan gateway gagal.');

        return $response->json();
    }

    public function delivery(WhatsappAccount $account, string $action, array $data): array
    {
        abort_unless(in_array($action, ['messages', 'receipts'], true), 400);

        return $this->call($account, 'POST', "/$account->session_id/$action", $data);
    }

    public function state(LinkedDevice $device, string $action): array
    {
        $id = $device->session_id;
        $data = match ($action) {
            'connect' => $this->call($device, 'POST', '', ['id' => $id]),
            'reconnect' => $this->reconnect($device),
            'disconnect' => $this->call($device, 'DELETE', "/$id"),
            'status','qr' => $this->call($device, 'GET', "/$id/$action"),
        };
        $status = $data['status'] ?? 'failed';
        abort_unless(in_array($status, ['initializing', 'waiting_qr', 'authenticated', 'connected', 'failed', 'disconnected'], true), 502);
        if ($action === 'disconnect') {
            abort_unless($status === 'disconnected', 502);
        }
        $ready = $status === 'connected';
        $values = ['connection_status' => $status, 'connected' => $ready, 'last_activity_at' => now()];
        if ($ready) {
            $values['phone'] = $data['phone'] ?? '';
            $values['disconnected_at'] = null;
            if (! $device->connected) {
                $values['connected_at'] = now();
            }
        } elseif (in_array($status, ['failed', 'disconnected']) && $device->connection_status !== $status) {
            $values['disconnected_at'] = now();
        }
        if ($action === 'disconnect') {
            $values['phone'] = '';
            $values['session_id'] = (string) Str::uuid();
        }
        // Poll responses from a retired session cannot revive it.
        if (($ready && $device->phone !== $values['phone']) || $device->connection_status !== $status || $action === 'disconnect' || ! $device->last_activity_at || $device->last_activity_at->lt(now()->subMinute())) {
            LinkedDevice::whereKey($device->id)->whereSessionId($id)->update($values);
        }
        $device->refresh();
        if ($action !== 'disconnect') {
            abort_if($device->session_id !== $id, 409);
        }

        return ['account' => $device, 'qr' => $action === 'qr' && $status === 'waiting_qr' ? ($data['qr'] ?? null) : null,
            'expiresIn' => $data['expiresIn'] ?? 0, 'unlinked' => $data['unlinked'] ?? null];
    }

    private function reconnect(LinkedDevice $device): array
    {
        $result = $this->call($device, 'POST', '', ['id' => $device->session_id]);
        if (in_array($result['status'] ?? null, ['disconnected', 'failed'], true)) {
            return $this->call($device, 'POST', "/$device->session_id/reconnect");
        }

        return $result;
    }

    public function contacts(LinkedDevice $device): array
    {
        return $this->call($device, 'POST', "/$device->session_id/contacts", ['approved' => true])['contacts'] ?? [];
    }
}

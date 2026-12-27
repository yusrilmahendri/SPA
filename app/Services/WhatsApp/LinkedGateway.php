<?php

namespace App\Services\WhatsApp;

use App\Models\LinkedDevice;
use App\Models\WhatsappAccount;
use App\Tenancy\Tenant;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LinkedGateway
{
    private function requestId(): string
    {
        $attributes = request()->attributes;
        if (! $attributes->has('linked_request_id')) {
            $attributes->set('linked_request_id', (string) Str::uuid());
        }

        return $attributes->get('linked_request_id');
    }

    private function sessionError(string $message, int $status = 502, string $code = 'invalid_response'): never
    {
        abort(response()->json(['gateway_error' => $message, 'error_code' => $code, 'request_id' => $this->requestId()], $status)
            ->header('Cache-Control', 'private, no-store'));
    }

    private function call(LinkedDevice|WhatsappAccount $device, string $method, string $suffix = '', array $body = []): array
    {
        abort_unless(Tenant::internal() && (int) $device->workspace_id === Tenant::id(), 403);
        if ($device instanceof LinkedDevice) {
            abort_unless($device->owner_id && (int) $device->owner_id === auth()->id(), 403);
            if (! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', (string) $device->session_id)) {
                $this->sessionError('ID sesi WhatsApp tidak valid. Periksa data perangkat.', 422);
            }
        } else {
            abort_unless($device->provider === 'linked' && $device->owner_id && Str::isUuid($device->session_id), 403);
        }
        $url = rtrim(config('sapa.gateway_url'), '/');
        $token = config('sapa.gateway_token');
        if (! preg_match('~^http://127\.0\.0\.1:\d{1,5}$~D', $url) || strlen((string) $token) < 32) {
            throw ValidationException::withMessages(['gateway' => 'Konfigurasi gateway lokal belum lengkap.']);
        }
        $headers = ['X-Sapa-Workspace' => (string) $device->workspace_id, 'X-Sapa-Owner' => (string) $device->owner_id];
        if ($device instanceof LinkedDevice) {
            $headers['X-Request-ID'] = $this->requestId();
            $headers['X-Sapa-Account'] = (string) $device->id;
            $start = hrtime(true);
            $context = [
                'request_id' => $headers['X-Request-ID'],
                'workspace_id' => $device->workspace_id,
                'account_id' => $device->id,
                'method' => $method,
                'endpoint' => $url.'/api/sessions'.str_replace($device->session_id, ':id', $suffix),
                'http_status' => null,
                'exception' => null,
                'error_code' => null,
            ];
        }
        try {
            $client = Http::acceptJson()->withToken($token)->withHeaders($headers)
                ->withoutRedirecting()->connectTimeout(3)->timeout(30);
            if ($device instanceof LinkedDevice) {
                // The authenticated session API must always go directly to loopback.
                $client->withOptions(['proxy' => '']);
            }
            $response = $client->send($method, $url.'/api/sessions'.$suffix, $body ? ['json' => $body] : []);
            if ($device instanceof LinkedDevice) {
                $context['http_status'] = $response->status();
                $context['error_code'] = match ($response->status()) {
                    401 => 'authentication_failed',
                    403 => 'ownership_denied',
                    404 => in_array($response->json('error'), ['session_not_found', 'request_failed'], true) ? 'session_not_found' : 'endpoint_not_found',
                    409 => $response->json('error') === 'unowned_profile' ? 'unowned_profile' : 'session_conflict',
                    429 => 'rate_limited',
                    504, 408 => 'request_timeout',
                    default => match (true) {
                        ! $response->successful() => 'gateway_http_error',
                        ! is_array($response->json()) => 'invalid_response',
                        $response->json('status') === 'failed' => match ($response->json('failure')) {
                            'qr_timeout' => 'qr_timeout',
                            'qr_encoding' => 'qr_encoding',
                            'auth_failure' => 'authentication_failed',
                            'timeout' => 'request_timeout',
                            default => 'browser_initialization_failed',
                        },
                        default => null,
                    },
                };
            }
        } catch (\Throwable $e) {
            if (! ($device instanceof LinkedDevice)) {
                abort(503, 'Gateway tidak dapat dijangkau.');
            }
            $context['exception'] = $e::class;
            $context['error_code'] = 'client_error';
            if (! ($e instanceof ConnectionException)) {
                throw $e;
            }
            $previous = $e->getPrevious();
            $errno = $previous instanceof ConnectException ? ($previous->getHandlerContext()['errno'] ?? null) : null;
            $context['curl_errno'] = $errno;
            [$status, $code, $reason] = match ($errno) {
                28 => [504, 'request_timeout', 'Waktu tunggu gateway habis. Periksa status sesi sebelum mencoba lagi.'],
                7 => [503, 'gateway_offline', "Gateway tidak menerima koneksi di $url. Periksa proses gateway."],
                default => [502, 'connection_failed', 'Koneksi gateway terputus sebelum menerima respons.'],
            };
            $context['error_code'] = $code;
            $context['response_status'] = $status;
            $this->sessionError($reason, $status, $code);
        } finally {
            if ($device instanceof LinkedDevice) {
                $context['duration_ms'] = round((hrtime(true) - $start) / 1e6, 1);
                Log::log($context['error_code'] ? 'warning' : 'info', 'whatsapp.gateway', $context);
            }
        }
        if ($device instanceof LinkedDevice && $response->status() === 404
            && in_array($response->json('error'), ['session_not_found', 'request_failed'], true)
            && (in_array($method, ['GET', 'DELETE'], true) || str_ends_with($suffix, '/reconnect'))) {
            // Older gateway builds used request_failed for a missing session.
            return ['status' => 'disconnected', 'unlinked' => false, 'missing' => true];
        }
        if ($device instanceof WhatsappAccount && str_ends_with($suffix, '/messages') && in_array($response->status(), [404, 409, 422], true)) {
            if ($response->status() === 422) {
                return ['error' => 'Nomor atau pesan WhatsApp tidak valid.'];
            }
            WhatsappAccount::withoutGlobalScope('provider')->whereKey($device->id)->whereSessionId($device->session_id)->update(['connected' => false, 'connection_status' => 'disconnected', 'disconnected_at' => now()]);

            return ['error' => 'Sesi kedaluwarsa atau terputus. Periksa perangkat tertaut.'];
        }
        if ($device instanceof LinkedDevice && (! $response->successful() || ! is_array($response->json()))) {
            $reason = match ($response->status()) {
                400 => 'ID sesi atau format permintaan tidak valid.',
                401 => 'Token internal ditolak. Periksa token kedua layanan dan cache konfigurasi Laravel.',
                403 => 'Akses ditolak. Periksa workspace dan pemilik sesi.',
                404 => 'Endpoint atau sesi tidak ditemukan. Hubungkan ulang perangkat.',
                409 => $response->json('error') === 'unowned_profile'
                    ? 'Profil tanpa bukti kepemilikan. Periksa cadangan marker sesi sebelum menyambungkan ulang.'
                    : 'Sesi sedang diproses atau belum siap. Coba lagi.',
                422 => 'Data permintaan tidak valid.',
                429 => 'Terlalu banyak permintaan. Tunggu sebentar sebelum mencoba lagi.',
                408, 504 => 'Waktu tunggu gateway habis.',
                503 => 'Layanan sesi gagal memproses permintaan. Periksa log gateway.',
                default => 'Respons gateway tidak valid.',
            };
            $this->sessionError("Gateway HTTP {$response->status()}. $reason", 502, $context['error_code']);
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
        if (! isset($data['status']) || ! in_array($status, ['initializing', 'waiting_qr', 'authenticated', 'connected', 'failed', 'disconnected'], true)) {
            $this->sessionError('Status sesi dari gateway tidak valid.');
        }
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

        $detail = match (true) {
            $action !== 'disconnect' && ! empty($data['missing']) => 'Gateway HTTP 404. Sesi belum terdaftar. Pilih Hubungkan Ulang.',
            $status === 'failed' => match ($data['failure'] ?? null) {
                'qr_timeout' => 'Waktu pemindaian QR habis. Hubungkan ulang untuk meminta QR baru.',
                'qr_encoding' => 'Gateway gagal membuat gambar QR.',
                'auth_failure' => 'WhatsApp menolak autentikasi sesi. Hubungkan ulang.',
                'browser_initialization_failed' => 'Chrome gagal membuka profil WhatsApp. Periksa izin profil dan apakah Chrome lain sedang menggunakannya.',
                'timeout' => 'WhatsApp Web tidak merespons dalam batas waktu.',
                default => 'Inisialisasi WhatsApp Web gagal. Periksa koneksi internet dan profil Chrome.',
            },
            default => null,
        };

        return ['account' => $device, 'detail' => $detail, 'qr' => $action === 'qr' && $status === 'waiting_qr' ? ($data['qr'] ?? null) : null,
            'expiresIn' => $data['expiresIn'] ?? 0, 'unlinked' => $data['unlinked'] ?? null];
    }

    private function reconnect(LinkedDevice $device): array
    {
        $result = $this->call($device, 'POST', "/$device->session_id/reconnect");
        if (! empty($result['missing'])) {
            // Re-register only this UUID. Never claim another profile or retry an access denial.
            return $this->call($device, 'POST', '', ['id' => $device->session_id]);
        }

        return $result;
    }

    public function contacts(LinkedDevice $device): array
    {
        return $this->call($device, 'POST', "/$device->session_id/contacts", ['approved' => true])['contacts'] ?? [];
    }
}

<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappAccount;
use App\Tenancy\Quota;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class EmbeddedSignup
{
    public static function options(): array
    {
        $ready = config('sapa.provider') === 'meta' && filled(config('meta.secret')) && filled(config('meta.verify'))
            && ctype_digit((string) config('meta.app_id')) && ctype_digit((string) config('meta.config_id'))
            && preg_match('/^v\d+\.\d+$/', config('meta.version'));

        return ['ready' => $ready, 'appId' => config('meta.app_id'), 'configId' => config('meta.config_id'), 'version' => config('meta.version')];
    }

    public function connect(array $data): WhatsappAccount
    {
        abort_unless(self::options()['ready'], 409);
        $version = config('meta.version');
        $base = "https://graph.facebook.com/$version/";
        $waba = $data['waba_id'];
        $phone = $data['phone_number_id'] ?? null;
        $step = 'Pertukaran kode Meta gagal';
        try {
            $token = Http::withoutRedirecting()->timeout(12)->get($base.'oauth/access_token', [
                'client_id' => config('meta.app_id'), 'client_secret' => config('meta.secret'), 'code' => $data['code'],
            ])->throw()->json('access_token');
            if (! is_string($token) || blank($token)) {
                throw new \RuntimeException;
            }

            $step = 'Nomor Coexistence belum terverifikasi di akun bisnis ini';
            $client = Http::withToken($token)->withoutRedirecting()->timeout(12);
            $numbers = $client->get($base.$waba.'/phone_numbers', ['fields' => 'id,display_phone_number,is_on_biz_app,platform_type', 'limit' => 100])->throw()->json('data');
            $number = collect($numbers)->filter(fn ($n) => (! $phone || $n['id'] === $phone) &&
                ($n['is_on_biz_app'] ?? false) === true && ($n['platform_type'] ?? null) === 'CLOUD_API')->sole();
            if (! ctype_digit($number['id']) || blank($number['display_phone_number'])) {
                throw new \RuntimeException;
            }
            $a = WhatsappAccount::firstOrNew(['phone_id' => $number['id']]);
            if ($a->exists && $a->waba !== $waba) {
                throw new \RuntimeException;
            }
            if (! $a->exists) {
                Quota::check('accounts');
            }
            $step = 'Langganan webhook Meta gagal';
            if ($client->post($base.$waba.'/subscribed_apps')->throw()->json('success') !== true) {
                throw new \RuntimeException;
            }
            $step = 'Penyimpanan akun gagal';

            return DB::transaction(function () use ($a, $number, $waba, $version, $token) {
                if ($a->exists) {
                    $a = WhatsappAccount::lockForUpdate()->findOrFail($a->id);
                }
                if (! $a->coexistence || $a->disconnected_at) {
                    $a->fill(['onboarded_at' => now(), 'sync_status' => 'idle', 'sync_error' => null, 'sync_requested_at' => null, 'sync_request_id' => null, 'last_synced_at' => null]);
                }
                $a->fill(['name' => $a->name ?: 'WhatsApp Business', 'phone' => $number['display_phone_number'], 'waba' => $waba,
                    'coexistence' => true, 'connected' => true, 'disconnected_at' => null, 'version' => $version, 'token' => $token,
                    'verify' => config('meta.verify'), 'secret' => config('meta.secret'), 'mps' => min(20, $a->mps ?: 5)])->save();

                return $a;
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['meta' => $step]);
        }
    }
}

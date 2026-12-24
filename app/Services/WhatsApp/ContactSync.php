<?php

namespace App\Services\WhatsApp;

use App\Jobs\SyncWhatsAppContacts;
use App\Models\WhatsappAccount;
use Illuminate\Validation\ValidationException;

class ContactSync
{
    public static function start(WhatsappAccount $account): void
    {
        $mock = $account->provider === 'mock';
        $q = WhatsappAccount::whereKey($account->id)->where('connected', true)->whereNull('disconnected_at')->whereNotIn('sync_status', ['queued', 'requesting']);
        if (! $mock) {
            $q->where('coexistence', true)->whereNull('sync_requested_at')->where('onboarded_at', '>', now()->subDay());
        }
        if (! $q->update(['sync_status' => 'queued', 'sync_error' => null])) {
            throw ValidationException::withMessages(['sync' => 'Periksa koneksi dan jendela 24 jam. Permintaan awal Coexistence hanya sekali.']);
        }
        SyncWhatsAppContacts::dispatch($account->id);
    }

    public static function disconnect(WhatsappAccount $a): void
    {
        $a->update(['connected' => false, 'token' => '', 'secret' => '', 'verify' => '', 'disconnected_at' => now(), 'sync_status' => 'disconnected', 'sync_error' => null]);
    }
}

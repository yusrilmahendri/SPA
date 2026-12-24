<?php

namespace App\Services\Contact;

use App\Jobs\ProcessWhatsAppWebhookJob;
use App\Models\Contact;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StateSync
{
    public static function enqueue(WhatsappAccount $a, array $rows): void
    {
        foreach (array_chunk($rows, 100) as $chunk) {
            $event = WebhookEvent::firstOrCreate(['fingerprint' => hash('sha256', "state:$a->id:".json_encode($chunk, JSON_THROW_ON_ERROR))],
                ['whatsapp_account_id' => $a->id, 'payload' => ['state_sync' => $chunk]]);
            if (! $event->processed_at) {
                ProcessWhatsAppWebhookJob::dispatch($event->id);
            }
        }
    }

    // Called inside the event transaction. Serialize batches for the same sender.
    public static function apply(WebhookEvent $event): void
    {
        $a = WhatsappAccount::lockForUpdate()->find($event->whatsapp_account_id);
        if (! $a || $a->disconnected_at || (! $a->coexistence && $a->provider !== 'mock')) {
            return;
        }
        $skipped = 0;
        foreach ($event->payload['state_sync'] as $row) {
            if (($row['type'] ?? null) !== 'contact') {
                continue;
            }
            $raw = data_get($row, 'contact.phone_number');
            $stamp = data_get($row, 'metadata.timestamp');
            $action = $row['action'] ?? null;
            if (! is_scalar($raw) || ! ctype_digit((string) $stamp) || strlen((string) $stamp) > 13 || ! in_array($action, ['add', 'remove'], true)) {
                $skipped++;

                continue;
            }
            try {
                $phone = Directory::phone(str_starts_with((string) $raw, '0') ? $raw : '+'.ltrim((string) $raw, '+'));
            } catch (ValidationException) {
                $skipped++;

                continue;
            }
            $key = ['whatsapp_account_id' => $a->id, 'phone' => $phone];
            $link = DB::table('whatsapp_contact_links')->where($key)->first();
            $remove = $action === 'remove';
            if ($link && ($link->event_time > $stamp || ($link->event_time == $stamp && $link->removed))) {
                continue;
            }
            $origin = $a->provider === 'mock' ? 'mock' : 'whatsapp';
            $name = trim((string) (data_get($row, 'contact.full_name') ?: data_get($row, 'contact.first_name')));
            $name = mb_substr($name, 0, 120);
            if (! $remove) {
                // Only update sync metadata on conflicts. Never grant consent or overwrite manual fields.
                Contact::upsert([['phone' => $phone, 'name' => $name ?: $phone, 'consent' => false, 'status' => 'active',
                    'origin' => $origin, 'synced_at' => now()]], ['phone'], ['synced_at']);
            }
            $c = Contact::withTrashed()->wherePhone($phone)->lockForUpdate()->first();
            DB::table('whatsapp_contact_links')->updateOrInsert($key, ['event_time' => (int) $stamp, 'removed' => $remove,
                'contact_id' => $c?->id, 'created_at' => $link?->created_at ?? now(), 'updated_at' => now()]);
            if (! $c || $c->trashed() || $c->origin !== $origin) {
                continue;
            }
            if ($remove) {
                if (! DB::table('whatsapp_contact_links')->where('contact_id', $c->id)->where('removed', false)->exists()) {
                    $c->removed_at = now();
                }
            } else {
                if ($name !== '') {
                    $c->name = $name;
                }
                $c->removed_at = null;
            }
            $c->synced_at = now();
            $c->save();
        }
        $a->update(['last_synced_at' => now(), 'sync_status' => $a->provider === 'mock' ? 'simulated' : 'received',
            'sync_error' => $skipped ? "$skipped entri dilewati dalam batch terakhir (nomor atau data tidak tersedia)." : null]);
    }
}

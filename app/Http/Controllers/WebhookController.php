<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWhatsAppWebhookJob;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use App\Services\Contact\StateSync;
use App\Services\WhatsApp\ContactSync;
use App\Tenancy\Tenant;
use Illuminate\Http\Request;

class WebhookController
{
    public function __invoke(Request $r, ?string $account = null)
    {
        $shared = $account === null;
        if (! $shared) {
            $account = WhatsappAccount::withoutGlobalScope('workspace')->findOrFail($account);
        }
        abort_if($shared && config('sapa.provider') !== 'meta', 404);
        abort_if($account?->disconnected_at, 403);
        $verify = $shared ? config('meta.verify') : $account->verify;
        $secret = $shared ? config('meta.secret') : $account->secret;
        if ($r->isMethod('GET')) {
            abort_unless(filled($verify) && $r->hub_mode === 'subscribe' && hash_equals($verify, (string) $r->hub_verify_token), 403);

            return response((string) $r->hub_challenge, 200, ['Content-Type' => 'text/plain']);
        }
        abort_unless(filled($secret) && hash_equals('sha256='.hash_hmac('sha256', $r->getContent(), $secret), (string) $r->header('X-Hub-Signature-256')), 403);
        foreach ($r->json('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $v = $change['value'] ?? [];
                $field = $change['field'] ?? '';
                if ($field === 'account_update' && ($v['event'] ?? null) === 'PARTNER_REMOVED') {
                    $waba = data_get($v, 'waba_info.waba_id') ?? $entry['id'] ?? null;
                    if ($waba) {
                        foreach (WhatsappAccount::withoutGlobalScope('workspace')->whereWaba($waba)->where('coexistence', true)->whereNull('disconnected_at')->when($account, fn ($q) => $q->whereKey($account->id))->get() as $a) {
                            if (! isset($entry['time']) || $entry['time'] >= $a->onboarded_at?->timestamp) {
                                Tenant::run($a->workspace_id, fn () => ContactSync::disconnect($a));
                            }
                        }
                    }

                    continue;
                }
                $phone = data_get($v, 'metadata.phone_number_id');
                if (! $phone && $phone !== '0') {
                    continue;
                }
                $a = $account ?? WhatsappAccount::withoutGlobalScope('workspace')->where('coexistence', true)->wherePhoneId($phone)->first();
                if (! $a || $a->disconnected_at || ($entry['id'] ?? null) !== $a->waba || $phone !== $a->phone_id) {
                    continue;
                }
                Tenant::run($a->workspace_id, fn () => $this->receive($a, $field, $v));
            }
        }

        return response('OK');
    }

    private function receive(WhatsappAccount $a, string $field, array $v): void
    {
        if ($field === 'smb_app_state_sync') {
            if (! empty($v['errors']) || ! is_array($v['state_sync'] ?? null)) {
                $a->update(['sync_status' => 'failed', 'sync_error' => 'Webhook Meta gagal ('.(int) data_get($v, 'errors.0.code').')']);
            } else {
                StateSync::enqueue($a, $v['state_sync']);
                if (! $v['state_sync']) {
                    $a->update(['sync_status' => 'received', 'last_synced_at' => now()]);
                }
            }

            return;
        }
        if (! in_array($field, ['', 'messages'], true)) {
            return;
        }
        foreach (array_merge($v['statuses'] ?? [], $v['messages'] ?? []) as $p) {
            if (empty($p['id'])) {
                continue;
            }
            $event = WebhookEvent::firstOrCreate(['fingerprint' => hash('sha256', $a->id.'|'.$p['id'].'|'.($p['status'] ?? 'in'))], ['whatsapp_account_id' => $a->id, 'payload' => $p]);
            if (! $event->processed_at) {
                ProcessWhatsAppWebhookJob::dispatch($event->id);
            }
        }
    }
}

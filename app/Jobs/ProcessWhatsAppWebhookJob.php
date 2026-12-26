<?php

namespace App\Jobs;

use App\Models\BroadcastRecipient as Recipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Suppression;
use App\Models\WebhookEvent;
use App\Services\Broadcast\Progress;
use App\Services\Contact\StateSync;
use App\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ProcessWhatsAppWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $workspaceId;

    public function __construct(public int $id)
    {
        $this->workspaceId = Tenant::id();
    }

    public int $tries = 6;

    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->workspaceId, fn () => $this->failInWorkspace($e));
    }

    private function failInWorkspace(?\Throwable $e): void
    {
        $event = WebhookEvent::find($this->id);
        if (isset($event?->payload['state_sync'])) {
            $event->whatsappAccount()->whereNull('disconnected_at')->update(['sync_status' => 'failed', 'sync_error' => 'Pemrosesan webhook kontak gagal.']);
        }
    }

    public function handle(): void
    {
        Tenant::run($this->workspaceId, fn () => $this->processInWorkspace());
    }

    private function processInWorkspace(): void
    {
        $id = DB::transaction(function () {
            $e = WebhookEvent::lockForUpdate()->findOrFail($this->id);
            if ($e->processed_at) {
                return null;
            }
            $p = $e->payload;
            if (isset($p['state_sync'])) {
                StateSync::apply($e);
                $e->update(['processed_at' => now()]);

                return null;
            }
            $status = $p['status'] ?? null;
            $id = null;
            if (in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
                $m = Recipient::whereExternalId($p['id'])->whereHas('broadcast', fn ($q) => $q->whereWhatsappAccountId($e->whatsapp_account_id))->lockForUpdate()->first();
                if (! $m) {
                    if ($this->attempts() < 6) {
                        $this->release(10);
                    }

                    return null;
                }
                $rank = ['accepted' => 0, 'sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];
                if ($rank[$status] > ($rank[$m->status] ?? -1)) {
                    Progress::record($m, ['provider_response' => ['webhook' => $p], 'status' => $status, 'sent_at' => $status === 'failed' ? $m->sent_at : ($m->sent_at ?? now()), 'error' => $status === 'failed' ? 'Meta '.(int) data_get($p, 'errors.0.code') : null, 'retryable' => false]);
                    $id = $m->broadcast_id;
                }
            } elseif (in_array(strtoupper(trim(data_get($p, 'text.body', data_get($p, 'button.text', '')))), ['STOP', 'UNSUBSCRIBE', 'BERHENTI'], true) && preg_match('/^\d{7,15}$/', $p['from'] ?? '')) {
                $phone = '+'.$p['from'];
                Suppression::firstOrCreate(compact('phone'));
                if ($c = Contact::wherePhone($phone)->first()) {
                    $c->update(['consent' => false, 'status' => 'unsubscribe']);
                    ContactConsent::create(['contact_id' => $c->id, 'consent' => false, 'status' => 'unsubscribe', 'source' => 'WhatsApp']);
                }
            }
            $e->update(['processed_at' => now()]);

            return $id;
        });
        if ($id) {
            Progress::finish($id);
        }
    }
}

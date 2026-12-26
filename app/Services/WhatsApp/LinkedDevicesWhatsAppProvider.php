<?php

namespace App\Services\WhatsApp;

use App\Contracts\DeliveryProvider;
use App\Models\BroadcastRecipient as Recipient;
use App\Models\WhatsappAccount;
use App\Services\Broadcast\Progress;
use App\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

class LinkedDevicesWhatsAppProvider implements DeliveryProvider
{
    public function __construct(private LinkedGateway $gateway) {}

    public function key(Recipient $row): string
    {
        return hash('sha256', $row->broadcast->confirmation.':'.$row->id);
    }

    public function send(WhatsappAccount $a, Recipient $row): array
    {
        $b = $row->broadcast;
        $sender = $b->config['linked_sender'] ?? [];
        if ($a->provider !== 'linked' || $a->owner_id !== $b->user_id || $a->id !== $b->whatsapp_account_id ||
            ($sender['session'] ?? null) !== hash('sha256', $a->session_id) || ($sender['phone'] ?? null) !== $a->phone ||
            ! $b->user?->enabled || ! DB::table('workspace_users')->whereWorkspaceId(Tenant::id())->whereUserId($b->user_id)->whereIn('role', ['owner', 'admin'])->exists() || blank($row->payload['text'] ?? null)) {
            return ['status' => 'failed', 'error' => 'Sesi atau izin pengirim berubah.'];
        }
        $data = $this->gateway->delivery($a, 'messages', ['key' => $this->key($row), 'phone' => $row->phone, 'sender' => $a->phone, 'text' => $row->payload['text']]);
        if (isset($data['error'])) {
            return ['status' => 'failed', 'error' => $data['error']];
        }
        if (! is_string($data['id'] ?? null) || blank($data['id']) || ($data['key'] ?? null) !== $this->key($row)) {
            return ['status' => 'unknown', 'error' => 'Gateway belum mengembalikan ID. Jangan kirim ulang.'];
        }

        return ['status' => 'pending', 'external_id' => $data['id'], 'provider_response' => ['provider' => 'linked', 'id' => $data['id']], 'acks' => $data['acks'] ?? []];
    }

    public function reconcile(Recipient $recipient, array $receipt): void
    {
        DB::transaction(function () use ($recipient, $receipt) {
            $row = Recipient::lockForUpdate()->findOrFail($recipient->id);
            $id = $receipt['id'] ?? null;
            if (! is_string($id) || blank($id) || ($receipt['key'] ?? null) !== $this->key($row) || ($row->external_id && $row->external_id !== $id)) {
                return;
            }
            if (! $row->external_id && $row->status === 'unknown') {
                Progress::record($row, ['status' => 'pending', 'external_id' => $id, 'error' => null]);
            }
            if ($row->external_id !== $id) {
                return;
            }
            $rank = ['pending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];
            foreach ($receipt['acks'] ?? [] as $ack) {
                if (! isset($rank[$row->status]) || ! in_array($ack, [-1, 1, 2, 3, 4], true)) {
                    continue;
                }
                $failed = $ack === -1;
                if ($failed ? $rank[$row->status] >= 2 : $rank[$row->status] >= min(3, $ack)) {
                    continue;
                }
                Progress::record($row, [
                    'status' => $failed ? 'failed' : array_search(min(3, $ack), $rank, true),
                    'sent_at' => $failed ? $row->sent_at : ($row->sent_at ?? now()),
                    'error' => $failed ? 'WhatsApp ACK_ERROR' : null, 'retryable' => false,
                    'provider_response' => ['provider' => 'linked', 'ack' => $ack],
                ]);
            }
        });
        Progress::finish($recipient->broadcast_id);
    }
}

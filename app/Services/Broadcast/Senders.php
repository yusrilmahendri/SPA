<?php

namespace App\Services\Broadcast;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\LinkedDevice;
use App\Models\MessageTemplate;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\LinkedGateway;

class Senders
{
    public function all(): array
    {
        $accounts = WhatsappAccount::where('provider', 'meta')->get(['id', 'name', 'phone', 'provider', 'coexistence', 'connected']);
        $devices = auth()->user()->can('admin') ? LinkedDevice::all() : collect();

        return $accounts->toBase()->concat($devices)->map(fn ($a) => [
            'id' => $a->id, 'name' => $a->name, 'phone' => $a->phone, 'provider' => $a->provider,
            'authentication' => $a instanceof LinkedDevice ? 'QR' : 'Meta',
            'contact_sync' => $a instanceof LinkedDevice || $a->coexistence,
            'manual' => $a instanceof LinkedDevice,
            'connected' => $a->connected, 'test_message' => true,
            'campaigns' => true,
        ])->values()->all();
    }

    public function find(int $id): WhatsappAccount|LinkedDevice
    {
        $sender = WhatsappAccount::find($id);
        if (! $sender && auth()->user()->can('admin')) {
            $sender = LinkedDevice::find($id);
        }
        if (! $sender) {
            Composer::invalid('Akun tidak tersedia untuk Anda. Pilih akun lain atau simpan tanpa akun.');
        }

        return $sender;
    }

    public function status(WhatsappAccount|LinkedDevice $sender): string
    {
        try {
            if ($sender instanceof LinkedDevice) {
                return app(LinkedGateway::class)->state($sender, 'status')['account']->connection_status;
            }
            if (! $sender->connected || $sender->disconnected_at) {
                return 'disconnected';
            }

            return app(WhatsAppProviderInterface::class)->test($sender) ? 'connected' : 'disconnected';
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    public function validate(array $data): WhatsappAccount|LinkedDevice|null
    {
        $sending = in_array($data['action'], ['test', 'test_preview', 'send', 'schedule'], true);
        $sender = isset($data['whatsapp_account_id']) ? $this->find($data['whatsapp_account_id']) : null;
        $template = $data['message_template_id'] ?? null;
        if ($sending) {
            if (! $sender) {
                Composer::invalid('Pilih akun WhatsApp untuk mengirim kampanye.');
            }
            if ($sender instanceof LinkedDevice && blank($data['message'] ?? null)) {
                Composer::invalid('Isi teks pesan Linked Devices.');
            }
            if ($sender instanceof WhatsappAccount && ! $template) {
                Composer::invalid('Pilih template yang disetujui Meta untuk mengirim kampanye.');
            }
        }
        if ($template !== null && (! ($sender instanceof WhatsappAccount) || ! MessageTemplate::whereWhatsappAccountId($sender->id)->whereStatus('APPROVED')->whereKey($template)->exists())) {
            Composer::invalid('Template tidak tersedia atau belum disetujui untuk akun ini.');
        }
        if ($sending && ($this->status($sender) !== 'connected' || blank($sender->phone))) {
            Composer::invalid('Koneksi pengirim belum terverifikasi. Periksa akun WhatsApp sebelum mengirim.');
        }

        return $sender;
    }
}

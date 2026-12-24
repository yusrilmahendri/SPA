<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\BroadcastRecipient;
use App\Models\MessageTemplate;
use App\Models\WhatsappAccount as Account;
use App\Services\Contact\StateSync;

class MockWhatsAppProvider implements WhatsAppProviderInterface
{
    public function authenticate(Account $a): array
    {
        return ['authenticated' => true, 'provider' => 'mock', 'http' => 200, 'response' => ['mode' => 'test']];
    }
    public function syncContacts(Account $a): void
    {
        $this->sync($a);
    }
    public function testMessage(Account $a, string $phone, array $template): array
    {
        if (! app()->runningUnitTests()) {
            return ['status' => 'failed', 'error' => 'Mock Provider tidak dapat mengirim pesan aktual', 'provider_response' => ['provider' => 'mock']];
        }
        return ['status' => 'accepted', 'external_id' => 'mock-test-'.$phone];
    }
    public function sendCampaign(Account $a, BroadcastRecipient $row): array
    {
        return $this->send($a, $row);
    }
    public function test(Account $a): bool
    {
        return true;
    }

    public function sync(Account $a): void
    {
        foreach (['TEXT', 'IMAGE', 'VIDEO', 'DOCUMENT'] as $format) {
            MessageTemplate::updateOrCreate(['whatsapp_account_id' => $a->id, 'name' => 'sapa_'.strtolower($format), 'language' => 'id'], ['category' => 'MARKETING', 'status' => 'APPROVED', 'components' => [
                ['type' => 'HEADER', 'format' => $format, 'text' => $format === 'TEXT' ? 'Kabar terbaru' : ''],
                ['type' => 'BODY', 'text' => 'Halo {{1}}, kami punya informasi terbaru untuk Anda.'],
                ['type' => 'FOOTER', 'text' => 'Balas STOP untuk berhenti.']]]);
        }
    }

    public function simulateContacts(Account $a): void
    {
        $rows = [];
        foreach (['Ayu Demo', 'Bima Demo', 'Citra Demo'] as $i => $name) {
            $rows[] = ['type' => 'contact', 'action' => 'add', 'metadata' => ['timestamp' => now()->getTimestampMs()], 'contact' => ['full_name' => $name, 'phone_number' => '1202555010'.$i]];
        }
        StateSync::enqueue($a, $rows);
    }

    public function send(Account $a, BroadcastRecipient $row): array
    {
        return ['status' => 'accepted', 'external_id' => 'mock-'.$row->id];
    }
}

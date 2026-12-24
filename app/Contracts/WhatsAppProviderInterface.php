<?php

namespace App\Contracts;

use App\Models\BroadcastRecipient;
use App\Models\WhatsappAccount as Account;

interface WhatsAppProviderInterface extends DeliveryProvider
{
    // Authentication and connection verification
    public function authenticate(Account $a): array;

    // Contact synchronization
    public function syncContacts(Account $a): void;

    // Real provider test message
    public function testMessage(Account $a, string $phone, array $template): array;

    // Official campaign delivery
    public function sendCampaign(Account $a, BroadcastRecipient $row): array;

    // Backward-compatible primitives
    public function test(Account $a): bool;

    public function sync(Account $a): void;
}

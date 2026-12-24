<?php

namespace App\Contracts;

use App\Models\BroadcastRecipient;
use App\Models\WhatsappAccount;

interface DeliveryProvider
{
    public function send(WhatsappAccount $a, BroadcastRecipient $row): array;
}

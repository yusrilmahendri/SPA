<?php

namespace App\Console\Commands;

use App\Models\BroadcastRecipient;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\LinkedDevicesWhatsAppProvider;
use App\Services\WhatsApp\LinkedGateway;
use App\Tenancy\Tenant;
use Illuminate\Console\Command;

class SyncLinkedReceipts extends Command
{
    protected $signature = 'whatsapp:receipts';

    public function handle(LinkedGateway $gateway, LinkedDevicesWhatsAppProvider $provider): void
    {
        Tenant::each(fn () => $this->processWorkspace($gateway, $provider));
    }

    private function processWorkspace(LinkedGateway $gateway, LinkedDevicesWhatsAppProvider $provider): void
    {
        if (! Tenant::internal()) {
            return;
        } foreach (WhatsappAccount::withoutGlobalScope('provider')->whereProvider('linked')->get() as $account) {
            BroadcastRecipient::with('broadcast')->whereHas('broadcast', fn ($q) => $q->whereWhatsappAccountId($account->id)->whereUserId($account->owner_id))
                ->whereIn('status', ['pending', 'sent', 'delivered', 'unknown'])->where('attempts', '>', 0)
                ->chunkById(100, function ($rows) use ($account, $gateway, $provider) {
                    $byKey = $rows->keyBy(fn ($row) => $provider->key($row));
                    try {
                        $result = $gateway->delivery($account, 'receipts', ['keys' => $byKey->keys()->all()]);
                    } catch (\Throwable $e) {
                        report($e);

                        return false;
                    }
                    foreach ($result['receipts'] ?? [] as $receipt) {
                        if ($row = $byKey->get($receipt['key'] ?? '')) {
                            $provider->reconcile($row, $receipt);
                        }
                    }
                });
        }
    }
}

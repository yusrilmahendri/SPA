<?php

namespace App\Console\Commands;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\WhatsappAccount;
use App\Tenancy\Tenant;
use Illuminate\Console\Command;

class SyncWhatsAppTemplatesCommand extends Command
{
    protected $signature = 'whatsapp:sync';

    public function handle(WhatsAppProviderInterface $provider)
    {
        Tenant::each(fn () => $this->processWorkspace($provider));
    }

    private function processWorkspace(WhatsAppProviderInterface $provider): void
    {
        foreach (WhatsappAccount::whereConnected(true)->get() as $a) {
            try {
                $provider->sync($a);
            } catch (\Throwable) {
                $this->error("Akun $a->id gagal");
            }
        }
    }
}

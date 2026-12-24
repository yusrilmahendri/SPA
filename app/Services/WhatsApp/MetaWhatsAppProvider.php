<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\BroadcastRecipient;
use App\Models\MessageAttachment;
use App\Models\MessageTemplate;
use App\Models\Setting;
use App\Models\WhatsappAccount as Account;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class MetaWhatsAppProvider implements WhatsAppProviderInterface
{
    private function client(Account $a)
    {
        return Http::baseUrl("https://graph.facebook.com/{$a->version}/")->withToken($a->token)->withoutRedirecting()->connectTimeout(4)->timeout(18);
    }

    public function test(Account $a): bool
    {
        $res = $this->client($a)->get($a->phone_id, ['fields' => $a->coexistence ? 'id,is_on_biz_app,platform_type' : 'id']);

        return $res->successful() && $res->json('id') === $a->phone_id && (! $a->coexistence || ($res->json('is_on_biz_app') === true && $res->json('platform_type') === 'CLOUD_API'));
    }

    public function authenticate(Account $a): array
    {
        $res = $this->client($a)->get($a->phone_id, ['fields' => $a->coexistence ? 'id,is_on_biz_app,platform_type' : 'id']);
        return [
            'authenticated' => $this->test($a),
            'provider' => 'meta',
            'http' => $res->status(),
            'response' => $res->json(),
        ];
    }

    public function syncContacts(Account $a): void
    {
        $this->sync($a);
    }

    public function testMessage(Account $a, string $phone, array $template): array
    {
        if (! $this->test($a)) {
            return ['status' => 'failed', 'error' => 'Meta Cloud API tidak terhubung', 'provider_response' => ['provider' => 'meta']];
        }
        $res = $this->client($a)->post("$a->phone_id/messages", [
            'messaging_product' => 'whatsapp',
            'to' => ltrim($phone, '+'),
            'type' => 'template',
            'template' => $template,
        ]);
        $evidence = ['provider_response' => ['http' => $res->status(), 'body' => $res->json()]];
        $id = $res->json('messages.0.id');
        return $res->successful() && is_string($id) && filled($id)
            ? $evidence + ['status' => 'accepted', 'external_id' => $id]
            : $evidence + ['status' => 'failed', 'error' => 'Meta '.(int) $res->json('error.code')];
    }

    public function sendCampaign(Account $a, BroadcastRecipient $row): array
    {
        return $this->send($a, $row);
    }

    public function sync(Account $a): void
    {
        $params = ['fields' => 'name,language,status,category,components', 'limit' => 100];
        $ids = [];
        do {
            $res = $this->client($a)->get("$a->waba/message_templates", $params);
            if (! $res->successful() || ! is_array($res->json('data'))) {
                throw new \RuntimeException('Meta sync failed');
            }
            foreach ($res->json('data') as $item) {
                $ids[] = MessageTemplate::updateOrCreate(['whatsapp_account_id' => $a->id, 'name' => $item['name'], 'language' => $item['language']], array_intersect_key($item, array_flip(['status', 'category', 'components'])))->id;
            }
            $params['after'] = $res->json('paging.cursors.after');
        } while ($res->json('paging.next') && $params['after']);
        MessageTemplate::whereWhatsappAccountId($a->id)->whereNotIn('id', $ids)->update(['status' => 'INACTIVE']);
    }

    public function requestContacts(Account $a): string
    {
        $id = $this->client($a)->post("$a->phone_id/smb_app_data", ['messaging_product' => 'whatsapp', 'sync_type' => 'smb_app_state_sync'])->throw()->json('request_id');
        if (! is_string($id) || blank($id)) {
            throw new \RuntimeException;
        }

        return $id;
    }

    public function send(Account $a, BroadcastRecipient $row): array
    {
        $p = $row->payload;
        if ($file = MessageAttachment::whereBroadcastId($row->broadcast_id)->first()) {
            $upload = $this->client($a)->attach('file', Storage::disk('local')->readStream($file->path), basename($file->path), ['Content-Type' => $file->mime])->post("$a->phone_id/media", ['messaging_product' => 'whatsapp', 'type' => $file->mime]);
            $id=$upload->json('id');
            if (!$upload->successful()||! $id) {
                return ['status' => 'failed', 'error' => 'Upload media gagal','provider_response'=>['http'=>$upload->status(),'body'=>$upload->json()], 'retryable' => true];
            }
            $type = $p['components'][0]['parameters'][0]['type'];
            $p['components'][0]['parameters'][0][$type] = ['id' => $id];
        }
        // Media upload can take seconds. Check suppression again before the request.
        $c = $row->contact()->first();
        $current=$a->fresh();
        if (! $current?->connected || $current->disconnected_at || $row->broadcast->messageTemplate?->status!=='APPROVED' || ! $c || $c->phone !== $row->phone || $c->reason() || $row->broadcast()->value('status') !== 'processing' || ! Setting::current()->enabled) {
            return ['status' => 'skipped', 'error' => 'Izin atau status berubah'];
        }
        $res = $this->client($a)->post("$a->phone_id/messages", ['messaging_product' => 'whatsapp', 'to' => ltrim($row->phone, '+'), 'type' => 'template', 'template' => $p]);
        $evidence=['provider_response'=>['http'=>$res->status(),'body'=>$res->json()]];
        $id = $res->json('messages.0.id');
        if ($res->successful() && is_string($id) && filled($id)) {
            return $evidence+['status' => 'accepted', 'external_id' => $id];
        }
        if ($res->status() === 429 || in_array($res->json('error.code'), [130429, 131056, 4, 80007], true)) {
            return $evidence+['status' => 'failed', 'retryable' => true, 'error' => 'Batas API'];
        }
        if ($res->clientError() && $res->status() !== 408) {
            return $evidence+['status' => 'failed', 'error' => 'Meta '.(int) $res->json('error.code')];
        }

        return $evidence+['status' => 'unknown', 'error' => 'Respons tidak pasti'];
    }
}

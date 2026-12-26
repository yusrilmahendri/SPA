<?php

namespace App\Http\Controllers;

use App\Http\Requests\CampaignRequest;
use App\Jobs\ProcessBroadcastJob;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\ContactGroup;
use App\Models\LinkedDevice;
use App\Models\MessageTemplate;
use App\Models\Setting;
use App\Models\WhatsappAccount;
use App\Services\Broadcast\CampaignMedia;
use App\Services\Broadcast\Composer;
use App\Services\Broadcast\Senders;
use App\Tenancy\Quota;
use App\Tenancy\Tenant;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class CampaignController
{
    public function edit(Senders $senders, CampaignMedia $media, ?Broadcast $broadcast = null)
    {
        if ($broadcast) {
            Gate::authorize('manage', $broadcast);
        }
        $contacts = Contact::listed()->with('groups:id', 'suppression', 'latestConsent')->orderBy('name')->get()->map(fn ($c) => $c->broadcastPermissions() + [
            'name' => $c->name, 'groups' => $c->groups->pluck('id'),
        ]);

        return inertia('Compose', [
            'enabled' => Setting::current()->enabled, 'testConfigured' => count(config('sapa.tests')) > 0, 'draft' => $broadcast, 'attachment' => $media->describe($broadcast), 'accounts' => $senders->all(),
            'templates' => MessageTemplate::whereHas('whatsappAccount', fn ($q) => $q->where('provider', 'meta'))->whereStatus('APPROVED')->get(),
            'groups' => ContactGroup::orderBy('name')->get(['id', 'name']), 'contacts' => $contacts,
            'internal' => Broadcast::whereUserId(auth()->id())->whereStatus('draft')->whereNotNull('config->message')->latest('updated_at')->limit(30)
                ->get()->filter(fn ($b) => $b->id !== $broadcast?->id && filled($b->config['message'] ?? null))
                ->map(fn ($b) => ['id' => $b->id, 'title' => $b->title, 'message' => $b->config['message']])->values(),
        ]);
    }

    public function status(int $id, Senders $senders)
    {
        $sender = $senders->find($id);
        $status = $senders->status($sender);

        return response()->json(['status' => $status, 'phone' => $sender->phone])->header('Cache-Control', 'no-store');
    }

    public function attachment(Broadcast $broadcast, CampaignMedia $media)
    {
        Gate::authorize('manage', $broadcast);
        $item = $media->existing($broadcast);
        abort_unless($item && Storage::disk('local')->exists($item->path), 404);

        return response()->file(Storage::disk('local')->path($item->path), [
            'Content-Type' => $item->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function manual(Request $request, Senders $senders)
    {
        $d = $request->validate(['sender' => 'required|integer', 'contact' => 'required|integer', 'message' => 'required|string|max:4096']);
        $sender = $senders->find($d['sender']);
        if (! ($sender instanceof LinkedDevice)) {
            Composer::invalid('Gunakan perangkat tertaut untuk opsi manual.');
        }
        if (! $sender->connected || $sender->disconnected_at) {
            Composer::invalid('Perangkat tertaut belum terhubung.');
        }
        $contact = Contact::listed()->findOrFail($d['contact']);
        if ($why = $contact->reason()) {
            Composer::invalid('Chat diblokir. '.$why);
        }
        if (! preg_match('/^\+[1-9]\d{6,14}$/D', $contact->phone)) {
            Composer::invalid('Nomor kontak tidak valid.');
        }
        $text = preg_replace_callback('/\{\{\s*(nama|name)\s*\}\}/i', fn () => $contact->name, $d['message']);

        return response()->json(['url' => 'https://wa.me/'.substr($contact->phone, 1).'?text='.rawurlencode($text)])->header('Cache-Control', 'no-store');
    }

    public function store(CampaignRequest $r, Composer $composer, Senders $senders, CampaignMedia $media)
    {
        $d = $r->validated() + ['mode' => 'contacts'];
        $action = $d['action'];
        $sender = $senders->validate($d);
        if ($sender instanceof LinkedDevice) {
            $d['linked_sender'] = ['id' => $sender->id, 'phone' => $sender->phone, 'session' => hash('sha256', $sender->session_id)];
        }
        $when = $action === 'schedule' ? Carbon::parse($d['schedule'], 'Asia/Jakarta')->utc() : null;
        if ($when?->isPast()) {
            Composer::invalid('Jadwal telah lewat');
        }

        return DB::transaction(function () use ($d, $r, $composer, $media, $when, $action) {
            if (in_array($action, ['send', 'test', 'schedule'], true)) {
                $this->lockSender($d['whatsapp_account_id']);
            }
            $draft = isset($d['id']) ? Broadcast::lockForUpdate()->findOrFail($d['id']) : null;
            if ($draft) {
                Gate::authorize('manage', $draft);
                if ($draft->status !== 'draft') {
                    Composer::invalid('Draft telah diproses');
                }
            }
            $file = $media->resolve($draft, $r->file('media'), $r->boolean('remove_media'));
            if ($action !== 'draft') {
                [$rows,$preview] = $composer->prepare($d, $file);
                if ($action === 'preview') {
                    if (isset($d['linked_sender'])) {
                        Cache::put('wa-send:'.Tenant::id().':'.auth()->id().':'.$preview['confirmation'], $preview['digest'], now()->addMinutes(5));
                    }

                    return response()->json($preview);
                }
                if (! $rows) {
                    Composer::invalid('Tidak ada penerima dengan persetujuan aktif.');
                }
                if (in_array($action, ['test_preview', 'test'], true)) {
                    if (count($rows) !== 1) {
                        Composer::invalid('Pilih tepat satu nomor uji.');
                    }
                    $key = 'wa-test:'.Tenant::id().':'.auth()->id().':'.($action === 'test_preview' ? $preview['confirmation'] : ($d['confirmation'] ?? ''));
                    if ($action === 'test_preview') {
                        Cache::put($key, $preview['digest'], now()->addMinutes(5));

                        return response()->json($preview + ['phone' => $rows[0]['phone']]);
                    }
                    if (Cache::get($key) !== $preview['digest']) {
                        Composer::invalid('Konfirmasi ulang pengiriman uji untuk nomor dan pesan ini.');
                    }
                }
                if (isset($d['linked_sender']) && $action !== 'test' && Cache::get('wa-send:'.Tenant::id().':'.auth()->id().':'.($d['confirmation'] ?? '')) !== $preview['digest']) {
                    Composer::invalid('Konfirmasi ulang pratinjau Linked Devices.');
                }
                if ($preview['digest'] !== ($d['digest'] ?? null)) {
                    Composer::invalid('Perbarui pratinjau penerima');
                }
            }
            $b = ($draft && $action !== 'test') ? $draft : new Broadcast(['user_id' => auth()->id()]);
            if (in_array($action, ['schedule', 'send', 'test'])) {
                if (empty($d['confirmation']) || Broadcast::whereConfirmation($d['confirmation'])->exists()) {
                    Composer::invalid('Konfirmasi sudah digunakan atau tidak tersedia');
                }
                if (isset($d['linked_sender']) && $b->user_id !== auth()->id()) {
                    Composer::invalid('Gunakan salinan draft Anda sendiri untuk perangkat ini.');
                }
                $b->confirmation = $d['confirmation'];
            }
            $config = collect($d)->only('mapping', 'groups', 'contacts', 'numbers', 'mode', 'schedule', 'message')->all();
            foreach (['groups', 'contacts'] as $key) {
                if (isset($config[$key])) {
                    $config[$key] = array_values(array_unique(array_map('intval', $config[$key])));
                }
            }
            if ($action === 'test') {
                $config = ['test' => true, 'contacts' => [$rows[0]['contact_id']], 'mode' => 'contacts', 'mapping' => $d['mapping'] ?? []];
            }
            if (isset($d['linked_sender'])) {
                $config['linked_sender'] = $d['linked_sender'];
                if ($action === 'test' && isset($rows[0]['payload']['consent_id'])) {
                    $reserved = ContactConsent::whereKey($rows[0]['payload']['consent_id'])->whereStatus('test_once')->update(['status' => 'used']);
                    if (! $reserved) {
                        Composer::invalid('Izin uji sudah digunakan.');
                    }
                }
            }
            if ($file) {
                $config['media_name'] = $r->file('media')?->getClientOriginalName() ?? $draft?->config['media_name'] ?? 'Lampiran';
            }
            $b->fill([
                'title' => ($action === 'test' ? '[Tes] ' : '').($d['title'] ?? 'Draft'),
                'description' => $d['description'] ?? null, 'whatsapp_account_id' => $d['whatsapp_account_id'] ?? null,
                'message_template_id' => $d['message_template_id'] ?? null, 'status' => $action === 'draft' ? 'draft' : ($when ? 'scheduled' : 'queued'),
                'scheduled_at' => $when, 'config' => $config,
            ])->save();
            $media->save($b, $file);
            if ($action !== 'draft') {
                if (! $when) {
                    Quota::check('messages', count($rows));
                }
                foreach (array_chunk($rows, 300) as $chunk) {
                    BroadcastRecipient::insert(array_map(function ($row) use ($b) {
                        $row['payload'] = json_encode($row['payload'], JSON_THROW_ON_ERROR);

                        return ['workspace_id' => $b->workspace_id] + $row + ['broadcast_id' => $b->id, 'created_at' => now(), 'updated_at' => now()];
                    }, $chunk));
                }
                if (! $when) {
                    ProcessBroadcastJob::dispatch($b->id)->afterCommit();
                }
            }

            return response()->json(['id' => $b->id, 'attachment' => $media->describe($b)]);
        });
    }

    // Serialize starts and retries with account removal.
    private function lockSender(?int $id): void
    {
        $account = WhatsappAccount::withoutGlobalScope('provider')->lockForUpdate()->find($id);
        if (! $account || ! $account->connected || $account->disconnected_at) {
            Composer::invalid('Akun pengirim telah dihapus atau terputus.');
        }
    }

    public function action(Broadcast $broadcast, string $action)
    {
        Gate::authorize('manage', $broadcast);

        return DB::transaction(function () use ($broadcast, $action) {
            if (in_array($action, ['resume', 'retry'], true)) {
                $this->lockSender($broadcast->whatsapp_account_id);
            }
            $b = Broadcast::lockForUpdate()->findOrFail($broadcast->id);
            $allowed = ['pause' => ['processing', 'queued'], 'resume' => ['paused'], 'cancel' => ['scheduled', 'queued', 'paused', 'processing'], 'retry' => ['completed_with_errors', 'failed']];
            if (! in_array($b->status, $allowed[$action] ?? [])) {
                Composer::invalid('Tindakan tidak tersedia');
            }
            if ($action === 'retry' && $b->status !== 'failed' && ! $b->recipients()->whereStatus('failed')->whereRetryable(true)->update(['archived_at' => null, 'status' => 'pending', 'attempts' => 0, 'error' => null, 'retryable' => false])) {
                Composer::invalid('Tidak ada pesan aman untuk dicoba ulang');
            }
            if ($action === 'cancel') {
                $b->recipients()->whereStatus('pending')->whereNull('external_id')->update(['status' => 'cancelled']);
            }
            $b->update(['status' => match ($action) {
                'cancel' => 'cancelled','pause' => 'paused',default => 'queued'
            }, 'finished_at' => $action === 'cancel' ? now() : null]);
            if ($b->status === 'queued') {
                ProcessBroadcastJob::dispatch($b->id)->afterCommit();
            }

            return back();
        });
    }
}

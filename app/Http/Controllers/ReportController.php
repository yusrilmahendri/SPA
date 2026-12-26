<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient as Recipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Tenancy\Quota;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ReportController
{
    public function dashboard()
    {
        $q = Recipient::whereIn('broadcast_id', Broadcast::visible()->select('id'));
        $counts = (clone $q)->selectRaw('status,count(*) as total')->groupBy('status')->pluck('total', 'status');
        $read = $counts['read'] ?? 0;
        $delivered = $read + ($counts['delivered'] ?? 0);
        $sent = $delivered + ($counts['sent'] ?? 0);
        $stats = ['Kontak' => Contact::listed()->count(), 'Grup' => ContactGroup::count(), 'Broadcast' => Broadcast::visible()->count(), 'Terjadwal' => Broadcast::visible()->whereStatus('scheduled')->count(), 'Antrean' => ($counts['pending'] ?? 0) + ($counts['processing'] ?? 0), 'Terkirim' => $sent, 'Diterima' => $delivered, 'Dibaca' => $read, 'Gagal' => $counts['failed'] ?? 0, 'Delivery rate' => round(100 * $delivered / max(1, $sent), 1).'%', 'Read rate' => round(100 * $read / max(1, $delivered), 1).'%', 'Diterima API' => $counts['accepted'] ?? 0];
        $expr = \DB::getDriverName() === 'mysql' ? 'date(date_add(sent_at, interval 7 hour))' : "date(sent_at,'+7 hours')";

        return inertia('Dashboard', ['usage' => Quota::summary(), 'stats' => $stats, 'daily' => $q->where('sent_at', '>=', now()->subYear())->selectRaw("$expr as day,count(*) as total")->groupBy('day')->pluck('total', 'day'), 'recent' => Broadcast::visible()->latest('updated_at')->limit(6)->get()]);
    }

    public function index(Request $r)
    {
        $items = Broadcast::visible()->withCount('recipients')->withExists('sending')
            ->when($r->q, fn ($q, $s) => $q->where('title', 'like', "%$s%"))
            ->when($r->is('scheduled'), fn ($q) => $q->whereStatus('scheduled'))
            ->when($r->is('history'), fn ($q) => $q->whereIn('status', Broadcast::FINISHED))
            ->latest('id')->paginate(20)->withQueryString()
            ->through(fn ($b) => $b->setAttribute('delete_block', $b->deletionBlock()));

        return inertia('Campaigns', compact('items'));
    }

    public function logs(Request $r, ?Broadcast $broadcast = null)
    {
        if ($broadcast) {
            Gate::authorize('manage', $broadcast);
        }
        $archived = $r->boolean('archived');
        if ($archived) {
            Gate::authorize('admin');
        }
        $q = $broadcast ? $broadcast->recipients() : Recipient::whereIn('broadcast_id', Broadcast::withTrashed()->visible()->select('id'));
        $archived ? $q->whereNotNull('archived_at') : $q->whereNull('archived_at');
        $counts = (clone $q)->selectRaw('status,count(*) as total')->groupBy('status')->pluck('total', 'status');
        if ($r->status) {
            $q->whereStatus($r->status);
        }
        $fields = ['broadcast_id', 'name', 'phone', 'status', 'error', 'updated_at', 'external_id'];
        if ($r->download) {
            return AudienceController::csv('report', $fields, $q->cursor()->map(fn ($m) => array_values($m->only($fields))));
        }

        $admin = $r->user()->can('admin');
        $items = $q->with([
            'logs:id,broadcast_recipient_id,status,error,created_at',
            'broadcast:id,status,deleted_at,whatsapp_account_id',
            'broadcast.whatsappAccount:id,provider,name',
        ])->latest('id')->paginate(30, [...$fields, 'id', 'archived_at'])->withQueryString()
            ->through(fn ($m) => $m->setAttribute('can_archive', $admin && $m->canArchive()));
        $campaign = $broadcast?->load('whatsappAccount:id,provider,name,deleted_at', 'messageTemplate');

        return inertia('Logs', compact('archived', 'campaign', 'counts', 'items'));
    }
}

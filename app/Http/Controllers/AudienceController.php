<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\ContactGroup;
use App\Models\LinkedDevice;
use App\Models\WhatsappAccount;
use App\Services\Broadcast\Senders;
use App\Services\Contact\Directory;
use App\Tenancy\Tenant;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

class AudienceController
{
    public static function csv($name, $header, $rows)
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => preg_match('/^\s*[=+@-]/', (string) $v) && ! preg_match('/^\+\d+$/', (string) $v) ? "'".$v : $v, $row), ',', '"', '');
            }
        }, $name.'.csv');
    }

    public function index(Request $r)
    {
        $search = trim($r->string('q')->toString());
        $digits = preg_replace('/\D/', '', $search);
        $local = str_starts_with($digits, '08') ? '62'.substr($digits, 1) : $digits;
        $q = Contact::when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%$search%")
            ->when($digits !== '', fn ($q) => $q->orWhere('phone', 'like', "%$digits%")->orWhere('phone', 'like', "%$local%"))))->when($r->status, fn ($q, $s) => $q->whereStatus($s))->when($r->group, fn ($q, $id) => $q->whereHas('groups', fn ($q) => $q->whereKey($id)));
        $q->listed();
        if ($r->boolean('synced')) {
            $q->whereNotNull('synced_at');
        }
        if ($r->boolean('selection')) {
            return response()->json($q->pluck('id'));
        }
        $header = ['name', 'phone', 'email', 'company', 'city', 'status', 'consent', 'source', 'consent_at', 'notes'];
        if ($r->download === 'xlsx') {
            return response()->streamDownload(function () use ($q, $header) {
                $writer = new Writer;
                $writer->openToFile('php://output');
                try {
                    $writer->addRow(Row::fromValues($header));
                    foreach ($q->lazyById() as $contact) {
                        // Explicit strings preserve E.164 and keep spreadsheet formulas inert.
                        $cells = array_map(fn ($key) => new StringCell((string) $contact->getRawOriginal($key), null), $header);
                        $writer->addRow(new Row($cells));
                    }
                } finally {
                    $writer->close();
                }
            }, 'contacts.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        }
        if ($r->download) {
            return self::csv('contacts', $header, $r->download === 'template' ? [] : $q->cursor()->map(fn ($c) => array_map(fn ($k) => $c->getRawOriginal($k), $header)));
        }

        $eligible = (clone $q)->with('suppression')->lazyById()->filter(fn ($c) => ! $c->reason())->count();
        $devices = $r->user()->can('admin') ? LinkedDevice::all()->map(fn ($a) => $a->only('id', 'name', 'phone', 'provider', 'connected', 'disconnected_at')) : [];

        return inertia('Audience', ['eligible' => $eligible, 'senders' => WhatsappAccount::get(['provider', 'id', 'name', 'phone', 'coexistence', 'connected', 'sync_status', 'sync_error', 'last_synced_at', 'sync_requested_at', 'disconnected_at', 'onboarded_at'])->toBase()->concat($devices), 'groups' => ContactGroup::withCount(['contacts' => fn ($q) => $q->listed()])->get(), 'contacts' => $q->with('groups', 'fields', 'suppression', 'latestConsent')->latest('id')->paginate(20)->withQueryString()->through(fn ($c) => $c->makeHidden(['suppression', 'latestConsent'])->setAttribute('test_once', $c->reason() && $c->testAllowed())->setAttribute('reason', $c->reason())), 'filters' => $r->only('q', 'status', 'group', 'synced')]);
    }

    public function compose(Request $r)
    {
        $data = $r->validate(['ids' => 'required|array', 'ids.*' => 'integer', 'sender' => 'nullable|integer']);
        $ids = Contact::listed()->whereKey(array_unique($data['ids']))->pluck('id');
        if ($ids->count() !== count(array_unique($data['ids']))) {
            throw ValidationException::withMessages(['ids' => 'Daftar kontak berubah. Perbarui pilihan.']);
        }
        $sender = isset($data['sender']) ? app(Senders::class)->find($data['sender']) : null;
        if ($sender && (! $sender->connected || $sender->disconnected_at)) {
            throw ValidationException::withMessages(['sender' => 'Pilih akun pengirim yang aktif.']);
        }
        $draft = Broadcast::create(['user_id' => $r->user()->id, 'title' => 'Draft', 'status' => 'draft', 'whatsapp_account_id' => $sender?->id,
            'config' => ['mode' => 'contacts', 'contacts' => $ids->all()]]);

        return redirect('/compose/'.$draft->id);
    }

    public function consent(Request $r, ?Contact $contact = null)
    {
        $data = $r->validate([
            'scope' => Tenant::internal() ? 'required|string|in:test_once,broadcast' : 'required|string|in:broadcast',
            'source' => 'required|string|max:200',
            'consent_at' => 'required|date|before_or_equal:now',
            'confirmed' => 'accepted',
        ] + ($contact ? ['phone' => 'required|string'] : [
            'contacts' => 'required|array|min:1|max:100',
            'contacts.*.id' => 'required|integer|distinct',
            'contacts.*.phone' => 'required|string',
        ]), [
            'confirmed.accepted' => 'Konfirmasi persetujuan setiap penerima.',
            'consent_at.before_or_equal' => 'Waktu persetujuan tidak boleh di masa depan.',
            'contacts.max' => 'Pilih maksimal 100 kontak per pencatatan.',
        ]);
        $targets = $contact ? [['id' => $contact->id, 'phone' => $data['phone']]] : $data['contacts'];
        $phones = collect($targets)->pluck('phone', 'id');
        $values = ['consent' => true, 'source' => $data['source'], 'consent_at' => Carbon::parse($data['consent_at'])->utc()];
        $once = $data['scope'] === 'test_once';

        $updated = DB::transaction(function () use ($phones, $values, $once) {
            $contacts = Contact::listed()->whereKey($phones->keys()->all())->orderBy('id')
                ->lockForUpdate()->with('suppression', 'latestConsent')->get();
            if ($contacts->count() !== $phones->count()) {
                throw ValidationException::withMessages(['contacts' => 'Daftar kontak berubah. Tidak ada izin yang disimpan.']);
            }
            foreach ($contacts as $c) {
                $permissions = $c->broadcastPermissions();
                if ($c->phone !== $phones->get($c->id) || ! $permissions[$once ? 'can_record_test' : 'can_record']) {
                    throw ValidationException::withMessages(['consent' => "Periksa nomor, status dan izin {$c->name}. Tidak ada izin yang disimpan."]);
                }
                if (! $once) {
                    $c->update($values);
                }
                ContactConsent::create($values + ['contact_id' => $c->id, 'status' => $once ? 'test_once' : 'active']);
            }

            return $contacts->load('latestConsent')->map(fn ($c) => $c->broadcastPermissions());
        });

        return $contact ? back() : response()->json(['contacts' => $updated]);
    }

    public function store(Request $r, Directory $directory, ?Contact $contact = null)
    {
        $directory->save($r->all(), $contact);

        return back();
    }

    public function bulk(Request $r)
    {
        $r->validate(['ids' => 'required|array', 'ids.*' => ['integer', Rule::exists('contacts', 'id')->where('workspace_id', Tenant::id())], 'group' => ['nullable', 'required_unless:action,delete', 'integer', Rule::exists('contact_groups', 'id')->where('workspace_id', Tenant::id())]]);
        if ($r->action === 'delete') {
            Contact::whereKey($r->ids)->delete();
        } else {
            ContactGroup::findOrFail($r->group)->contacts()->syncWithoutDetaching($r->ids);
        }

        return back();
    }

    public function group(Request $r, ?ContactGroup $group = null)
    {
        if ($r->isMethod('delete')) {
            abort_unless($group, 404);
            $group->delete();
        } else {
            ($group ?? new ContactGroup)->fill($r->validate(['name' => ['required', 'string', 'max:120', Rule::unique('contact_groups')->where('workspace_id', Tenant::id())->ignore($group)]]))->save();
        }

        return back();
    }

    public function upload(Request $r, Directory $directory)
    {
        $r->validate(['file' => 'required|file|max:4096|extensions:csv,xlsx|mimes:csv,txt,xlsx']);
        $rows = $directory->rows($r->file('file'));
        if (! $r->boolean('commit')) {
            return response()->json($rows);
        }
        if (! $rows || collect($rows)->contains('error', '!=', null)) {
            throw ValidationException::withMessages(['file' => 'Periksa semua baris']);
        }
        DB::transaction(fn () => collect($rows)->each(fn ($d) => $directory->save($d)));

        return back();
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\LinkedDevice;
use App\Models\Suppression;
use App\Services\Contact\Directory;
use App\Services\WhatsApp\LinkedGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LinkedDeviceController
{
    private function json(array $result)
    {
        $response = response()->json($result)->header('Cache-Control', 'private, no-store');
        if ($id = request()->attributes->get('linked_request_id')) {
            $response->header('X-Request-ID', $id);
        }

        return $response;
    }

    public function create(Request $request)
    {
        $input = $request->validate(['name' => 'required|string|max:100']);
        $id = (string) Str::uuid();
        $device = LinkedDevice::create(['provider' => 'linked', 'owner_id' => $request->user()->id, 'session_id' => $id,
            'connection_status' => 'disconnected', 'name' => $input['name'], 'phone_id' => 'linked-'.$id,
            'phone' => '', 'waba' => '', 'version' => '', 'token' => '', 'verify' => '', 'secret' => '', 'mps' => 0, 'connected' => false]);

        return $this->json(['account' => $device]);
    }

    public function state(LinkedDevice $linked, string $action, LinkedGateway $gateway)
    {
        if (in_array($action, ['connect', 'reconnect', 'disconnect'], true)) {
            return DB::transaction(function () use ($linked, $action, $gateway) {
                $device = LinkedDevice::lockForUpdate()->findOrFail($linked->id);
                abort_if($linked->session_id !== $device->session_id, 409);

                return $this->json($gateway->state($device, $action));
            });
        }

        return $this->json($gateway->state($linked, $action));
    }

    public function preview(LinkedDevice $linked, Request $request, LinkedGateway $gateway)
    {
        $request->validate(['approved' => 'accepted']);
        $list = [];
        foreach ($gateway->contacts($linked) as $entry) {
            try {
                $phone = Directory::phone($entry['phone']);
            } catch (ValidationException) {
                continue;
            }
            $name = mb_substr(trim($entry['name']), 0, 120) ?: $phone;
            $list[$phone] = ['name' => $name, 'phone' => $phone, 'permitted' => false, 'existing' => false, 'blocked' => false,
                'selection' => Crypt::encryptString(json_encode([$linked->session_id, $name, $phone, now()->addMinutes(10)->timestamp], JSON_THROW_ON_ERROR))];
        }
        foreach (array_chunk(array_keys($list), 500) as $phones) {
            foreach (Contact::withTrashed()->with('suppression')->whereIn('phone', $phones)->get() as $contact) {
                $list[$contact->phone]['existing'] = true;
                $list[$contact->phone]['blocked'] = $contact->trashed() || $contact->status === 'unsubscribe' || $contact->suppression !== null;
                $list[$contact->phone]['permitted'] = ! $contact->trashed() && ! $contact->reason();
            }
            foreach (Suppression::whereIn('phone', $phones)->pluck('phone') as $phone) {
                $list[$phone]['blocked'] = true;
            }
        }

        return $this->json(['contacts' => array_values($list)]);
    }

    public function save(LinkedDevice $linked, Request $request, LinkedGateway $gateway)
    {
        $data = $request->validate(['selections' => 'required|array|max:1000', 'selections.*' => 'required|string|max:4096']);
        $gateway->state($linked, 'status');
        abort_unless($linked->connected, 409);
        $rows = [];
        foreach ($data['selections'] as $value) {
            try {
                [$id,$name,$phone,$expiry] = json_decode(Crypt::decryptString($value), true, flags: JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['selections' => 'Pilihan tidak valid.']);
            }
            if ($id !== $linked->session_id || now()->timestamp >= $expiry) {
                throw ValidationException::withMessages(['selections' => 'Pratinjau kedaluwarsa. Muat ulang kontak.']);
            }
            $rows[$phone] = ['phone' => $phone, 'name' => $name, 'origin' => 'linked', 'status' => 'active', 'consent' => false, 'synced_at' => now()];
        }
        $blocked = Suppression::whereIn('phone', array_keys($rows))->pluck('phone')->all();
        $rows = array_diff_key($rows, array_flip($blocked));
        // Unique phone constraint resolves concurrent imports without changing consent or manual data.
        foreach (array_chunk(array_values($rows), 250) as $chunk) {
            Contact::syncRows($chunk);
        }
        $ids = Contact::listed()->whereIn('phone', array_keys($rows))->where('status', '!=', 'unsubscribe')->pluck('id');

        return $this->json(['ids' => $ids]);
    }
}

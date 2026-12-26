<?php

namespace App\Services\Contact;

use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Suppression;
use App\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use OpenSpout\Reader\XLSX\Reader;

class Directory
{
    public static function phone($raw): string
    {
        $u = PhoneNumberUtil::getInstance();
        try {
            $v = trim((string) $raw);
            $n = $u->parse(str_starts_with($v, '62') ? '+'.$v : $v, 'ID');
            if ($u->isValidNumber($n) && ! $n->hasExtension()) {
                return $u->format($n, PhoneNumberFormat::E164);
            }
        } catch (NumberParseException) {
        }
        throw ValidationException::withMessages(['phone' => 'Nomor tidak valid']);
    }

    public function validate(array $data, ?Contact $contact = null)
    {
        if (! is_string($data['phone'] ?? null) && ! is_numeric($data['phone'] ?? null)) {
            throw ValidationException::withMessages(['phone' => 'Periksa nomor']);
        }
        $data['phone'] = self::phone($data['phone'] ?? '');
        if (isset($data['consent_at']) && $data['consent_at'] instanceof \DateTimeInterface) {
            $data['consent_at'] = $data['consent_at']->format('Y-m-d H:i:s');
        }
        $d = Validator::make($data, ['name' => 'required|string|max:120', 'phone' => ['required', Rule::unique('contacts')->where('workspace_id', Tenant::id())->ignore($contact)], 'email' => 'nullable|email|max:200', 'company' => 'nullable|string|max:200', 'city' => 'nullable|string|max:100', 'notes' => 'nullable|string|max:5000', 'status' => 'required|in:active,inactive,unsubscribe', 'consent' => 'required|boolean', 'source' => 'nullable|required_if:consent,1,true|string|max:200', 'consent_at' => 'nullable|required_if:consent,1,true|date|before_or_equal:now', 'custom' => 'nullable|array|max:30', 'custom.*' => 'required|string|max:200', 'groups' => 'array', 'groups.*' => ['integer', Rule::exists('contact_groups', 'id')->where('workspace_id', Tenant::id())]])->validate();
        if (($d['consent'] ?? false) && (! filled($d['source'] ?? null) || ! filled($d['consent_at'] ?? null))) {
            throw ValidationException::withMessages(['consent' => 'Lengkapi bukti izin']);
        }
        foreach (array_keys($d['custom'] ?? []) as $key) {
            if (! preg_match('/^[a-zA-Z]\w{0,39}$/', $key)) {
                throw ValidationException::withMessages(['custom' => 'Nama atribut tidak valid']);
            }
        }
        if ($d['status'] === 'unsubscribe') {
            $d['consent'] = false;
        } elseif ($contact?->status === 'unsubscribe' || Suppression::wherePhone($d['phone'])->exists()) {
            throw ValidationException::withMessages(['phone' => 'Nomor telah unsubscribe']);
        }
        if ($contact && $contact->origin !== 'local' && $contact->phone !== $d['phone']) {
            throw ValidationException::withMessages(['phone' => 'Nomor dari sinkronisasi harus diubah di sumbernya.']);
        }
        if ($contact && $contact->phone !== $d['phone'] && $d['consent']) {
            throw ValidationException::withMessages(['phone' => 'Simpan nomor baru tanpa izin dahulu']);
        }

        return $d;
    }

    public function save(array $data, ?Contact $contact = null)
    {
        return DB::transaction(function () use ($contact, $data) {
            $d = $this->validate($data, $contact);
            $contact ??= new Contact;
            $contact->fill(collect($d)->except(['groups', 'custom'])->all())->save();
            if ($contact->status === 'unsubscribe') {
                Suppression::firstOrCreate(['phone' => $contact->phone]);
            }
            ContactConsent::create(['contact_id' => $contact->id] + $contact->only('consent', 'source', 'status', 'consent_at'));
            $contact->groups()->sync($d['groups'] ?? []);
            $contact->fields()->delete();
            foreach ($d['custom'] ?? [] as $name => $value) {
                $contact->fields()->create(compact('name', 'value'));
            }

            return $contact;
        });
    }

    public function rows($file)
    {
        $reader = match (strtolower($file->getClientOriginalExtension())) {
            'xlsx' => new Reader,
            default => new \OpenSpout\Reader\CSV\Reader
        };
        $rows = [];
        $seen = [];
        try {
            $reader->open($file->path());
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $i => $row) {
                    if ($i > 2001) {
                        throw ValidationException::withMessages(['file' => 'Maksimal 2000 baris']);
                    }
                    $values = $row->toArray();
                    if ($i === 1) {
                        $header = $values;

                        continue;
                    }
                    $data = array_combine($header, array_slice(array_pad($values, count($header), null), 0, count($header)));
                    $data = array_map(fn ($v) => $v === '' ? null : $v, $data);
                    if (isset($data['phone']) && is_numeric($data['phone'])) {
                        $data['phone'] = (string) $data['phone'];
                    }
                    try {
                        $d = $this->validate($data);
                        if (isset($seen[$d['phone']])) {
                            throw ValidationException::withMessages(['phone' => 'Duplikat di berkas']);
                        }
                        $seen[$d['phone']] = 1;
                        $rows[] = $d;
                    } catch (ValidationException $e) {
                        $rows[] = ['name' => $data['name'] ?? "Baris $i", 'error' => collect($e->errors())->flatten()->join(' ')];
                    }
                }break;
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'Berkas tidak dapat dibaca']);
        } finally {
            $reader->close();
        }

        return $rows;
    }
}

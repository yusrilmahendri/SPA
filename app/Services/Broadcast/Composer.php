<?php

namespace App\Services\Broadcast;

use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\Setting;
use App\Services\Contact\Directory;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Composer
{
    public static function invalid($error): never
    {
        throw ValidationException::withMessages(['campaign' => $error]);
    }

    public function render(MessageTemplate $template, Contact $c, array $mapping)
    {
        $parts = [];
        $preview = [];
        $media = null;
        $values = $c->only('name', 'phone', 'company', 'email', 'city') + $c->fields->pluck('value', 'name')->all();
        foreach ($template->components as $component) {
            $type = strtolower($component['type']);
            if (! in_array($type, ['header', 'body', 'footer', 'buttons'])) {
                self::invalid('Komponen belum didukung');
            }
            if ($type === 'header' && ($component['format'] ?? 'TEXT') !== 'TEXT') {
                $media = strtolower($component['format']);
                array_unshift($parts, ['type' => 'header', 'parameters' => [['type' => $media]]]);

                continue;
            }
            foreach ($component['buttons'] ?? [$component] as $i => $item) {
                $isButton = $type === 'buttons';
                if ($isButton && ! in_array($item['type'], ['URL', 'PHONE_NUMBER', 'QUICK_REPLY'])) {
                    self::invalid('Tombol belum didukung');
                }
                $text = ($item['text'] ?? '').' '.($item['url'] ?? '');
                $params = [];
                $preview[] = trim(preg_replace_callback('/\{\{(\w+)\}\}/', function ($m) use (&$params, $values, $mapping, $type, $i) {
                    $key = $type.'.'.$i.'.'.$m[1];
                    $field = $mapping[$key] ?? null;
                    $v = str_starts_with((string) $field, '=') ? substr($field, 1) : ($values[$field] ?? '');
                    if (blank($v) || preg_match('/[\r\n\t]/', $v)) {
                        self::invalid("Parameter $key kosong atau tidak valid");
                    }
                    $params[$m[1]] = ['type' => 'text', 'text' => $v] + (ctype_digit($m[1]) ? [] : ['parameter_name' => $m[1]]);

                    return $v;
                }, $text));
                if ($params) {
                    if (is_numeric(array_key_first($params))) {
                        ksort($params);
                    }
                    $parts[] = ['type' => $isButton ? 'button' : $type, 'parameters' => array_values($params)] + ($isButton ? ['sub_type' => 'url', 'index' => (string) $i] : []);
                }
            }
        }

        return [['name' => $template->name, 'language' => ['code' => $template->language], 'components' => $parts], $preview, $media];
    }

    public function prepare(array $d, $file)
    {
        $t = isset($d['message_template_id']) ? MessageTemplate::whereWhatsappAccountId($d['whatsapp_account_id'])->whereStatus('APPROVED')->find($d['message_template_id']) : null;
        $linked = isset($d['linked_sender']);
        $test = in_array($d['action'], ['test', 'test_preview'], true);
        $media = null;
        $free = $linked || $d['action'] === 'preview' && ! isset($d['message_template_id']);
        if ($d['action'] !== 'preview' && ! Setting::current()->enabled) {
            self::invalid('Pengiriman dinonaktifkan');
        }
        if (! $free && (! $t || ! $t->whatsappAccount || ($d['action'] !== 'preview' && ! $t->whatsappAccount->connected))) {
            self::invalid('Periksa akun dan persetujuan template');
        }
        $q = Contact::listed()->with('fields', 'suppression');
        $excluded = [];
        $rows = [];
        $samples = [];
        if (in_array($d['action'], ['test', 'test_preview'], true)) {
            $phone = Directory::phone($d['test']);
            if ((! $linked || config('sapa.tests')) && ! in_array($phone, config('sapa.tests'), true)) {
                self::invalid('Nomor uji belum diizinkan. Daftarkan nomor E.164 di WA_TEST_NUMBERS.');
            }
            $q->wherePhone($phone)->with('latestConsent');
            if ($d['action'] === 'test') {
                $q->lockForUpdate();
            }
            $target = (clone $q)->first();
            if (! $target) {
                self::invalid('Daftarkan nomor uji di Kontak dan catat persetujuannya.');
            }
            if (($why = $target->reason()) && ! ($linked && $target->testAllowed())) {
                self::invalid('Uji diblokir. '.$why);
            }
        } elseif ($d['mode'] === 'groups') {
            $q->whereHas('groups', fn ($g) => $g->whereKey($d['groups'] ?? []));
        } elseif ($d['mode'] === 'contacts') {
            $q->whereKey($d['contacts'] ?? []);
        } elseif ($d['mode'] === 'numbers') {
            $phones = [];
            foreach (preg_split('/[,\r\n;]+/', $d['numbers'] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $n) {
                $phones[] = Directory::phone($n);
            }
            $q->whereIn('phone', $phones);
            foreach (array_diff(array_unique($phones), (clone $q)->pluck('phone')->all()) as $n) {
                $excluded[] = "$n · Belum terdaftar";
            }
        }
        foreach ($q->lazyById(500) as $c) {
            if (($why = $c->reason()) && ! ($test && $linked && $c->testAllowed())) {
                $excluded[] = "$c->name · $c->phone · $why";

                continue;
            }
            if ($free) {
                $preview = [preg_replace_callback('/\{\{\s*(nama|name)\s*\}\}/i', fn () => $c->name, $d['message'] ?? '')];
                $payload = ['text' => $preview[0]];
                if ($linked && mb_strlen($preview[0]) > 4096) {
                    self::invalid('Teks setelah personalisasi melebihi 4096 karakter.');
                }
                if ($linked && $test && $c->reason()) {
                    $payload['consent_id'] = $c->latestConsent->id;
                }
            } else {
                [$payload,$preview,$media] = $this->render($t, $c, $d['mapping'] ?? []);
            }
            if (count($samples) < 10) {
                $samples[] = ['name' => $c->name, 'lines' => $preview];
            }
            $rows[] = ['contact_id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'payload' => $payload, 'attempts' => 0, 'retryable' => false, 'status' => 'pending'];
        }
        if ($free && ! $linked) {
            return [[], ['samples' => $samples, 'excluded' => $excluded, 'count' => count($rows), 'seconds' => null, 'confirmation' => null, 'digest' => null]];
        }
        if ($linked && $file) {
            self::invalid('Linked Devices hanya mendukung teks. Hapus lampiran.');
        }
        if ($rows) {
            $allowed = ['image' => ['image/png', 'image/jpeg'], 'video' => ['video/mp4'], 'document' => ['application/pdf']];
            if (($media && ! in_array($file?->getMimeType(), $allowed[$media] ?? [])) || (! $media && $file) || ($media === 'image' && $file->getSize() > 5242880)) {
                self::invalid('Lampiran harus sesuai header. Gambar maksimal 5 MB.');
            }
        }

        return [$rows, ['samples' => $samples, 'excluded' => $excluded, 'count' => count($rows), 'seconds' => ceil(count($rows) / max(1, $t?->whatsappAccount?->mps ?? 1)), 'confirmation' => (string) Str::uuid(), 'digest' => hash('sha256', serialize([$rows, $d['linked_sender'] ?? null, $t?->id, $t?->whatsapp_account_id, $t?->components, $file ? hash_file('sha256', $file->path()) : null]))]];
    }
}

<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CampaignRequest extends FormRequest
{
    public function rules(): array
    {
        $sending = in_array($this->input('action'), ['send', 'schedule', 'test'], true);

        return [
            'confirmation' => 'nullable|uuid',
            'id' => 'nullable|integer',
            'action' => 'required|in:draft,preview,send,schedule,test,test_preview',
            'title' => [$sending ? 'required' : 'nullable', 'string', 'max:160'],
            'description' => 'nullable|string|max:4000',
            'message' => 'nullable|string|max:4096',
            'message_template_id' => 'nullable|integer',
            'whatsapp_account_id' => 'nullable|integer',
            'mode' => [$sending ? 'required' : 'sometimes', 'in:all,groups,contacts,numbers'],
            'groups' => 'array', 'groups.*' => 'integer',
            'contacts' => 'array', 'contacts.*' => 'integer',
            'numbers' => 'nullable|string|max:50000',
            'mapping' => 'array', 'mapping.*' => 'nullable|string|max:250',
            'test' => 'nullable|required_if:action,test,test_preview|string|max:32',
            'schedule' => 'nullable|required_if:action,schedule|date_format:Y-m-d\TH:i',
            'media' => 'nullable|file|max:15360|mimetypes:image/jpeg,image/png,video/mp4,application/pdf',
            'remove_media' => 'sometimes|boolean',
            'digest' => 'nullable|string',
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Isi judul broadcast sebelum mengirim.',
            'mode.required' => 'Pilih penerima terlebih dahulu.',
            'test.required_if' => 'Isi nomor WhatsApp untuk pengujian.',
            'schedule.required_if' => 'Tentukan tanggal dan waktu pengiriman WIB.',
            'media.mimetypes' => 'Gunakan gambar JPEG/PNG, video MP4, atau dokumen PDF.',
            'media.max' => 'Ukuran lampiran maksimal 15 MB.',
            'message.max' => 'Teks draft maksimal 4.096 karakter.',
        ];
    }
}

<?php

namespace App\Services\Broadcast;

use App\Models\Broadcast;
use App\Models\MessageAttachment;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CampaignMedia
{
    public function existing(?Broadcast $draft): ?MessageAttachment
    {
        return $draft ? MessageAttachment::whereBroadcastId($draft->id)->first() : null;
    }

    public function describe(?Broadcast $draft): ?array
    {
        $item = $this->existing($draft);

        return $item ? ['name' => $draft->config['media_name'] ?? basename($item->path), 'mime' => $item->mime, 'url' => "/broadcasts/{$draft->id}/media?v={$item->id}"] : null;
    }

    public function resolve(?Broadcast $draft, ?UploadedFile $upload, bool $remove): File|UploadedFile|null
    {
        if ($upload) {
            if (str_starts_with($upload->getMimeType(), 'image/') && $upload->getSize() > 5242880) {
                Composer::invalid('Gambar maksimal 5 MB.');
            }

            return $upload;
        }
        if ($remove || ! ($item = $this->existing($draft))) {
            return null;
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($item->path)) {
            Composer::invalid('Lampiran tidak tersedia. Unggah ulang atau hapus lampiran.');
        }

        return new File($disk->path($item->path));
    }

    public function save(Broadcast $b, File|UploadedFile|null $file): void
    {
        $old = $this->existing($b);
        if ($file && $old && ! ($file instanceof UploadedFile)) {
            return;
        }
        if ($file) {
            $path = Storage::disk('local')->putFile('campaigns', $file) ?: Composer::invalid('Upload gagal');
            MessageAttachment::create(['broadcast_id' => $b->id, 'path' => $path, 'mime' => $file->getMimeType()]);
        }
        if ($old) {
            $old->delete();
            DB::afterCommit(fn () => Storage::disk('local')->delete($old->path));
        }
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\LinkedDevice;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\LinkedGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RemovalController
{
    private function ids(Request $request, ?int $id): array
    {
        return $id !== null ? [$id] : $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'required|integer|min:1|distinct',
        ])['ids'];
    }

    private function audit(string $action, int $id): void
    {
        request()->attributes->set('item_audited', true);
        ActivityLog::create(['user_id' => auth()->id(), 'action' => "$action #$id"]);
    }

    public function broadcasts(Request $request, ?int $id = null)
    {
        $ids = $this->ids($request, $id);
        DB::transaction(function () use ($ids) {
            $items = Broadcast::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($items->count() === count($ids), 404);
            foreach ($items as $item) {
                Gate::authorize('manage', $item);
            }
            foreach ($items as $item) {
                if ($reason = $item->deletionBlock()) {
                    throw ValidationException::withMessages(['ids' => "#{$item->id} · $reason"]);
                }
                $item->delete();
                $this->audit('delete broadcast', $item->id);
            }
        });

        return response()->json(['message' => count($ids).' broadcast dihapus. Log tetap tersimpan.']);
    }

    public function archive(Request $request, ?int $id = null)
    {
        $ids = $this->ids($request, $id);
        DB::transaction(function () use ($ids) {
            // Lock campaigns before recipients, as in the sending worker.
            $parents = BroadcastRecipient::whereKey($ids)->pluck('broadcast_id');
            $campaigns = Broadcast::withTrashed()->whereKey($parents->unique()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $rows = BroadcastRecipient::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($rows->count() === count($ids), 404);
            foreach ($rows as $row) {
                $row->setRelation('broadcast', $campaigns->get($row->broadcast_id));
                if (! $row->canArchive()) {
                    throw ValidationException::withMessages(['ids' => "Log #{$row->id} masih aktif atau sudah diarsipkan."]);
                }
                $row->timestamps = false;
                $row->update(['archived_at' => now()]);
                $this->audit('archive delivery', $row->id);
            }
        });

        return response()->json(['message' => count($ids).' log diarsipkan.']);
    }

    public function linked(LinkedDevice $linked)
    {
        return $this->removeAccount($linked);
    }

    public function account(WhatsappAccount $account)
    {
        return $this->removeAccount($account);
    }

    private function removeAccount(LinkedDevice|WhatsappAccount $account)
    {
        return DB::transaction(function () use ($account) {
            $sender = $account->newQuery()->lockForUpdate()->findOrFail($account->id);
            $active = Broadcast::whereWhatsappAccountId($sender->id)
                ->where(fn ($q) => $q->whereNotIn('status', Broadcast::REMOVABLE)->orWhereHas('sending'))
                ->lockForUpdate()->first();
            if ($active) {
                throw ValidationException::withMessages(['account' => "Broadcast #{$active->id} masih aktif. Batalkan atau tunggu hingga selesai."]);
            }
            $message = 'Akun dihapus dari Sapa. Riwayat tetap tersimpan.';
            if ($sender instanceof LinkedDevice && $sender->session_id) {
                try {
                    $result = app(LinkedGateway::class)->state($sender, 'disconnect');
                } catch (HttpExceptionInterface $e) {
                    throw ValidationException::withMessages(['account' => 'Gateway belum mengonfirmasi penutupan sesi. Akun belum dihapus.']);
                }
                if (! $result['unlinked']) {
                    $message .= ' Periksa Perangkat Tertaut di ponsel untuk memastikan Sapa sudah dilepas.';
                }
            }
            $sender->update([
                'connected' => false, 'disconnected_at' => now(), 'connection_status' => 'disconnected',
                'sync_status' => 'disconnected', 'session_id' => null,
                'token' => '', 'secret' => '', 'verify' => '',
                // Release the unique identifier for a future, explicitly added account.
                'phone_id' => 'retired-'.$sender->id,
            ]);
            $sender->delete();
            $this->audit('delete whatsapp_account', $sender->id);

            return response()->json(['message' => $message]);
        });
    }
}

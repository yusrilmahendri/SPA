<?php

namespace App\Http\Controllers;

use App\Models\WhatsappAccount;
use App\Services\WhatsApp\ContactSync;
use App\Services\WhatsApp\EmbeddedSignup;
use App\Services\WhatsApp\MetaWhatsAppProvider;
use Illuminate\Http\Request;

class ConnectionController
{
    public function signup(Request $request, EmbeddedSignup $signup)
    {
        $a = $signup->connect($request->validate(['code' => 'required|string|max:4096', 'waba_id' => 'required|string|regex:/^\d{1,40}$/', 'phone_number_id' => 'nullable|string|regex:/^\d{1,40}$/']));
        if (! $a->sync_requested_at && $a->sync_status === 'idle') {
            ContactSync::start($a);
        }
        try {
            app(MetaWhatsAppProvider::class)->sync($a);
        } catch (\Throwable) {
            return back()->withErrors(['templates' => 'Nomor terverifikasi. Sinkronkan ulang template di Akun WhatsApp.']);
        }

        return redirect('/contacts?sender='.$a->id);
    }

    public function sync(WhatsappAccount $account)
    {
        ContactSync::start($account);

        return back();
    }

    public function disconnect(WhatsappAccount $account)
    {
        ContactSync::disconnect($account);

        return back();
    }
}

<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\LinkedDevice;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Tenancy\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

class LinkedDeviceTest extends TestCase
{
    private User $owner;

    private LinkedDevice $device;

    private string $secret;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->secret = Str::random(48);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'sapa.gateway_token' => $this->secret,
            'sapa.gateway_url' => 'http://127.0.0.1:3001', 'sapa.provider' => 'meta', 'sapa.password' => 'test-only']);
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        $this->seed();
        $this->owner = User::first();
        $this->actingAs($this->owner);
        $this->postJson('/linked-devices', ['name' => 'Toko 1'])->assertOk()->assertJsonMissingPath('account.session_id');
        $this->device = LinkedDevice::sole();
        $this->base = '/linked-devices/'.$this->device->id;
    }

    public function test_owner_only_linking_and_no_mock_or_linked_sender(): void
    {
        $this->assertTrue(Str::isUuid($this->device->session_id));
        $this->assertSame(0, WhatsappAccount::count());
        $this->get('/accounts')->assertDontSee($this->secret)->assertDontSee($this->device->session_id)
            ->assertInertia(fn ($p) => $p->has('devices', 1)->has('accounts', 0));
        $u = User::factory()->create();
        \DB::table('workspace_users')->updateOrInsert(['workspace_id' => Tenant::id(), 'user_id' => $u->id], ['role' => 'admin']);
        $this->actingAs($u)->getJson("$this->base/qr")->assertNotFound();
        $this->postJson("$this->base/disconnect")->assertNotFound();
        $this->get('/accounts')->assertInertia(fn ($p) => $p->has('devices', 0));
        \DB::table('workspace_users')->updateOrInsert(['workspace_id' => Tenant::id(), 'user_id' => $u->id], ['role' => 'operator']);
        $this->postJson('/linked-devices', ['name' => 'No'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_status_transitions_and_retirement(): void
    {
        Http::fakeSequence()->push(['status' => 'initializing'])->push(['status' => 'waiting_qr'])->push(['status' => 'authenticated'])
            ->push(['status' => 'connected', 'phone' => '+6281234567890'])->push(['status' => 'disconnected', 'unlinked' => true]);
        $id = $this->device->session_id;
        $this->postJson("$this->base/connect")->assertOk();
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer '.$this->secret) && $r->hasHeader('X-Sapa-Owner', (string) $this->owner->id) && $r['id'] === $id);
        $this->getJson("$this->base/qr")->assertJsonPath('account.connection_status', 'waiting_qr')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson("$this->base/status")->assertJsonPath('account.connection_status', 'authenticated');
        $this->assertFalse($this->device->refresh()->connected);
        $this->getJson("$this->base/status")->assertJsonPath('account.phone', '+6281234567890');
        $this->assertNotNull($this->device->refresh()->connected_at);
        $this->assertTrue($this->device->connected);
        $this->postJson("$this->base/disconnect")->assertOk();
        $this->assertNotSame($id, $this->device->refresh()->session_id);
        $this->assertFalse($this->device->connected);
        $this->assertNotNull($this->device->disconnected_at);
    }

    public function test_excel_export_keeps_phone_and_name_as_text(): void
    {
        Contact::factory()->create(['phone' => '+6281234567890', 'name' => '=1+1']);
        $data = $this->get('/contacts?download=xlsx')->assertOk()->assertDownload('contacts.xlsx')->streamedContent();
        $file = tempnam(sys_get_temp_dir(), 'sapa-export-');
        file_put_contents($file, $data);
        $reader = new Reader;
        try {
            $reader->open($file);
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = iterator_to_array($sheet->getRowIterator(), false);
                $this->assertSame(['=1+1', '+6281234567890'], array_slice($rows[1]->toArray(), 0, 2));
            }
        } finally {
            $reader->close();
            unlink($file);
        }
    }

    public function test_preview_is_explicit_and_only_selected_contacts_saved_without_consent(): void
    {
        $this->postJson("$this->base/contacts/preview")->assertUnprocessable();
        Http::assertNothingSent();
        $existing = Contact::factory()->create(['phone' => '+6281234567890', 'name' => 'Manual']);
        Http::fake(['*/contacts' => Http::response(['contacts' => [
            ['name' => 'A', 'phone' => '081234567891'], ['name' => 'B', 'phone' => '+6281234567891'],
            ['name' => 'Other', 'phone' => '+6281234567890'], ['name' => 'Ignored', 'phone' => '+6281234567892'],
        ]]), '*/status' => Http::response(['status' => 'connected'])]);
        $list = $this->postJson("$this->base/contacts/preview", ['approved' => true])->assertOk()
            ->assertJsonCount(3, 'contacts')->assertJsonPath('contacts.1.permitted', true)->json('contacts');
        $this->assertDatabaseCount('contacts', 1);
        $this->postJson("$this->base/contacts/save", ['selections' => ['malformed']])->assertUnprocessable();
        $selection = [$list[0]['selection'], $list[1]['selection']];
        foreach ([1, 2] as $round) {
            $ids = $this->postJson("$this->base/contacts/save", ['selections' => $selection])->assertOk()->json('ids');
        }
        $this->assertDatabaseCount('contacts', 2);
        $this->assertSame('Manual', $existing->fresh()->name);
        $this->assertTrue($existing->fresh()->consent);
        $this->assertDatabaseHas('contacts', ['phone' => '+6281234567891', 'origin' => 'linked', 'consent' => false]);
        $this->post('/contacts/compose', compact('ids'))->assertRedirect('/compose/'.Broadcast::sole()->id);
        $this->assertNull(Broadcast::sole()->whatsapp_account_id);
        $this->travel(11)->minutes();
        $this->postJson("$this->base/contacts/save", ['selections' => $selection])->assertUnprocessable();
    }
}

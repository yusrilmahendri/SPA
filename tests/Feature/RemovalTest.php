<?php

namespace Tests\Feature;

use App\Jobs\ProcessBroadcastJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\ActivityLog;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Contact;
use App\Models\LinkedDevice;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Services\Broadcast\Progress;
use App\Tenancy\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class RemovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'sapa.provider' => 'meta', 'sapa.password' => 'test-only', 'sapa.gateway_token' => Str::random(48), 'sapa.gateway_url' => 'http://127.0.0.1:3001']);
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        $this->seed();
        $this->actingAs(User::first());
        app(Tenant::class)->select(User::first());
        Queue::fake();
    }

    private function campaign(string $status, ?int $account = null): Broadcast
    {
        return Broadcast::create(['title' => 'Tes '.$status, 'user_id' => auth()->id(), 'config' => [], 'status' => $status, 'whatsapp_account_id' => $account, 'scheduled_at' => now()->subDay()]);
    }

    private function recipient(Broadcast $b, string $status = 'sent'): BroadcastRecipient
    {
        $c = Contact::factory()->create();
        $row = $b->recipients()->create(['name' => $c->name, 'phone' => $c->phone, 'contact_id' => $c->id, 'status' => 'pending', 'payload' => [], 'attempts' => 1, 'retryable' => false]);
        Progress::record($row, ['status' => $status, 'external_id' => in_array($status, ['processing', 'pending']) ? null : 'id-'.$row->id, 'provider_response' => ['ack' => 1]]);

        return $row;
    }

    private function device(bool $connected = true): LinkedDevice
    {
        $this->postJson('/linked-devices', ['name' => 'QR'])->assertOk();
        $a = LinkedDevice::latest('id')->first();
        if ($connected) {
            $a->update(['connected' => true, 'connection_status' => 'connected', 'phone' => '+6281234567890']);
        }

        return $a;
    }

    public function test_draft_and_completed_disappear_from_both_lists_and_keep_delivery_audit(): void
    {
        $draft = $this->campaign('draft');
        $done = $this->campaign('completed');
        $row = $this->recipient($done);
        $this->get('/broadcasts?q=Tes')->assertInertia(fn ($p) => $p->has('items.data', 2)->where('items.data.0.delete_block', null));
        $this->get('/history')->assertInertia(fn ($p) => $p->has('items.data', 1));
        foreach ([$draft, $done] as $b) {
            $this->deleteJson("/broadcasts/$b->id")->assertOk();
            $this->assertSoftDeleted($b);
            $this->get("/compose/$b->id")->assertNotFound();
            $this->postJson("/broadcasts/$b->id/retry")->assertNotFound();
            $this->assertDatabaseHas('activity_logs', ['user_id' => auth()->id(), 'action' => "delete broadcast #$b->id"]);
        }
        foreach (['/broadcasts', '/history'] as $path) {
            $this->get($path)->assertInertia(fn ($p) => $p->has('items.data', 0));
        }
        $this->get("/logs/$done->id")->assertInertia(fn ($p) => $p->where('items.data.0.external_id', $row->external_id)->has('items.data.0.logs', 1));
        $this->assertTrue($row->fresh()->broadcast->trashed());
        Progress::record($row, ['status' => 'read', 'provider_response' => ['ack' => 3]]);
        Progress::finish($done->id);
        $this->assertEquals([1, 3], $row->logs()->orderBy('id')->get()->map(fn ($l) => $l->provider_response['ack'])->all());
    }

    public function test_bulk_is_atomic_and_blocks_active_campaigns_and_in_flight_work(): void
    {
        $draft = $this->campaign('draft');
        foreach (['scheduled', 'queued', 'processing', 'paused'] as $state) {
            $active = $this->campaign($state);
            $this->deleteJson("/broadcasts/$active->id")->assertUnprocessable();
            $this->deleteJson('/broadcasts', ['ids' => [$draft->id, $active->id]])->assertUnprocessable();
            $this->assertNotSoftDeleted($draft);
        }
        $this->assertSame(0, ActivityLog::count());
        $cancelled = $this->campaign('cancelled');
        $row = $this->recipient($cancelled, 'processing');
        $this->deleteJson("/broadcasts/$cancelled->id")->assertUnprocessable();
        $row->update(['status' => 'sent']);
        $ids = [$draft->id, $cancelled->id, $this->campaign('completed_with_errors')->id, $this->campaign('failed')->id];
        $this->deleteJson('/broadcasts', ['ids' => $ids])->assertOk();
        $this->assertSame(4, Broadcast::onlyTrashed()->count());
        $this->assertSame(4, ActivityLog::count());
        $this->deleteJson('/broadcasts', ['ids' => []])->assertUnprocessable();
    }

    public function test_queue_and_scheduler_ignore_deleted_and_cancelled_campaigns(): void
    {
        $scheduled = $this->campaign('scheduled');
        $this->post("/broadcasts/$scheduled->id/cancel")->assertSessionHasNoErrors();
        foreach (['scheduled', 'queued', 'processing', 'cancelled'] as $status) {
            $b = $this->campaign($status);
            $row = $this->recipient($b, 'pending');
            if ($status !== 'cancelled') {
                $b->delete();
            }
            (new ProcessBroadcastJob($b->id))->handle();
            app()->call([new SendWhatsAppMessageJob($row->id), 'handle']);
            $this->assertSame('pending', $row->fresh()->status);
        }
        $this->artisan('broadcasts:dispatch')->assertSuccessful();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_log_archive_preserves_evidence_filters_csv_and_blocks_active_rows(): void
    {
        $done = $this->campaign('completed');
        $row = $this->recipient($done);
        $other = $this->recipient($done, 'read');
        $busy = $this->recipient($this->campaign('processing'));
        $waiting = $this->recipient($this->campaign('cancelled'), 'pending');
        foreach ([$busy, $waiting] as $blocked) {
            $this->deleteJson('/logs', ['ids' => [$row->id, $blocked->id]])->assertUnprocessable();
            $this->assertNull($row->fresh()->archived_at);
        }
        $this->deleteJson("/logs/$row->id")->assertOk();
        $this->assertNotNull($row->fresh()->archived_at);
        $this->assertSame($row->external_id, $row->logs()->sole()->external_id);
        $this->get("/logs/$done->id")->assertInertia(fn ($p) => $p->has('items.data', 1)->where('items.data.0.id', $other->id));
        $this->get('/logs?archived=1&status=sent')->assertInertia(fn ($p) => $p->has('items.data', 1)->where('items.data.0.id', $row->id));
        $csv = $this->get('/logs?archived=1&status=sent&download=1')->assertOk()->streamedContent();
        $this->assertStringContainsString($row->external_id, $csv);
        $this->assertStringNotContainsString($busy->external_id, $csv);
        $this->deleteJson('/logs', ['ids' => [$other->id, $this->recipient($done)->id]])->assertOk();
        $this->assertSame(3, ActivityLog::where('action', 'like', 'archive delivery%')->count());
        $this->assertDatabaseCount('message_logs', 5);
    }

    public function test_permissions_and_owner_isolation(): void
    {
        $device = $this->device();
        $foreign = $this->campaign('completed');
        $operator = User::factory()->create();
        \DB::table('workspace_users')->updateOrInsert(['workspace_id' => Tenant::id(), 'user_id' => $operator->id], ['role' => 'operator']);
        $this->actingAs($operator);
        $own = $this->campaign('completed');
        $row = $this->recipient($own);
        $this->deleteJson('/broadcasts', ['ids' => [$own->id, $foreign->id]])->assertForbidden();
        $this->assertNotSoftDeleted($own);
        $this->deleteJson("/logs/$row->id")->assertForbidden();
        $this->deleteJson('/logs', ['ids' => [$row->id]])->assertForbidden();
        $this->get('/logs?archived=1')->assertForbidden();
        $this->deleteJson("/linked-devices/$device->id")->assertNotFound();
        $owner = $device->owner_id;
        $device->update(['owner_id' => $operator->id]);
        $this->deleteJson("/linked-devices/$device->id")->assertForbidden();
        $device->update(['owner_id' => $owner]);
        $this->deleteJson("/broadcasts/$own->id")->assertOk();
        \DB::table('workspace_users')->updateOrInsert(['workspace_id' => Tenant::id(), 'user_id' => $operator->id], ['role' => 'admin']);
        $this->deleteJson("/linked-devices/$device->id")->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_connected_device_removal_retires_session_and_preserves_foreign_keys(): void
    {
        $device = $this->device();
        $b = $this->campaign('completed', $device->id);
        $row = $this->recipient($b);
        Http::fake(['*' => Http::response(['status' => 'disconnected', 'unlinked' => true])]);
        $this->deleteJson("/linked-devices/$device->id")->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req->method() === 'DELETE' && str_ends_with($req->url(), '/sessions/'.$device->session_id) && $req->hasHeader('X-Sapa-Owner', (string) $device->owner_id));
        $this->assertSoftDeleted($device);
        $retired = $b->fresh()->whatsappAccount;
        $this->assertTrue($retired->trashed());
        $this->assertNull($retired->session_id);
        $this->assertFalse($retired->connected);
        $this->assertSame($row->external_id, $row->logs()->sole()->external_id);
        $this->postJson("/linked-devices/$device->id/reconnect")->assertNotFound();
        $this->get('/accounts')->assertInertia(fn ($p) => $p->has('devices', 0));
        $this->get("/logs/$b->id")->assertInertia(fn ($p) => $p->where('campaign.whatsapp_account.name', 'QR'));
        $this->assertDatabaseHas('activity_logs', ['action' => "delete whatsapp_account #$device->id"]);
    }

    public function test_disconnected_device_cleanup_is_idempotent_and_gateway_failure_is_safe(): void
    {
        $device = $this->device(false);
        Http::fakeSequence()->pushStatus(503)->pushStatus(404);
        $this->deleteJson("/linked-devices/$device->id")->assertUnprocessable();
        $this->assertNotSoftDeleted($device);
        $this->assertSame($device->session_id, $device->fresh()->session_id);
        $this->deleteJson("/linked-devices/$device->id")->assertOk();
        $this->assertSoftDeleted($device);
        $this->deleteJson("/linked-devices/$device->id")->assertNotFound();
        Http::assertSentCount(2);
    }

    public function test_active_account_is_blocked_before_any_gateway_request(): void
    {
        $device = $this->device();
        $b = $this->campaign('scheduled', $device->id);
        foreach (['scheduled', 'processing', 'queued', 'paused'] as $status) {
            $b->update(compact('status'));
            $this->deleteJson("/linked-devices/$device->id")->assertUnprocessable();
        }
        $b->update(['status' => 'cancelled']);
        $this->recipient($b, 'processing');
        $this->deleteJson("/linked-devices/$device->id")->assertUnprocessable();
        $this->assertNotSoftDeleted($device);
        Http::assertNothingSent();
    }

    public function test_meta_credentials_are_cleared_locally_only(): void
    {
        $a = WhatsappAccount::create(['phone_id' => '123', 'name' => 'Cloud', 'phone' => '+6281234567891', 'waba' => '88', 'version' => 'v23.0', 'mps' => 5, 'connected' => true, 'secret' => 'secret', 'verify' => 'verify', 'token' => 'token']);
        $b = $this->campaign('failed', $a->id);
        $this->deleteJson("/accounts/$a->id")->assertOk();
        $this->assertSoftDeleted($a);
        $retired = $b->fresh()->whatsappAccount;
        foreach (['token', 'secret', 'verify'] as $field) {
            $this->assertSame('', $retired->$field);
        }
        $this->postJson("/broadcasts/$b->id/retry")->assertUnprocessable();
        $this->assertSame(0, WhatsappAccount::count());
        Http::assertNothingSent();
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\ProcessBroadcastJob;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Tenancy\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CoexistenceTest extends TestCase
{
    private WhatsappAccount $sender;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'sapa.provider' => 'mock', 'sapa.password' => 'test-only']);
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        $this->seed();
        $this->actingAs(User::first());
        $this->sender = WhatsappAccount::firstOrFail();
    }

    public function test_simulation_is_explicit_and_idempotent(): void
    {
        $this->get('/accounts')->assertInertia(fn ($page) => $page->where('provider', 'mock')->where('signup.ready', false));
        foreach ([1, 2] as $round) {
            $this->post('/accounts/'.$this->sender->id.'/contacts')->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('contacts', 3);
        $this->assertSame(0, Contact::whereConsent(true)->count());
        $this->assertSame('simulated', $this->sender->refresh()->sync_status);
        $this->get('/contacts?synced=1')->assertInertia(fn ($page) => $page->where('contacts.total', 3)->where('contacts.data.0.origin', 'mock'));
        Http::assertNothingSent();
    }

    private function setupMeta(bool $eligible = true): void
    {
        config(['sapa.provider' => 'meta', 'meta.app_id' => '123', 'meta.config_id' => '456', 'meta.secret' => 'app-signature-secret', 'meta.verify' => 'example-verify']);
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'private-business-token']),
            '*/88/phone_numbers*' => Http::response(['data' => [['id' => '99', 'display_phone_number' => '+6281234567890', 'is_on_biz_app' => $eligible, 'platform_type' => 'CLOUD_API']]]),
            '*/88/subscribed_apps' => Http::response(['success' => true]),
            '*/99/smb_app_data' => Http::response(['request_id' => 'req-1']),
            '*/88/message_templates*' => Http::response(['data' => []]),
        ]);
        $response = $this->post('/accounts/signup', ['waba_id' => '88', 'code' => 'temporary-code']);
        if (! $eligible) {
            $response->assertSessionHasErrors('meta');

            return;
        }
        $this->sender = WhatsappAccount::wherePhoneId('99')->sole();
        $response->assertRedirect('/contacts?sender='.$this->sender->id);
    }

    public function test_embedded_signup_requires_verified_coexistence(): void
    {
        $this->setupMeta(false);
        $this->assertSame(0, WhatsappAccount::count());
        Http::assertSentCount(2);
    }

    public function test_signup_requests_contacts_once_and_disconnect_removes_local_access(): void
    {
        $this->setupMeta();
        $this->assertSame('waiting', $this->sender->sync_status);
        $this->assertSame('req-1', $this->sender->sync_request_id);
        $this->assertTrue($this->sender->connected);
        $this->assertNotSame('private-business-token', $this->sender->getRawOriginal('token'));
        $this->get('/accounts')->assertDontSee('private-business-token')->assertDontSee('app-signature-secret');
        $this->post('/accounts/'.$this->sender->id.'/contacts')->assertSessionHasErrors('sync');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/99/smb_app_data') && $r['sync_type'] === 'smb_app_state_sync' && $r->hasHeader('Authorization', 'Bearer private-business-token'));
        Http::assertSentCount(5);
        $this->post('/accounts/'.$this->sender->id.'/disconnect')->assertRedirect();
        $this->assertFalse($this->sender->refresh()->connected);
        $this->assertSame('', $this->sender->token);
    }

    private function webhook(array $value, bool $valid = true, string $field = 'smb_app_state_sync')
    {
        $payload = ['entry' => [['id' => '88', 'changes' => [['field' => $field, 'value' => $value + ['metadata' => ['phone_number_id' => '99']]]]]]];

        return $this->postJson('/hooks/meta', $payload, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), $valid ? 'app-signature-secret' : 'wrong')]);
    }

    private function change(string $action, int $time, string $name = 'Dian'): array
    {
        return ['type' => 'contact', 'contact' => ['phone_number' => '6281234567891', 'full_name' => $name], 'action' => $action, 'metadata' => ['timestamp' => (string) $time]];
    }

    public function test_signed_sync_normalizes_updates_removes_and_ignores_stale_data(): void
    {
        $this->setupMeta();
        $this->get('/hooks/meta?hub.mode=subscribe&hub.challenge=hello&hub.verify_token=example-verify')->assertSee('hello');
        $data = ['state_sync' => [$this->change('add', 100)]];
        $this->webhook($data, false)->assertForbidden();
        $this->webhook(['metadata' => ['phone_number_id' => '999']] + $data)->assertOk();
        $this->assertDatabaseCount('contacts', 0);
        $this->webhook($data)->assertOk();
        $this->webhook($data)->assertOk();
        $this->assertDatabaseCount('webhook_events', 1);
        $c = Contact::sole();
        $this->assertSame('+6281234567891', $c->phone);
        $this->assertFalse($c->consent);
        $this->assertNull($c->source);
        $this->assertSame('whatsapp', $c->origin);
        $this->assertNotNull($c->synced_at);
        $this->webhook(['state_sync' => [$this->change('add', 101, 'Dian Edit')]])->assertOk();
        $this->assertSame('Dian Edit', $c->refresh()->name);
        $this->webhook(['state_sync' => [$this->change('remove', 104)]])->assertOk();
        $this->webhook(['state_sync' => [$this->change('add', 103, 'Old')]])->assertOk();
        $this->assertNotNull($c->refresh()->removed_at);
        $this->get('/contacts')->assertInertia(fn ($page) => $page->where('contacts.total', 0));
        $this->webhook(['state_sync' => [$this->change('add', 105)]])->assertOk();
        $this->assertNull($c->refresh()->removed_at);
        $this->assertFalse($c->consent);
        $this->assertDatabaseCount('contacts', 1);
        $this->webhook(['event' => 'PARTNER_REMOVED', 'waba_info' => ['waba_id' => '88']], true, 'account_update')->assertOk();
        $this->assertFalse($this->sender->refresh()->connected);
    }

    public function test_manual_contact_unsubscribe_and_missing_numbers_are_preserved(): void
    {
        $this->setupMeta();
        $c = Contact::factory()->create(['phone' => '+6281234567891', 'name' => 'Lokal', 'status' => 'unsubscribe', 'consent' => false]);
        $this->webhook(['state_sync' => [$this->change('add', 100), ['type' => 'contact', 'action' => 'add', 'contact' => ['user_id' => 'abc'], 'metadata' => ['timestamp' => '100']]]])->assertOk();
        $this->assertNotNull($this->sender->refresh()->sync_error);
        $this->webhook(['state_sync' => [$this->change('remove', 101)]])->assertOk();
        $this->assertSame('unsubscribe', $c->refresh()->status);
        $this->assertSame('Lokal', $c->name);
        $this->assertNull($c->removed_at);
        $this->assertDatabaseCount('contacts', 1);
    }

    public function test_multiple_selection_to_draft_and_queue_excludes_unconsented_and_unsubscribed(): void
    {
        $this->post('/accounts/'.$this->sender->id.'/contacts')->assertSessionHasNoErrors();
        $ids = $this->getJson('/contacts?selection=1&q=Demo')->assertJsonCount(3)->json();
        Contact::whereKey($ids[0])->update(['consent' => true, 'source' => 'Form', 'consent_at' => now()]);
        Contact::whereKey($ids[1])->update(['status' => 'unsubscribe']);
        $this->post('/contacts/compose', ['ids' => []])->assertSessionHasErrors('ids');
        $response = $this->post('/contacts/compose', ['ids' => [...$ids, $ids[0]], 'sender' => $this->sender->id]);
        $b = Broadcast::sole();
        $response->assertRedirect('/compose/'.$b->id);
        $this->assertEqualsCanonicalizing($ids, $b->config['contacts']);
        $this->get('/compose/'.$b->id)->assertInertia(fn ($page) => $page->where('draft.config.mode', 'contacts')->has('draft.config.contacts', 3));
        $d = $b->config + ['id' => $b->id, 'title' => 'Uji', 'whatsapp_account_id' => $this->sender->id, 'message_template_id' => MessageTemplate::whereName('sapa_text')->first()->id, 'mapping' => ['body.0.1' => 'name']];
        $preview = $this->postJson('/broadcasts', ['action' => 'preview'] + $d)->assertOk()->assertJsonPath('count', 1)->assertJsonCount(2, 'excluded');
        Queue::fake();
        $this->postJson('/broadcasts', ['action' => 'send', 'confirmation' => $preview->json('confirmation'), 'digest' => $preview->json('digest')] + $d)->assertOk();
        $this->assertSame($ids[0], $b->recipients()->sole()->contact_id);
        Queue::assertPushed(ProcessBroadcastJob::class);
        Http::assertNothingSent();
    }

    public function test_connection_management_is_admin_only(): void
    {
        $u = User::factory()->create();
        \DB::table('workspace_users')->updateOrInsert(['workspace_id' => Tenant::id(), 'user_id' => $u->id], ['role' => 'operator']);
        $this->actingAs($u);
        foreach (['signup', $this->sender->id.'/contacts', $this->sender->id.'/disconnect'] as $path) {
            $this->post('/accounts/'.$path)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_database_worker_handles_sync_and_simulated_webhook(): void
    {
        config(['queue.default' => 'database']);
        $this->post('/accounts/'.$this->sender->id.'/contacts')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame('queued', $this->sender->refresh()->sync_status);
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('contacts', 3);
        $this->assertSame('simulated', $this->sender->refresh()->sync_status);
        config(['sapa.provider' => 'meta']);
        $this->getJson('/contacts?selection=1')->assertExactJson([]);
        $this->assertSame('Hanya simulasi', Contact::first()->reason());
        Http::assertNothingSent();
    }

    public function test_sync_error_and_expired_window_do_not_initiate_a_second_request(): void
    {
        $this->setupMeta();
        $this->webhook(['errors' => [['code' => 2593108, 'message' => 'sensitive']]])->assertOk();
        $this->assertSame('failed', $this->sender->refresh()->sync_status);
        $this->assertStringNotContainsString('sensitive', $this->sender->sync_error);
        $this->sender->update(['sync_requested_at' => null, 'onboarded_at' => now()->subHours(25)]);
        $this->post('/accounts/'.$this->sender->id.'/contacts')->assertSessionHasErrors('sync');
        Http::assertSentCount(5);
    }

    public function test_select_all_spans_filtered_pages_and_accepts_local_search(): void
    {
        Contact::factory()->count(25)->create(['name' => 'Batch']);
        Contact::factory()->create(['phone' => '+6281234567890', 'name' => 'Only']);
        $this->getJson('/contacts?selection=1&q=Batch')->assertJsonCount(25);
        $this->getJson('/contacts?selection=1&q=0812-3456-7890')->assertJsonCount(1);
    }
}

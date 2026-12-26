<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppProviderInterface;
use App\Jobs\ProcessBroadcastJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\LinkedDevice;
use App\Models\MessageTemplate;
use App\Models\Suppression;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\MockWhatsAppProvider;
use App\Tenancy\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ComposerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'sapa.provider' => 'meta', 'sapa.password' => 'test-only', 'sapa.gateway_token' => Str::random(48)]);
        $this->artisan('migrate', ['--database' => 'sqlite'])->assertSuccessful();
        $this->seed();
        $this->actingAs(User::first());
        app(Tenant::class)->select(User::first());
        Storage::fake('local');
        Queue::fake();
    }

    private function cloud(): WhatsappAccount
    {
        $a = WhatsappAccount::create(['phone_id' => '123', 'name' => 'Cloud', 'phone' => '+6281234567890', 'waba' => '88', 'version' => 'v23.0', 'mps' => 5, 'connected' => true, 'secret' => 'secret', 'verify' => 'verify', 'token' => 'token']);
        app(MockWhatsAppProvider::class)->sync($a);

        return $a;
    }

    public function test_text_draft_and_group_preview_without_account_or_template(): void
    {
        $text = ['message' => 'Hai {{nama}}!'];
        $this->postJson('/broadcasts', ['action' => 'draft'] + $text)->assertOk();
        $b = Broadcast::sole();
        $this->assertNull($b->whatsapp_account_id);
        $this->assertNull($b->message_template_id);
        $this->assertSame($text['message'], $b->config['message']);
        $c = Contact::factory()->create(['name' => 'Ayu']);
        $blocked = Contact::factory()->create(['consent' => false]);
        foreach (['A', 'B'] as $name) {
            $group = ContactGroup::create(compact('name'));
            $group->contacts()->attach([$c->id, $blocked->id]);
            $groups[] = $group->id;
        }
        $this->postJson('/broadcasts', ['action' => 'preview', 'mode' => 'groups', 'groups' => $groups] + $text)
            ->assertOk()->assertJsonPath('count', 1)->assertJsonCount(1, 'excluded')->assertJsonPath('samples.0.lines.0', 'Hai Ayu!')->assertJsonPath('confirmation', null);
        Queue::assertNothingPushed();
    }

    public function test_linked_status_and_production_restrictions(): void
    {
        $this->postJson('/linked-devices', ['name' => 'Toko'])->assertOk();
        $device = LinkedDevice::sole();
        $cloud = $this->cloud();
        $this->get('/compose')->assertInertia(fn ($p) => $p->has('accounts', 2)->where('accounts.0.provider', 'meta')->where('accounts.1.provider', 'linked')->where('accounts.1.campaigns', true));
        Http::fake(['*' => Http::response(['status' => 'connected', 'phone' => '+6281123456789'])]);
        $this->getJson("/compose/senders/$device->id")->assertOk()->assertJson(['status' => 'connected', 'phone' => '+6281123456789']);
        $data = ['title' => 'Info', 'mode' => 'all', 'message' => 'Halo', 'whatsapp_account_id' => $device->id];
        foreach (['draft', 'preview'] as $action) {
            $this->postJson('/broadcasts', compact('action') + $data)->assertOk();
        }
        foreach (['send', 'test', 'schedule'] as $action) {
            $this->postJson('/broadcasts', compact('action') + ['message' => '', 'schedule' => '2039-01-01T10:00', 'test' => '081234567890'] + $data)->assertJsonValidationErrors('campaign')->assertSee('Linked Devices');
        }
        $this->postJson('/broadcasts', ['action' => 'send', 'whatsapp_account_id' => $cloud->id] + $data)->assertJsonValidationErrors('campaign')->assertSee('disetujui Meta');
        $template = MessageTemplate::first();
        $template->update(['status' => 'REJECTED']);
        $this->postJson('/broadcasts', ['action' => 'send', 'whatsapp_account_id' => $cloud->id, 'message_template_id' => $template->id] + $data)->assertJsonValidationErrors('campaign')->assertSee('belum disetujui');
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    public function test_linked_single_permission_delivery_and_acknowledgements(): void
    {
        config(['sapa.tests' => []]);
        $this->postJson('/linked-devices', ['name' => 'QR'])->assertOk();
        $device = LinkedDevice::sole();
        $c = Contact::factory()->create(['name' => 'Ayu', 'phone' => '+6281234567890', 'consent' => false, 'origin' => 'linked']);
        $message = ['whatsapp_account_id' => $device->id, 'mode' => 'contacts', 'contacts' => [$c->id], 'title' => 'Uji', 'message' => 'Halo {{nama}}', 'test' => $c->phone];
        Http::fake([
            '*/status' => Http::response(['status' => 'connected', 'phone' => '+6281234567891']),
            '*/messages' => fn ($req) => Http::response(['key' => $req['key'], 'id' => 'true_real', 'acks' => [0]]),
            '*/receipts' => fn ($req) => Http::response(['receipts' => [['key' => $req['keys'][0], 'id' => 'true_real', 'acks' => [1, 2, 1, 3]]]]),
        ]);
        $this->postJson('/broadcasts', ['action' => 'test_preview'] + $message)->assertUnprocessable();
        $this->post('/contacts/'.$c->id.'/consent', ['phone' => $c->phone, 'scope' => 'test_once', 'source' => 'Form', 'consent_at' => now()->toISOString(), 'confirmed' => true])->assertSessionHasNoErrors();
        $this->get('/contacts')->assertInertia(fn ($p) => $p->where('eligible', 0)->where('contacts.data.0.test_once', true));
        $this->postJson('/broadcasts', ['action' => 'preview'] + $message)->assertJsonPath('count', 0);
        $preview = $this->postJson('/broadcasts', ['action' => 'test_preview'] + $message)->assertOk()->json();
        $send = ['action' => 'test', 'confirmation' => $preview['confirmation'], 'digest' => $preview['digest']] + $message;
        $this->postJson('/broadcasts', $send)->assertOk();
        $this->postJson('/broadcasts', $send)->assertUnprocessable();
        $b = Broadcast::sole();
        $row = $b->recipients()->sole();
        auth()->logout();
        (new ProcessBroadcastJob($b->id))->handle();
        $job = new SendWhatsAppMessageJob($row->id);
        $job->handle(app(WhatsAppProviderInterface::class));
        $job->handle(app(WhatsAppProviderInterface::class));
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame('true_real', $row->external_id);
        $this->artisan('whatsapp:receipts')->assertSuccessful();
        $this->assertSame(['processing', 'pending', 'sent', 'delivered', 'read'], $row->logs()->orderBy('id')->pluck('status')->all());
        $this->assertSame('completed', $b->refresh()->status);
        $this->assertCount(1, Http::recorded(fn ($req) => str_ends_with($req->url(), '/messages') && $req['text'] === 'Halo Ayu'));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'facebook'));
    }

    public function test_linked_campaign_rechecks_suppression(): void
    {
        $this->postJson('/linked-devices', ['name' => 'QR'])->assertOk();
        Http::fake(['*/status' => Http::response(['status' => 'connected', 'phone' => '+6281234567891'])]);
        $c = Contact::factory()->create();
        $data = ['whatsapp_account_id' => LinkedDevice::sole()->id, 'mode' => 'contacts', 'contacts' => [$c->id], 'message' => 'Uji', 'title' => 'Tes'];
        $this->getJson('/compose/senders/'.$data['whatsapp_account_id'])->assertOk();
        $p = $this->postJson('/broadcasts', ['action' => 'preview'] + $data)->assertOk()->json();
        $this->postJson('/broadcasts', ['action' => 'send', 'confirmation' => $p['confirmation'], 'digest' => $p['digest']] + $data)->assertOk();
        Suppression::create(['phone' => $c->phone]);
        $b = Broadcast::sole();
        (new ProcessBroadcastJob($b->id))->handle();
        (new SendWhatsAppMessageJob($b->recipients()->sole()->id))->handle(app(WhatsAppProviderInterface::class));
        $this->assertSame('skipped', $b->recipients()->sole()->status);
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/messages'));
    }

    public function test_batch_requires_explicit_evidence_and_rolls_back_if_any_number_is_blocked(): void
    {
        $contacts = Contact::factory()->count(2)->create(['consent' => false, 'source' => null, 'consent_at' => null]);
        $items = $contacts->map(fn ($c) => $c->only('id', 'phone'))->all();
        $data = ['scope' => 'broadcast', 'contacts' => $items, 'source' => 'Form acara', 'consent_at' => now()->subDay()->toISOString(), 'confirmed' => true];
        foreach ([
            ['confirmed' => false], ['source' => '  '], ['scope' => 'all'], ['contacts' => []],
            ['consent_at' => now()->addDay()->toISOString()], ['contacts' => [$items[0], $items[0]]],
            ['contacts' => [$items[0], ['phone' => '+6281234567890'] + $items[1]]],
        ] as $invalid) {
            $this->postJson('/compose/consents', $invalid + $data)->assertUnprocessable();
        }
        $last = $contacts->last();
        $last->update(['status' => 'unsubscribe']);
        $this->postJson('/compose/consents', $data)->assertJsonValidationErrors('consent');
        $last->update(['status' => 'active']);
        Suppression::create(['phone' => $last->phone]);
        $this->postJson('/compose/consents', $data)->assertJsonValidationErrors('consent');
        $this->assertDatabaseCount('contact_consents', 0);
        $this->assertFalse($contacts->first()->refresh()->consent);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_consent_from_composer_preserves_draft_and_queues_only_valid_linked_recipients(): void
    {
        config(['sapa.tests' => []]);
        $this->postJson('/linked-devices', ['name' => 'QR'])->assertOk();
        $device = LinkedDevice::sole();
        $contacts = Contact::factory()->count(3)->create(['consent' => false, 'source' => null, 'consent_at' => null]);
        $items = $contacts->map(fn ($c) => $c->only('id', 'phone'))->all();
        Http::fake([
            '*/status' => Http::response(['status' => 'connected', 'phone' => '+6281234567890']),
            '*/messages' => fn ($req) => Http::response(['key' => $req['key'], 'id' => 'qr-'.$req['phone'], 'acks' => $req['phone'] === $items[0]['phone'] ? [0, 1, 2] : [0, -1]]),
        ]);
        $this->getJson('/compose/senders/'.$device->id)->assertOk();
        $data = ['mode' => 'contacts', 'contacts' => $contacts->modelKeys(), 'whatsapp_account_id' => $device->id, 'title' => 'Acara', 'message' => 'Halo {{nama}}'];
        $data['id'] = $this->postJson('/broadcasts', ['action' => 'draft'] + $data)->assertOk()->json('id');
        $draft = Broadcast::sole();
        $before = $this->postJson('/broadcasts', ['action' => 'preview'] + $data)->assertJsonPath('count', 0)->json();
        $evidence = ['confirmed' => true, 'source' => 'Form acara', 'consent_at' => '2025-01-10T10:30:00+07:00'];
        $this->postJson('/compose/consents', ['contacts' => [$items[2]], 'scope' => 'test_once'] + $evidence)
            ->assertOk()->assertJsonPath('contacts.0.test_once', true)->assertJsonPath('contacts.0.test_allowed', true);
        $this->postJson('/broadcasts', ['action' => 'preview'] + $data)->assertJsonPath('count', 0);
        $this->postJson('/compose/consents', ['contacts' => array_slice($items, 0, 2), 'scope' => 'broadcast'] + $evidence)
            ->assertOk()->assertJsonCount(2, 'contacts')->assertJsonPath('contacts.0.reason', null)->assertJsonPath('contacts.1.reason', null);
        $this->assertSame($draft->config, $draft->fresh()->config);
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertFalse($contacts->last()->refresh()->consent);
        $this->assertDatabaseCount('contact_consents', 3);
        foreach ($contacts as $c) {
            $this->assertDatabaseHas('contact_consents', ['contact_id' => $c->id, 'source' => 'Form acara', 'consent_at' => '2025-01-10 03:30:00']);
        }
        $send = fn ($preview) => $this->postJson('/broadcasts', ['action' => 'send', 'digest' => $preview['digest'], 'confirmation' => $preview['confirmation']] + $data);
        $send($before)->assertUnprocessable();
        Queue::assertNothingPushed();
        $preview = $this->postJson('/broadcasts', ['action' => 'preview'] + $data)->assertJsonPath('count', 2)->assertJsonCount(1, 'excluded')->json();
        $send($preview)->assertOk();
        $send($preview)->assertUnprocessable();
        Queue::assertPushed(ProcessBroadcastJob::class, 1);
        auth()->logout();
        Queue::pushed(ProcessBroadcastJob::class)->sole()->handle();
        Queue::assertPushed(SendWhatsAppMessageJob::class, 2);
        foreach (Queue::pushed(SendWhatsAppMessageJob::class) as $job) {
            $job->handle(app(WhatsAppProviderInterface::class));
            $job->handle(app(WhatsAppProviderInterface::class));
            $this->travel(2)->seconds();
        }
        $rows = $draft->recipients()->orderBy('contact_id')->get();
        $this->assertSame(array_slice($contacts->modelKeys(), 0, 2), $rows->pluck('contact_id')->all());
        $this->assertSame(['delivered', 'failed'], $rows->pluck('status')->all());
        foreach ($rows as $row) {
            $this->assertSame('qr-'.$row->phone, $row->external_id);
            $this->assertSame(1, $row->attempts);
            $this->assertSame($row->status === 'failed' ? ['processing', 'pending', 'failed'] : ['processing', 'pending', 'sent', 'delivered'], $row->logs()->orderBy('id')->pluck('status')->all());
            $this->assertSame($row->external_id, $row->logs()->latest('id')->first()->external_id);
        }
        $this->assertSame('completed_with_errors', $draft->fresh()->status);
        $this->assertCount(2, Http::recorded(fn ($r) => str_ends_with($r->url(), '/messages')));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'facebook'));
    }

    public function test_multipart_draft_round_trip_and_removal(): void
    {
        $c = Contact::factory()->create();
        $file = UploadedFile::fake()->createWithContent('info.pdf', "%PDF-1.4\n%%EOF");
        $id = $this->post('/broadcasts', ['action' => 'draft', 'mode' => 'contacts', 'contacts' => [(string) $c->id, (string) $c->id], 'media' => $file])->assertOk()->json('id');
        $this->get("/compose/$id")->assertInertia(fn ($p) => $p->where('draft.config.contacts', [$c->id])->where('attachment.name', 'info.pdf'));
        $this->postJson('/broadcasts', ['id' => $id, 'action' => 'draft', 'remove_media' => true])->assertOk()->assertJsonPath('attachment', null);
        $this->get("/broadcasts/$id/media")->assertNotFound();
        $this->assertDatabaseCount('message_attachments', 0);
        $this->assertDatabaseCount('broadcasts', 1);
    }

    public function test_saved_attachment_reused_and_consent_rechecked_before_wib_schedule(): void
    {
        $file = UploadedFile::fake()->createWithContent('info.pdf', "%PDF-1.4\n%%EOF");
        $draft = $this->post('/broadcasts', ['action' => 'draft', 'media' => $file])->assertOk();
        $this->get($draft->json('attachment.url'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $a = $this->cloud();
        $contacts = Contact::factory()->count(2)->create();
        $data = ['id' => $draft->json('id'), 'title' => 'Promo', 'mode' => 'contacts', 'contacts' => $contacts->modelKeys(), 'whatsapp_account_id' => $a->id, 'message_template_id' => MessageTemplate::whereName('sapa_document')->first()->id, 'mapping' => ['body.0.1' => 'name']];
        $preview = $this->postJson('/broadcasts', ['action' => 'preview'] + $data)->assertOk()->assertJsonPath('count', 2);
        $send = ['action' => 'schedule', 'schedule' => '2039-01-01T09:00', 'confirmation' => $preview->json('confirmation'), 'digest' => $preview->json('digest')] + $data;
        $contacts->first()->update(['consent' => false]);
        $this->postJson('/broadcasts', $send)->assertJsonValidationErrors('campaign');
        $preview = $this->postJson('/broadcasts', ['action' => 'preview'] + $data)->assertOk()->assertJsonPath('count', 1);
        $this->postJson('/broadcasts', ['confirmation' => $preview->json('confirmation'), 'digest' => $preview->json('digest')] + $send)->assertOk();
        $b = Broadcast::sole();
        $this->assertSame('scheduled', $b->status);
        $this->assertSame('2039-01-01 02:00:00', $b->scheduled_at->utc()->toDateTimeString());
        $this->assertSame($contacts->last()->id, $b->recipients()->sole()->contact_id);
        $this->assertDatabaseCount('message_attachments', 1);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}

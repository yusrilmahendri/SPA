<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppProviderInterface;
use App\Jobs\ProcessBroadcastJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient as Recipient;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\MetaWhatsAppProvider;
use App\Tenancy\Quota;
use App\Tenancy\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\MemoryDatabase;
use Tests\TestCase;

class BroadcastTest extends TestCase
{
    use MemoryDatabase;

    private Contact $c;

    private WhatsappAccount $a;

    private array $data;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config(['sapa.password' => 'unit-test-secret', 'sapa.provider' => 'mock']);
        $this->seed();
        $this->actingAs(User::first());
        $this->c = Contact::factory()->create(['phone' => '+6281234567890']);
        $this->a = WhatsappAccount::first();
        $this->data = ['action' => 'preview', 'title' => 'Promo', 'whatsapp_account_id' => $this->a->id, 'message_template_id' => MessageTemplate::first()->id, 'mode' => 'all', 'mapping' => ['body.0.1' => 'name']];
    }

    private function campaign($action = 'send')
    {
        $preview = $this->postJson('/broadcasts', $this->data)->assertOk()->assertJsonPath('count', 1);
        $this->postJson('/broadcasts', ['action' => $action, 'confirmation' => $preview->json('confirmation'), 'digest' => $preview->json('digest'), 'schedule' => now('Asia/Jakarta')->addHour()->format('Y-m-d\TH:i')] + $this->data)->assertOk();

        return Broadcast::latest('id')->first();
    }

    public function test_pages_and_permissions()
    {
        foreach (['dashboard', 'contacts', 'groups', 'compose', 'accounts', 'templates', 'users', 'logs', 'settings', 'scheduled', 'history', 'analytics', 'broadcasts'] as $url) {
            $this->get('/'.$url)->assertOk();
        }
        $this->assertStringNotContainsString($this->a->secret, $this->get('/accounts')->getContent());
        $b = $this->campaign();
        $operator = User::factory()->create();
        \DB::table('workspace_users')->updateOrInsert(['workspace_id' => Tenant::id(), 'user_id' => $operator->id], ['role' => 'operator']);
        $this->actingAs($operator);
        $this->get('/accounts')->assertForbidden();
        $this->get('/logs/'.$b->id)->assertForbidden();
    }

    public function test_csv_and_duplicate()
    {
        $file = UploadedFile::fake()->createWithContent('list.csv', "name,phone,status,consent,source,consent_at\nAnn,081234567891,active,1,web,2020-01-01\n");
        $this->postJson('/contacts/import', compact('file'))->assertOk()->assertJsonPath('0.phone', '+6281234567891');
        $this->post('/contacts/import', ['file' => $file, 'commit' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('contacts', 2);
        $this->postJson('/contacts', ['phone' => '081234567890', 'name' => 'Other', 'status' => 'active', 'consent' => false])->assertJsonValidationErrors('phone');
    }

    public function test_mapping_groups_and_consent()
    {
        $ids = [];
        foreach (['A', 'B'] as $name) {
            $g = ContactGroup::create(compact('name'));
            $g->contacts()->attach($this->c);
            $ids[] = $g->id;
        }
        $this->postJson('/broadcasts', ['groups' => $ids, 'mode' => 'groups'] + $this->data)->assertJsonPath('count', 1)->assertJsonPath('samples.0.lines.1', 'Halo '.$this->c->name.', kami punya informasi terbaru untuk Anda.');
        $this->postJson('/broadcasts', ['mapping' => []] + $this->data)->assertUnprocessable();
        $this->c->update(['consent' => false]);
        $this->postJson('/broadcasts', $this->data)->assertJsonPath('count', 0);
    }

    public function test_schedule_pause_resume_cancel()
    {
        Queue::fake();
        $b = $this->campaign('schedule');
        $this->artisan('broadcasts:dispatch');
        Queue::assertNothingPushed();
        $this->travel(65)->minutes();
        $this->artisan('broadcasts:dispatch');
        $this->artisan('broadcasts:dispatch');
        Queue::assertPushed(ProcessBroadcastJob::class, 1);
        foreach (['pause' => 'paused', 'resume' => 'queued', 'cancel' => 'cancelled'] as $a => $s) {
            $this->post("/broadcasts/$b->id/$a")->assertSessionHasNoErrors();
            $this->assertSame($s, $b->refresh()->status);
        }
        $this->assertSame('cancelled', Recipient::first()->status);
    }

    public function test_queued_send_pauses_before_provider_if_quota_changes(): void
    {
        Queue::fake();
        $broadcast = $this->campaign();
        (new ProcessBroadcastJob($broadcast->id))->handle();
        \DB::table('plans')->whereName('Free')->update(['messages' => 0]);
        $provider = $this->mock(WhatsAppProviderInterface::class);
        $provider->shouldNotReceive('send');
        (new SendWhatsAppMessageJob(Recipient::sole()->id))->handle($provider);
        $this->assertSame('paused', $broadcast->refresh()->status);
        $this->assertSame(0, Recipient::sole()->attempts);
        $this->assertSame(0, Quota::used('messages'));
    }

    public function test_recheck_permission()
    {
        Queue::fake();
        $b = $this->campaign();
        $this->c->update(['consent' => false]);
        (new ProcessBroadcastJob($b->id))->handle();
        (new SendWhatsAppMessageJob(Recipient::first()->id))->handle(app(WhatsAppProviderInterface::class));
        $this->assertSame('skipped', Recipient::first()->status);
    }

    public function test_retry_only_known_rejection()
    {
        Queue::fake();
        $b = $this->campaign();
        (new ProcessBroadcastJob($b->id))->handle();
        $provider = $this->mock(WhatsAppProviderInterface::class);
        $provider->shouldReceive('send')->once()->andReturn(['status' => 'failed', 'retryable' => true, 'error' => 'Rate']);
        $j = new SendWhatsAppMessageJob(Recipient::first()->id);
        $j->handle($provider);
        $this->assertSame('pending', Recipient::first()->status);
        $provider->shouldReceive('send')->once()->andThrow(new \RuntimeException);
        $j->handle($provider);
        $j->handle($provider);
        $this->assertSame('unknown', Recipient::first()->status);
        $this->assertSame(1, Quota::used('messages'));
    }

    public function test_webhook_and_idempotency()
    {
        $b = $this->campaign();
        $m = Recipient::first();
        $this->assertSame('accepted', $m->status);
        (new SendWhatsAppMessageJob($m->id))->handle(app(WhatsAppProviderInterface::class));
        $this->assertSame(1, $m->refresh()->attempts);
        $url = '/hooks/'.$this->a->id;
        $this->get($url.'?hub.mode=subscribe&hub.challenge=xyz&hub.verify_token='.$this->a->verify)->assertSee('xyz');
        $this->postJson($url, [])->assertForbidden();
        foreach (['read', 'sent', 'read'] as $status) {
            $payload = ['entry' => [['id' => $this->a->waba, 'changes' => [['value' => ['metadata' => ['phone_number_id' => $this->a->phone_id], 'statuses' => [['id' => $m->external_id, 'status' => $status]]]]]]]];
            $this->postJson($url, $payload, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), $this->a->secret)])->assertOk();
        }
        $this->assertDatabaseCount('webhook_events', 2);
        $this->assertSame('read', $m->refresh()->status);
        $this->get('/analytics')->assertInertia(fn ($p) => $p->where('stats.Dibaca', 1)->where('stats.Delivery rate', '100%'));
    }

    public function test_excel_preview()
    {
        $path = tempnam(sys_get_temp_dir(), 'sapa');
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ([['name', 'phone', 'status', 'consent', 'source', 'consent_at'], ['Rina', '081234567891', 'active', 1, 'event', '2022-05-01']] as $values) {
            $writer->addRow(Row::fromValues($values));
        }
        $writer->close();
        $file = new UploadedFile($path, 'contacts.xlsx', null, null, true);
        $this->postJson('/contacts/import', compact('file'))->assertOk()->assertJsonPath('0.name', 'Rina')->assertJsonPath('0.phone', '+6281234567891');
        unlink($path);
    }

    public function test_media_and_duplicate_confirmation()
    {
        \Storage::fake('local');
        $d = ['message_template_id' => MessageTemplate::whereName('sapa_document')->first()->id, 'media' => UploadedFile::fake()->createWithContent('sample.pdf', "%PDF-1.4\n%%EOF")] + $this->data;
        $preview = $this->post('/broadcasts', $d)->assertOk();
        $payload = ['action' => 'send', 'digest' => $preview->json('digest'), 'confirmation' => $preview->json('confirmation')] + $d;
        $this->post('/broadcasts', $payload)->assertOk();
        $this->postJson('/broadcasts', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('broadcasts', 1);
        $this->assertDatabaseCount('message_attachments', 1);
    }

    public function test_operator_can_save_draft_and_admin_can_disable_user()
    {
        $this->post('/users', ['name' => 'Agent', 'email' => 'agent@example.test', 'password' => 'Example-password-2026', 'role' => 'operator'])->assertSessionHasNoErrors();
        $user = User::whereEmail('agent@example.test')->firstOrFail();
        $user->markEmailAsVerified();
        $this->actingAs($user)->postJson('/broadcasts', ['action' => 'draft', 'mode' => 'groups', 'title' => 'Draft'])->assertOk();
        $this->post('/settings', ['enabled' => false, 'workspace' => 'X'])->assertForbidden();
        $this->actingAs(User::first())->post('/users/'.$user->id, ['name' => $user->name, 'email' => $user->email, 'role' => 'operator', 'enabled' => false])->assertSessionHasNoErrors();
        $this->actingAs($user->refresh());
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_stop_suppresses_contact()
    {
        $p = ['entry' => [['id' => $this->a->waba, 'changes' => [['value' => ['metadata' => ['phone_number_id' => $this->a->phone_id], 'messages' => [['id' => 'in1', 'from' => '6281234567890', 'text' => ['body' => 'STOP']]]]]]]]];
        $this->postJson('/hooks/'.$this->a->id, $p, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($p), $this->a->secret)])->assertOk();
        $this->assertDatabaseHas('suppressions', ['phone' => $this->c->phone]);
        $this->postJson('/broadcasts', $this->data)->assertJsonPath('count', 0);
    }

    public function test_meta_http_contract_uses_mock_transport()
    {
        Queue::fake();
        $b = $this->campaign();
        $b->update(['status' => 'processing']);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test']]])]);
        $result = (new MetaWhatsAppProvider)->send($this->a, Recipient::first());
        $this->assertSame('accepted', $result['status']);
        Http::assertSent(fn ($r) => $r['to'] === '6281234567890' && $r['template']['components'][0]['parameters'][0]['text'] === $this->c->name);
    }

    public function test_database_queue_worker()
    {
        config(['queue.default' => 'database']);
        $b = $this->campaign();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame('pending', Recipient::first()->status);
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1]);
        $this->assertDatabaseCount('jobs', 0);
        app(Tenant::class)->select(User::first());
        $this->assertSame('completed', $b->refresh()->status);
        $this->assertSame('accepted', Recipient::first()->status);
    }
}

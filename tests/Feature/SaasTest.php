<?php

namespace Tests\Feature;

use App\Jobs\ProcessBroadcastJob;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\User;
use App\Tenancy\Quota;
use App\Tenancy\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Page;
use Tests\MemoryDatabase;
use Tests\TestCase;

class SaasTest extends TestCase
{
    use MemoryDatabase;

    private User $owner;

    private int $first;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['sapa.gateway_token' => null]);
        $this->owner = User::factory()->create()->refresh();
        $this->first = Tenant::create($this->owner, 'First');
        $this->actingAs($this->owner);
        app(Tenant::class)->select($this->owner);
    }

    private function platform(): void
    {
        $this->owner->forceFill(['super_admin' => true])->save();
    }

    public function test_bound_models_pivots_exports_and_admin_actions_are_scoped(): void
    {
        $other = User::factory()->create()->refresh();
        $second = Tenant::create($other, 'Second');
        $phone = '+6281234567890';
        [$contact,$group,$broadcast] = Tenant::run($second, function () use ($phone, $other) {
            return [Contact::factory()->create(['name' => 'Private', 'phone' => $phone]), ContactGroup::create(['name' => 'Same']), Broadcast::create(['title' => 'Private', 'status' => 'draft', 'user_id' => $other->id, 'config' => []])];
        });
        $mine = Contact::factory()->create(['name' => 'Own', 'phone' => $phone]);
        $mineGroup = ContactGroup::create(['name' => 'Same']);
        $this->assertSame(1, Contact::count());
        $this->postJson('/contacts/'.$contact->id, [])->assertNotFound();
        $this->get('/compose/'.$broadcast->id)->assertNotFound();
        $this->get('/logs/'.$broadcast->id)->assertNotFound();
        $this->postJson('/contacts/bulk', ['ids' => [$contact->id], 'group' => $mineGroup->id])->assertUnprocessable();
        $this->postJson('/contacts/bulk', ['ids' => [$mine->id], 'group' => $group->id])->assertUnprocessable();
        $this->assertDatabaseCount('contact_group_members', 0);
        $this->postJson('/users/'.$other->id, ['role' => 'operator', 'enabled' => false])->assertForbidden();
        $this->postJson('/workspaces/'.$second)->assertForbidden();
        $csv = $this->get('/contacts?download=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Own', $csv);
        $this->assertStringNotContainsString('Private', $csv);
        $this->get('/users')->assertInertia(fn (Page $p) => $p->has('users', 1));
        $this->post('/settings', ['workspace' => 'New', 'enabled' => false])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('settings', ['workspace_id' => $second, 'workspace' => 'Second', 'enabled' => true]);
    }

    public function test_worker_and_scheduler_use_only_authorized_workspace(): void
    {
        Queue::fake();
        $other = User::factory()->create();
        $second = Tenant::create($other, 'Second');
        $foreign = Tenant::run($second, fn () => Broadcast::create(['user_id' => $other->id, 'title' => 'Foreign', 'status' => 'queued', 'config' => []]));
        (new ProcessBroadcastJob($foreign->id))->handle();
        $this->assertDatabaseHas('broadcasts', ['id' => $foreign->id, 'status' => 'queued']);
        $job = Tenant::run($second, fn () => new ProcessBroadcastJob($foreign->id));
        $job->handle();
        $this->assertSame($this->first, Tenant::id());
        $this->assertDatabaseHas('broadcasts', ['id' => $foreign->id, 'status' => 'completed']);
        DB::table('broadcasts')->whereId($foreign->id)->update(['status' => 'scheduled', 'scheduled_at' => now()->subHour()]);
        DB::table('workspaces')->whereId($second)->update(['enabled' => false]);
        $this->artisan('broadcasts:dispatch')->assertSuccessful();
        Queue::assertNothingPushed();
        DB::table('workspaces')->whereId($second)->update(['enabled' => true]);
        $this->artisan('broadcasts:dispatch')->assertSuccessful();
        Queue::assertPushed(ProcessBroadcastJob::class, fn ($job) => $job->workspaceId === $second);
    }

    public function test_limits_and_roles_are_separate_from_platform_access(): void
    {
        $this->get('/platform')->assertForbidden();
        $this->postJson('/workspaces', ['name' => 'Extra'])->assertUnprocessable();
        $this->platform();
        $this->post('/platform/plan', ['workspaces' => 2, 'accounts' => 0, 'contacts' => 1, 'messages' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(DB::transaction(fn () => Quota::charge()));
        $this->assertFalse(DB::transaction(fn () => Quota::charge()));
        Contact::factory()->create();
        $this->postJson('/contacts', ['name' => 'Blocked', 'phone' => '081234567891', 'status' => 'active', 'consent' => false])->assertJsonValidationErrors('quota');
        $this->postJson('/accounts', ['name' => 'Cloud', 'phone' => '081234567890', 'waba' => '1', 'phone_id' => '2', 'version' => 'v23.0', 'mps' => 1, 'secret' => 'test', 'verify' => 'test', 'token' => 'test'])->assertJsonValidationErrors('quota');
        $this->post('/workspaces', ['name' => 'Extra'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertInertia(fn (Page $p) => $p->where('workspace', 'Extra')->where('usage.contacts.0', 0)->where('usage.messages.0', 0));
        $this->post('/workspaces/'.$this->first)->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertInertia(fn (Page $p) => $p->where('usage.contacts.0', 1));
    }

    public function test_dashboard_reports_real_records_and_custom_periods(): void
    {
        $this->platform();
        $this->post('/platform/entry', ['recorded_on' => today()->toDateString(), 'rupiah' => 12000, 'reference' => 'INV-1'])->assertSessionHasNoErrors();
        $this->get('/platform?period=day')->assertOk()->assertInertia(fn (Page $p) => $p->where('snapshot.Total pengguna', 1)->where('stats.Pengguna baru', 1)->where('stats.Pengguna aktif', 1)->where('stats.Biaya operasional (Rp)', 12000)->where('stats.Pendapatan sponsor (Rp)', null)->where('resources', null));
        $this->get('/platform?period=custom&from=2000-01-01&to=2000-01-31')->assertInertia(fn (Page $p) => $p->where('stats.Pengguna baru', 0)->where('stats.Biaya operasional (Rp)', null));
    }

    public function test_sponsor_slots_require_live_campaign_and_feature_and_only_count_events_once(): void
    {
        Storage::fake('local');
        $this->post('/platform/feature', ['enabled' => true])->assertForbidden();
        $this->platform();
        $this->post('/platform/sponsor', ['name' => 'Studio'])->assertSessionHasNoErrors();
        $file = UploadedFile::fake()->createWithContent('banner.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aZkAAAAASUVORK5CYII='));
        $this->post('/platform/campaign', ['advertiser_id' => 1, 'ad_placement_id' => 1, 'destination' => 'https://example.org', 'starts' => today()->toDateString(), 'ends' => today()->toDateString(), 'banner' => $file])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('advertisements', ['active' => false]);
        $this->post('/platform/advertisements', ['id' => 1, 'enabled' => true])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('feature_flags', ['enabled' => false]);
        $this->post('/platform/feature', ['enabled' => true])->assertSessionHasNoErrors();
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('banners', []));
        $this->post('/logout');
        $home = $this->get('/')->assertOk();
        $nonce = $home->inertiaProps('banners.articles.nonce');
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->get("/sponsor/$nonce/image")->assertOk();
        $this->assertDatabaseCount('ad_events', 0);
        $this->post("/sponsor/$nonce/impression")->assertNoContent();
        $this->post("/sponsor/$nonce/impression")->assertNoContent();
        $this->post("/sponsor/$nonce/click")->assertJsonPath('destination', 'https://example.org');
        $this->assertDatabaseCount('ad_events', 2);
        $this->actingAs($this->owner)->get('/platform')->assertInertia(fn (Page $p) => $p->where('ads.0.impression', 1)->where('ads.0.click', 1));
        $this->post('/platform/feature', ['enabled' => false]);
        $this->post('/logout');
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('banners',[]));
        $this->post("/sponsor/$nonce/click")->assertNotFound();
    }
}

<?php

namespace Tests\Feature;

use App\Models\CommissionSetting;
use App\Models\Kyc;
use App\Models\Order;
use App\Models\PaymentGateway\PaymentGatewayCheckout;
use App\Models\Portfolio;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\User;
use App\Services\Order\OrderService;
use App\Services\Payment\TapService;
use App\Services\Portfolio\PortfolioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Bans with a duration, hiding with a reason, reviews of services and works.
 */
class BansAndReviewsTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $freelancer;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tap.enabled' => true, 'tap.secret_key' => 'x', 'tap.currency' => 'SAR', 'tap.merchant_id' => null, 'moawen.review_portfolios' => false]);
        Notification::fake();
        Http::preventStrayRequests();
        Schema::disableForeignKeyConstraints();

        foreach (['seeker' => true, 'provider' => true, 'root' => false] as $name => $allowed) {
            Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['uuid' => (string) Str::uuid(), 'allowed_user' => $allowed]);
        }
        foreach (['Toggle User Status', 'Toggle Service Visibility', 'Approve Services', 'Toggle Portfolio Visibility', 'View Users', 'View Services', 'View Portfolios'] as $name) {
            Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['uuid' => (string) Str::uuid()]);
        }
        Role::findByName('root', 'api')->syncPermissions(Permission::all());
        foreach (['seeker', 'provider', 'seeker_renew'] as $key) {
            CommissionSetting::query()->updateOrCreate(['key' => $key], ['value' => 0.1]);
        }

        $this->client = $this->user('seeker');
        $this->freelancer = $this->user('provider');
        $this->admin = $this->user('root');
    }

    protected function tearDown(): void
    {
        Schema::enableForeignKeyConstraints();
        parent::tearDown();
    }

    public function test_a_ban_stops_new_work_only_and_ends_by_itself(): void
    {
        $open = $this->project();
        $running = $this->project(['status' => 'in_progress']);
        Order::create(['price' => 100, 'time' => 5, 'seeker_commissions' => 10, 'code' => '1', 'status' => 'in_progress', 'orderable_id' => $running->id, 'orderable_type' => Project::class, 'seeker_id' => $this->client->id, 'provider_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1]);
        $late = $this->checkout($open);

        Passport::actingAs($this->admin);
        $url = '/admin/v1/users/'.$this->client->uuid;
        $this->postJson($url.'/ban', ['duration' => 'two_days'])->assertStatus(422);
        $this->postJson('/admin/v1/users/'.$this->admin->uuid.'/ban', ['duration' => 'one_week'])->assertStatus(400);
        $ban = $this->postJson($url.'/ban', ['duration' => 'one_week'])->assertOk()->json('data.ban');
        $this->assertSame('one_week', $ban['duration']);
        $this->assertNotNull($ban['expires_at_iso']);
        $listed = $this->getJson('/admin/v1/users?banned=1&limit=50')->assertOk()->json('data.users');
        $this->assertSame([$this->client->uuid], collect($listed['data'] ?? $listed)->pluck('id')->all());

        $this->assertSame('cancelled', $open->fresh()->status);
        $this->assertSame('in_progress', $running->fresh()->status);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->client->id, 'type' => 'user_banned']);

        // a payment started before the ban: no order, the money is flagged to be given back
        Http::fake(['*/charges/chg_late' => Http::response(['id' => 'chg_late', 'status' => 'CAPTURED', 'amount' => 110, 'currency' => 'SAR', 'metadata' => ['checkout_uuid' => $late->uuid]])]);
        app(TapService::class)->syncCharge('chg_late');
        $this->assertSame(1, Order::count());
        $this->assertSame(TapService::CHARGE_REFUND_NEEDED, $late->fresh()->gateway_status);

        Passport::actingAs($this->client->fresh());
        foreach (['projects/add', 'services/add', 'portfolios/add', 'proposals/add', 'checkouts/service', 'checkouts/project'] as $path) {
            $this->postJson('/api/v1/'.$path)->assertStatus(403)->assertJsonPath('data.ban.duration', 'one_week');
        }
        $this->getJson('/api/v1/orders/seeker')->assertOk();
        $this->getJson('/api/v1/projects/my-projects')->assertOk();

        $this->travel(8)->days();
        $this->assertNotSame(403, $this->postJson('/api/v1/projects/add')->status());
        $this->travelBack();

        Passport::actingAs($this->admin);
        $this->postJson($url.'/ban', ['duration' => 'permanent'])->assertOk()->assertJsonPath('data.ban.expires_at_iso', null);
        $this->postJson($url.'/unban')->assertOk()->assertJsonPath('data.ban', null);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->client->id, 'type' => 'user_unbanned']);
    }

    public function test_a_banned_freelancer_is_not_offered_to_clients(): void
    {
        $service = $this->service();
        $project = $this->project();
        $proposal = $project->proposals()->first();
        $this->assertContains($service->uuid, $this->homeServices());

        Passport::actingAs($this->admin);
        $this->postJson('/admin/v1/users/'.$this->freelancer->uuid.'/ban', ['duration' => 'permanent'])->assertOk();

        $this->assertNotContains($service->uuid, $this->homeServices());
        Passport::actingAs($this->client);
        $this->getJson('/api/v1/services/'.$service->uuid)->assertStatus(404);
        $this->postJson('/api/v1/projects/'.$project->uuid.'/proposals/'.$proposal->uuid.'/accept')->assertStatus(400);
    }

    public function test_hiding_a_service_keeps_who_and_why(): void
    {
        $service = $this->service();
        $mine = '/api/v1/services/'.$service->uuid.'/toggle-hidden';
        $admin = '/admin/v1/services/'.$service->uuid.'/toggle-hidden';

        Passport::actingAs($this->freelancer);
        $this->postJson($mine)->assertOk()->assertJsonPath('data.hidden_by', 'provider');
        $this->postJson($mine)->assertOk()->assertJsonPath('data.hidden', false);

        Passport::actingAs($this->admin);
        $this->postJson($admin, ['reason' => 'Contact details in the text'])->assertOk()
            ->assertJsonPath('data.hidden_by', 'admin')->assertJsonPath('data.hidden_reason', 'Contact details in the text');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->freelancer->id, 'type' => 'service_hidden']);

        Passport::actingAs($this->freelancer);
        $this->postJson($mine)->assertStatus(400);
        $this->getJson('/api/v1/services/'.$service->uuid)->assertOk()->assertJsonPath('data.hidden_reason', 'Contact details in the text');

        Passport::actingAs($this->client);
        $this->postJson($mine)->assertStatus(403);
        $this->getJson('/api/v1/services/'.$service->uuid)->assertStatus(404);

        Passport::actingAs($this->admin);
        $this->postJson($admin)->assertOk()->assertJsonPath('data.hidden', false)->assertJsonPath('data.hidden_by', null);
    }

    public function test_a_bought_service_stays_open_to_its_client_and_cannot_be_edited(): void
    {
        $service = $this->service();
        $package = $service->packages()->first();
        $order = app(OrderService::class)->store($this->checkout($package), $package, $this->client);

        Passport::actingAs($this->freelancer);
        $this->getJson('/api/v1/services/'.$service->uuid)->assertOk()->assertJsonPath('data.has_active_orders', true);
        $this->deleteJson('/api/v1/services/'.$service->uuid.'/delete')->assertStatus(400);
        $this->postJson('/api/v1/services/'.$service->uuid.'/skills/delete', ['skill_ids' => []]);
        $this->assertTrue($service->fresh()->is_approved);

        $order->update(['status' => 'completed']);
        $service->fresh()->sendToReview();
        $this->assertSame('update', $service->fresh()->reviewType());
        $this->assertDatabaseHas('dashboard_notifications', ['title' => 'خدمة معدلة بانتظار المراجعة', 'target_id' => $service->uuid]);

        // the client who bought it can still open it; it stays in the purchases even when deleted
        Passport::actingAs($this->client);
        $this->getJson('/api/v1/services/'.$service->uuid)->assertOk();
        $service->fresh()->delete();
        $this->assertStringContainsString($order->uuid, $this->getJson('/api/v1/orders/seeker')->assertOk()->getContent());
        $this->postJson('/api/v1/checkouts/service/preview', ['package_id' => $package->uuid, 'payment_method' => 'card'])->assertStatus(400);

        Passport::actingAs($this->admin);
        $new = $this->service(['is_approved' => false, 'first_approved_at' => null]);
        $this->assertSame('new', $new->reviewType());
        $this->postJson('/admin/v1/services/'.$new->uuid.'/approve')->assertOk()->assertJsonPath('data.review_type', null);
        $this->assertNotNull($new->fresh()->first_approved_at);
    }

    public function test_a_private_offer_can_be_bought(): void
    {
        $offer = $this->service(['hidden' => true, 'custom_offer' => true, 'is_approved' => false, 'first_approved_at' => null]);
        Passport::actingAs($this->client);
        $this->postJson('/api/v1/checkouts/service/preview', ['package_id' => $offer->packages()->first()->uuid, 'payment_method' => 'card'])->assertOk();
        $this->assertNotContains($offer->uuid, $this->homeServices());
    }

    public function test_a_client_opens_a_chat_with_the_freelancer_of_a_service(): void
    {
        $service = $this->service();
        Passport::actingAs($this->client);
        $chat = $this->postJson('/api/v1/chats/open', ['type' => 'service', 'service_uuid' => $service->uuid, 'user_uuid' => $this->freelancer->uuid])->assertOk()->json('data.id');
        $this->assertNotEmpty($chat);
        $this->postJson('/api/v1/chats/open', ['type' => 'user', 'user_uuid' => $this->freelancer->uuid])->assertOk();
    }

    public function test_works_are_reviewed_when_it_is_turned_on(): void
    {
        $works = app(PortfolioService::class);
        $work = $this->work();
        $public = '/api/v1/portfolios/'.$work->uuid;

        // off: an edit stays published
        $work->sendToReview();
        $this->assertTrue($work->fresh()->is_approved);

        config(['moawen.review_portfolios' => true]);
        Passport::actingAs($this->freelancer);
        $this->postJson($public.'/toggle-hidden')->assertOk()->assertJsonPath('data.hidden_by', 'provider')->assertJsonPath('data.review_status', 'approved');
        $this->postJson($public.'/toggle-hidden')->assertOk();
        $works->update($work->fresh(), ['title' => 'New title']);
        $this->getJson($public)->assertOk()->assertJsonPath('data.review_status', 'under_review')->assertJsonPath('data.review_type', 'update');

        Passport::actingAs($this->client);
        $this->assertGreaterThanOrEqual(400, $this->getJson($public)->status());

        Passport::actingAs($this->admin);
        $admin = '/admin/v1/portfolios/'.$work->uuid;
        $this->assertStringContainsString($work->uuid, $this->getJson('/admin/v1/portfolios?review_status=under_review')->assertOk()->getContent());
        $this->postJson($admin.'/reject', ['reason' => 'Blurred pictures'])->assertOk()->assertJsonPath('data.review_status', 'rejected')->assertJsonPath('data.rejection_reason', 'Blurred pictures');

        // an edit after a rejection is reviewed again, even when new works are not
        config(['moawen.review_portfolios' => false]);
        $work->refresh()->sendToReview();
        $this->postJson($admin.'/approve')->assertOk()->assertJsonPath('data.review_status', 'approved');
        $this->postJson($admin.'/toggle-hidden', ['reason' => 'Copied'])->assertOk()->assertJsonPath('data.hidden_reason', 'Copied');
        foreach (['portfolio_rejected', 'portfolio_approved', 'portfolio_hidden'] as $type) {
            $this->assertDatabaseHas('notifications', ['user_id' => $this->freelancer->id, 'type' => $type]);
        }
        Passport::actingAs($this->freelancer);
        $this->postJson($public.'/toggle-hidden')->assertStatus(400);
    }

    public function test_the_payment_page_replaces_the_bare_api_address(): void
    {
        config(['tap.success_url' => 'http://localhost', 'tap.failure_url' => 'http://localhost/']);
        $to = $this->get('http://localhost/webhook/tap/return')->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/webhook/payment/result?', $to);
        $this->assertStringContainsString('payment_result=failed', $to);
        $this->get($to, ['Accept-Language' => 'ar'])->assertOk()->assertSee('لم يكتمل الدفع');
        $this->get('/webhook/payment/result?status=paid', ['Accept-Language' => 'en'])->assertOk()->assertSee('Payment successful');
    }

    // ---------------------------------------------------------------- helpers

    private function homeServices(): array
    {
        return app(\App\Services\Home\HomeService::class)->oneTimeServices(50)->pluck('uuid')->all();
    }

    private function user(string $role): User
    {
        $user = User::create(['name' => 'User '.$role, 'email' => Str::random(10).'@example.com', 'password' => bcrypt('secret-password'), 'active' => true, 'status' => 'active', 'email_verified_at' => now()]);
        $user->assignRole($role);
        DB::table('kycs')->insert($this->fill('kycs', ['user_id' => $user->id, 'status' => 'approved']));

        return $user->fresh();
    }

    private function service(array $with = []): Service
    {
        $service = Service::forceCreate($with + ['title' => 'Logo', 'description' => 'S', 'type' => 'one_time', 'is_approved' => true, 'first_approved_at' => now(), 'user_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1]);
        DB::table('service_packages')->insert(['uuid' => (string) Str::uuid(), 'price' => 100, 'days' => 5, 'revisions' => 2, 'service_id' => $service->id, 'created_at' => now(), 'updated_at' => now()]);

        return $service->fresh();
    }

    private function work(): Portfolio
    {
        return Portfolio::forceCreate($this->fill('portfolios', ['title' => 'Work', 'description' => 'W', 'user_id' => $this->freelancer->id, 'is_approved' => true, 'first_approved_at' => now(), 'hidden' => false]))->fresh();
    }

    private function project(array $with = []): Project
    {
        $project = Project::create($with + ['title' => 'Test project', 'description' => 'Test', 'status' => 'pending', 'is_approved' => true, 'min_price' => 50, 'max_price' => 10000, 'time' => 5, 'user_id' => $this->client->id, 'category_id' => 1, 'sub_category_id' => 1]);
        Proposal::create(['project_id' => $project->id, 'user_id' => $this->freelancer->id, 'price' => 100, 'time' => 5, 'description' => 'Test', 'status' => 'pending']);

        return $project->fresh();
    }

    private function checkout(Project|ServicePackage $payable): PaymentGatewayCheckout
    {
        return PaymentGatewayCheckout::create([
            'amount' => 110, 'base_price' => 100, 'payable_id' => $payable->id, 'payable_type' => $payable::class,
            'proposal_id' => $payable instanceof Project ? $payable->proposals()->first()->id : null,
            'user_id' => $this->client->id, 'payment_gateway' => 'tap', 'gateway_reference' => $payable instanceof Project ? 'chg_late' : 'chg_ok', 'currency' => 'SAR',
        ])->fresh();
    }

    /** The required columns this test doesn't care about. */
    private function fill(string $table, array $values): array
    {
        foreach (DB::select('SHOW COLUMNS FROM '.$table) as $column) {
            if ($column->Null === 'NO' && $column->Default === null && $column->Extra !== 'auto_increment' && !array_key_exists($column->Field, $values)) {
                $values[$column->Field] = str_contains($column->Type, 'char') || str_contains($column->Type, 'text') ? 'x'
                    : (str_starts_with($column->Type, 'date') || str_starts_with($column->Type, 'time') ? now()->format('Y-m-d') : (str_starts_with($column->Type, 'enum') ? explode("'", $column->Type)[1] : 1));
            }
        }
        if (array_key_exists('uuid', array_flip(Schema::getColumnListing($table)))) {
            $values['uuid'] = (string) Str::uuid();
        }

        return $values;
    }
}

<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionSetting;
use App\Models\Message;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Dashboard: the sales counters of a service, its chats, and the album limit of a work.
 */
class ServiceCountersAndChatsTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $freelancer;
    private User $admin;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('public');
        Storage::fake('s3');
        Schema::disableForeignKeyConstraints();

        foreach (['seeker' => true, 'provider' => true, 'root' => false] as $name => $allowed) {
            Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['uuid' => (string) Str::uuid(), 'allowed_user' => $allowed]);
        }
        foreach (['Index Services', 'Details Services', 'Index Projects', 'Details Projects', 'Index Users', 'Details Users', 'View Users', 'Index Chats', 'Details Chats', 'Open Chats', 'Index Orders', 'Details Orders'] as $name) {
            Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['uuid' => (string) Str::uuid()]);
        }
        Role::findByName('root', 'api')->syncPermissions(Permission::all());
        CommissionSetting::query()->updateOrCreate(['key' => 'provider'], ['value' => 0.1]);

        $this->client = $this->user('seeker');
        $this->freelancer = $this->user('provider');
        $this->admin = $this->user('root');
        $this->service = Service::forceCreate(['title' => 'Logo', 'description' => 'S', 'type' => 'one_time', 'is_approved' => true, 'user_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1]);
        $this->package(100);
        $this->package(300);
    }

    protected function tearDown(): void
    {
        Schema::enableForeignKeyConstraints();
        parent::tearDown();
    }

    public function test_the_counters_follow_the_real_sales(): void
    {
        [$small, $big] = ServicePackage::query()->where('service_id', $this->service->id)->orderBy('id')->get()->all();
        $other = $this->user('seeker');
        $this->order($small, $this->client, 'in_progress');
        $this->order($small, $this->client, 'released', ['provider_commissions' => 20, 'released_at' => now()]);
        $this->order($big, $other, 'approval_pending');
        foreach (['cancelled', 'refunded', 'rejected'] as $status) {
            $this->order($big, $this->user('seeker'), $status);
        }
        // sold, then the freelancer removed the package
        $big->delete();

        Passport::actingAs($this->admin);
        $show = $this->getJson('/admin/v1/services/'.$this->service->uuid)->assertOk();
        $this->assertEquals(3, $show->json('analytics.orders_count'));
        $this->assertEquals(2, $show->json('analytics.buyers_count'));
        $this->assertEquals(500, $show->json('analytics.total_revenue'));
        // 100 - 10%, 100 - the 20 really taken, 300 - 10%
        $this->assertEquals(440, $show->json('analytics.user_profit'));
        $this->assertEquals(30, $show->json('analytics.platform_profit'));
        // the purchases table keeps every order
        $this->assertCount(6, $show->json('data.orders'));

        $row = collect($this->getJson('/admin/v1/services')->assertOk()->json('data'))->firstWhere('id', $this->service->uuid);
        $this->assertEquals(3, $row['purchase_count']);
        $this->assertEquals(500, $row['total_revenue']);
        $this->assertEquals(100, $row['first_package_price']);

        $services = app(\App\Services\Users\UsersService::class);
        $method = new \ReflectionMethod($services, 'loadServicesWithSalesData');
        $method->setAccessible(true);
        $method->invoke($services, $this->freelancer);
        $this->assertEquals(3, $this->freelancer->services->first()->purchase_count);
        $this->assertEquals('Logo', $this->freelancer->services->first()->title);
    }

    public function test_a_service_without_sales_shows_zeros(): void
    {
        Passport::actingAs($this->admin);
        $row = $this->getJson('/admin/v1/services')->assertOk()->json('data.0');
        $this->assertSame([0, 0], [(int) $row['purchase_count'], (int) $row['total_revenue']]);
        $this->getJson('/admin/v1/services/'.$this->service->uuid)->assertOk()
            ->assertJsonPath('data.chats', [])->assertJsonPath('analytics.orders_count', 0);
    }

    public function test_a_rate_stored_as_a_percentage_is_read_as_one(): void
    {
        // as on the live server: 2 means 2%, written before rates were saved as fractions
        DB::table('commission_settings')->where('key', 'provider')->update(['value' => 2]);
        $this->order(ServicePackage::query()->where('service_id', $this->service->id)->firstOrFail(), $this->client, 'in_progress');

        $this->assertEquals(98, $this->freelancer->pendingBalance('provider'));
        Passport::actingAs($this->admin);
        $this->assertEquals(98, $this->getJson('/admin/v1/services/'.$this->service->uuid)->assertOk()->json('analytics.user_profit'));
    }

    public function test_the_service_page_returns_its_chats(): void
    {
        $chat = $this->chat(['type' => 'service', 'service_uuid' => $this->service->uuid, 'user_uuid' => $this->freelancer->uuid], 'Can you start today?');

        Passport::actingAs($this->admin);
        $chats = $this->getJson('/admin/v1/services/'.$this->service->uuid)->assertOk()->json('data.chats');
        $this->assertCount(1, $chats);
        $this->assertSame($chat, $chats[0]['id']);
        $this->assertCount(2, $chats[0]['participants']);
        $this->assertSame('Can you start today?', $chats[0]['messages'][0]['content']);
        $this->assertSame($this->client->uuid, $chats[0]['messages'][0]['sender']['id']);
    }

    public function test_the_dashboard_opens_every_type_of_chat(): void
    {
        $project = Project::forceCreate(['title' => 'Site', 'description' => 'P', 'min_price' => 100, 'max_price' => 500, 'time' => 5, 'status' => 'pending', 'is_approved' => true, 'user_id' => $this->client->id, 'category_id' => 1, 'sub_category_id' => 1]);
        $direct = $this->chat(['type' => 'user', 'user_uuid' => $this->freelancer->uuid], 'Hello');
        $chats = [
            'user' => $direct,
            'service' => $this->chat(['type' => 'service', 'service_uuid' => $this->service->uuid], 'Is it ready?'),
            'project' => $this->chat(['type' => 'project', 'project_uuid' => $project->uuid, 'user_uuid' => $this->freelancer->uuid], 'Can you start?'),
        ];

        Passport::actingAs($this->admin);
        foreach ($chats as $type => $id) {
            $data = $this->getJson('/admin/v1/chats/'.$id)->assertOk()->json('data');
            $this->assertSame($type, $data['type']);
            $this->assertCount(2, $data['participants'], $type);
            $this->assertCount(1, $data['messages'], $type);
        }
        $this->getJson('/admin/v1/chats/'.$direct)->assertJsonPath('data.chattable', null);
        $this->getJson('/admin/v1/chats')->assertOk();

        // a direct message with a deleted account still opens
        $this->freelancer->delete();
        $this->getJson('/admin/v1/chats/'.$direct)->assertOk()->assertJsonPath('data.chattable', null);

        // the admin starts a direct message and opens it
        $mine = $this->postJson('/admin/v1/chats/open', ['user_uuid' => $this->client->uuid])->assertOk()->json('data.id');
        $this->getJson('/admin/v1/chats/'.$mine)->assertOk()->assertJsonPath('data.type', 'user');
    }

    public function test_the_project_chat_stays_when_someone_joins_it(): void
    {
        $project = Project::create(['title' => 'P', 'description' => 'T', 'status' => 'pending', 'is_approved' => true, 'min_price' => 50, 'max_price' => 100, 'time' => 5, 'user_id' => $this->client->id, 'category_id' => 1, 'sub_category_id' => 1]);
        $proposal = Proposal::create(['project_id' => $project->id, 'user_id' => $this->freelancer->id, 'price' => 100, 'time' => 5, 'description' => 'T', 'status' => 'pending']);
        $project->update(['selected_proposal_id' => $proposal->id]);
        $chat = $this->chat(['type' => 'project', 'project_uuid' => $project->uuid, 'user_uuid' => $this->freelancer->uuid], 'Hello');
        \App\Models\Chat::query()->where('uuid', $chat)->first()->participants()->attach($this->user('provider')->id, ['is_admin' => false, 'joined_at' => now()]);

        Passport::actingAs($this->admin);
        $this->getJson('/admin/v1/projects/'.$project->uuid)->assertOk()
            ->assertJsonPath('data.chat_with_selected_proposal.id', $chat)
            ->assertJsonPath('data.chat_with_selected_proposal.messages.0.content', 'Hello');
    }

    public function test_a_service_is_bought_with_its_extras_in_one_payment(): void
    {
        config(['tap.enabled' => true, 'tap.secret_key' => 'sk_test_x', 'tap.currency' => 'SAR']);
        CommissionSetting::query()->updateOrCreate(['key' => 'seeker'], ['value' => 0.1]);
        DB::table('settings')->whereIn('setting_name', ['gateway_fee_percentage', 'gateway_fee_fixed'])->update(['setting_value' => 0]);
        // the service: 20 SAR in 5 days, the extra: 5 SAR in 1 day
        $service = Service::forceCreate(['title' => 'Shop', 'description' => 'S', 'type' => 'one_time', 'is_approved' => true, 'user_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1]);
        $add = fn (string $title, float $price, int $days) => ServicePackage::create(['title' => $title, 'price' => $price, 'days' => $days, 'revisions' => 2, 'service_id' => $service->id])->fresh();
        [$base, $extra, $other] = [$add('Shop', 20, 5), $add('Fast', 5, 1), $add('Logo', 7, 2)];
        $foreign = ServicePackage::query()->where('service_id', $this->service->id)->orderByDesc('id')->first();

        Passport::actingAs($this->client);
        $packages = $this->getJson('/api/v1/services/'.$service->uuid)->assertOk()->json('data.packages');
        $this->assertSame([[$base->uuid, false], [$extra->uuid, true], [$other->uuid, true]], array_map(fn ($p) => [$p['id'], $p['is_extra']], $packages));

        $preview = '/api/v1/checkouts/service/preview';
        $alone = $this->postJson($preview, ['package_id' => $base->uuid])->assertOk()->json('data');
        $this->assertEquals([20, 2, 22, [], 5], [$alone['service_price'], $alone['platform_commission'], $alone['total'], $alone['extras'], $alone['days']]);
        $both = $this->postJson($preview, ['package_id' => $base->uuid, 'extra_ids' => [$extra->uuid]])->assertOk()->json('data');
        $this->assertEquals([25, 20, 2.5, 27.5, 6], [$both['service_price'], $both['package_price'], $both['platform_commission'], $both['total'], $both['days']]);
        $this->assertEquals([['id' => $extra->uuid, 'title' => 'Fast', 'price' => 5, 'days' => 1]], $both['extras']);

        // another service's package, the service itself, the same extra twice, an extra as the service
        foreach ([[$base, [$foreign->uuid]], [$base, [$base->uuid]], [$base, [$extra->uuid, $extra->uuid]], [$extra, [$other->uuid]]] as [$package, $ids]) {
            foreach ([$preview, '/api/v1/checkouts/service'] as $url) {
                $this->postJson($url, ['package_id' => $package->uuid, 'extra_ids' => $ids])->assertStatus(422);
            }
        }
        $this->assertSame(0, PaymentGatewayCheckout::count());

        Http::fake(['*/charges' => Http::response(['id' => 'chg_x', 'status' => 'INITIATED', 'amount' => 27.5, 'currency' => 'SAR', 'transaction' => ['url' => 'https://tap.example/pay']])]);
        $this->postJson('/api/v1/checkouts/service', ['package_id' => $base->uuid, 'extra_ids' => [$extra->uuid]])->assertOk();
        Http::assertSent(fn ($request) => (float) $request['amount'] === 27.5);
        $checkout = PaymentGatewayCheckout::firstOrFail();
        $this->assertEquals([27.5, 25], [$checkout->amount, $checkout->base_price]);

        // the freelancer changes and deletes the extra before the payment is confirmed
        $extra->update(['price' => 50, 'days' => 9]);
        $extra->delete();
        Http::fake(['*/charges/chg_x' => Http::response(['id' => 'chg_x', 'status' => 'CAPTURED', 'amount' => 27.5, 'currency' => 'SAR', 'metadata' => ['checkout_uuid' => $checkout->uuid]])]);
        app(TapService::class)->syncCharge('chg_x');

        $order = Order::where('orderable_id', $base->id)->firstOrFail();
        $this->assertEquals([25, 27.5, 6, 2.5], [$order->price, $order->paidAmount(), $order->time, $order->seeker_commissions]);
        $expected = fn (array $data) => $this->assertEquals(
            [25, 20, 6, [['id' => $extra->uuid, 'title' => 'Fast', 'price' => 5, 'days' => 1]]],
            [$data['price'], $data['package_price'], $data['time'], $data['extras']]
        );
        $expected($this->getJson('/api/v1/orders/'.$order->uuid)->assertOk()->json('data'));
        Passport::actingAs($this->admin);
        $expected($this->getJson('/admin/v1/orders/'.$order->uuid)->assertOk()->json('data'));

        // the freelancer earns the total less the commission (10%)
        $order->update(['status' => 'release_pending']);
        app(OrderService::class)->release($order->fresh());
        $this->assertEquals(22.5, $this->freelancer->walletBalance());
        $this->assertEquals([], $this->order($foreign, $this->client, 'in_progress')->fresh()->extras ?? []);
    }

    public function test_a_work_takes_a_cover_and_five_album_files(): void
    {
        Passport::actingAs($this->freelancer);
        $files = array_map(fn ($i) => UploadedFile::fake()->create("$i.png", 10, 'image/png'), range(1, 7));
        $errors = $this->postJson('/api/v1/portfolios/add', ['title' => 'W', 'attachments' => $files], ['app-language' => 'ar'])->assertStatus(422);
        $this->assertStringContainsString('يمكنك رفع صورة غلاف', json_encode($errors->json(), JSON_UNESCAPED_UNICODE));

        $work = Portfolio::forceCreate(['title' => 'W', 'description' => 'W', 'user_id' => $this->freelancer->id, 'is_approved' => true, 'hidden' => false, 'category_id' => 1, 'sub_category_id' => 1]);
        foreach (range(0, 5) as $i) {
            app(PortfolioService::class)->addAttachment($this->freelancer, $work, ['attachment' => $files[$i]]);
        }
        $this->assertSame(6, $work->attachments()->count());
        $this->assertGreaterThanOrEqual(400, $this->postJson('/api/v1/portfolios/'.$work->uuid.'/attachments/add', ['attachment' => $files[6]])->status());
        $this->assertSame(6, $work->attachments()->count());
    }

    // ---------------------------------------------------------------- helpers

    private function chat(array $open, string $text): string
    {
        Passport::actingAs($this->client);
        $id = $this->postJson('/api/v1/chats/open', $open)->assertOk()->json('data.id');
        $chat = \App\Models\Chat::query()->where('uuid', $id)->firstOrFail();
        Message::create(['chat_id' => $chat->id, 'sender_id' => $this->client->id, 'content' => $text, 'type' => 'text']);

        return $id;
    }

    private function package(float $price): void
    {
        DB::table('service_packages')->insert(['uuid' => (string) Str::uuid(), 'price' => $price, 'days' => 5, 'revisions' => 2, 'service_id' => $this->service->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function order(ServicePackage $package, User $buyer, string $status, array $with = []): Order
    {
        $order = Order::create($with + ['price' => $package->price, 'time' => 5, 'seeker_commissions' => 10, 'status' => $status, 'orderable_id' => $package->id, 'orderable_type' => ServicePackage::class, 'seeker_id' => $buyer->id, 'provider_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1]);
        Commission::create(['title' => 'Order seeker commissions', 'amount' => 10, 'payable_id' => $order->id, 'payable_type' => Order::class]);

        return $order;
    }

    private function user(string $role): User
    {
        $user = User::create(['name' => 'User '.$role, 'email' => Str::random(10).'@example.com', 'password' => bcrypt('secret-password'), 'active' => true, 'status' => 'active', 'email_verified_at' => now()]);
        $user->assignRole($role);

        return $user->fresh();
    }
}

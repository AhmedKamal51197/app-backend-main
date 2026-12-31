<?php

namespace Tests\Feature;

use App\Models\CommissionSetting;
use App\Models\Education;
use App\Models\Order;
use App\Models\PaymentGateway\PaymentGatewayCheckout;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Order\AdminOrderService;
use App\Services\Order\OrderService;
use App\Services\Payment\TapService;
use App\Services\PaymentRequest\PaymentRequestService;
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
 * Who may change what, and money steps that must never run twice.
 */
class AccessAndMoneyGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $freelancer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tap.enabled' => true, 'tap.secret_key' => 'x', 'tap.currency' => 'SAR', 'tap.merchant_id' => null]);
        Notification::fake();
        Http::preventStrayRequests();
        Schema::disableForeignKeyConstraints();

        foreach (['seeker' => true, 'provider' => true, 'root' => false, 'support' => false] as $name => $allowed) {
            Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['uuid' => (string) Str::uuid(), 'allowed_user' => $allowed]);
        }
        foreach (['seeker', 'provider', 'seeker_renew'] as $key) {
            CommissionSetting::query()->updateOrCreate(['key' => $key], ['value' => 0.1]);
        }

        $this->client = $this->user('seeker');
        $this->freelancer = $this->user('provider');
    }

    protected function tearDown(): void
    {
        Schema::enableForeignKeyConstraints();
        parent::tearDown();
    }

    // -------------------------------------------------------------- dashboard

    public function test_a_support_supervisor_cannot_take_over_accounts(): void
    {
        $root = $this->user('root');
        $support = $this->user('support');
        Passport::actingAs($support);
        $url = '/admin/v1/roles/supervisor-users/';

        $this->postJson($url.$root->uuid.'/update-password', $this->passwords())->assertStatus(403);

        // even with the supervisors permission, root and clients stay out of reach
        Role::findByName('support', 'api')->givePermissionTo(
            Permission::query()->firstOrCreate(['name' => 'settings.supervisors', 'guard_name' => 'api'], ['uuid' => (string) Str::uuid()])
        );
        $support = User::find($support->id);
        Passport::actingAs($support);
        $this->postJson($url.$root->uuid.'/update-password', $this->passwords())->assertStatus(403);
        $this->postJson($url.$this->client->uuid.'/update-password', $this->passwords())->assertStatus(403);
        $this->postJson($url.$support->uuid.'/edit', [
            'name' => 'Support', 'email' => $support->email, 'mobile' => '500000001',
            'role_id' => DB::table('roles')->where('name', 'root')->value('uuid'),
        ])->assertStatus(403);
        $this->deleteJson($url.$this->client->uuid.'/delete')->assertStatus(403);
        $this->assertNotNull(User::find($this->client->id));
        $this->assertFalse(User::find($support->id)->hasRole('root'));

        // root still can
        Passport::actingAs($root);
        $this->postJson($url.$support->uuid.'/update-password', $this->passwords())->assertOk();
    }

    public function test_a_supervisor_without_permission_cannot_delete_users(): void
    {
        Passport::actingAs($this->user('support'));

        $this->deleteJson('/admin/v1/users/'.$this->client->uuid.'/delete')->assertStatus(403);
        $this->assertNotNull(User::find($this->client->id));
    }

    // -------------------------------------------------------------- own records

    public function test_only_the_owner_changes_an_education(): void
    {
        $education = Education::create(['title' => 'BSc', 'user_id' => $this->freelancer->id, 'major' => 'CS', 'education_degree_id' => 1]);

        Passport::actingAs($this->client);
        $this->deleteJson('/api/v1/educations/'.$education->uuid.'/delete')->assertStatus(403);
        $this->assertNotNull(Education::find($education->id));

        Passport::actingAs($this->freelancer);
        $this->deleteJson('/api/v1/educations/'.$education->uuid.'/delete')->assertOk();
    }

    public function test_only_the_parties_get_the_order_id(): void
    {
        [$project, $proposal] = $this->project();
        $project->update(['selected_proposal_id' => $proposal->id]);
        $order = $this->order($project, 'in_progress');

        $this->assertSame($order->uuid, $project->orderIdFor($this->client));
        $this->assertSame($order->uuid, $project->orderIdFor($this->freelancer));
        $this->assertNull($project->orderIdFor($this->user('provider')));
        $this->assertNull($project->orderIdFor(null));
    }

    // -------------------------------------------------------------- payments

    public function test_the_order_keeps_the_price_that_was_paid(): void
    {
        [$project, $proposal] = $this->project();
        $checkout = $this->checkout($project, $proposal, 'chg_1');
        $proposal->update(['price' => 9000]);

        $this->capture($checkout);

        $order = Order::firstOrFail();
        $this->assertEquals(100, $order->price);
        $this->assertEquals(10, $order->seeker_commissions);
    }

    public function test_a_project_paid_twice_gets_one_order_and_a_refund_flag(): void
    {
        [$project, $proposal] = $this->project();
        $first = $this->checkout($project, $proposal, 'chg_1');
        $second = $this->checkout($project, $proposal, 'chg_2');

        $this->capture($first);
        $this->capture($second);

        $this->assertSame(1, Order::count());
        $this->assertSame(TapService::CHARGE_REFUND_NEEDED, $second->fresh()->gateway_status);
    }

    public function test_a_charge_whose_creation_timed_out_is_matched_by_uuid(): void
    {
        [$project, $proposal] = $this->project();
        $checkout = $this->checkout($project, $proposal, null);

        $this->capture($checkout, 'chg_late');

        $this->assertSame(1, Order::count());
        $this->assertSame('chg_late', $checkout->fresh()->gateway_reference);
    }

    public function test_release_pays_the_freelancer_once(): void
    {
        [$project] = $this->project();
        $order = $this->order($project, 'release_pending');
        $sameOrder = Order::find($order->id); // second tap, loaded before the first finished

        app(OrderService::class)->release($order);
        $this->assertThrows(fn () => app(OrderService::class)->release($sameOrder));

        $this->assertEquals(90, $this->freelancer->walletBalance());
    }

    public function test_withdrawals_cannot_exceed_the_balance(): void
    {
        [$project] = $this->project();
        app(OrderService::class)->release($this->order($project, 'release_pending'));
        $service = app(PaymentRequestService::class);

        $request = $service->store($this->freelancer, ['amount' => 90]);
        $this->assertThrows(fn () => $service->store($this->freelancer, ['amount' => 90]));
        $this->assertEquals(0, $this->freelancer->walletBalance());

        $stale = $request->fresh();
        $service->reject($request->fresh());
        $this->assertThrows(fn () => $service->reject($stale));
        $this->assertEquals(90, $this->freelancer->walletBalance());
    }

    // -------------------------------------------------------------- cancelling

    public function test_cancelling_a_paid_project_asks_for_the_refund_and_can_be_withdrawn(): void
    {
        [$project, $proposal] = $this->project();
        $this->capture($this->checkout($project, $proposal, 'chg_1'));
        Passport::actingAs($this->client);

        $this->postJson('/api/v1/projects/'.$project->uuid.'/cancel', ['cancellation_reason' => 'Changed my mind about it'])->assertOk();
        $this->assertSame('cancel_pending', Order::first()->status);
        $this->assertSame(1, RefundRequest::count());
        $this->assertEquals(100, RefundRequest::first()->amount); // a cancel keeps the fees

        $this->postJson('/api/v1/projects/'.$project->uuid.'/cancel/withdraw')->assertOk();
        $this->assertSame('in_progress', Order::first()->status);
        $this->assertSame('in_progress', $project->fresh()->status);
        $this->assertSame(0, RefundRequest::count());
    }

    public function test_a_chosen_proposal_is_a_hire_only_after_the_payment(): void
    {
        [$project, $proposal] = $this->project();
        $project->update(['selected_proposal_id' => $proposal->id]);
        Passport::actingAs($this->client);
        $url = '/api/v1/projects/'.$project->uuid;

        $before = $this->getJson($url)->assertOk()->json('data');
        $this->assertNull($before['selected_proposal']);
        $this->assertNotNull($before['proposals'][0]['created_at_iso']);

        $this->capture($this->checkout($project, $proposal, 'chg_1'));
        $this->getJson($url)->assertOk()->assertJsonPath('data.selected_proposal.id', $proposal->uuid);
    }

    public function test_one_account_is_a_client_and_a_freelancer(): void
    {
        [$bought] = $this->project();
        $this->order($bought, 'in_progress');
        Passport::actingAs($this->client);
        $switch = '/api/v1/user/switch-role';

        $this->postJson($switch, ['role' => 'root'])->assertStatus(422);
        $this->postJson($switch, ['role' => 'provider'])->assertOk()
            ->assertJsonPath('data.joined', true)->assertJsonPath('data.user.role', 'provider');

        // each side has its own orders
        $sold = $this->order($bought, 'in_progress');
        $sold->update(['seeker_id' => $this->freelancer->id, 'provider_id' => $this->client->id]);
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sold->uuid);

        $user = $this->postJson($switch, ['role' => 'seeker'])->assertOk()->assertJsonPath('data.joined', false)->json('data.user');
        $this->assertSame('seeker', $user['role']);
        $this->assertEqualsCanonicalizing(['seeker', 'provider'], $user['roles']);
        $this->assertNotSame($sold->uuid, $this->getJson('/api/v1/orders')->assertJsonCount(1, 'data')->json('data.0.id'));
        $this->getJson('/api/v1/user/profile')->assertOk()->assertJsonPath('data.role', 'seeker');

        // never on your own project, with either side
        $this->postJson($switch, ['role' => 'provider'])->assertOk();
        $this->assertThrows(fn () => (new \ReflectionMethod(\App\Services\Proposal\ProposalService::class, 'validateProposal'))
            ->invoke(app(\App\Services\Proposal\ProposalService::class), $this->client->fresh(), $bought->fresh(), []),
            \Exception::class, __('You cannot submit a proposal on your own project'));

        // an account with one role still sees both sides of its orders
        Passport::actingAs($this->freelancer->fresh());
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_the_dashboard_knows_both_sides_of_an_account(): void
    {
        [$project, $proposal] = $this->project();
        $this->client->assignRole('provider');
        $package = fn (string $status, User $seeker, User $provider) => $this->order($project, $status)
            ->update(['orderable_type' => \App\Models\ServicePackage::class, 'seeker_id' => $seeker->id, 'provider_id' => $provider->id]);
        $package('released', $this->client, $this->freelancer);
        $package('revision', $this->client, $this->freelancer);
        $package('rejected', $this->freelancer, $this->client);
        Passport::actingAs($this->user('root'));

        $details = $this->getJson('/admin/v1/users/'.$this->client->uuid)->assertOk()->json('data.analytics');
        $this->assertSame(['total' => 2, 'active' => 1, 'completed' => 1, 'cancelled' => 0], $details['ordered_services']);
        $this->assertSame(['total' => 1, 'active' => 0, 'completed' => 0, 'cancelled' => 1], $details['sold_services']);

        $this->getJson('/admin/v1/users?role=both')->assertOk()->assertJsonCount(1, 'data.users')
            ->assertJsonPath('data.users.0.id', $this->client->uuid)->assertJsonPath('data.analytics.both', 1);

        // chats: roles of the participants, the owner and the author, also after the author's account is deleted
        $service = \App\Models\Service::forceCreate(['title' => 'S', 'description' => 'S', 'type' => 'one_time', 'user_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1]);
        $ids = [];
        foreach (['project' => $project, 'service' => $service] as $type => $subject) {
            $chat = \App\Models\Chat::forceCreate(['type' => $type, 'chattable_id' => $subject->id, 'chattable_type' => $subject::class, 'created_by' => $this->client->id, 'is_active' => true, 'last_message_at' => now()]);
            $chat->participants()->attach([$this->client->id => ['joined_at' => now()], $this->freelancer->id => ['joined_at' => now()]]);
            \App\Models\Message::forceCreate(['chat_id' => $chat->id, 'sender_id' => $this->freelancer->id, 'content' => 'Hi', 'type' => 'text']);
            $ids[$type] = $chat->uuid;
        }
        $project->update(['selected_proposal_id' => $proposal->id]);

        foreach (['project' => $this->client, 'service' => $this->freelancer] as $type => $owner) {
            $chat = $this->getJson('/admin/v1/chats/'.$ids[$type])->assertOk()
                ->assertJsonPath('data.chattable.user.id', $owner->uuid)
                ->assertJsonPath('data.messages.0.sender.id', $this->freelancer->uuid)->json('data');
            $roles = collect($chat['participants'])->firstWhere('id', $this->client->uuid)['roles'];
            $this->assertEqualsCanonicalizing(['seeker', 'provider'], $roles);
        }
        foreach ($this->getJson('/admin/v1/chats')->assertOk()->assertJsonCount(2, 'data')->json('data') as $chat) {
            $this->assertNotNull($chat['chattable']['user']['id']);
            $this->assertNotEmpty($chat['participants'][0]['roles']);
        }
        $this->getJson('/admin/v1/projects/'.$project->uuid)->assertOk()
            ->assertJsonPath('data.chat_with_selected_proposal.messages.0.sender.id', $this->freelancer->uuid);

        $this->freelancer->delete();
        $this->getJson('/admin/v1/chats/'.$ids['service'])->assertOk()
            ->assertJsonPath('data.chattable.user.id', $this->freelancer->uuid)
            ->assertJsonPath('data.messages.0.sender.id', $this->freelancer->uuid);
    }

    public function test_a_paid_service_starts_without_the_freelancer_accepting(): void
    {
        $service = \App\Models\Service::forceCreate(['title' => 'Logo', 'description' => 'S', 'type' => 'part_time', 'user_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1]);
        $packageId = DB::table('service_packages')->insertGetId([
            'uuid' => (string) Str::uuid(), 'price' => 100, 'days' => 5, 'revisions' => 2, 'service_id' => $service->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $package = \App\Models\ServicePackage::findOrFail($packageId);
        $checkout = fn (string $type, int $id) => PaymentGatewayCheckout::create([
            'amount' => 110, 'base_price' => 100, 'payable_id' => $id, 'payable_type' => $type,
            'user_id' => $this->client->id, 'payment_gateway' => 'tap', 'currency' => 'SAR',
        ])->fresh();

        $order = app(OrderService::class)->store($checkout($package::class, $packageId), $package, $this->client)->fresh();
        $this->assertSame('in_progress', $order->status);
        $this->assertNotNull($order->approved_at);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->client->id, 'type' => 'service_order_placed']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->freelancer->id, 'type' => 'service_order_received']);

        // the renewal of a monthly service too
        $renewal = app(\App\Services\Order\RenewOrderService::class)->store($checkout(Order::class, $order->id), $order, $this->client)->fresh();
        $this->assertSame('in_progress', $renewal->status);

        // nothing to accept or reject: a freelancer who can't do it asks to cancel, and everything goes back
        Passport::actingAs($this->freelancer);
        $url = '/api/v1/orders/'.$order->uuid;
        $this->postJson($url.'/approve')->assertStatus(400);
        $this->postJson($url.'/reject')->assertStatus(400);
        $this->postJson($url.'/cancel-request', ['cancellation_reason' => 'I am not available this month'])->assertOk();
        $this->assertEquals(110, RefundRequest::where('refundable_id', $order->id)->sole()->amount);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->client->id, 'type' => 'order_cancelled_by_freelancer']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->freelancer->id, 'type' => 'order_cancelled_by_you']);
    }

    public function test_a_paid_project_is_active_and_its_money_is_pending(): void
    {
        [$project, $proposal] = $this->project();
        $this->assertSame('unpaid', $project->paymentStatus());
        $this->capture($this->checkout($project, $proposal, 'chg_1'));

        $this->assertSame(['in_progress', 'paid'], [$project->fresh()->status, $project->fresh()->paymentStatus()]);
        $this->assertSame('in_progress', $proposal->fresh()->status);
        $this->assertNotNull($project->fresh()->started_at);
        $order = Order::sole();
        $this->assertSame('in_progress', $order->status);

        // what the client paid, and what the freelancer will earn after the 10% commission
        $this->assertEquals([110, 90], [$this->client->pendingBalance(), $this->freelancer->pendingBalance()]);
        Passport::actingAs($this->user('root'));
        foreach (['seeker' => 110, 'provider' => 90] as $role => $amount) {
            $this->getJson('/admin/v1/wallets?user_role='.$role)->assertOk()->assertJsonPath('data.user_wallets.data.0.pending_balance', $amount);
        }
        $this->getJson('/admin/v1/projects')->assertOk()->assertSee('"payment_status":"paid"', false);

        // released: earned, not pending any more
        $order->update(['status' => 'release_pending']);
        app(OrderService::class)->release($order->fresh());
        $this->assertEquals([0, 0, 90], [$this->client->pendingBalance(), $this->freelancer->pendingBalance(), $this->freelancer->walletBalance()]);
    }

    public function test_orders_waiting_for_the_freelancer_become_active(): void
    {
        [$project, $proposal] = $this->project();
        $project->update(['selected_proposal_id' => $proposal->id]);
        $proposal->update(['status' => 'accepted']);
        $waiting = $this->order($project, 'approval_pending');
        [$unpaid] = $this->project();
        [$asked] = $this->project();
        $asked->update(['status' => 'cancel_pending']);
        $cancelling = $this->order($asked, 'cancel_pending');
        $cancelling->update(['status_before_cancel' => 'approval_pending']);
        $cancelled = $this->order($asked, 'cancelled');

        $migration = require database_path('migrations/2026_12_30_000001_projects_start_after_payment.php');
        $migration->moveExistingRows();

        $this->assertSame('in_progress', $waiting->fresh()->status);
        $this->assertNotNull($waiting->fresh()->approved_at);
        $this->assertSame(['in_progress', 'in_progress'], [$project->fresh()->status, $proposal->fresh()->status]);
        $this->assertSame(['pending', 'cancel_pending'], [$unpaid->fresh()->status, $asked->fresh()->status]);
        $this->assertSame(['cancel_pending', 'in_progress'], [$cancelling->fresh()->status, $cancelling->fresh()->status_before_cancel]);
        $this->assertSame('client_favored', $cancelled->fresh()->disputeInfo()['decision']);
    }

    public function test_a_paid_project_tells_both_sides_it_is_active(): void
    {
        [$project] = $this->project();
        // sent directly: under the test's own transaction, Laravel drops the callbacks of nested ones
        (new \App\Services\Notifications\OrderNotificationService())->newOrder($this->order($project, 'in_progress'), 110);

        $this->assertDatabaseHas('notifications', ['user_id' => $this->client->id, 'type' => 'project_order_placed']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->freelancer->id, 'type' => 'project_order_received']);
    }

    public function test_the_reports_list_keeps_the_decided_ones(): void
    {
        $orders = [];
        foreach (['chg_1', 'chg_2', 'chg_3'] as $charge) {
            [$project, $proposal] = $this->project();
            $this->capture($this->checkout($project, $proposal, $charge));
            $orders[] = Order::latest('id')->first();
        }
        Passport::actingAs($this->client);
        foreach ($orders as $order) {
            $order->update(['status' => 'release_pending']);
            $this->postJson('/api/v1/orders/'.$order->uuid.'/dispute', ['disputed_reason' => 'The work is not what we agreed'])->assertOk();
        }

        Passport::actingAs($this->user('root'));
        $this->postJson('/admin/v1/orders/'.$orders[0]->uuid.'/cancel')->assertOk();
        $this->postJson('/admin/v1/orders/'.$orders[1]->uuid.'/reject-cancellation')->assertOk();

        $this->assertSame(['cancelled', 'cancelled'], [$orders[0]->fresh()->status, $orders[0]->orderable->fresh()->status]);
        $this->assertEquals([110], RefundRequest::pluck('amount')->all()); // the client was right: all of it
        $this->assertSame(['release_pending', 'in_progress'], [$orders[1]->fresh()->status, $orders[1]->orderable->fresh()->status]);

        $url = '/admin/v1/orders/disputed';
        $this->getJson($url)->assertOk()->assertJsonCount(3, 'data');
        $this->getJson($url.'?state=open')->assertJsonCount(1, 'data')->assertJsonPath('data.0.dispute', ['state' => 'open', 'decision' => null, 'resolved_at_iso' => null]);
        $decisions = collect($this->getJson($url.'?state=resolved')->assertJsonCount(2, 'data')->json('data'))->pluck('dispute.decision', 'id');
        $this->assertSame(['client_favored', 'rejected'], [$decisions[$orders[0]->uuid], $decisions[$orders[1]->uuid]]);
        $this->getJson($url.'?search=nobody')->assertJsonCount(0, 'data');
        $this->getJson($url.'?search='.urlencode($this->client->name))->assertJsonCount(3, 'data');
        $this->getJson('/admin/v1/orders/'.$orders[1]->uuid)->assertOk()->assertJsonPath('data.dispute.state', 'resolved');
    }

    public function test_unpaid_top_ups_are_listed_in_the_deposits(): void
    {
        $topUp = fn (string $id, array $more = []) => PaymentGatewayCheckout::forceCreate($more + [
            'amount' => 500, 'payable_id' => $this->client->id, 'payable_type' => User::class,
            'user_id' => $this->client->id, 'payment_gateway' => 'tap', 'gateway_reference' => $id, 'gateway_status' => 'INITIATED', 'currency' => 'SAR',
        ])->fresh();
        $fake = fn (string $id, string $status) => Http::fake(['*/charges/'.$id => Http::response(['id' => $id, 'status' => $status, 'amount' => 500, 'currency' => 'SAR'])]);

        $open = $topUp('chg_open');
        $old = $topUp('chg_old', ['created_at' => now()->subDays(5)]);
        $refused = $topUp('chg_no');
        $paid = $topUp('chg_yes');
        $fake('chg_no', 'DECLINED');
        $fake('chg_yes', 'CAPTURED');
        foreach (['chg_no', 'chg_no', 'chg_yes'] as $id) {
            app(TapService::class)->syncCharge($id);
        }

        $this->assertSame(1, DB::table('notifications')->where(['user_id' => $this->client->id, 'type' => 'wallet_topup_failed'])->count());
        $this->assertStringContainsString('رفض البنك البطاقة', DB::table('notifications')->where('type', 'wallet_topup_failed')->value('body'));
        $this->assertEquals(0, $this->client->pendingBalance()); // a page that was only opened is not money

        Passport::actingAs($this->user('root'));
        $list = fn (string $query = '') => $this->getJson('/admin/v1/wallets?'.$query, ['app-language' => 'ar'])->assertOk()->json('data.deposits');
        $all = $list();
        $this->assertSame(4, $all['meta']['total_items']);
        $rows = collect($all['data'])->keyBy('id');
        $this->assertSame(['processing', null], [$rows[$open->uuid]['status'], $rows[$open->uuid]['reason']]);
        $this->assertSame(['rejected', 'رفض البنك البطاقة'], [$rows[$refused->uuid]['status'], $rows[$refused->uuid]['reason']]);
        $this->assertSame('rejected', $rows[$old->uuid]['status']);
        $this->assertSame($this->client->uuid, $rows[$open->uuid]['user']['id']);
        foreach (['processing' => 1, 'rejected' => 2, 'completed' => 1] as $status => $count) {
            $this->assertCount($count, $list('deposit_status='.$status)['data'], $status);
        }
        $done = $list('deposit_status=completed')['data'][0];
        $this->assertEquals([0, 500, 500], [$done['balance_before'], $done['credit_amount'], $done['balance_after']]);
        $this->assertCount(2, $list('deposits_limit=2&deposits_page=2')['data']);

        // every row has a receipt, with its own status
        $receipt = fn (string $id) => $this->getJson('/admin/v1/wallets/'.$id.'/receipt', ['app-language' => 'ar']);
        foreach ([[$open->uuid, 'processing', null, 0], [$refused->uuid, 'rejected', 'رفض البنك البطاقة', 0], [$done['id'], 'completed', null, 500]] as [$id, $status, $reason, $added]) {
            $data = $receipt($id)->assertOk()->json('data');
            $this->assertSame([$status, $reason, $this->client->uuid], [$data['status'], $data['reason'], $data['user']['id']]);
            $this->assertEquals([500, $added], [$data['amount'], $data['balance_after'] - $data['balance_before']]);
            $this->assertNotNull($data['id']);
        }
        $receipt($paid->uuid)->assertNotFound(); // its row is the wallet credit now
        $receipt((string) Str::uuid())->assertNotFound();
    }

    public function test_a_declined_refund_keeps_both_reasons(): void
    {
        [$project] = $this->project();
        $refund = RefundRequest::create(['amount' => 100, 'refundable_id' => $this->order($project, 'cancelled')->id, 'refundable_type' => Order::class, 'status' => 'pending', 'reason' => 'Client reason']);
        Passport::actingAs($this->user('root'));
        $this->postJson('/admin/v1/refund-requests/'.$refund->uuid.'/reject', ['reason' => 'Admin reason'])->assertOk();

        $this->getJson('/admin/v1/wallets')->assertOk()
            ->assertJsonPath('data.refunds.data.0.reason', 'Admin reason')
            ->assertJsonPath('data.refunds.data.0.request_reason', 'Client reason');
    }

    public function test_a_disabled_account_is_signed_out_and_cannot_sign_in(): void
    {
        $supervisor = $this->user('root');
        $token = $supervisor->tokens()->create(['id' => Str::random(40), 'client_id' => 1, 'revoked' => false]);

        Passport::actingAs($this->user('root'));
        $this->postJson('/admin/v1/users/'.$supervisor->uuid.'/toggle-active')->assertOk();
        $this->assertTrue((bool) $token->fresh()->revoked);

        $login = ['email' => $supervisor->email, 'password' => 'secret-password'];
        $this->postJson('/api/auth/login', $login, ['app-language' => 'ar'])->assertStatus(403)
            ->assertJsonPath('message', 'الحساب غير مفعّل، تواصل مع الدعم لتفعيل حسابك.');

        Passport::actingAs($supervisor->fresh());
        $this->getJson('/admin/v1/users')->assertStatus(401);
    }

    public function test_a_cancel_asked_by_the_freelancer_refunds_everything(): void
    {
        [$project, $proposal] = $this->project();
        $this->capture($this->checkout($project, $proposal, 'chg_1'));
        $order = Order::first();
        $url = '/api/v1/orders/'.$order->uuid.'/cancel-request';

        Passport::actingAs($this->freelancer);
        $this->postJson($url, ['cancellation_reason' => 'I cannot finish this work'])->assertOk();
        $this->assertEquals([110], RefundRequest::pluck('amount')->all());
        // cancelled at once: nothing for the admin to decide, nothing to withdraw
        $this->assertSame(['cancelled', 'provider', null], [$order->fresh()->status, $order->fresh()->cancelled_by, $order->fresh()->disputeInfo()]);
        $this->assertSame('cancelled', $project->fresh()->status);
        $this->postJson($url.'/withdraw')->assertStatus(400);

        // the client changes their mind: the price, without the fees
        RefundRequest::query()->delete();
        [$project, $proposal] = $this->project();
        $this->capture($this->checkout($project, $proposal, 'chg_2'));
        Passport::actingAs($this->client);
        $this->postJson('/api/v1/orders/'.Order::latest('id')->first()->uuid.'/cancel-request', ['cancellation_reason' => 'I do not need it anymore'])->assertOk();
        $this->assertEquals([100], RefundRequest::pluck('amount')->all());
    }

    public function test_a_rejected_order_refunds_everything_the_client_paid(): void
    {
        [$project, $proposal] = $this->project();
        $this->capture($this->checkout($project, $proposal, 'chg_1'));
        $order = Order::first();
        $this->assertEquals([100, 110], [$order->price, $order->paid_amount]);

        // an order from before the column finds its payment; without one, at least the price
        $order->paid_amount = null;
        $this->assertEquals(110, $order->paidAmount());
        PaymentGatewayCheckout::query()->update(['is_processed' => false]);
        $this->assertEquals(100, $order->paidAmount());

        $order->fresh()->update(['status' => 'approval_pending']); // an order from before 30/12
        app(OrderService::class)->reject($order->fresh());
        $this->assertEquals([110], RefundRequest::pluck('amount')->all());

        app(AdminOrderService::class)->refund($this->client, $order->fresh());
        $this->assertEquals([110], \App\Models\Refund::pluck('amount')->all());
    }

    public function test_an_approved_refund_cannot_be_followed_by_a_live_order(): void
    {
        [$project] = $this->project();
        $order = $this->order($project, 'cancel_pending');
        RefundRequest::create(['amount' => 100, 'refundable_id' => $order->id, 'refundable_type' => Order::class, 'status' => 'approved', 'reason' => 'x']);

        $this->assertThrows(fn () => app(OrderService::class)->withdrawCancel($order, $this->client));
        $this->assertThrows(fn () => app(AdminOrderService::class)->rejectCancellation($order));
        $this->assertSame('cancel_pending', $order->fresh()->status);
    }

    // -------------------------------------------------------------- order details

    public function test_order_details_cover_delivery_dates_cancellation_and_rating(): void
    {
        $serviceId = DB::table('services')->insertGetId([
            'uuid' => (string) Str::uuid(), 'title' => 'Logo design', 'description' => 'Test', 'category_id' => 1, 'sub_category_id' => 1,
            'user_id' => $this->freelancer->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $packageId = DB::table('service_packages')->insertGetId([
            'uuid' => (string) Str::uuid(), 'price' => 100, 'days' => 5, 'revisions' => 2, 'service_id' => $serviceId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $order = Order::create([
            'price' => 100, 'seeker_commissions' => 10, 'code' => '1', 'status' => 'approval_pending', 'time' => 5, 'allowed_revisions' => 2,
            'orderable_id' => $packageId, 'orderable_type' => \App\Models\ServicePackage::class,
            'seeker_id' => $this->client->id, 'provider_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1,
        ]);
        $url = '/api/v1/orders/'.$order->uuid;

        Passport::actingAs($this->freelancer);
        $this->postJson($url.'/approve')->assertOk();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.delivery', null)->assertJsonPath('data.cancellation', null)
            ->assertJsonPath('data.orderable.service.title', 'Logo design')->assertJsonPath('data.seeker.id', $this->client->uuid)
            ->assertJsonStructure(['data' => ['started_at_iso', 'orderable' => ['service' => ['skills', 'attachments']]]]);

        // released before delivery: refused
        Passport::actingAs($this->client);
        $this->postJson($url.'/release')->assertStatus(400);
        $this->postJson($url.'/cancel-request', ['cancellation_reason' => 'I no longer need this service'])->assertOk();
        $this->getJson($url)->assertJsonPath('data.cancellation.state', 'pending')
            ->assertJsonPath('data.cancellation.requested_by', 'client')->assertJsonPath('data.cancellation.can_withdraw', true);
        Passport::actingAs($this->freelancer);
        $this->getJson($url)->assertJsonPath('data.cancellation.can_withdraw', false);
        Passport::actingAs($this->client);
        $this->postJson($url.'/cancel-request/withdraw')->assertOk()->assertJsonPath('data.status', 'in_progress');

        app(OrderService::class)->requestRelease($order->fresh(), ['details' => 'First version']);
        $this->postJson($url.'/request-revision', ['details' => 'Please change the colour'])->assertOk()->assertJsonPath('data.status', 'revision');
        Passport::actingAs($this->freelancer);
        $this->getJson($url)->assertJsonPath('data.revision_request.details', 'Please change the colour')
            ->assertJsonPath('data.histories.1.status', 'release_pending')->assertJsonPath('data.histories.1.user.id', $this->freelancer->uuid)
            ->assertJsonPath('data.histories.2.status', 'revision')->assertJsonPath('data.histories.2.user.id', $this->client->uuid);

        // the order cards of both sides, next to a project order (which has no service)
        [$project] = $this->project();
        $this->order($project, 'in_progress');
        foreach ([$this->freelancer, $this->client] as $viewer) {
            Passport::actingAs($viewer);
            $list = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'));
            $this->assertCount(2, $list);
            $card = $list->firstWhere('id', $order->uuid);
            $this->assertSame($this->client->uuid, $card['seeker']['id']);
            $this->assertSame($this->freelancer->uuid, $card['provider']['id']);
            $this->assertSame('Logo design', $card['orderable']['service']['title']);
            $this->assertSame([], $card['orderable']['service']['attachments']);
        }
        $this->assertSame($this->client->uuid, $this->getJson('/api/v1/orders/one-time')->assertOk()->json('data.revision.0.seeker.id'));

        // a dispute is open to both sides and needs `disputed_reason`
        DB::beginTransaction();
        Passport::actingAs($this->freelancer);
        $this->postJson($url.'/dispute', ['reason' => 'x'])->assertStatus(422);
        $this->postJson($url.'/dispute', ['disputed_reason' => 'The request is outside the service'])->assertOk()
            ->assertJsonPath('data.status', 'disputed')->assertJsonPath('data.disputed_by', 'provider');
        DB::rollBack();
        Passport::actingAs($this->client);

        app(OrderService::class)->requestRelease($order->fresh(), ['details' => 'Second version']);
        $this->getJson($url)->assertJsonPath('data.delivery.message', 'Second version')->assertJsonPath('data.delivery.attachments', []);

        $this->postJson($url.'/release')->assertOk();
        $this->postJson($url.'/rate', ['rate' => 5])->assertOk();
        $done = $this->getJson($url)->assertJsonPath('data.status', 'completed')->assertJsonPath('data.rates.0.user.id', $this->client->uuid)->json('data');
        $this->assertNotNull($done['released_at_iso']);
        $this->assertNotNull($done['completed_at_iso']);
    }

    public function test_dashboard_user_details_have_job_title_and_join_date(): void
    {
        $this->freelancer->forceFill(['specialization' => 'UI designer'])->save();
        Passport::actingAs($this->user('root'));

        $this->getJson('/admin/v1/users/'.$this->freelancer->uuid)->assertOk()
            ->assertJsonPath('data.specialization', 'UI designer')
            ->assertJsonPath('data.joined_at_iso', $this->freelancer->created_at->toIso8601String());
    }

    // -------------------------------------------------------------- limits

    public function test_routes_do_not_share_their_request_counter(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->getJson('/api/v1/home/portfolios')->assertOk();
        }

        // 20 per minute here: it used to be blocked by the 25 requests above
        $this->assertNotSame(429, $this->postJson('/api/auth/register/start', [])->status());
    }

    public function test_login_guessing_is_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'a@example.com', 'password' => 'wrong-pass'.$i]);
        }

        $this->postJson('/api/auth/login', ['email' => 'a@example.com', 'password' => 'wrong-pass'])->assertStatus(429);
        $this->assertNotSame(429, $this->postJson('/api/auth/login', ['email' => 'b@example.com', 'password' => 'wrong-pass'])->status());
    }

    // -------------------------------------------------------------- helpers

    private function passwords(): array
    {
        return ['password' => 'New-pass-123', 'password_confirmation' => 'New-pass-123'];
    }

    private function user(string $role): User
    {
        $user = User::create([
            'name' => 'User '.$role, 'email' => Str::random(10).'@example.com',
            'password' => bcrypt('secret-password'), 'active' => true, 'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** @return array{0: Project, 1: Proposal} */
    private function project(): array
    {
        $project = Project::create([
            'title' => 'Test project', 'description' => 'Test', 'status' => 'pending', 'is_approved' => true,
            'min_price' => 50, 'max_price' => 10000, 'time' => 5, 'user_id' => $this->client->id, 'category_id' => 1, 'sub_category_id' => 1,
        ]);
        $proposal = Proposal::create([
            'project_id' => $project->id, 'user_id' => $this->freelancer->id, 'price' => 100, 'time' => 5, 'description' => 'Test', 'status' => 'pending',
        ]);

        return [$project->fresh(), $proposal->fresh()];
    }

    private function order(Project $project, string $status): Order
    {
        return Order::create([
            'price' => 100, 'time' => 5, 'seeker_commissions' => 10, 'code' => '1', 'status' => $status,
            'orderable_id' => $project->id, 'orderable_type' => Project::class,
            'seeker_id' => $this->client->id, 'provider_id' => $this->freelancer->id, 'category_id' => 1, 'sub_category_id' => 1,
        ])->fresh();
    }

    private function checkout(Project $project, Proposal $proposal, ?string $reference): PaymentGatewayCheckout
    {
        return PaymentGatewayCheckout::create([
            'amount' => 110, 'base_price' => 100, 'payable_id' => $project->id, 'payable_type' => Project::class,
            'proposal_id' => $proposal->id, 'user_id' => $this->client->id, 'payment_gateway' => 'tap',
            'gateway_reference' => $reference, 'currency' => 'SAR',
        ]);
    }

    private function capture(PaymentGatewayCheckout $checkout, ?string $id = null): void
    {
        $id ??= $checkout->gateway_reference;
        Http::fake(['*/charges/'.$id => Http::response([
            'id' => $id, 'status' => 'CAPTURED', 'amount' => 110, 'currency' => 'SAR',
            'metadata' => ['checkout_uuid' => $checkout->uuid],
        ])]);

        app(TapService::class)->syncCharge($id);
    }
}

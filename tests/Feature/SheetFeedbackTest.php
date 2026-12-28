<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\User;
use App\Notifications\VerifyEmail\VerifyEmailOtpNotification;
use App\Services\Payment\Tap\TapClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Problems reported in the support log (feedback of 26 and 27/12).
 */
class SheetFeedbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tap.secret_key' => 'x']);
        Notification::fake();
        Http::preventStrayRequests();
        Storage::fake('public');
        Storage::fake(config('filesystems.default'));
        Schema::disableForeignKeyConstraints();

        foreach (['seeker' => true, 'provider' => true, 'root' => false] as $name => $allowed) {
            Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'api'], ['uuid' => (string) Str::uuid(), 'allowed_user' => $allowed]);
        }
    }

    protected function tearDown(): void
    {
        Schema::enableForeignKeyConstraints();
        parent::tearDown();
    }

    public function test_a_service_takes_a_cover_and_five_album_images(): void
    {
        Passport::actingAs($this->user('provider'));

        $this->postJson('/api/v1/services/add', $this->servicePayload(6))->assertOk();
        $this->assertCount(6, Service::query()->firstOrFail()->attachments);

        $this->postJson('/api/v1/services/add', $this->servicePayload(7), ['app-language' => 'ar'])
            ->assertStatus(422)->assertJsonPath('message', 'يمكنك رفع صورة غلاف وحتى 5 ملفات في الألبوم');
        $this->assertSame(1, Service::query()->count());
    }

    public function test_the_owner_edits_a_service_waiting_for_review(): void
    {
        $owner = $this->user('provider');
        Passport::actingAs($owner);
        $id = $this->postJson('/api/v1/services/add', $this->servicePayload(2))->assertOk()->json('data.id');
        $url = '/api/v1/services/'.$id;

        // the form opens with everything, for the owner only
        $service = $this->getJson($url)->assertOk()->json('data');
        $this->assertCount(2, $service['attachments']);
        $this->assertCount(1, $service['packages'][0]['features']);
        $first = $service['packages'][0]['id'];

        // a new price keeps the features
        $this->postJson("$url/packages/$first/edit", ['price' => 150])->assertOk();
        $package = $this->getJson($url)->json('data.packages.0');
        $this->assertEquals(150, $package['price']);
        $this->assertCount(1, $package['features']);

        // extras: add, delete, never the last one, never a bought one
        $this->postJson("$url/packages/add", ['title' => 'Fast', 'price' => 20, 'days' => 1])->assertOk();
        $extra = $this->getJson($url)->assertJsonCount(2, 'data.packages')->json('data.packages.1.id');
        $this->deleteJson("$url/packages/$extra/delete")->assertOk();
        $this->getJson($url)->assertJsonCount(1, 'data.packages');
        $this->assertFalse($this->deleteJson("$url/packages/$first/delete")->isOk());
        $this->postJson("$url/packages/add", ['title' => 'Paid', 'price' => 20, 'days' => 1])->assertOk();
        $paid = \App\Models\ServicePackage::where('title', 'Paid')->first();
        \App\Models\PaymentGateway\PaymentGatewayCheckout::create([
            'amount' => 20, 'payable_id' => $paid->id, 'payable_type' => \App\Models\ServicePackage::class,
            'user_id' => $owner->id, 'payment_gateway' => 'tap',
        ]);
        $this->assertFalse($this->deleteJson("$url/packages/{$paid->uuid}/delete")->isOk());

        // a rejected service that is edited goes back to review
        \App\Models\Service::where('uuid', $id)->update(['rejected_at' => now(), 'rejection_reason' => 'x']);
        $this->postJson("$url/edit", ['title' => 'Better title'])->assertOk()->assertJsonPath('data.review_status', 'under_review');

        Passport::actingAs($this->user('provider'));
        $this->getJson($url)->assertNotFound();
        $this->deleteJson("$url/packages/$first/delete")->assertForbidden();
    }

    public function test_a_mail_failure_does_not_fail_the_new_service(): void
    {
        Passport::actingAs($this->user('provider'));
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('SMTP down'));

        $this->postJson('/api/v1/services/add', $this->servicePayload(1))->assertOk();
        $this->assertSame(1, Service::query()->count());
    }

    public function test_a_rejected_project_is_not_counted_under_review(): void
    {
        $client = $this->user('seeker');
        $this->project($client, ['status' => 'cancelled']);
        $rejected = $this->project($client, ['rejected_at' => now(), 'rejection_reason' => 'Not clear']);
        $this->project($client, ['is_approved' => true]);

        Passport::actingAs($this->user('root'));
        $this->getJson('/admin/v1/users/'.$client->uuid)->assertOk()
            ->assertJsonPath('data.analytics.projects_under_review', 0)
            ->assertJsonPath('data.analytics.projects_rejected', 1)
            ->assertJsonPath('data.analytics.projects.under_review', 0)
            ->assertJsonPath('data.analytics.projects.rejected', 1)
            ->assertJsonPath('data.analytics.projects.open', 1)
            ->assertJsonPath('data.analytics.projects.cancelled', 1)
            ->assertJsonPath('data.analytics.projects.total', 3);

        // the client sees the state and the reason
        Passport::actingAs($client);
        $this->getJson('/api/v1/projects/'.$rejected)->assertOk()
            ->assertJsonPath('data.review_status', 'rejected')->assertJsonPath('data.rejection_reason', 'Not clear');
    }

    public function test_the_tap_page_follows_the_app_language(): void
    {
        Http::fake(['api.tap.company/*' => Http::response(['id' => 'chg_1'])]);

        // exactly one language per request: English by default, the app's one when enabled
        foreach ([['en', 'ar', 'en'], ['app', 'ar', 'ar'], ['app', 'en', 'en']] as $i => [$setting, $locale, $expected]) {
            config(['tap.lang_code' => $setting]);
            app()->setLocale($locale);
            app(TapClient::class)->createCharge(['amount' => 1]);
            $this->assertSame([$expected], Http::recorded()[$i][0]->header('lang_code'));
        }
    }

    public function test_an_expired_sign_up_code_is_refused_and_a_new_one_works(): void
    {
        $email = 'new-client@example.com';
        app(\Laravel\Passport\ClientRepository::class)->createPersonalAccessClient(null, 'Test', 'http://localhost');
        $this->postJson('/api/auth/register/start', [
            'name' => 'New client', 'email' => $email, 'password' => 'secret-123', 'password_confirmation' => 'secret-123',
            'country_id' => $this->countryId(), 'role' => 'seeker', 'mobile' => '500000009',
        ])->assertOk();
        $this->assertFalse(User::where('email', $email)->exists());
        $old = $this->lastCode();

        $this->travel(11)->minutes();
        $this->postJson('/api/auth/register/verify', ['email' => $email, 'otp' => $old])->assertJsonPath('data.reason', 'otp_expired');
        $this->assertFalse(User::where('email', $email)->exists());

        $this->postJson('/api/auth/register/resend', ['email' => $email])->assertOk();
        $this->postJson('/api/auth/register/verify', ['email' => $email, 'otp' => $this->lastCode()])->assertOk();
        $this->assertSame('500000009', (string) User::where('email', $email)->value('mobile'));
    }

    public function test_correcting_the_proposal_price_is_never_blocked(): void
    {
        $project = $this->project($this->user('seeker'), ['is_approved' => true]);
        Passport::actingAs($this->user('provider'));
        $proposal = ['project_id' => $project, 'description' => 'My offer', 'time' => 3];

        for ($i = 0; $i < 25; $i++) {
            $this->assertNotSame(429, $this->postJson('/api/v1/proposals/add', $proposal + ['price' => 99999])->status());
        }
        $this->postJson('/api/v1/proposals/add', $proposal + ['price' => 150])->assertOk();
    }

    // -------------------------------------------------------------- helpers

    private function lastCode(): string
    {
        $code = '';
        Notification::assertSentTo(new AnonymousNotifiable(), VerifyEmailOtpNotification::class, function ($notification) use (&$code) {
            foreach ((array) $notification as $value) {
                if (is_string($value) && preg_match('/^\d{6}$/', $value)) {
                    $code = $value;
                }
            }

            return true;
        });

        return $code;
    }

    private function countryId(): int
    {
        return (int) $this->row('countries', 'id');
    }

    /** The first row of a lookup table; one is made (required columns only) when it is empty. */
    private function row(string $table, string $column): mixed
    {
        if (!DB::table($table)->exists()) {
            $row = [];
            foreach (DB::select("show columns from {$table}") as $field) {
                if ($field->Null === 'NO' && $field->Default === null && $field->Extra === '') {
                    $row[$field->Field] = preg_match('/int|decimal|double/', $field->Type) ? 1 : 'Test';
                }
            }
            DB::table($table)->insert(array_merge($row, ['uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]));
        }

        return DB::table($table)->value($column);
    }

    private function user(string $role): User
    {
        $user = User::create([
            'name' => 'User '.$role, 'email' => Str::random(10).'@example.com',
            'password' => bcrypt('secret-password'), 'active' => true, 'email_verified_at' => now(),
        ]);
        $user->assignRole(Role::findByName($role, 'api'));

        return $user->fresh();
    }

    private function project(User $owner, array $attributes): string
    {
        DB::table('projects')->insert($attributes + [
            'uuid' => $uuid = (string) Str::uuid(), 'title' => 'Logo', 'description' => 'Test', 'min_price' => 100, 'max_price' => 200,
            'time' => 5, 'status' => 'pending', 'is_approved' => false, 'user_id' => $owner->id, 'category_id' => 1, 'sub_category_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $uuid;
    }

    private function servicePayload(int $files): array
    {
        $uuids = [];
        foreach (['categories', 'sub_categories', 'features'] as $table) {
            $uuids[$table] = $this->row($table, 'uuid');
        }

        return [
            'title' => 'Logo design', 'description' => 'Test', 'type' => 'one_time',
            'category_id' => $uuids['categories'], 'sub_category_id' => $uuids['sub_categories'],
            'attachments' => array_map(fn ($i) => UploadedFile::fake()->create("p$i.png", 10, 'image/png'), range(1, $files)),
            'new_skills' => ['Branding'],
            'packages' => [['price' => 100, 'days' => 3, 'unlimited_revisions' => 1, 'feature_ids' => [$uuids['features']]]],
        ];
    }
}

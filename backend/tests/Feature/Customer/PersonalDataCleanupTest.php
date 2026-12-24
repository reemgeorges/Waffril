<?php

namespace Tests\Feature\Customer;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\AdminAuditLog;
use App\Models\Branch;
use App\Models\DeviceToken;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\Otp;
use App\Models\PlusRequest;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Customer\Auth\CustomerAuthService;
use App\Services\Customer\CustomerAccountService;
use App\Services\Customer\CustomerOrderBlockService;
use App\Services\Driver\DriverTripService;
use App\Services\Messaging\FakeTextGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

/**
 * WAFFRLI (2026-12-24, phase 6) — automatic removal of closed accounts'
 * personal data. Synthetic customers only. The race on real MySQL row locks
 * is in PersonalDataCleanupConcurrencyTest.
 */
class PersonalDataCleanupTest extends AdminPanelTestCase
{
    use RefreshDatabase;
    use WaffrliFixtures;

    private const COMMAND = 'waffrli:anonymize-closed-accounts';

    /** Text planted in every place that holds personal data. */
    private const SECRET = 'SECRET-PERSON';

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->travelTo(now()->startOfDay()->addHours(9));
        $this->branch = $this->branch($this->store(), $this->city());
        config(['waffrli.customer.personal_data_cleanup.enabled' => true]);
    }

    /** A customer with something in every store of personal data, and one delivered order. */
    private function person(): array
    {
        $user = $this->customer();
        $avatar = "avatars/{$user->id}/photo.jpg";
        Storage::disk('public')->put($avatar, 'x');
        $user->forceFill(['first_name' => self::SECRET, 'last_name' => self::SECRET, 'name' => self::SECRET, 'email' => 'secret-person-'.$user->id.'@example.test',
            'avatar' => $avatar, 'suspension_reason' => self::SECRET])->save();
        UserAddress::create(['user_id' => $user->id, 'city_id' => $this->branch->city_id, 'label' => self::SECRET, 'address_line' => self::SECRET, 'lat' => 33.51, 'lng' => 36.31, 'is_default' => true]);

        $driver = $this->driver($this->branch->city);
        $order = $this->order($user, $this->branch, '10', ['status' => OrderStatus::Delivered, 'driver' => $driver]);
        $photo = "delivery-proofs/{$order->id}/p.jpg";
        Storage::disk('local')->put($photo, 'x');
        Order::query()->whereKey($order->id)->update(['delivery_address' => json_encode(['line' => self::SECRET]), 'customer_notes' => self::SECRET, 'delivery_photo_path' => $photo]);
        DB::table('order_items')->where('order_id', $order->id)->update(['notes' => self::SECRET]);
        OrderCancellationRequest::create(['order_id' => $order->id, 'customer_note' => self::SECRET])->forceFill(['status' => 'rejected'])->save();
        DB::table('order_status_histories')->insert([
            ['order_id' => $order->id, 'to_status' => 'pending', 'actor_type' => 'customer', 'actor_id' => $user->id, 'note' => self::SECRET, 'created_at' => now()],
            ['order_id' => $order->id, 'to_status' => 'accepted', 'actor_type' => 'admin', 'actor_id' => 1, 'note' => 'staff note', 'created_at' => now()],
        ]);
        PlusRequest::create(['user_id' => $user->id, 'type' => PlusRequest::TYPE_CUSTOM, 'customer_note' => self::SECRET, 'source' => 'customer', 'status' => 'pending']);
        DB::table('order_ratings')->insert(['order_id' => $order->id, 'user_id' => $user->id, 'rating' => 5, 'comment' => self::SECRET, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('favorites')->insert(['user_id' => $user->id, 'product_id' => $order->items()->value('product_id'), 'created_at' => now()]);
        DB::table('carts')->insert(['user_id' => $user->id, 'branch_id' => $this->branch->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'order.accepted', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'data' => '{}', 'created_at' => now()]);
        DeviceToken::create(['tokenable_type' => $user->getMorphClass(), 'tokenable_id' => $user->id, 'token' => 'fcm-'.$user->id, 'platform' => 'android', 'device_name' => self::SECRET]);
        $user->createToken('app');

        $trip = DriverTrip::create(['driver_id' => $driver->id, 'status' => DriverTrip::STATUS_COMPLETED, 'start_source' => 'office', 'started_at' => now(), 'completed_at' => now()]);
        $points = [['type' => 'store', 'order_id' => $order->id, 'lat' => 33.5, 'lng' => 36.3], ['type' => 'customer', 'order_id' => $order->id, 'lat' => 33.51, 'lng' => 36.31]];
        $trip->forceFill(['stops' => $points, 'segments' => [['from' => $points[0], 'to' => $points[1], 'kind' => 'store_to_customer', 'estimated_m' => 1500, 'source' => 'osrm']],
            'actual_distance_m' => 1400, 'payable_distance_m' => 1400, 'earnings_amount' => '1900', 'total_amount' => '1900', 'pay_policy' => ['per_km' => '1000'],
            'settlement_status' => DriverTrip::SETTLEMENT_PENDING])->save();
        DriverTripOrder::create(['driver_trip_id' => $trip->id, 'order_id' => $order->id, 'sequence' => 1, 'attached_at' => now(), 'outcome' => 'delivered']);

        return [$user->fresh(), $order->fresh(), $trip->fresh()];
    }

    private function close(User $user): User
    {
        app(CustomerAuthService::class)->requestDeletion($user);

        return $this->reload($user);
    }

    private function reload(User $user): User
    {
        return User::withTrashed()->findOrFail($user->id);
    }

    private function cleanup(array $options = []): string
    {
        $code = Artisan::call(self::COMMAND, $options);
        $output = Artisan::output(); // can be read once
        $this->assertSame(0, $code, $output);

        return $output;
    }

    /** Everything financial or relational that must survive, byte for byte. */
    private function financial(User $user): array
    {
        $orders = Order::query()->where('user_id', $user->id)->pluck('id');
        $without = fn ($rows, array $columns) => $rows->map(fn ($row) => array_diff_key((array) $row, array_flip($columns)))->all();

        return [
            $without(DB::table('orders')->where('user_id', $user->id)->get(), ['delivery_address', 'delivery_lat', 'delivery_lng', 'customer_notes', 'user_address_id', 'updated_at', 'delivery_photo_path']),
            $without(DB::table('order_items')->whereIn('order_id', $orders)->get(), ['notes']),
            DB::table('order_payments')->whereIn('order_id', $orders)->get()->all(),
            DB::table('wallets')->where('user_id', $user->id)->get()->all(),
            $without(DB::table('driver_trips')->get(), ['stops', 'segments']),
            DB::table('driver_trip_orders')->get()->all(),
        ];
    }

    /** Every table and stored file that still contains the planted text. @return list<string> */
    private function leaks(): array
    {
        $found = [];
        foreach (DB::connection()->getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            foreach (DB::table($table)->get() as $row) {
                if (str_contains(json_encode($row), self::SECRET) || str_contains(json_encode($row), 'secret-person')) {
                    $found[] = $table;
                }
            }
        }

        return array_values(array_unique($found));
    }

    public function test_it_is_off_by_default_and_the_preview_never_writes(): void
    {
        $this->assertFalse((require config_path('waffrli.php'))['customer']['personal_data_cleanup']['enabled'], 'Off until the owner approves.');
        [$user] = $this->person();
        $this->close($user);
        $this->travel(31)->days();
        config(['waffrli.customer.personal_data_cleanup.enabled' => false]);
        $before = $this->reload($user)->getAttributes();

        $this->assertStringContainsString('Nothing changed', $this->cleanup());
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            $writes += preg_match('/^\s*(insert|update|delete)/i', $query->sql);
        });
        $preview = $this->cleanup(['--dry-run' => true]);
        $this->assertSame(0, $writes, 'The preview reads only.');
        $this->assertStringContainsString('Would anonymize 1 account(s)', $preview);
        foreach (['addresses', 'orders', 'notifications', 'device_tokens', 'trip_coordinates', 'avatar_files'] as $item) {
            $this->assertStringContainsString('Would remove: '.$item, $preview);
        }
        $this->assertStringNotContainsString(self::SECRET, $preview);
        $this->assertSame($before, $this->reload($user)->getAttributes());
    }

    public function test_personal_data_is_removed_everywhere_and_financial_records_stay(): void
    {
        [$user, $order, $trip] = $this->person();
        $phone = $user->phone;
        [$other] = $this->person(); // another customer, still active: must not change
        $this->close($user);
        Log::spy();
        $this->travel(31)->days();
        $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => $phone])->assertOk();
        $this->assertTrue(Otp::query()->whereNull('verifiable_id')->exists());
        $financial = $this->financial($user);
        $othersOrder = DB::table('orders')->where('user_id', $other->id)->get()->all();
        $othersProfile = $this->reload($other)->getAttributes();

        $output = $this->cleanup(['-v' => true]);

        $gone = $this->reload($user);
        $this->assertNotNull($gone->anonymized_at);
        $this->assertSame([null, null, null, null, null], [$gone->phone, $gone->first_name, $gone->avatar, $gone->suspension_reason, $gone->phone_verified_at]);
        $this->assertEquals($financial, $this->financial($user), 'Orders, payments, wallet and trips keep every financial value.');
        $this->assertSame(['redacted' => true], $order->fresh()->delivery_address);
        $this->assertSame([], Storage::disk('public')->allFiles("avatars/{$user->id}"));
        foreach (['user_addresses', 'favorites', 'carts'] as $table) {
            $this->assertSame(0, DB::table($table)->where('user_id', $user->id)->count(), $table);
        }
        $this->assertSame([0, 0, 0], [DeviceToken::query()->where('tokenable_id', $user->id)->count(), $gone->tokens()->count(), Otp::query()->count()]);
        $this->assertSame(0, DB::table('notifications')->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)->count());
        $this->assertSame('staff note', DB::table('order_status_histories')->where('order_id', $order->id)->where('actor_type', 'admin')->value('note'));

        // The trip keeps distances and pay, not where the customer lives; it cannot be recalculated from missing points.
        $stops = $trip->fresh()->stops;
        $this->assertSame([33.5, null], [$stops[0]['lat'], $stops[1]['lat']]);
        $this->assertNull($trip->fresh()->segments[0]['to']['lat']);
        $this->assertSame(1500, $trip->fresh()->segments[0]['estimated_m']);
        try {
            app(DriverTripService::class)->recalculate($trip->fresh(), $this->superAdmin());
            $this->fail('A trip without its points must not be recalculated.');
        } catch (BusinessRuleException $e) {
            $this->assertSame(409, $e->getStatus());
        }

        // The other customer is untouched.
        $this->assertSame($othersProfile, $this->reload($other)->getAttributes());
        $this->assertEquals($othersOrder, DB::table('orders')->where('user_id', $other->id)->get()->all());
        $this->assertNotEmpty(Storage::disk('public')->allFiles("avatars/{$other->id}"));

        // Audit, output and log: ids and counts only.
        $audit = AdminAuditLog::query()->where('action', 'customer.anonymized')->sole();
        $this->assertSame([null, true], [$audit->admin_id, $audit->properties['automatic']]);
        $this->assertGreaterThan(10, $audit->properties['erased']);
        foreach ([$output, json_encode($audit->properties)] as $text) {
            $this->assertStringNotContainsString(self::SECRET, $text);
            $this->assertStringNotContainsString(ltrim($phone, '+'), $text);
        }
        Log::shouldHaveReceived('log')->withArgs(fn ($level, $message, $context = []) => $level === 'warning' && $message === 'personal_data_cleanup.finished'
            && $context['anonymized'] === 1 && ! str_contains(json_encode($context), ltrim($phone, '+')))->once();
    }

    public function test_no_table_keeps_the_customers_text_once_the_optional_categories_are_enabled(): void
    {
        [$user, $order] = $this->person();
        $this->close($user);
        $this->travel(31)->days();
        $this->cleanup();
        // Default: rating comments and delivery photos wait for the owner's decision.
        $this->assertSame(['order_ratings'], $this->leaks());
        Storage::disk('local')->assertExists($order->delivery_photo_path);

        config(['waffrli.customer.personal_data_cleanup.erase_rating_comments' => true, 'waffrli.customer.personal_data_cleanup.erase_delivery_photos' => true]);
        $this->assertStringContainsString('leftovers of 1 older account(s)', $this->cleanup(['--repair' => true]));
        $this->assertSame([], $this->leaks());
        Storage::disk('local')->assertMissing($order->delivery_photo_path);
        $this->assertSame(5, (int) DB::table('order_ratings')->where('order_id', $order->id)->value('rating'), 'The rating itself stays.');
        $this->assertStringContainsString('leftovers of 0 older account(s)', $this->cleanup(['--repair' => true]));
    }

    public function test_an_account_restored_before_the_deadline_is_never_processed(): void
    {
        [$user] = $this->person();
        $phone = $user->phone;
        $this->close($user);
        // Near the deadline: 29 days, 23 hours and 58 minutes later.
        $this->travelTo($this->reload($user)->recovery_until->copy()->subMinutes(2));
        $this->assertStringContainsString('Anonymized 0 account(s)', $this->cleanup());
        $this->postJson('/api/v1/customer/auth/recovery/request', ['phone' => $phone])->assertOk();
        preg_match('/\b(\d{6})\b/', FakeTextGateway::last($phone)['message'], $code);
        $this->postJson('/api/v1/customer/auth/recovery/verify', ['phone' => $phone, 'code' => $code[1]])->assertOk();

        $this->travel(40)->days();
        $this->assertStringContainsString('Anonymized 0 account(s)', $this->cleanup());
        $restored = $this->reload($user);
        $this->assertSame([false, null, self::SECRET, $phone], [$restored->trashed(), $restored->anonymized_at, $restored->first_name, $restored->phone]);
        $this->assertSame(1, $restored->addresses()->count());
    }

    public function test_the_deadline_and_the_extra_delay_are_respected_to_the_second(): void
    {
        [$user] = $this->person();
        $deadline = $this->close($user)->recovery_until->copy();
        config(['waffrli.customer.personal_data_cleanup.delay_days' => 7]);
        foreach ([$deadline->copy()->subSecond(), $deadline->copy()->addDay(), $deadline->copy()->addDays(7)->subSecond()] as $tooEarly) {
            $this->travelTo($tooEarly);
            $this->cleanup();
            $this->assertSame(['recovery_window'], app(CustomerAccountService::class)->anonymizeExpired($user->id, 7)['blockers']);
            $this->assertNull($this->reload($user)->anonymized_at);
        }
        $this->travelTo($deadline->copy()->addDays(7));
        $this->cleanup();
        $this->assertNotNull($this->reload($user)->anonymized_at);
    }

    /** The account list was read, then the customer recovered the account before its turn came. */
    public function test_a_restoration_between_selection_and_processing_wins_and_the_opposite_is_refused(): void
    {
        [$first] = $this->person();
        [$second] = $this->person();
        $this->close($first);
        $this->close($second);
        $this->travel(31)->days();
        $accounts = app(CustomerAccountService::class);
        $selected = $accounts->expiredAccounts()->pluck('id')->all();
        $this->assertSame([$first->id, $second->id], $selected);
        $this->reload($second)->restore();
        User::query()->whereKey($second->id)->update(['recovery_until' => null]);

        $this->assertSame([], $accounts->anonymizeExpired($first->id)['blockers']);
        $this->assertSame(['blockers' => ['not_deleted'], 'erased' => []], $accounts->anonymizeExpired($second->id));
        $this->assertSame(self::SECRET, $this->reload($second)->first_name);

        // Recovery after the cleanup finds no account: 409 for the row, nothing revealed by the API.
        $this->postJson('/api/v1/customer/auth/recovery/request', ['phone' => $first->phone])->assertOk()->assertJsonPath('data.channel', null);
        $this->assertTrue($this->reload($first)->trashed());
    }

    public function test_repeated_scheduled_runs_change_nothing_more(): void
    {
        [$user] = $this->person();
        $this->close($user);
        $this->travel(31)->days();
        $this->cleanup();
        $after = $this->reload($user)->getAttributes();
        $this->travel(1)->days();
        $this->assertStringContainsString('Anonymized 0 account(s)', $this->cleanup());
        $this->assertSame(['already_anonymized'], app(CustomerAccountService::class)->anonymizeExpired($user->id)['blockers']);
        $this->assertSame($after, $this->reload($user)->getAttributes());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'customer.anonymized')->count());
    }

    public function test_an_interrupted_account_is_left_complete_and_finished_by_the_next_run(): void
    {
        [$broken] = $this->person();
        [$fine] = $this->person();
        $this->close($broken);
        $this->close($fine);
        $this->travel(31)->days();
        $before = $this->reload($broken)->getAttributes();
        $crash = true;
        User::updating(function (User $user) use ($broken, &$crash) { // the last database step of this account fails
            if ($crash && $user->id === $broken->id) {
                throw new \RuntimeException('connection lost near '.self::SECRET);
            }
        });
        Log::spy();
        $this->assertSame(1, Artisan::call(self::COMMAND));
        $this->assertStringNotContainsString(self::SECRET, Artisan::output());
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context = []) => $message === 'personal_data_cleanup.account_failed'
            && $context === ['user_id' => $broken->id, 'exception' => \RuntimeException::class])->once();
        $this->assertSame($before, $this->reload($broken)->getAttributes(), 'Rolled back as a whole.');
        $this->assertSame([1, 1], [UserAddress::withTrashed()->where('user_id', $broken->id)->count(), DB::table('notifications')->where('notifiable_id', $broken->id)->where('type', 'order.accepted')->count()]);
        $this->assertNotEmpty(Storage::disk('public')->allFiles("avatars/{$broken->id}"));
        $this->assertNotNull($this->reload($fine)->anonymized_at, 'One failure does not stop the others.');

        $crash = false;
        $this->cleanup();
        $this->assertNotNull($this->reload($broken)->anonymized_at);
        $this->assertSame([], Storage::disk('public')->allFiles("avatars/{$broken->id}"));
    }

    public function test_open_obligations_keep_the_account_and_do_not_use_up_the_batch(): void
    {
        $admin = $this->superAdmin();
        [$wallet] = $this->person();
        $this->fundWallet($wallet, $this->branch, '5', $admin);
        [$pending] = $this->person();
        [$ready] = $this->person();
        foreach ([$wallet, $pending, $ready] as $user) {
            $this->close($user);
        }
        // The customer flow refuses deletion with an open order; an order opened by any other way still protects the account.
        $this->order($this->reload($pending), $this->branch, '10');
        $this->travel(31)->days();
        $output = $this->cleanup(['--limit' => 1]);
        $this->assertStringContainsString('Anonymized 1 account(s)', $output);
        foreach (['Kept: wallet_balance', 'Kept: open_orders', 'Kept: pending_payments'] as $reason) {
            $this->assertStringContainsString($reason, $output);
        }
        $this->assertSame([null, null], [$this->reload($wallet)->anonymized_at, $this->reload($pending)->anonymized_at]);
        $this->assertNotNull($this->reload($ready)->anonymized_at);
    }

    public function test_accounts_closed_without_a_recovery_date_are_reported_not_processed(): void
    {
        [$user] = $this->person();
        $user->delete();
        $this->travel(400)->days();
        $output = $this->cleanup();
        $this->assertStringContainsString('Closed without a recovery date', $output);
        $this->assertNull($this->reload($user)->anonymized_at);
    }

    public function test_the_number_can_register_again_as_a_new_empty_customer(): void
    {
        [$user, $order] = $this->person();
        $phone = $user->phone;
        $this->close($user);
        $this->travel(31)->days();
        $this->cleanup();

        $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => $phone])->assertOk();
        preg_match('/\b(\d{6})\b/', FakeTextGateway::last($phone)['message'], $code);
        $registration = $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => $phone, 'code' => $code[1], 'device_id' => 'd1'])
            ->assertOk()->assertJsonPath('data.status', 'registration_required')->json('data.registration_token');
        $token = $this->postJson('/api/v1/customer/auth/register', ['registration_token' => $registration, 'first_name' => 'New', 'last_name' => 'Person', 'device_id' => 'd1'])
            ->assertSuccessful()->json('data.token');
        $newcomer = User::query()->where('phone', $phone)->sole();
        $this->assertNotSame($user->id, $newcomer->id);
        $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/api/v1/customer/orders')->assertOk()->assertJsonCount(0, 'data.orders');
        $this->assertSame($user->id, $order->fresh()->user_id);
    }

    public function test_an_active_ordering_block_keeps_its_number_and_a_lifted_one_does_not(): void
    {
        $admin = $this->superAdmin();
        $blocks = app(CustomerOrderBlockService::class);
        [$active] = $this->person();
        [$lifted] = $this->person();
        $activeBlock = $blocks->blockUser($active, 'abuse', $admin);
        $liftedBlock = $blocks->blockUser($lifted, self::SECRET, $admin);
        $blocks->unblock($liftedBlock, $admin, self::SECRET);
        $this->close($active);
        $this->close($lifted);
        $this->travel(31)->days();
        $this->cleanup();
        $this->assertSame([$activeBlock->phone, 'abuse'], [$activeBlock->fresh()->phone, $activeBlock->fresh()->reason]);
        $this->assertNotNull($blocks->activeForPhone($activeBlock->phone), 'Re-creating the account does not escape the block.');
        $this->assertSame(['erased', 'erased', null], [$liftedBlock->fresh()->phone, $liftedBlock->fresh()->reason, $liftedBlock->fresh()->unblock_reason]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class CustomerAuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/customer';

    private const PASSWORD = 'Synthetic-Test-Password-2026';

    private function makeCustomer(
        string $suffix = '1001',
        string $status = 'Active'
    ): Customer {
        return Customer::create([
            'customer_id' => 'HFL' . $suffix,
            'customer_code' => 'HFL' . $suffix,
            'username' => 'synthetic-' . $suffix,
            'full_name' => 'Synthetic Customer ' . $suffix,
            'email' => 'customer-' . $suffix . '@example.com',
            'password' => Hash::make(self::PASSWORD),
            'status' => $status,
        ]);
    }

    private function login(Customer $customer)
    {
        return $this->postJson(self::BASE . '/login', [
            'username' => $customer->username,
            'password' => self::PASSWORD,
        ]);
    }

    private function token(Customer $customer): string
    {
        return $customer
            ->createToken('synthetic-security-test')
            ->plainTextToken;
    }

    public function test_valid_customer_can_login(): void
    {
        $customer = $this->makeCustomer();

        $response = $this->login($customer);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.customer.id', $customer->id)
            ->assertJsonStructure([
                'data' => ['token', 'customer'],
            ])
            ->assertJsonMissingPath('data.customer.password');

        $token = $response->json('data.token');

        $this->assertNotEmpty($token);
        $this->assertNotNull(
            PersonalAccessToken::findToken($token)
        );

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_issued_customer_token_expires_after_seven_days(): void
    {
        $this->freezeTime();

        $customer = $this->makeCustomer();

        $response = $this->login($customer)->assertOk();

        $token = $response->json('data.token');

        $storedToken = PersonalAccessToken::findToken($token);

        $this->assertNotNull($storedToken);
        $this->assertNotNull($storedToken->expires_at);

        $this->assertSame(
            now()->addDays(7)->toDateTimeString(),
            $storedToken->expires_at->toDateTimeString()
        );

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertOk();

        $this->travel(8)->days();

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_login_with_customer_id(): void
    {
        $customer = $this->makeCustomer();

        $this->postJson(self::BASE . '/login', [
            'username' => $customer->customer_id,
            'password' => self::PASSWORD,
        ])->assertOk()
          ->assertJsonPath('data.customer.id', $customer->id);
    }

    public function test_wrong_password_is_rejected(): void
    {
        $customer = $this->makeCustomer();

        $this->postJson(self::BASE . '/login', [
            'username' => $customer->username,
            'password' => 'incorrect-synthetic-password',
        ])->assertStatus(401);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unknown_customer_is_rejected(): void
    {
        $this->postJson(self::BASE . '/login', [
            'username' => 'nonexistent-synthetic-customer',
            'password' => self::PASSWORD,
        ])->assertStatus(401);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_inactive_customer_cannot_login(): void
    {
        $customer = $this->makeCustomer('1001', 'Inactive');

        $this->login($customer)->assertStatus(401);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_missing_credentials_are_rejected(): void
    {
        $this->postJson(self::BASE . '/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'username',
                'password',
            ]);
    }

    public function test_guest_cannot_access_customer_profile(): void
    {
        $this->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_invalid_token_cannot_access_profile(): void
    {
        $this->withToken('invalid-synthetic-token')
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_authenticated_customer_profile_hides_password(): void
    {
        $customer = $this->makeCustomer();

        $this->withToken($this->token($customer))
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonMissingPath('data.password');
    }

    public function test_inactive_customer_token_is_rejected(): void
    {
        $customer = $this->makeCustomer();

        $token = $this->token($customer);

        $customer->update(['status' => 'Inactive']);

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(403);
    }

    public function test_expired_token_is_rejected(): void
    {
        $customer = $this->makeCustomer();

        $token = $customer->createToken(
            'expired-synthetic-token',
            ['*'],
            now()->subMinute()
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_logout_revokes_customer_token(): void
    {
        $customer = $this->makeCustomer();

        $token = $this->token($customer);
        $otherToken = $this->token($customer);

        $this->withToken($token)
            ->postJson(self::BASE . '/logout')
            ->assertOk();

        $this->assertNull(
            PersonalAccessToken::findToken($token)
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($otherToken)
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_staff_token_cannot_access_customer_api(): void
    {
        $staff = User::create([
            'name' => 'Synthetic Staff',
            'email' => 'staff-test@example.com',
            'password' => Hash::make(self::PASSWORD),
            'role' => 'Super Admin',
            'permissions' => [],
            'is_active' => true,
        ]);

        $token = $staff->createToken(
            'synthetic-staff'
        )->plainTextToken;

        $this->withToken($token)
            ->getJson(self::BASE . '/me')
            ->assertStatus(403);
    }

    public function test_customer_token_cannot_access_staff_dashboard(): void
    {
        $customer = $this->makeCustomer();

        $this->withToken($this->token($customer))
            ->getJson('/api/v1/dashboard')
            ->assertStatus(403);
    }

    public function test_customer_only_receives_own_shipments(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        foreach ([
            [$customerA, 'SYNTHETIC-TRACK-A'],
            [$customerB, 'SYNTHETIC-TRACK-B'],
        ] as [$customer, $tracking]) {
            DB::table('packages')->insert([
                'package_id' => $tracking,
                'code' => $tracking,
                'tracking_number' => $tracking,
                'customer_id' => $customer->customer_id,
                'product_name' => 'Synthetic Package',
                'status' => 'In Transit',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->withToken($this->token($customerA))
            ->getJson(
                self::BASE . '/shipments?customer_id=' .
                $customerB->customer_id
            )
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.tracking_number',
                'SYNTHETIC-TRACK-A'
            )
            ->assertJsonMissing([
                'tracking_number' => 'SYNTHETIC-TRACK-B',
            ]);
    }

    private function makeStaffToken(): string
    {
        $staff = User::create([
            'name' => 'Synthetic Security Admin',
            'email' => 'revocation-admin@example.com',
            'password' => Hash::make(self::PASSWORD),
            'role' => 'Super Admin',
            'permissions' => [],
            'is_active' => true,
        ]);

        return $staff->createToken(
            'synthetic-security-admin'
        )->plainTextToken;
    }

    public function test_password_change_revokes_only_target_customer_tokens(): void
    {
        $customer = $this->makeCustomer('1001');
        $otherCustomer = $this->makeCustomer('1002');

        $oldToken = $this->token($customer);
        $secondToken = $this->token($customer);
        $otherToken = $this->token($otherCustomer);
        $staffToken = $this->makeStaffToken();

        $newPassword = 'New-Synthetic-Password-2026';

        $this->withToken($staffToken)
            ->putJson('/api/v1/customers/' . $customer->id, [
                'full_name' => $customer->full_name,
                'password' => $newPassword,
            ])
            ->assertOk();

        $this->assertTrue(
            Hash::check($newPassword, $customer->fresh()->password)
        );

        $this->assertFalse(
            Hash::check(self::PASSWORD, $customer->fresh()->password)
        );

        $this->assertNull(
            PersonalAccessToken::findToken($oldToken)
        );

        $this->assertNull(
            PersonalAccessToken::findToken($secondToken)
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($otherToken)
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($staffToken)
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($oldToken)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);

        $this->app['auth']->forgetGuards();

        $this->withToken($otherToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $otherCustomer->id);
    }

    public function test_account_deactivation_revokes_customer_tokens(): void
    {
        $customer = $this->makeCustomer();

        $oldToken = $this->token($customer);
        $secondToken = $this->token($customer);
        $staffToken = $this->makeStaffToken();

        $this->withToken($staffToken)
            ->putJson('/api/v1/customers/' . $customer->id, [
                'full_name' => $customer->full_name,
                'status' => 'Inactive',
            ])
            ->assertOk();

        $this->assertSame(
            'Inactive',
            $customer->fresh()->status
        );

        $this->assertNull(
            PersonalAccessToken::findToken($oldToken)
        );

        $this->assertNull(
            PersonalAccessToken::findToken($secondToken)
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($staffToken)
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($oldToken)
            ->getJson(self::BASE . '/me')
            ->assertStatus(401);
    }

    public function test_ordinary_profile_update_preserves_customer_tokens(): void
    {
        $customer = $this->makeCustomer();

        $customerToken = $this->token($customer);
        $staffToken = $this->makeStaffToken();

        $this->withToken($staffToken)
            ->putJson('/api/v1/customers/' . $customer->id, [
                'full_name' => 'Updated Synthetic Customer',
            ])
            ->assertOk();

        $this->assertSame(
            'Updated Synthetic Customer',
            $customer->fresh()->full_name
        );

        $this->assertNotNull(
            PersonalAccessToken::findToken($customerToken)
        );

        $this->assertTrue(
            Hash::check(self::PASSWORD, $customer->fresh()->password)
        );

        $this->app['auth']->forgetGuards();

        $this->withToken($customerToken)
            ->getJson(self::BASE . '/me')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id);
    }

    private function createIsolationPackage(
        Customer $customer,
        string $tracking
    ): void {
        DB::table('packages')->insert([
            'package_id' => $tracking,
            'code' => $tracking,
            'tracking_number' => $tracking,
            'customer_id' => $customer->customer_id,
            'customer_name' => $customer->full_name,
            'product_name' => 'Synthetic Isolation Package',
            'shipping_mode' => 'Land',
            'status' => 'In Transit',
            'total_cbm' => 1.25,
            'total_weight' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_shipment_counts_are_isolated_by_customer(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $this->createIsolationPackage($customerA, 'ISO-COUNT-A1');
        $this->createIsolationPackage($customerA, 'ISO-COUNT-A2');
        $this->createIsolationPackage($customerB, 'ISO-COUNT-B1');

        $this->withToken($this->token($customerA))
            ->getJson(
                self::BASE . '/shipments/counts?customer_id=' .
                $customerB->customer_id
            )
            ->assertOk()
            ->assertJsonPath('data.all', 2)
            ->assertJsonPath('data.in_transit', 2);
    }

    public function test_customer_cannot_read_another_customer_shipment(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $this->createIsolationPackage($customerA, 'ISO-DETAIL-A');
        $this->createIsolationPackage($customerB, 'ISO-DETAIL-B');

        $token = $this->token($customerA);

        $this->withToken($token)
            ->getJson(self::BASE . '/shipments/ISO-DETAIL-A')
            ->assertOk();

        $this->withToken($token)
            ->getJson(self::BASE . '/shipments/ISO-DETAIL-B')
            ->assertStatus(404);

        $this->withToken($token)
            ->getJson(self::BASE . '/shipments/ISO-NONEXISTENT')
            ->assertStatus(404);
    }

    public function test_customer_cannot_track_another_customer_shipment(): void
    {
        $customerA = $this->makeCustomer('1001');
        $customerB = $this->makeCustomer('1002');

        $this->createIsolationPackage($customerA, 'ISO-TRACK-A');
        $this->createIsolationPackage($customerB, 'ISO-TRACK-B');

        $token = $this->token($customerA);

        $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/ISO-TRACK-A/tracking'
            )
            ->assertOk();

        $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/ISO-TRACK-B/tracking'
            )
            ->assertStatus(404);

        $this->withToken($token)
            ->getJson(
                self::BASE . '/shipments/ISO-NONEXISTENT/tracking'
            )
            ->assertStatus(404);
    }

    public function test_login_rate_limit_is_enforced(): void
    {
        $customer = $this->makeCustomer();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::BASE . '/login', [
                'username' => $customer->username,
                'password' => 'incorrect-synthetic-password',
            ])->assertStatus(401);
        }

        $this->login($customer)->assertStatus(429);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}

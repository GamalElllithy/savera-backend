<?php

namespace Tests\Feature\Savera;

use App\Exceptions\SaveraApiException;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Accounts slice: profile, change/forgot/reset password, email
 * normalization, disabled accounts, admin account management.
 * Fixture passwords only; no real credential anywhere.
 */
class AccountsTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function registerPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'عميل تجريبي',
            'email' => 'new-customer@example.test',
            'password' => 'fixture-pass-123',
        ], $overrides);
    }

    public function test_register_normalizes_email_and_phone_and_forces_customer_role(): void
    {
        $response = $this->postJson('/api/v1/auth/register', $this->registerPayload([
            'email' => '  MixedCase@Example.TEST ',
            'phone' => '01550000000',
            'role' => 'admin',
            'disabled_at' => now()->toIso8601String(),
            'email_verified_at' => now()->toIso8601String(),
        ]))->assertCreated()
            ->assertJsonPath('data.email', 'mixedcase@example.test')
            ->assertJsonPath('data.role', 'customer')
            ->assertJsonPath('data.phone', '+201550000000')
            ->assertJsonPath('data.email_verified_at', null)
            ->assertJsonPath('data.disabled_at', null);

        $user = User::query()->find($response->json('data.id'));
        $this->assertSame('customer', $user->role);
        $this->assertNull($user->disabled_at);
        $this->assertNull($user->email_verified_at);
    }

    public function test_register_duplicate_email_different_case_is_validation_error(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registerPayload())->assertCreated();
        $this->postJson('/api/v1/auth/logout')->assertOk();

        $this->postJson('/api/v1/auth/register', $this->registerPayload([
            'email' => 'NEW-CUSTOMER@example.test',
        ]))->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->assertSame(1, User::query()->count());
    }

    public function test_register_password_policy_min_10_letters_and_numbers(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registerPayload(['password' => 'short1']))
            ->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->postJson('/api/v1/auth/register', $this->registerPayload(['password' => 'onlylettershere']))
            ->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->assertSame(0, User::query()->count());
    }

    public function test_login_email_case_and_whitespace_insensitive(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registerPayload())->assertCreated();
        $this->postJson('/api/v1/auth/logout')->assertOk();

        $this->postJson('/api/v1/auth/login', [
            'email' => ' New-Customer@EXAMPLE.test ',
            'password' => 'fixture-pass-123',
        ])->assertOk()->assertJsonPath('data.email', 'new-customer@example.test');
        $this->assertAuthenticated();
    }

    public function test_disabled_account_login_denied_with_generic_error(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['disabled_at' => now()])->save();

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'fixture-password',
        ])->assertStatus(401)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
        $this->assertGuest();
    }

    public function test_disabled_account_live_session_ends_on_account_endpoint(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['disabled_at' => now()])->save();

        $this->actingAs($user)->getJson('/api/v1/account/me')
            ->assertStatus(401)->assertJsonPath('error.code', 'ACCOUNT_DISABLED');
    }

    public function test_logout_idempotent_for_guest_and_double_logout(): void
    {
        $this->postJson('/api/v1/auth/logout')->assertOk()
            ->assertJsonPath('data.logged_out', true);

        $user = $this->makeUser();
        $this->actingAs($user)->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_me_guest_401_and_shape_has_no_credential_fields(): void
    {
        $this->getJson('/api/v1/account/me')->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $user = $this->makeUser();
        $data = $this->actingAs($user)->getJson('/api/v1/account/me')
            ->assertOk()->json('data');
        $this->assertSame($user->email, $data['email']);
        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('remember_token', $data);
    }

    public function test_profile_update_name_phone_and_privilege_fields_ignored(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->patchJson('/api/v1/account/profile', [
            'name' => 'اسم جديد',
            'phone' => '00201550000000',
            'role' => 'admin',
            'disabled_at' => now()->toIso8601String(),
            'email_verified_at' => now()->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.name', 'اسم جديد')
            ->assertJsonPath('data.phone', '+201550000000')
            ->assertJsonPath('data.role', 'customer')
            ->assertJsonPath('data.disabled_at', null)
            ->assertJsonPath('data.email_verified_at', null);

        $this->actingAs($user)->patchJson('/api/v1/account/profile', ['phone' => '12'])
            ->assertStatus(422)->assertJsonValidationErrors(['phone']);
    }

    public function test_email_change_requires_current_password_and_clears_verification(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['email_verified_at' => now()])->save();

        $this->actingAs($user)->patchJson('/api/v1/account/profile', [
            'email' => 'changed@example.test',
        ])->assertStatus(422)->assertJsonValidationErrors(['current_password']);

        $this->actingAs($user)->patchJson('/api/v1/account/profile', [
            'email' => 'changed@example.test', 'current_password' => 'wrong-password',
        ])->assertStatus(422)->assertJsonValidationErrors(['current_password']);

        $this->actingAs($user)->patchJson('/api/v1/account/profile', [
            'email' => 'Changed@Example.test', 'current_password' => 'fixture-password',
        ])->assertOk()
            ->assertJsonPath('data.email', 'changed@example.test')
            ->assertJsonPath('data.email_verified_at', null);

        $this->assertSame(1, AuditLog::query()
            ->where('action', 'account.email_changed')
            ->where('subject_id', $user->id)->count());
    }

    public function test_email_change_to_another_accounts_email_rejected_any_case(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();

        $this->actingAs($user)->patchJson('/api/v1/account/profile', [
            'email' => strtoupper($other->email), 'current_password' => 'fixture-password',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    public function test_change_password_wrong_current_and_weak_new_rejected(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->postJson('/api/v1/account/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-fixture-123', 'password_confirmation' => 'new-fixture-123',
        ])->assertStatus(422)->assertJsonValidationErrors(['current_password']);

        $this->actingAs($user)->postJson('/api/v1/account/password', [
            'current_password' => 'fixture-password',
            'password' => 'weak', 'password_confirmation' => 'weak',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);
    }

    public function test_change_password_success_old_password_stops_working(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->postJson('/api/v1/account/password', [
            'current_password' => 'fixture-password',
            'password' => 'new-fixture-123', 'password_confirmation' => 'new-fixture-123',
        ])->assertOk();
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'account.password_changed')
            ->where('subject_id', $user->id)->count());

        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'fixture-password',
        ])->assertStatus(401);
        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'new-fixture-123',
        ])->assertOk();
    }

    public function test_forgot_password_enumeration_safe_known_unknown_disabled(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $disabled = $this->makeUser();
        $disabled->forceFill(['disabled_at' => now()])->save();

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => strtoupper($user->email)])
            ->assertOk()->json();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.test'])
            ->assertOk()->json();
        $disabledResponse = $this->postJson('/api/v1/auth/forgot-password', ['email' => $disabled->email])
            ->assertOk()->json();

        $this->assertSame($known, $unknown);
        $this->assertSame($known, $disabledResponse);
        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertNotSentTo($disabled, ResetPassword::class);
    }

    public function test_reset_password_with_broker_token_and_token_reuse_rejected(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $token = null;
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();
        Notification::assertSentTo($user, ResetPassword::class,
            function (ResetPassword $notification) use (&$token) {
                $token = $notification->token;

                return true;
            });
        $this->assertNotEmpty($token);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email, 'token' => 'not-the-token',
            'password' => 'reset-fixture-123', 'password_confirmation' => 'reset-fixture-123',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RESET_TOKEN');

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => strtoupper($user->email), 'token' => $token,
            'password' => 'reset-fixture-123', 'password_confirmation' => 'reset-fixture-123',
        ])->assertOk();
        $this->assertGuest(); // reset never auto-logs in
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'account.password_reset')
            ->where('subject_id', $user->id)->count());

        // Token is single-use.
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email, 'token' => $token,
            'password' => 'another-fixture-123', 'password_confirmation' => 'another-fixture-123',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RESET_TOKEN');

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'reset-fixture-123',
        ])->assertOk();
    }

    public function test_reset_password_unknown_email_same_generic_error(): void
    {
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'nobody@example.test', 'token' => 'whatever',
            'password' => 'reset-fixture-123', 'password_confirmation' => 'reset-fixture-123',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RESET_TOKEN');
    }

    public function test_admin_accounts_guest_401_customer_and_staff_403(): void
    {
        $this->getJson('/api/v1/admin/accounts')->assertStatus(401);

        $customer = $this->makeUser('customer');
        $this->actingAs($customer)->getJson('/api/v1/admin/accounts')
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->actingAs($customer)->postJson('/api/v1/admin/accounts', [
            'name' => 'x', 'email' => 'x@example.test', 'role' => 'admin',
        ])->assertStatus(403);

        $staff = $this->makeUser('staff');
        $this->actingAs($staff)->getJson('/api/v1/admin/accounts')->assertStatus(403);
        $this->actingAs($staff)->postJson("/api/v1/admin/accounts/{$customer->id}/disable")
            ->assertStatus(403);
    }

    public function test_admin_list_accounts_role_filter_and_no_credential_fields(): void
    {
        $admin = $this->makeUser('admin');
        $this->makeUser('customer');
        $this->makeUser('staff');

        $all = $this->actingAs($admin)->getJson('/api/v1/admin/accounts')
            ->assertOk()->assertJsonPath('meta.total', 3)->json('data');
        foreach ($all as $row) {
            $this->assertArrayNotHasKey('password', $row);
            $this->assertArrayNotHasKey('remember_token', $row);
        }

        $this->actingAs($admin)->getJson('/api/v1/admin/accounts?role=staff')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.role', 'staff');
    }

    public function test_admin_create_staff_by_invitation_supplied_password_ignored(): void
    {
        Notification::fake();
        $admin = $this->makeUser('admin');

        $created = $this->actingAs($admin)->postJson('/api/v1/admin/accounts', [
            'name' => 'موظف تجريبي',
            'email' => 'Staff@Example.test',
            'role' => 'staff',
            'password' => 'admin-chosen-123',
        ])->assertCreated()
            ->assertJsonPath('data.email', 'staff@example.test')
            ->assertJsonPath('data.role', 'staff')
            ->assertJsonPath('reset_link_sent', true)
            ->json('data');

        $staff = User::query()->find($created['id']);
        Notification::assertSentTo($staff, ResetPassword::class);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'account.created_by_admin')
            ->where('actor_user_id', $admin->id)
            ->where('subject_id', $staff->id)->count());

        // The admin-supplied password is not the account password.
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@example.test', 'password' => 'admin-chosen-123',
        ])->assertStatus(401);
    }

    public function test_admin_create_customer_role_rejected_and_duplicate_email_rejected(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->postJson('/api/v1/admin/accounts', [
            'name' => 'x', 'email' => 'x@example.test', 'role' => 'customer',
        ])->assertStatus(422)->assertJsonValidationErrors(['role']);

        $this->actingAs($admin)->postJson('/api/v1/admin/accounts', [
            'name' => 'x', 'email' => strtoupper($admin->email), 'role' => 'staff',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    public function test_admin_disable_and_reactivate_customer_audited_and_login_blocked(): void
    {
        $admin = $this->makeUser('admin');
        $customer = $this->makeUser('customer');

        $disabled = $this->actingAs($admin)->postJson("/api/v1/admin/accounts/{$customer->id}/disable")
            ->assertOk()->json('data');
        $this->assertNotNull($disabled['disabled_at']);
        // Idempotent second disable: still 200, still one audit row.
        $this->actingAs($admin)->postJson("/api/v1/admin/accounts/{$customer->id}/disable")
            ->assertOk();
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'account.disabled')
            ->where('actor_user_id', $admin->id)
            ->where('subject_id', $customer->id)->count());

        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', [
            'email' => $customer->email, 'password' => 'fixture-password',
        ])->assertStatus(401);

        $this->actingAs($admin)->postJson("/api/v1/admin/accounts/{$customer->id}/reactivate")
            ->assertOk()->assertJsonPath('data.disabled_at', null);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'account.reactivated')
            ->where('subject_id', $customer->id)->count());

        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->postJson('/api/v1/auth/login', [
            'email' => $customer->email, 'password' => 'fixture-password',
        ])->assertOk();
    }

    public function test_admin_cannot_disable_self_or_change_own_role(): void
    {
        $admin = $this->makeUser('admin');
        $this->makeUser('admin');

        $this->actingAs($admin)->postJson("/api/v1/admin/accounts/{$admin->id}/disable")
            ->assertStatus(422)->assertJsonPath('error.code', 'CANNOT_DISABLE_SELF');
        $this->actingAs($admin)->patchJson("/api/v1/admin/accounts/{$admin->id}/role", [
            'role' => 'customer',
        ])->assertStatus(422)->assertJsonPath('error.code', 'CANNOT_CHANGE_OWN_ROLE');
        $this->assertNull($admin->refresh()->disabled_at);
        $this->assertSame('admin', $admin->role);
    }

    public function test_admin_role_change_audited(): void
    {
        $admin = $this->makeUser('admin');
        $customer = $this->makeUser('customer');

        $this->actingAs($admin)->patchJson("/api/v1/admin/accounts/{$customer->id}/role", [
            'role' => 'staff',
        ])->assertOk()->assertJsonPath('data.role', 'staff');

        $log = AuditLog::query()->where('action', 'account.role_changed')
            ->where('subject_id', $customer->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('customer', $log->before['role']);
        $this->assertSame('staff', $log->after['role']);
    }

    public function test_last_active_admin_cannot_be_disabled_or_demoted_service_guard(): void
    {
        // Via the API this is unreachable while the actor is an active
        // admin (self-disable is banned first); the service guard is
        // the backstop for concurrent disables and future callers.
        $onlyAdmin = $this->makeUser('admin');
        $actor = $this->makeUser('customer');
        $service = app(AccountService::class);

        try {
            $service->disableAccount($actor, $onlyAdmin);
            $this->fail('disable of last active admin should throw');
        } catch (SaveraApiException $e) {
            $this->assertSame('LAST_ACTIVE_ADMIN', $e->errorCode);
        }

        try {
            $service->changeRole($actor, $onlyAdmin, 'staff');
            $this->fail('demotion of last active admin should throw');
        } catch (SaveraApiException $e) {
            $this->assertSame('LAST_ACTIVE_ADMIN', $e->errorCode);
        }

        $this->assertNull($onlyAdmin->refresh()->disabled_at);
        $this->assertSame('admin', $onlyAdmin->role);
    }

    public function test_admin_password_reset_trigger_sends_link_and_audits_without_token(): void
    {
        Notification::fake();
        $admin = $this->makeUser('admin');
        $customer = $this->makeUser('customer');

        $response = $this->actingAs($admin)
            ->postJson("/api/v1/admin/accounts/{$customer->id}/password-reset")
            ->assertOk()->assertJsonPath('reset_link_sent', true);
        $this->assertStringNotContainsString('token', $response->getContent());

        Notification::assertSentTo($customer, ResetPassword::class);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'account.password_reset_requested_by_admin')
            ->where('actor_user_id', $admin->id)
            ->where('subject_id', $customer->id)->count());
    }

    public function test_admin_account_not_found_404(): void
    {
        $admin = $this->makeUser('admin');
        $this->actingAs($admin)->postJson('/api/v1/admin/accounts/999999/disable')
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_staff_can_login_via_customer_endpoint_but_gains_no_admin_api(): void
    {
        // Documented decision: same user table/guard; admin surfaces
        // re-check role per route, so this session is not a backdoor.
        $staff = $this->makeUser('staff');

        $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email, 'password' => 'fixture-password',
        ])->assertOk()->assertJsonPath('data.role', 'staff');

        $this->getJson('/api/v1/admin/accounts')->assertStatus(403);
        $this->getJson('/api/v1/account/me')->assertOk()
            ->assertJsonPath('data.role', 'staff');
    }
}

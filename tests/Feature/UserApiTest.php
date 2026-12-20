<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ChartAccount;
use App\Models\ShopBranchIntegration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_creates_a_viewer_with_a_profile_and_token(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Juan Dela Cruz',
            'username' => 'juan.cruz',
            'email' => 'juan@example.test',
            'password' => 'Secure123',
            'password_confirmation' => 'Secure123',
            'role' => User::ROLE_SUPER_ADMIN,
            'is_active' => false,
            'device_name' => 'web-registration',
            'profile' => [
                'first_name' => 'Juan',
                'last_name' => 'Dela Cruz',
                'country' => 'ph',
            ],
        ])->assertCreated()
            ->assertJsonStructure(['token', 'user'])
            ->assertJsonPath('user.role', User::ROLE_VIEWER)
            ->assertJsonPath('user.is_active', true)
            ->assertJsonPath('user.profile.country', 'PH')
            ->assertJsonMissingPath('user.password');

        $this->assertDatabaseHas('users', [
            'id' => $response->json('user.id'),
            'role' => User::ROLE_VIEWER,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $response->json('user.id'),
            'name' => 'web-registration',
        ]);
    }

    public function test_registration_validates_unique_credentials_and_password_confirmation(): void
    {
        User::factory()->create([
            'username' => 'existing.user',
            'email' => 'existing@example.test',
        ]);

        $this->postJson('/api/register', [
            'name' => 'Duplicate User',
            'username' => 'existing.user',
            'email' => 'existing@example.test',
            'password' => 'Secure123',
            'password_confirmation' => 'Different123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['username', 'email', 'password']);
    }

    public function test_super_admin_can_create_a_user_with_credentials_and_profile(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]));

        $response = $this->postJson('/api/users', [
            'name' => 'Maria Santos',
            'username' => 'maria.santos',
            'email' => 'maria@example.test',
            'password' => 'Secure123',
            'password_confirmation' => 'Secure123',
            'role' => User::ROLE_ACCOUNTANT,
            'profile' => [
                'first_name' => 'Maria',
                'last_name' => 'Santos',
                'phone' => '+63 917 123 4567',
                'department' => 'Finance',
                'country' => 'ph',
            ],
        ])->assertCreated()
            ->assertJsonPath('username', 'maria.santos')
            ->assertJsonPath('role', User::ROLE_ACCOUNTANT)
            ->assertJsonPath('profile.department', 'Finance')
            ->assertJsonPath('profile.country', 'PH')
            ->assertJsonMissingPath('password');

        $user = User::findOrFail($response->json('id'));
        $this->assertTrue(Hash::check('Secure123', $user->password));
        $this->assertDatabaseHas('user_profiles', [
            'user_id' => $user->id,
            'first_name' => 'Maria',
            'last_name' => 'Santos',
        ]);
    }

    public function test_non_super_admin_cannot_manage_users(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));

        $this->getJson('/api/users')
            ->assertForbidden()
            ->assertJsonPath('message', 'This action requires a super administrator.');
    }

    public function test_user_can_login_with_username_or_existing_email_field(): void
    {
        $user = User::factory()->create([
            'username' => 'super.accounting',
            'email' => 'super@example.test',
            'password' => 'Secure123',
            'role' => User::ROLE_SUPER_ADMIN,
        ]);
        $user->profile()->create(['job_title' => 'Super Administrator']);

        $this->postJson('/api/login', [
            'login' => 'super.accounting',
            'password' => 'Secure123',
        ])->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.profile.job_title', 'Super Administrator')
            ->assertJsonStructure(['token']);

        $this->postJson('/api/login', [
            'email' => 'super@example.test',
            'password' => 'Secure123',
        ])->assertOk()->assertJsonPath('user.id', $user->id);

        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_baking_store_session_can_be_exchanged_for_a_linked_accounting_user(): void
    {
        config(['services.bakingstore.api_url' => 'http://bakingstore.test/api']);
        Http::fake([
            'http://bakingstore.test/api/user' => Http::response([
                'id' => 73,
                'name' => 'Linked Operator',
                'email' => 'linked@example.test',
                'status' => 0,
            ]),
        ]);
        $user = User::factory()->create([
            'email' => 'linked@example.test',
            'is_active' => true,
        ]);

        $response = $this->withToken('12|valid-baking-store-token')
            ->postJson('/api/integrations/bakingstore/session')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonStructure(['token', 'user']);

        Http::assertSent(fn ($request) => $request->url() === 'http://bakingstore.test/api/user'
            && $request->hasHeader('Authorization', 'Bearer 12|valid-baking-store-token'));
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'bakingstore-frontend',
        ]);
        $this->assertNotNull($user->fresh()->last_login_at);

        $this->withToken($response->json('token'))
            ->postJson('/api/logout')
            ->assertNoContent();
    }

    public function test_baking_store_session_uses_the_mapped_branch_api_url(): void
    {
        config(['services.bakingstore.api_url' => 'http://commonwealth.test/api']);
        Http::fake([
            'http://caloocan.test/api/user' => Http::response([
                'id' => 88,
                'name' => 'Caloocan Operator',
                'email' => 'caloocan.operator@example.test',
                'status' => 0,
            ]),
            '*' => Http::response([], 401),
        ]);

        $inventory = ChartAccount::create(['code' => 'CAL-INV', 'name' => 'Caloocan inventory', 'type' => 'asset']);
        $dueFrom = ChartAccount::create(['code' => 'CAL-DF', 'name' => 'Caloocan due from', 'type' => 'asset']);
        $dueTo = ChartAccount::create(['code' => 'CAL-DT', 'name' => 'Caloocan due to', 'type' => 'liability']);
        $branch = Branch::create([
            'code' => 'MDR-CALOOCAN',
            'name' => 'MDR Caloocan',
            'inventory_account_id' => $inventory->id,
            'due_from_account_id' => $dueFrom->id,
            'due_to_account_id' => $dueTo->id,
            'is_active' => true,
        ]);
        ShopBranchIntegration::create([
            'branch_id' => $branch->id,
            'source_key' => 'bakingstore-branch-2',
            'display_name' => 'MDR Caloocan',
            'external_branch_id' => 8,
            'api_base_url' => 'http://caloocan.test/api',
            'is_active' => true,
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer caloocan-token',
            'X-Accounting-Source' => 'bakingstore-branch-2',
            'X-External-Branch-Id' => '8',
        ])->postJson('/api/integrations/bakingstore/session')
            ->assertOk()
            ->assertJsonPath('user.email', 'caloocan.operator@example.test');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'http://caloocan.test/api/user'
            && $request->hasHeader('Authorization', 'Bearer caloocan-token'));
    }

    public function test_baking_store_session_exchange_rejects_invalid_session_and_provisions_unlinked_user(): void
    {
        config(['services.bakingstore.api_url' => 'http://bakingstore.test/api']);
        Http::fake([
            'http://bakingstore.test/api/user' => Http::sequence()
                ->push([], 401)
                ->push([
                    'email' => 'not-linked@example.test',
                    'status' => 0,
                ]),
        ]);

        $this->withToken('invalid')->postJson('/api/integrations/bakingstore/session')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Your Baking Store session is no longer valid.');

        $this->withToken('valid-but-unlinked')->postJson('/api/integrations/bakingstore/session')
            ->assertOk()
            ->assertJsonPath('user.email', 'not-linked@example.test')
            ->assertJsonPath('user.role', User::ROLE_VIEWER);

        $this->assertDatabaseHas('users', [
            'email' => 'not-linked@example.test',
            'role' => User::ROLE_VIEWER,
            'is_active' => true,
        ]);
    }

    public function test_baking_store_session_exchange_does_not_reactivate_disabled_accounting_user(): void
    {
        config(['services.bakingstore.api_url' => 'http://bakingstore.test/api']);
        Http::fake([
            'http://bakingstore.test/api/user' => Http::response([
                'email' => 'disabled-link@example.test',
                'status' => 0,
            ]),
        ]);
        User::factory()->create([
            'email' => 'disabled-link@example.test',
            'is_active' => false,
        ]);

        $this->withToken('valid-disabled-link')->postJson('/api/integrations/bakingstore/session')
            ->assertForbidden()
            ->assertJsonPath('message', 'The linked Central Accounting user is inactive.');
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::factory()->create([
            'username' => 'disabled.user',
            'password' => 'Secure123',
            'is_active' => false,
        ]);

        $this->postJson('/api/login', [
            'login' => 'disabled.user',
            'password' => 'Secure123',
        ])->assertUnprocessable()->assertJsonValidationErrors('login');
    }

    public function test_authenticated_user_can_logout_and_revoke_the_current_token(): void
    {
        $user = User::factory()->create([
            'username' => 'logout.user',
            'email' => 'logout@example.test',
            'password' => 'Secure123',
        ]);

        $token = $this->postJson('/api/login', [
            'login' => 'logout.user',
            'password' => 'Secure123',
            'device_name' => 'logout-test',
        ])->assertOk()->json('token');

        $this->withToken($token)->postJson('/api/logout')->assertNoContent();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'logout-test',
        ]);
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/users')->assertUnauthorized();
    }

    public function test_last_active_super_admin_cannot_be_demoted_deactivated_or_deleted(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        Sanctum::actingAs($superAdmin);

        $this->putJson("/api/users/{$superAdmin->id}", ['role' => User::ROLE_ADMIN])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->putJson("/api/users/{$superAdmin->id}", ['is_active' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->deleteJson("/api/users/{$superAdmin->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user');
    }

    public function test_super_admin_can_update_profile_and_delete_another_user(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $user = User::factory()->create();
        $user->profile()->create(['department' => 'Operations']);
        Sanctum::actingAs($superAdmin);

        $this->putJson("/api/users/{$user->id}", [
            'role' => User::ROLE_VIEWER,
            'profile' => ['department' => 'Audit', 'job_title' => 'Reviewer'],
        ])->assertOk()
            ->assertJsonPath('role', User::ROLE_VIEWER)
            ->assertJsonPath('profile.department', 'Audit');

        $this->deleteJson("/api/users/{$user->id}")->assertNoContent();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('user_profiles', ['user_id' => $user->id]);
    }
}

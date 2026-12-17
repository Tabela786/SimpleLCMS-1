<?php

namespace Tests;

use App\Models\ConflictCheck;
use App\Models\Contact;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Support\DefaultRoles;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            PreventRequestForgery::class,
        ]);

        config(['inertia.testing.ensure_pages_exist' => false]);

        $this->seedRolesAndPermissions();
    }

    protected function seedRolesAndPermissions(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Mirrors production (RolePermissionSeeder): the lawyer working set.
        // Visibility still comes from matter assignment and money visibility
        // from the two grants below — permissions unlock modules, assignment
        // unlocks records. Tests needing other vocabulary rows create them
        // on demand via firstOrCreate.
        foreach (array_merge([
            'view_dashboard',
            'view_matters', 'create_matters', 'edit_matters',
            'view_all_matters', 'edit_all_matters', 'delete_all_matters',
            'view_contacts', 'create_contacts', 'edit_contacts',
            'view_time_entries', 'create_time_entries', 'edit_time_entries',
            'create_expenses', 'edit_expenses', 'delete_expenses',
            'view_documents', 'upload_documents',
            'send_letters', 'manage_letter_templates',
            'view_calendar', 'create_events', 'edit_events',
            'view_tasks', 'create_tasks', 'edit_tasks',
            'post_ledger', 'manage_data_import',
            'approve_client_account_payments',
        ], ['view_finances', 'manage_finances', 'approve_invoices', 'conflicts.clear', 'sign_reconciliation', 'manage_supervision']) as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $superAdmin = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web', 'firm_id' => null]);
        $superAdmin->update(['is_system' => true]);
        $superAdmin->syncPermissions(Permission::all());

        $firmAdmin = Role::firstOrCreate(['name' => 'firm_admin', 'guard_name' => 'web', 'firm_id' => null]);
        $firmAdmin->update(['is_system' => true]);
        $firmAdmin->syncPermissions(Permission::all());

        // Shared template only: real assignment always uses the firm's own
        // row (see assignFirmRole). Single perm definition in DefaultRoles.
        $lawyer = Role::firstOrCreate(['name' => 'lawyer', 'guard_name' => 'web', 'firm_id' => null]);
        $lawyer->update(['is_system' => true]);
        $lawyer->syncPermissions(DefaultRoles::LAWYER_PERMISSIONS);
    }

    /**
     * Assign a role by ID, preferring the user's own firm row: with per-firm
     * role rows in play, bare-name assignment could attach another firm's
     * row (Spatie resolves by name globally). Falls back to the shared row
     * for built-ins when the firm has none (e.g. super_admin users).
     */
    protected function assignFirmRole(User $user, string $name): void
    {
        $role = Role::where('name', $name)
            ->where('guard_name', 'web')
            ->where(fn ($q) => $q
                ->where('firm_id', $user->firm_id)
                ->orWhereNull('firm_id'))
            ->orderByRaw('firm_id IS NULL')
            ->firstOrFail();
        $user->assignRole($role);
    }

    protected function createFirmAndAdmin(array $firmAttrs = [], array $userAttrs = []): array
    {
        $firm = Firm::factory()->create($firmAttrs);
        $admin = User::factory()->firmAdmin()->forFirm($firm)->create($userAttrs);
        $admin->assignRole('firm_admin');

        return [$firm, $admin];
    }

    protected function createFirmAndUser(array $userAttrs = []): array
    {
        $firm = Firm::factory()->create();
        $user = User::factory()->forFirm($firm)->create($userAttrs);
        $role = $user->role;
        if (Role::where('name', $role)->exists()) {
            $this->assignFirmRole($user, $role);
        }

        return [$firm, $user];
    }

    /**
     * Assign a user to a matter (the visibility gate for non-admins).
     */
    protected function assignToMatter(User $user, Matter $matter): void
    {
        $matter->assignees()->syncWithoutDetaching([$user->id]);
    }

    /**
     * Grant financial access. $manage implies view (both flags are set).
     */
    protected function grantFinances(User $user, bool $manage = false): void
    {
        $user->givePermissionTo($manage ? ['view_finances', 'manage_finances'] : ['view_finances']);
    }

    /**
     * A clear check covering one client, so older tests can still open a
     * matter. The check is recorded; it does not search again.
     */
    protected function clearedConflictCheckId(User $user, Contact $contact): string
    {
        $check = ConflictCheck::create([
            'firm_id' => $user->firm_id,
            'contact_id' => $contact->id,
            'performed_by_id' => $user->id,
            'search_term' => $contact->name,
            'search_terms' => [
                'subjects' => [[
                    'name' => $contact->name,
                    'role' => 'client',
                    'contact_id' => $contact->id,
                    'email' => $contact->email,
                    'phone' => $contact->phone,
                ]],
                'contact_ids' => [$contact->id],
            ],
            'matches' => [],
            'result' => 'clear',
            'performed_at' => now(),
        ]);

        return $check->id;
    }

    /**
     * Sign in as someone who has finished two-step login.
     *
     * Existing tests mean "this person is fully signed in". Two-step login
     * is required, so the helper records that setup is done and this session
     * has already presented a code. Pass $withTwoFactor false only when the
     * test is about someone who has not set it up yet.
     */
    protected function actingAsUser(User $user, bool $withTwoFactor = true): static
    {
        if ($withTwoFactor && ! $user->totp_enabled) {
            $user->forceFill([
                'totp_enabled' => true,
                'totp_secret' => $user->totp_secret ?: 'ABCDEFGHIJKLMNOP',
            ])->save();
        }

        // An API call switches the default guard to Sanctum for the rest of
        // this process. Firm pages always sign in on the session guard.
        auth()->shouldUse('web');
        $this->flushHeaders();
        $this->actingAs($user, 'web');
        session(['totp_verified' => true]);

        return $this;
    }
}

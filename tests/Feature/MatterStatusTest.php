<?php

namespace Tests\Feature;

use App\Models\Matter;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers the status values added on top of the original
 * open/pending_court_date/awaiting_client/awaiting_opponent/on_hold/closed/
 * archived set, and the "still counts as an active matter" logic that goes
 * with them.
 */
class MatterStatusTest extends TestCase
{
    use RefreshDatabase;

    /** Every status the database column accepts must also pass validation, or vice versa. */
    public function test_every_declared_status_is_accepted_by_the_database_and_validation(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        foreach (Matter::ALL_STATUSES as $status) {
            $this->actingAsUser($admin)
                ->patch("/matters/{$matter->id}", [
                    'status' => $status,
                    'final_bill_settled' => true,
                    'documents_filed' => true,
                ])
                ->assertRedirect();

            $this->assertDatabaseHas('matters', ['id' => $matter->id, 'status' => $status]);
        }
    }

    public function test_an_unknown_status_is_a_validation_error_not_a_server_error(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        $this->actingAsUser($admin)
            ->patch("/matters/{$matter->id}", ['status' => 'invented_status'])
            ->assertSessionHasErrors('status');
    }

    public function test_new_awaiting_statuses_are_selectable(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        foreach ([
            'awaiting_response',
            'awaiting_third_party',
            'awaiting_respondent_solicitors',
            'awaiting_claimant_solicitors',
        ] as $status) {
            $this->actingAsUser($admin)
                ->patch("/matters/{$matter->id}", ['status' => $status])
                ->assertRedirect();

            $this->assertDatabaseHas('matters', ['id' => $matter->id, 'status' => $status]);
        }
    }

    /**
     * A matter moved into one of the "actively being worked" statuses must
     * keep counting as open everywhere status = 'open' used to be checked
     * literally: the dashboard's open-matters figure, the invoice-creation
     * matter picker, and the reports page's default filter. Otherwise a
     * matter disappears from all three the moment someone gives it a more
     * specific status, despite nothing about the work actually changing.
     */
    public function test_actively_working_statuses_still_count_as_open(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        foreach (Matter::ACTIVE_STATUSES as $status) {
            $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => $status, 'name' => "Matter ({$status})"]);

            $this->actingAsUser($admin)->get('/dashboard')
                ->assertInertia(fn ($page) => $page->where('stats.open_matters', fn ($count) => $count >= 1));

            $this->actingAsUser($admin)->get('/billing/create')
                ->assertInertia(fn ($page) => $page->has('matters', fn ($matters) => $matters
                    ->where('0.id', $matter->id)
                    ->etc()));

            $matter->delete();
        }
    }

    /**
     * Open vs closed is a two-bucket model: only closed/archived are finished.
     * Every awaiting_* status still counts as an OPEN matter on the dashboard
     * and under the Matters page Opened tab. The billing-create picker is a
     * separate question (billable right now vs finished) and keeps using
     * ACTIVE_STATUSES.
     */
    public function test_awaiting_statuses_count_as_open_but_stay_out_of_the_billing_picker(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        $awaiting = ['awaiting_response', 'awaiting_third_party', 'awaiting_respondent_solicitors', 'awaiting_claimant_solicitors'];

        foreach ($awaiting as $status) {
            $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => $status]);

            $this->actingAsUser($admin)->get('/dashboard')
                ->assertInertia(fn ($page) => $page->where('stats.open_matters', 1));

            $this->actingAsUser($admin)->get('/billing/create')
                ->assertInertia(fn ($page) => $page->has('matters', 0));

            $matter->delete();
        }
    }

    public function test_only_closed_and_archived_are_excluded_from_open_matters(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'awaiting_client']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'on_hold']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'closed']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'archived']);

        $this->actingAsUser($admin)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('stats.open_matters', 3));
    }

    public function test_matters_index_can_filter_by_open_closed_category_with_counts(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'awaiting_claimant_solicitors']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'closed']);

        $this->actingAsUser($admin)->get('/matters?category=open')
            ->assertInertia(fn ($page) => $page
                ->where('matters.total', 2)
                ->where('counts.open', 2)
                ->where('counts.closed', 1)
                ->where('counts.all', 3));

        $this->actingAsUser($admin)->get('/matters?category=closed')
            ->assertInertia(fn ($page) => $page->where('matters.total', 1));

        $this->actingAsUser($admin)->get('/matters?category=bogus')
            ->assertInertia(fn ($page) => $page
                ->where('matters.total', 3)
                ->where('filters.category', 'all'));
    }

    public function test_closing_a_matter_stamps_closed_at_and_moves_it_to_the_closed_bucket(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open']);

        $this->actingAsUser($admin)
            ->patch("/matters/{$matter->id}", [
                'status' => 'closed',
                'final_bill_settled' => true,
                'documents_filed' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('matters', ['id' => $matter->id, 'status' => 'closed']);
        $this->assertNotNull($matter->fresh()->closed_at);

        $this->actingAsUser($admin)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('stats.open_matters', 0));
        $this->actingAsUser($admin)->get('/matters?category=closed')
            ->assertInertia(fn ($page) => $page->where('matters.total', 1));
        $this->actingAsUser($admin)->get('/matters?category=open')
            ->assertInertia(fn ($page) => $page->where('matters.total', 0));
    }

    public function test_reopening_a_matter_clears_closed_at_and_restores_open_counts(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['status' => 'closed']);

        $this->actingAsUser($admin)
            ->patch("/matters/{$matter->id}", ['status' => 'open'])
            ->assertRedirect();

        $this->assertDatabaseMissing('matters', ['id' => $matter->id, 'status' => 'closed']);
        $this->assertNull($matter->fresh()->closed_at);

        $this->actingAsUser($admin)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('stats.open_matters', 1));
    }

    public function test_matters_index_sorts_by_closest_deadline_first(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        // Created newest-first so creation order opposes deadline order.
        $noDeadline = Matter::factory()->forFirm($firm, $admin)->create([
            'status' => 'open', 'deadline' => null, 'created_at' => now(),
        ]);
        $far = Matter::factory()->forFirm($firm, $admin)->create([
            'status' => 'open', 'deadline' => now()->addDays(11)->toDateString(), 'created_at' => now()->subHour(),
        ]);
        $near = Matter::factory()->forFirm($firm, $admin)->create([
            'status' => 'open', 'deadline' => now()->addDay()->toDateString(), 'created_at' => now()->subDay(),
        ]);
        $overdue = Matter::factory()->forFirm($firm, $admin)->create([
            'status' => 'open', 'deadline' => now()->subDays(13)->toDateString(), 'created_at' => now()->subDays(2),
        ]);
        // An earlier open task, and a done task, must not drag a matter upward.
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $far->id, 'status' => 'todo', 'due_date' => now()->subDays(40)->toDateString(),
        ]);
        Task::factory()->forFirm($firm, $admin)->done()->create([
            'matter_id' => $noDeadline->id, 'due_date' => now()->subDays(30)->toDateString(),
        ]);

        $this->actingAsUser($admin)->get('/matters')
            ->assertInertia(fn ($page) => $page
                ->where('matters.data.0.id', $overdue->id)
                ->where('matters.data.1.id', $near->id)
                ->where('matters.data.2.id', $far->id)
                ->where('matters.data.3.id', $noDeadline->id));
    }

    public function test_matters_index_can_filter_by_a_new_status(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'awaiting_third_party']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open']);

        $this->actingAsUser($admin)
            ->get('/matters?status=awaiting_third_party')
            ->assertInertia(fn ($page) => $page->where('matters.total', 1));
    }

    public function test_inline_status_endpoint_changes_open_matter_and_stamps_close(): void
    {
        [$firmX, $lawyer] = $this->createFirmAndUser(['role' => 'lawyer']);
        $admin = User::factory()->forFirm($firmX)->firmAdmin()->create();
        $admin->assignRole('firm_admin');
        $matter = Matter::factory()->forFirm($firmX)->create(['status' => 'open']);
        $this->assignToMatter($lawyer, $matter);

        // Assigned lawyer with the edit right moves open → on_hold.
        $this->actingAsUser($lawyer)
            ->put("/matters/{$matter->id}/status", ['status' => 'on_hold'])
            ->assertRedirect();
        $this->assertSame('on_hold', $matter->fresh()->status);
        $this->assertNull($matter->fresh()->closed_at);

        // Closing stamps closed_at.
        $this->actingAsUser($lawyer)
            ->put("/matters/{$matter->id}/status", [
                'status' => 'closed',
                'final_bill_settled' => true,
                'documents_filed' => true,
            ])
            ->assertRedirect();
        $this->assertSame('closed', $matter->fresh()->status);
        $this->assertNotNull($matter->fresh()->closed_at);

        // A closed file cannot be reopened by a lawyer (admin-only).
        $this->actingAsUser($lawyer)
            ->put("/matters/{$matter->id}/status", ['status' => 'open'])
            ->assertForbidden();

        // Unknown statuses are validation errors, not server errors.
        $this->actingAsUser($admin)
            ->put("/matters/{$matter->id}/status", ['status' => 'nope'])
            ->assertSessionHasErrors('status');
    }

    public function test_any_colleague_in_the_firm_can_change_an_open_matter(): void
    {
        [$firm, $lawyer] = $this->createFirmAndUser(['role' => 'lawyer']);
        $matter = Matter::factory()->forFirm($firm)->create(['status' => 'open']);

        $this->actingAsUser($lawyer)
            ->put("/matters/{$matter->id}/status", ['status' => 'on_hold'])
            ->assertRedirect();
        $this->assertSame('on_hold', $matter->fresh()->status);
    }

    public function test_category_tabs_match_state_buckets_exactly(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();

        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'open']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'awaiting_client']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'in_progress']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'actively_progressing']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'on_hold']);
        Matter::factory()->forFirm($firm, $admin)->create(['status' => 'closed']);

        // Opened shows opened-status matters only -- never in-progress ones.
        $this->actingAsUser($admin)->get('/matters?category=opened')
            ->assertInertia(fn ($page) => $page
                ->where('matters.total', 2)
                ->where('buckets.opened', 2)
                ->where('matters.data', fn ($data) => collect($data)->pluck('status')
                    ->every(fn ($s) => in_array($s, Matter::OPENED_STATUSES, true))));

        $this->actingAsUser($admin)->get('/matters?category=in_progress')
            ->assertInertia(fn ($page) => $page
                ->where('matters.total', 2)
                ->where('buckets.in_progress', 2)
                ->where('matters.data', fn ($data) => collect($data)->pluck('status')
                    ->every(fn ($s) => in_array($s, Matter::PROGRESS_STATUSES, true))));

        $this->actingAsUser($admin)->get('/matters?category=on_hold')
            ->assertInertia(fn ($page) => $page->where('matters.total', 1));

        // Buckets partition the whole list: nothing hides between tabs.
        $this->actingAsUser($admin)->get('/matters?category=all')
            ->assertInertia(fn ($page) => $page
                ->where('matters.total', 6)
                ->where('buckets.opened', 2)
                ->where('buckets.in_progress', 2)
                ->where('buckets.on_hold', 1)
                ->where('buckets.closed', 1));
    }
}

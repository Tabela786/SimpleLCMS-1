<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Matter;
use App\Models\MatterVisit;
use App\Models\Note;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Since you last looked" on a matter. Nothing on the first opening.
 * Later openings list what the activity log recorded in between.
 * Money lines are only for people who can view finances.
 */
class SinceLastLookTest extends TestCase
{
    use RefreshDatabase;

    public function test_changes_since_the_last_visit_are_listed_and_the_first_visit_is_blank(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $lawyer = User::factory()->forFirm($firm)->create(['role' => 'lawyer']);
        $this->assignFirmRole($lawyer, 'lawyer');

        $matter = Matter::factory()->forFirm($firm, $admin)->create(['matter_number' => 'MAT-0001']);
        $this->assignToMatter($lawyer, $matter);

        Note::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $admin->id,
            'body' => 'Before anyone looked',
            'type' => 'note',
            'logged_at' => now(),
        ]);

        $this->travelTo(Carbon::parse('2026-12-14 09:00:00', 'Europe/London'));

        $this->actingAsUser($lawyer)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sinceLastLook', null));

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sinceLastLook', null));

        $this->assertDatabaseHas('matter_visits', [
            'firm_id' => $firm->id,
            'user_id' => $lawyer->id,
            'matter_id' => $matter->id,
        ]);

        $this->travelTo(Carbon::parse('2026-12-16 10:00:00', 'Europe/London'));

        Note::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $admin->id,
            'body' => 'Client called about the hearing',
            'type' => 'note',
            'logged_at' => now(),
        ]);
        Note::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'user_id' => $admin->id,
            'body' => 'Email to the other side',
            'type' => 'email_log',
            'logged_at' => now(),
        ]);
        Document::create([
            'firm_id' => $firm->id,
            'matter_id' => $matter->id,
            'uploaded_by_id' => $admin->id,
            'name' => 'contract.pdf',
            'original_name' => 'contract.pdf',
            'folder' => 'General',
            'is_client_visible' => false,
            'is_signed' => false,
        ]);
        $task = Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Chase the client',
            'status' => 'todo',
        ]);
        $task->update(['status' => 'done', 'completed_at' => now()]);
        CalendarEvent::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Hearing',
            'type' => 'court_date',
            'is_court_date' => true,
            'start_at' => now()->addWeek(),
            'end_at' => now()->addWeek()->addHour(),
        ]);
        TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'description' => 'Attendance note',
        ]);
        $matter->update(['opened_at' => now()->subYear()]);
        Expense::factory()->forMatter($matter)->create([
            'user_id' => $admin->id,
            'description' => 'Court fee',
            'amount' => 120,
        ]);

        auth()->logout();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();
        $otherMatter = Matter::factory()->forFirm($otherFirm, $otherAdmin)->create();
        Note::create([
            'firm_id' => $otherFirm->id,
            'matter_id' => $otherMatter->id,
            'user_id' => $otherAdmin->id,
            'body' => 'SECRET other firm',
            'type' => 'note',
            'logged_at' => now(),
        ]);

        $this->actingAsUser($lawyer)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sinceLastLook.looked_on', '14.12.2026')
                ->where('sinceLastLook.count', 8)
                ->where('sinceLastLook.items', function ($items) {
                    $labels = collect($items)->pluck('label')->implode("\n");

                    return str_contains($labels, 'New note: Client called about the hearing')
                        && str_contains($labels, 'Email logged: Email to the other side')
                        && str_contains($labels, 'Document added: contract.pdf')
                        && str_contains($labels, 'Task added: Chase the client')
                        && str_contains($labels, 'Task completed: Chase the client')
                        && str_contains($labels, 'Hearing date added')
                        && str_contains($labels, 'Time entry added')
                        && str_contains($labels, 'Opened date changed')
                        && ! str_contains($labels, 'Disbursement')
                        && ! str_contains($labels, 'SECRET')
                        && ! str_contains($labels, 'Before anyone looked');
                }));

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sinceLastLook.looked_on', '14.12.2026')
                ->where('sinceLastLook.count', 9)
                ->where('sinceLastLook.items', function ($items) {
                    $labels = collect($items)->pluck('label')->implode("\n");

                    return str_contains($labels, 'Disbursement added: Court fee')
                        && ! str_contains($labels, 'SECRET')
                        && ! str_contains($labels, 'Before anyone looked');
                }));

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sinceLastLook', null));

        $this->actingAsUser($otherAdmin)->get("/matters/{$otherMatter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sinceLastLook', null));

        $this->assertDatabaseMissing('matter_visits', [
            'user_id' => $lawyer->id,
            'matter_id' => $otherMatter->id,
        ]);
        $this->assertSame(0, MatterVisit::acrossAllFirms()
            ->where('matter_id', $matter->id)
            ->where('firm_id', '!=', $firm->id)
            ->count());
    }
}

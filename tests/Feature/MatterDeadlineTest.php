<?php

namespace Tests\Feature;

use App\Models\Matter;
use App\Models\Task;
use App\Support\MatterDeadlineBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MatterDeadlineTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_earlier_task_does_not_change_the_matter_deadline(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create([
            'deadline' => '2026-09-15',
        ]);
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'status' => 'todo',
            'due_date' => '2026-01-02 09:00:00',
        ]);

        $this->assertSame('2026-09-15', $matter->fresh()->deadline->toDateString());

        $this->actingAsUser($admin)->get("/matters/{$matter->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('matter.next_deadline', '2026-09-15'));

        $this->actingAsUser($admin)->get('/matters')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('matters.data.0.next_deadline', '2026-09-15'));
    }

    public function test_changing_the_matter_deadline_does_not_change_or_create_a_task(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create(['name' => 'Boundary dispute']);
        $task = Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'title' => 'Chase opponent',
            'status' => 'todo',
            'due_date' => '2026-08-01 16:00:00',
        ]);

        $this->actingAsUser($admin)->put("/matters/{$matter->id}/deadline", [
            'deadline' => '2026-11-20',
            'deadline_time' => '09:30',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('2026-11-20', $matter->fresh()->deadline->toDateString());
        $this->assertSame('2026-08-01 16:00:00', $task->fresh()->due_date->format('Y-m-d H:i:s'));
        $this->assertSame('Chase opponent', $task->fresh()->title);
        $this->assertSame(1, Task::where('matter_id', $matter->id)->count());
        $this->assertDatabaseMissing('tasks', [
            'matter_id' => $matter->id,
            'title' => 'Deadline — Boundary dispute',
        ]);
    }

    public function test_data_migration_copies_the_deadline_already_shown(): void
    {
        $this->assertTrue(Schema::hasColumn('matters', 'deadline'));

        [$firm, $admin] = $this->createFirmAndAdmin();
        [$otherFirm, $otherAdmin] = $this->createFirmAndAdmin();

        $matter = Matter::factory()->forFirm($firm, $admin)->create(['deadline' => null]);
        $other = Matter::factory()->forFirm($otherFirm, $otherAdmin)->create(['deadline' => null]);

        // The date staff used to see: the earliest open task, including its day.
        $shown = Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'status' => 'in_progress',
            'due_date' => '2026-03-04 16:30:00',
            'title' => 'Shown deadline',
        ]);
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'status' => 'todo',
            'due_date' => '2026-06-01 10:00:00',
        ]);
        // Earlier, but finished, deleted, or on another matter: not the shown date.
        Task::factory()->forFirm($firm, $admin)->done()->create([
            'matter_id' => $matter->id,
            'due_date' => '2026-01-01 09:00:00',
        ]);
        $deleted = Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $matter->id,
            'status' => 'todo',
            'due_date' => '2025-12-01 09:00:00',
        ]);
        $deleted->delete();
        Task::factory()->forFirm($otherFirm, $otherAdmin)->create([
            'matter_id' => $other->id,
            'status' => 'todo',
            'due_date' => '2025-01-01 09:00:00',
        ]);

        $alreadySet = Matter::factory()->forFirm($firm, $admin)->create(['deadline' => '2030-01-01']);
        Task::factory()->forFirm($firm, $admin)->create([
            'matter_id' => $alreadySet->id,
            'status' => 'todo',
            'due_date' => '2020-01-01 09:00:00',
        ]);

        MatterDeadlineBackfill::copyFromOpenTasks();

        $this->assertSame('2026-03-04', $matter->fresh()->deadline->toDateString());
        $this->assertSame('2025-01-01', $other->fresh()->deadline->toDateString());
        $this->assertSame('2030-01-01', $alreadySet->fresh()->deadline->toDateString());

        // Tasks themselves are left exactly as they were.
        $this->assertSame('2026-03-04 16:30:00', $shown->fresh()->due_date->format('Y-m-d H:i:s'));
        $this->assertSame('Shown deadline', $shown->fresh()->title);
        $this->assertNotNull($deleted->fresh()->deleted_at);
    }
}

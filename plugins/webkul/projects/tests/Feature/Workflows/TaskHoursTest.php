<?php

use Webkul\Project\Models\Project;
use Webkul\Project\Models\Task;
use Webkul\Project\Models\Timesheet;
use Webkul\Security\Enums\PermissionType;

require_once __DIR__.'/../../../../support/tests/Helpers/SecurityHelper.php';
require_once __DIR__.'/../../../../support/tests/Helpers/TestBootstrapHelper.php';

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('projects');

    SecurityHelper::disableUserEvents();

    SecurityHelper::authenticateWithPermissions([])
        ->forceFill(['resource_permission' => PermissionType::GLOBAL])
        ->saveQuietly();

    $this->project = Project::factory()->create();

    $this->topTask = createHoursTask($this->project, allocatedHours: 10);
    $this->subTask = createHoursTask($this->project, $this->topTask);
    $this->nestedSubTask = createHoursTask($this->project, $this->subTask);
});

afterEach(fn () => SecurityHelper::restoreUserEvents());

function createHoursTask(Project $project, ?Task $parent = null, float $allocatedHours = 0): Task
{
    return Task::factory()
        ->afterMaking(function (Task $task): void {
            unset($task['visibility']);
        })
        ->create([
            'project_id'      => $project->id,
            'parent_id'       => $parent?->id,
            'allocated_hours' => $allocatedHours,
            'remaining_hours' => $allocatedHours,
        ]);
}

function logTaskHours(Task $task, float $hours): Timesheet
{
    return Task::findOrFail($task->id)->timesheets()->create([
        'type'        => 'projects',
        'date'        => now(),
        'unit_amount' => $hours,
    ]);
}

function taskHours(Task $task): array
{
    $task = Task::findOrFail($task->id);

    return [
        'own'       => (float) $task->effective_hours,
        'sub-tasks' => (float) $task->subtask_effective_hours,
        'total'     => (float) $task->total_hours_spent,
        'remaining' => (float) $task->remaining_hours,
        'progress'  => (float) $task->progress,
    ];
}

it('counts the hours of nested sub-tasks on every task above them', function () {
    logTaskHours($this->subTask, 2);
    logTaskHours($this->nestedSubTask, 3);

    expect(taskHours($this->topTask))->toBe(['own' => 0.0, 'sub-tasks' => 5.0, 'total' => 5.0, 'remaining' => 5.0, 'progress' => 50.0])
        ->and(taskHours($this->subTask))->toBe(['own' => 2.0, 'sub-tasks' => 3.0, 'total' => 5.0, 'remaining' => -5.0, 'progress' => 0.0])
        ->and(taskHours($this->nestedSubTask))->toBe(['own' => 3.0, 'sub-tasks' => 0.0, 'total' => 3.0, 'remaining' => -3.0, 'progress' => 0.0]);
});

it('keeps the hours of nested sub-tasks when time is logged on the tasks above them', function () {
    logTaskHours($this->nestedSubTask, 3);
    logTaskHours($this->subTask, 2);
    logTaskHours($this->topTask, 1);

    expect(taskHours($this->topTask))->toBe(['own' => 1.0, 'sub-tasks' => 5.0, 'total' => 6.0, 'remaining' => 4.0, 'progress' => 60.0]);
});

it('adds up every branch below a task', function () {
    $otherSubTask = createHoursTask($this->project, $this->topTask);
    $deepestSubTask = createHoursTask($this->project, $this->nestedSubTask);

    logTaskHours($otherSubTask, 1.5);
    logTaskHours($deepestSubTask, 4);

    expect(taskHours($this->topTask)['total'])->toBe(5.5)
        ->and(taskHours($this->subTask)['total'])->toBe(4.0)
        ->and(taskHours($otherSubTask)['total'])->toBe(1.5);
});

it('follows a changed and a deleted line up to the top task', function () {
    $timesheet = logTaskHours($this->nestedSubTask, 3);

    $timesheet->update(['unit_amount' => 6]);

    expect(taskHours($this->topTask)['total'])->toBe(6.0);

    $timesheet->delete();

    expect(taskHours($this->topTask))->toBe(['own' => 0.0, 'sub-tasks' => 0.0, 'total' => 0.0, 'remaining' => 10.0, 'progress' => 0.0]);
});

it('stops when tasks are each other\'s parent', function () {
    $this->topTask->update(['parent_id' => $this->nestedSubTask->id]);

    logTaskHours($this->subTask, 2);

    expect(taskHours($this->subTask)['total'])->toBe(2.0)
        ->and(taskHours($this->topTask)['total'])->toBe(2.0)
        ->and(taskHours($this->nestedSubTask)['total'])->toBe(2.0);
});

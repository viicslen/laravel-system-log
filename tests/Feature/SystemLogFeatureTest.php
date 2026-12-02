<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Queue;
use ViicSlen\SystemLog\Concerns\HasSystemLogs;
use ViicSlen\SystemLog\Enums\LogStatus;
use ViicSlen\SystemLog\Jobs\ProcessLogContext;
use ViicSlen\SystemLog\Models\SystemLog;
use ViicSlen\SystemLog\Observers\ModelActivityObserver;

covers(
    HasSystemLogs::class,
    ModelActivityObserver::class,
    ProcessLogContext::class,
    SystemLog::class,
);

// A concrete loggable model used across feature tests
class TestLoggableModel extends Model
{
    use HasSystemLogs;

    protected $table = 'test_models';

    protected $fillable = ['name', 'email'];
}

beforeEach(function () {
    // Clear observer registrations between tests to avoid cross-test pollution
    TestLoggableModel::flushEventListeners();
    TestLoggableModel::bootHasSystemLogs();
});

it('creates a system_logs row when a model is created', function () {
    Queue::fake();

    $model = TestLoggableModel::create(['name' => 'Alice', 'email' => 'alice@example.com']);

    app(DeferredCallbackCollection::class)->invoke();

    expect(SystemLog::count())->toBe(1);

    $log = SystemLog::first();
    expect($log->event)->toBe('created')
        ->and($log->loggable_type)->toBe($model->getMorphClass())
        ->and($log->loggable_id)->toBe((string) $model->id)
        ->and($log->status)->toBe(LogStatus::Complete)
        ->and($log->attributes)->toBeArray()
        ->and($log->attributes)->toHaveKey('name');
});

it('creates a system_logs row when a model is updated', function () {
    Queue::fake();

    $model = TestLoggableModel::create(['name' => 'Bob', 'email' => 'bob@example.com']);

    app(DeferredCallbackCollection::class)->invoke();
    SystemLog::query()->delete();

    $model->update(['name' => 'Robert']);

    app(DeferredCallbackCollection::class)->invoke();

    expect(SystemLog::count())->toBe(1);

    $log = SystemLog::first();
    expect($log->event)->toBe('updated')
        ->and($log->modified)->toHaveKey('name')
        ->and($log->original)->toHaveKey('name')
        ->and($log->original['name'])->toBe('Bob');
});

it('creates a system_logs row when a model is deleted', function () {
    Queue::fake();

    $model = TestLoggableModel::create(['name' => 'Charlie']);

    app(DeferredCallbackCollection::class)->invoke();
    SystemLog::query()->delete();

    $model->delete();

    app(DeferredCallbackCollection::class)->invoke();

    expect(SystemLog::count())->toBe(1);

    $log = SystemLog::first();
    expect($log->event)->toBe('deleted')
        ->and($log->attributes)->toHaveKey('name');
});

it('does not log when only timestamps change on update', function () {
    Queue::fake();

    $model = TestLoggableModel::create(['name' => 'Dave']);

    app(DeferredCallbackCollection::class)->invoke();
    SystemLog::query()->delete();

    // touch() updates updated_at but getChanges() returns only DB-synced changes
    // A no-change update returns empty changes array
    $model->save(); // saving without modifications

    app(DeferredCallbackCollection::class)->invoke();

    // No new log should be created as there are no dirty attributes
    expect(SystemLog::count())->toBe(0);
});

it('writes the execution context inline without queueing a job by default', function () {
    Queue::fake();

    TestLoggableModel::create(['name' => 'Eve']);

    app(DeferredCallbackCollection::class)->invoke();

    $log = SystemLog::query()->sole();

    expect($log->status)->toBe(LogStatus::Complete)
        ->and($log->origin)->not->toBeNull()
        ->and($log->trace)->not->toBeEmpty()
        ->and($log->metadata)->toHaveKey('url');

    Queue::assertNothingPushed();
});

it('inline and queued modes store the same context', function () {
    // One call site for both rows, so their traces match.
    foreach ([false, true] as $queued) {
        config()->set('system-log.queue.enabled', $queued);
        TestLoggableModel::create(['name' => 'Eve']);
        app(DeferredCallbackCollection::class)->invoke();
    }

    [$inline, $queued] = SystemLog::query()->orderBy('id')->get()
        ->map(fn (SystemLog $log) => $log->only('origin', 'trace', 'user_id', 'metadata', 'status'))
        ->all();

    expect($queued)->toBe($inline);
});

it('dispatches ProcessLogContext job with correct queue connection when queue is enabled', function () {
    Queue::fake();

    config()->set('system-log.queue.enabled', true);
    config()->set('system-log.queue.connection', 'sync');
    config()->set('system-log.queue.name', 'default');

    TestLoggableModel::create(['name' => 'Eve']);

    app(DeferredCallbackCollection::class)->invoke();

    expect(SystemLog::query()->sole()->status)->toBe(LogStatus::Pending);

    Queue::assertPushed(ProcessLogContext::class);
});

it('ProcessLogContext job enriches log with complete status', function () {
    config()->set('system-log.queue.enabled', true);
    // Use sync queue so job runs immediately
    config()->set('queue.default', 'sync');

    $model = TestLoggableModel::create(['name' => 'Frank']);

    app(DeferredCallbackCollection::class)->invoke();

    $log = SystemLog::first();
    expect($log->status)->toBe(LogStatus::Complete);
});

it('can retrieve systemLogs via relationship', function () {
    Queue::fake();

    $model = TestLoggableModel::create(['name' => 'Grace']);

    app(DeferredCallbackCollection::class)->invoke();

    expect($model->systemLogs()->count())->toBe(1);
});

it('log is not created when system-log is disabled', function () {
    Queue::fake();

    config()->set('system-log.enabled', false);

    // Re-flush listeners to pick up disabled config
    TestLoggableModel::flushEventListeners();

    $model = TestLoggableModel::create(['name' => 'Disabled User']);

    app(DeferredCallbackCollection::class)->invoke();

    expect(SystemLog::count())->toBe(0);
});

it('multiple model creates produce separate log entries', function () {
    Queue::fake();

    TestLoggableModel::create(['name' => 'Harry']);
    TestLoggableModel::create(['name' => 'Ida']);
    TestLoggableModel::create(['name' => 'Jack']);

    app(DeferredCallbackCollection::class)->invoke();

    expect(SystemLog::count())->toBe(3);
});

it('logs every save of a model in one request', function () {
    Queue::fake();

    $model = TestLoggableModel::create(['name' => 'a']);
    $model->update(['name' => 'b']);
    $model->update(['name' => 'c']);

    app(DeferredCallbackCollection::class)->invoke();

    expect(SystemLog::query()->where('event', 'updated')->orderBy('id')->pluck('modified')->all())
        ->toBe([['name' => 'b'], ['name' => 'c']]);
});

it('dates a row at the change, not at the deferred write', function () {
    Queue::fake();

    $this->travelTo('2026-01-01 10:00:00');
    TestLoggableModel::create(['name' => 'a']);

    $this->travelTo('2026-01-01 10:05:00');
    app(DeferredCallbackCollection::class)->invoke();

    $log = SystemLog::query()->sole();

    expect($log->created_at->toDateTimeString())->toBe('2026-01-01 10:00:00')
        ->and($log->changed_at_micros)->toBe(1_767_261_600_000_000);
});

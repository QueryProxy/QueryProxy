<?php

/*
 * What chat hears while a migration run goes through a real target: "Running"
 * once for the whole run, then the outcome, and no call to Slack while a
 * transaction is open on the application database or on the target.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on a target that
 * migrations do not run on.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationRunStatus;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;
use Tests\Support\SlackApp;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (IntegrationTarget::flavor() !== '' || ! in_array(IntegrationTarget::driver(), [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb], true)) {
        $this->markTestSkipped('PostgreSQL, MySQL and MariaDB only.');
    }

    Notification::fake();
    SlackApp::configure();
    SlackApp::fakeApi();

    $this->it = IntegrationTarget::start();
    $this->world = MigrationItWorld::make($this->it);
    SlackApp::install($this->it->team);

    foreach ([1, 2, 3] as $n) {
        $this->world->publish("CREATE TABLE {m{$n}} (id INT NOT NULL PRIMARY KEY); INSERT INTO {m{$n}} VALUES ({$n})");
    }
});

afterEach(function () {
    if (isset($this->it)) {
        $this->it->stop();
    }
});

test('a run of three migrations says Running once, never inside a transaction, then Succeeded', function () {
    $sent = [];
    Event::listen(RequestSending::class, function (RequestSending $event) use (&$sent) {
        $sent[] = [
            'method' => basename($event->request->url()),
            'text' => $event->request['text'],
            'openTransactions' => collect(DB::getConnections())->sum(fn ($connection) => $connection->transactionLevel()),
        ];
    });

    $run = $this->world->drain($this->world->approveApply());

    $updates = collect($sent)->where('method', 'chat.update')->pluck('text')->values()->all();

    expect($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and(array_slice($updates, 1))->toBe(["Migration run #{$run->id}: Running.", "Migration run #{$run->id}: Succeeded."])
        ->and(collect($sent)->pluck('openTransactions')->unique()->all())->toBe([0]);
});

test('Slack failing as the run starts changes nothing about the run', function () {
    $attempts = 0;
    Event::listen(RequestSending::class, function (RequestSending $event) use (&$attempts) {
        if (str_ends_with($event->request['text'], 'Running.')) {
            $attempts++;

            throw new RuntimeException('Slack is unreachable.');
        }
    });

    $run = $this->world->drain($this->world->approveApply());

    expect($attempts)->toBe(1)
        ->and($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($this->world->ledger())->toBe([1, 2, 3]);
});

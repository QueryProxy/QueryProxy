<?php

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Jobs\AnnounceMigrationRunStarted;
use App\Models\AuditLog;
use App\Models\ChatApprovalToken;
use App\Models\ChatIdentity;
use App\Models\ChatIntegration;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Models\QueryRequest;
use App\Models\Team;
use App\Models\User;
use App\Services\Approvals\ApprovalNotifier;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Chat\ChatNotifier;
use App\Services\Chat\SlackClient;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Execution\BackendCanceller;
use App\Services\Migrations\ConnectionMigrationSlot;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationReaper;
use App\Services\Migrations\MigrationRunService;
use App\Services\Sql\SqlInspector;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\MigrationRunWorld;
use Tests\Support\SlackApp;
use Tests\TestCase;

const RUN_TEAMS_SECRET = 'test-run-teams-secret';
const RUN_TEAMS_WEBHOOK = 'https://outlook.office.com/webhook/runs';
const RUN_WORKFLOWS_WEBHOOK = 'https://prod.environment.api.powerplatform.com/workflows/runs';

beforeEach(function () {
    Notification::fake();
    config(['queryproxy.migrations.enabled' => true]);
    SlackApp::configure();
    SlackApp::fakeApi([RUN_TEAMS_WEBHOOK => Http::response('ok'), RUN_WORKFLOWS_WEBHOOK => Http::response('ok')]);
});

/** The team of the world with the Slack app installed and its members linked. */
function runChatWorld(int $migrations = 3): MigrationRunWorld
{
    $world = MigrationRunWorld::make($migrations);
    SlackApp::install($world->team);

    foreach (['dba' => 'U_DBA', 'writer' => 'U_WRITER', 'admin' => 'U_ADMIN'] as $member => $slackId) {
        ChatIdentity::create(['user_id' => $world->{$member}->id, 'provider' => 'slack', 'external_id' => $slackId, 'team_id' => SlackApp::WORKSPACE]);
    }

    // A chat decision needs membership of the integration's team, admins included.
    $world->team->users()->attach($world->admin, ['role' => 'developer']);

    return $world;
}

function runChatTeams(MigrationRunWorld $world, User $actor, string $webhook = RUN_TEAMS_WEBHOOK): ChatIntegration
{
    ChatIdentity::create(['user_id' => $actor->id, 'provider' => 'teams', 'external_id' => 'aad-'.$actor->id]);

    return ChatIntegration::create([
        'team_id' => $world->team->id,
        'provider' => 'teams',
        'webhook_url' => $webhook,
        'signing_secret' => RUN_TEAMS_SECRET,
        'enabled' => true,
    ]);
}

/** @return list<Request> */
function runChatCalls(string $needle): array
{
    return Http::recorded()
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => str_contains($request->url(), $needle))
        ->values()
        ->all();
}

function pressRunButton(TestCase $test, MigrationRun|QueryRequest $subject, string $value, string $slackUser = 'U_DBA')
{
    return SlackApp::postForm($test, route('webhooks.slack'), ['payload' => json_encode([
        'type' => 'block_actions',
        'team' => ['id' => SlackApp::WORKSPACE],
        'user' => ['id' => $slackUser],
        'actions' => [['value' => $value]],
    ])]);
}

/** A pending run with a live token, as if its card had been posted. */
function cardedRun(MigrationRunWorld $world, ?User $requester = null): array
{
    $run = $world->pendingRun($requester, 1, 2);
    $run->forceFill(['slack_channel' => SlackApp::CHANNEL, 'slack_ts' => SlackApp::TS])->save();

    return [$run, ChatApprovalToken::issueFor($run)];
}

function postTeamsRunAction(TestCase $test, array $payload)
{
    $body = json_encode($payload);
    $timestamp = now()->getTimestamp();

    return $test->call('POST', route('webhooks.teams'), [], [], [], [
        'HTTP_Authorization' => 'HMAC '.base64_encode(hash_hmac('sha256', $timestamp.':'.$body, RUN_TEAMS_SECRET, true)),
        'HTTP_X-QueryProxy-Timestamp' => (string) $timestamp,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_Accept' => 'application/json',
    ], $body);
}

test('requesting a run posts a Slack card whose Approve button approves it once', function () {
    $world = runChatWorld();

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer, 2);

    $posts = runChatCalls('chat.postMessage');
    expect($posts)->toHaveCount(1);

    $card = json_encode($posts[0]['blocks'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    expect($card)->toContain("New migration apply run #{$run->id}")
        ->toContain('*Project:* '.$world->project->name)
        ->toContain('*Target:* '.$world->connection->name)
        ->toContain('*Migrations:* 1-2 (2)')
        ->toContain('*Transaction:* Transactional')
        ->toContain('-- migration 1')
        ->toContain('-- migration 2')
        ->and($run->fresh()->slack_ts)->toBe(SlackApp::TS)
        ->and($run->fresh()->slack_channel)->toBe(SlackApp::CHANNEL);

    $value = collect($posts[0]['blocks'])->firstWhere('type', 'actions')['elements'][0]['value'];
    expect($value)->toStartWith("approve_run:{$run->id}:");

    pressRunButton($this, $run, $value)->assertOk()->assertExactJson([]);

    $run->refresh();
    $token = ChatApprovalToken::sole();

    expect($run->status)->toBe(MigrationRunStatus::Queued)
        ->and($run->reviewed_by)->toBe($world->dba->id)
        ->and($run->review_channel)->toBe('slack')
        ->and($token->migration_run_id)->toBe($run->id)
        ->and($token->query_request_id)->toBeNull()
        ->and($token->used_at)->not->toBeNull()
        ->and($world->dispatcher->dispatched)->toHaveCount(1)
        ->and(AuditLog::where('action', 'migration_run.approved')->sole()->metadata['channel'])->toBe('slack');

    $updates = runChatCalls('chat.update');

    expect($updates)->toHaveCount(1)
        ->and($updates[0]['ts'])->toBe(SlackApp::TS)
        ->and($updates[0]['text'])->toContain("Approved by {$world->dba->name}")
        ->and(json_encode($updates[0]['blocks']))->not->toContain('approve_run');

    // The same button again decides nothing.
    pressRunButton($this, $run, $value)->assertJsonPath('response_type', 'ephemeral');

    expect(MigrationStep::where('run_id', $run->id)->count())->toBe(2)
        ->and($world->dispatcher->dispatched)->toHaveCount(1);
});

test('the Slack Reject button rejects the run and frees its target', function () {
    $world = runChatWorld();
    [$run, $token] = cardedRun($world);

    pressRunButton($this, $run, "reject_run:{$run->id}:{$token}")->assertOk();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Rejected)
        ->and($run->fresh()->rejection_reason)->toBe("Rejected via Slack by {$world->dba->name}.")
        ->and($world->target->fresh()->active_run_id)->toBeNull()
        ->and(runChatCalls('chat.update')[0]['text'])->toContain("Rejected by {$world->dba->name}");
});

test('the requester cannot approve their own run from Slack', function (string $requester, string $slackId) {
    $world = runChatWorld();
    [$run, $token] = cardedRun($world, $world->{$requester});

    pressRunButton($this, $run, "approve_run:{$run->id}:{$token}", $slackId)
        ->assertOk()
        ->assertJsonPath('response_type', 'ephemeral')
        ->assertJsonPath('text', 'You are not allowed to decide on this run (wrong team role, or it is your own request).');

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and(ChatApprovalToken::isValidFor($run, $token))->toBeTrue()
        ->and($world->dispatcher->dispatched)->toBe([]);
})->with([
    'a developer' => ['writer', 'U_WRITER'],
    'a dba' => ['dba', 'U_DBA'],
]);

test('an Approve press that would be an override is answered with the web form and applies nothing', function () {
    $world = runChatWorld();
    [$run, $token] = cardedRun($world);

    $response = pressRunButton($this, $run, "approve_run:{$run->id}:{$token}", 'U_ADMIN')
        ->assertOk()
        ->assertJsonPath('response_type', 'ephemeral');

    expect($response->json('text'))->toContain(route('migrations.runs.override', $run))
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and(ChatApprovalToken::isValidFor($run, $token))->toBeTrue()
        ->and($world->dispatcher->dispatched)->toBe([]);
});

test('an expired token is refused', function () {
    $world = runChatWorld();
    [$run, $token] = cardedRun($world);

    $this->travel(ChatApprovalToken::LIFETIME_HOURS + 1)->hours();

    $response = pressRunButton($this, $run, "approve_run:{$run->id}:{$token}")->assertOk();

    expect($response->json('text'))->toContain('this button has expired')->toContain('newer message')
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Pending);
});

test('a token decides only the kind of subject it was issued for', function () {
    $world = runChatWorld();
    [$run, $runToken] = cardedRun($world);

    // Same id on both sides: the columns, not the number, tell them apart.
    $request = SlackApp::request($world->team, $world->writer, ['id' => $run->id]);
    $requestToken = ChatApprovalToken::issueFor($request);

    pressRunButton($this, $run, "approve_run:{$run->id}:{$requestToken}")
        ->assertJsonPath('response_type', 'ephemeral');
    pressRunButton($this, $request, "approve:{$request->id}:{$runToken}")
        ->assertJsonPath('response_type', 'ephemeral');

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and($request->fresh()->status->value)->toBe('pending')
        ->and(ChatApprovalToken::isValidFor($run, $requestToken))->toBeFalse()
        ->and(ChatApprovalToken::isValidFor($request, $runToken))->toBeFalse()
        ->and(ChatApprovalToken::consume($run, $requestToken))->toBeFalse();
});

test('a team signing its own requests cannot decide a run of another team', function () {
    $world = runChatWorld();
    [$run, $token] = cardedRun($world);

    ChatIntegration::create([
        'team_id' => Team::factory()->create()->id,
        'provider' => 'slack',
        'webhook_url' => 'https://hooks.slack.com/services/T000/B000/XXX',
        'signing_secret' => 'other-team-secret',
        'enabled' => true,
    ]);

    SlackApp::postForm($this, route('webhooks.slack'), ['payload' => json_encode([
        'type' => 'block_actions',
        'team' => ['id' => SlackApp::WORKSPACE],
        'user' => ['id' => 'U_DBA'],
        'actions' => [['value' => "approve_run:{$run->id}:{$token}"]],
    ])], 'other-team-secret')->assertJsonPath('response_type', 'ephemeral');

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Pending);
});

test('with migration management turned off chat decides no run', function () {
    $world = runChatWorld();
    [$run, $token] = cardedRun($world);
    runChatTeams($world, $world->dba);
    config(['queryproxy.migrations.enabled' => false]);

    pressRunButton($this, $run, "approve_run:{$run->id}:{$token}")->assertJsonPath('response_type', 'ephemeral');
    postTeamsRunAction($this, ['action' => 'approve', 'run_id' => $run->id, 'actor_id' => 'aad-'.$world->dba->id, 'token' => $token])
        ->assertNotFound();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Pending);
});

test('pressing a button of a cancelled run changes nothing and takes the buttons off the card', function () {
    $world = runChatWorld();
    [$run, $token] = cardedRun($world);
    app(MigrationRunApprovalService::class)->cancel($run, $world->writer);

    $response = pressRunButton($this, $run, "approve_run:{$run->id}:{$token}")->assertOk();

    $updates = runChatCalls('chat.update');

    expect($response->json('text'))->toContain('no longer waiting for a decision')
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Cancelled)
        ->and($updates)->not->toBeEmpty()
        ->and(json_encode(end($updates)['blocks']))->not->toContain('approve_run');
});

test('cancelling a run takes the buttons off its Slack card', function () {
    $world = runChatWorld();
    [$run] = cardedRun($world);

    app(MigrationRunApprovalService::class)->cancel($run, $world->writer);

    $updates = runChatCalls('chat.update');

    expect($updates)->toHaveCount(1)
        ->and($updates[0]['ts'])->toBe(SlackApp::TS)
        ->and($updates[0]['text'])->toBe("Migration run #{$run->id}: Cancelled.")
        ->and(json_encode($updates[0]['blocks']))->not->toContain('approve_run')
        ->and(runChatCalls('chat.postMessage'))->toBe([]);
});

test('the card of a cancelled run is only updated after the surrounding transaction commits', function () {
    $world = runChatWorld();
    [$run] = cardedRun($world);

    DB::transaction(function () use ($run, $world) {
        app(MigrationRunApprovalService::class)->cancel($run, $world->writer);

        expect(runChatCalls('chat.update'))->toBe([]);
    });

    expect(runChatCalls('chat.update'))->toHaveCount(1);
});

test('a transaction left open on a target does not swallow the outcome of a run', function () {
    // The executor can report a failed run before it has closed the target session.
    $world = runChatWorld();
    [$run] = cardedRun($world);
    $run->forceFill(['status' => MigrationRunStatus::Failed])->save();
    config(['database.connections.open_target' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::connection('open_target')->beginTransaction();

    ApprovalNotifier::runFinished($run);
    DB::purge('open_target');

    expect(runChatCalls('chat.update'))->toHaveCount(1);
});

test('a chat failure is logged and does not undo the cancellation', function () {
    $world = runChatWorld();
    [$run] = cardedRun($world);
    $this->mock(SlackClient::class)->shouldReceive('updateMessage')->once()->andThrow(new RuntimeException('boom'));
    Log::spy();

    app(MigrationRunApprovalService::class)->cancel($run, $world->writer);

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Cancelled)
        ->and($world->target->fresh()->active_run_id)->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['migration_run_id'] === $run->id);
});

test('the Teams card carries a run token the action endpoint accepts once', function () {
    $world = runChatWorld();
    runChatTeams($world, $world->dba);

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);

    $card = runChatCalls('outlook.office.com')[0];

    expect($card['queryproxy']['run_id'])->toBe($run->id)
        ->and($card['queryproxy'])->not->toHaveKey('request_id')
        ->and(collect($card['sections'][0]['facts'])->pluck('value', 'name')->all())->toMatchArray([
            'Project' => $world->project->name,
            'Target' => $world->connection->name,
            'Migrations' => '1-3 (3)',
            'Transaction' => 'Transactional',
        ]);

    $payload = ['action' => 'approve', 'run_id' => $run->id, 'actor_id' => 'aad-'.$world->dba->id, 'token' => $card['queryproxy']['action_token']];

    postTeamsRunAction($this, $payload)->assertOk()->assertJsonPath('ok', true);
    postTeamsRunAction($this, $payload)->assertStatus(422);

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and($run->fresh()->review_channel)->toBe('teams')
        ->and($world->dispatcher->dispatched)->toHaveCount(1);
});

/** Migrations 1 and 2 are applied on the target, so migration 2 can be rolled back. */
function applyTwoMigrations(MigrationRunWorld $world): void
{
    $applied = MigrationRun::factory()->create([
        'project_id' => $world->project->id,
        'connection_id' => $world->connection->id,
        'status' => MigrationRunStatus::Succeeded,
        'from_sequence' => 1,
        'to_sequence' => 2,
        'requested_by' => $world->dba->id,
    ]);

    foreach ([1, 2] as $sequence) {
        MigrationStep::factory()->applied()->create(['run_id' => $applied->id, 'migration_id' => $world->migrations[$sequence]->id, 'sequence' => $sequence]);
    }
}

test('a rollback is carded to a Workflows webhook with its down script and a run token', function () {
    $world = runChatWorld(2);
    applyTwoMigrations($world);
    runChatTeams($world, $world->otherDba, RUN_WORKFLOWS_WEBHOOK);

    $run = app(MigrationRunService::class)->requestRollback($world->target, $world->dba);

    $message = runChatCalls('powerplatform.com')[0];
    $body = collect($message['attachments'][0]['content']['body']);
    $preview = $body->firstWhere('type', 'RichTextBlock')['inlines'][0]['text'];

    expect($run->kind)->toBe(MigrationRunKind::Rollback)
        ->and($message['queryproxy']['run_id'])->toBe($run->id)
        ->and($preview)->toContain('DROP TABLE t2')->not->toContain('ALTER TABLE')
        ->and(collect($body->firstWhere('type', 'FactSet')['facts'])->pluck('value', 'title')->all())->toMatchArray([
            'Migrations' => '2 (1)',
            'Transaction' => 'Transactional',
        ]);

    postTeamsRunAction($this, ['action' => 'approve', 'run_id' => $run->id, 'actor_id' => 'aad-'.$world->otherDba->id, 'token' => $message['queryproxy']['action_token']])
        ->assertOk();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Queued);
});

test('a status change does not read a rollback script through the guard again', function () {
    $world = runChatWorld(2);
    applyTwoMigrations($world);
    $run = app(MigrationRunService::class)->requestRollback($world->target, $world->writer);
    $token = ChatApprovalToken::issueFor($run);
    $this->mock(SqlInspector::class)->shouldNotReceive('inspectMigration');

    pressRunButton($this, $run, "approve_run:{$run->id}:{$token}")->assertOk();

    $card = json_encode(runChatCalls('chat.update')[0]['blocks'], JSON_UNESCAPED_SLASHES);

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and($card)->toContain('DROP TABLE t2')
        ->toContain('*Timeout:* 3600 s')
        ->not->toContain('*Transaction:*');
});

test('the run card states the time limits', function () {
    config(['queryproxy.migrations.timeout' => 3600, 'queryproxy.migrations.lock_timeout' => 7]);
    $world = runChatWorld(2);
    $world->migrations[2]->forceFill(['timeout_seconds' => 600])->save();

    app(ChatNotifier::class)->runSubmitted($world->pendingRun(to: 2));

    expect(json_encode(runChatCalls('chat.postMessage')[0]['blocks']))
        ->toContain('*Timeout:* 3600 s, 600 s')
        ->toContain('*Lock wait:* 7 s')
        ->not->toContain('*Retry:*');
});

test('the card of a retry says where the interrupted migration picks up', function (MigrationTxMode $txMode, string $expected) {
    $world = runChatWorld();
    $failed = MigrationRun::factory()->create([
        'project_id' => $world->project->id,
        'connection_id' => $world->connection->id,
        'status' => MigrationRunStatus::Failed,
        'requested_by' => $world->writer->id,
    ]);
    $step = MigrationStep::factory()->create([
        'run_id' => $failed->id,
        'migration_id' => $world->migrations[1]->id,
        'sequence' => 1,
        'tx_mode' => $txMode,
        'status' => MigrationStepStatus::Partial,
    ]);

    foreach ([1, 2] as $ordinal) {
        MigrationStatementExecution::factory()->create(['step_id' => $step->id, 'ordinal' => $ordinal, 'status' => MigrationStatementStatus::Succeeded]);
    }

    $retry = $world->pendingRun($world->dba);
    $retry->forceFill(['retry_of_run_id' => $failed->id])->save();

    app(ChatNotifier::class)->runSubmitted($retry);

    expect(json_encode(runChatCalls('chat.postMessage')[0]['blocks']))
        ->toContain("*Retry:* of run #{$failed->id}; migration 1 {$expected}");
})->with([
    'statement by statement' => [MigrationTxMode::PerStatement, 'resumes at statement 3'],
    'one transaction' => [MigrationTxMode::Transactional, 'runs again from its first statement'],
]);

test('a Teams override needs a reason, which the card or the web form can give', function () {
    $world = runChatWorld();
    runChatTeams($world, $world->admin);
    [$run, $token] = cardedRun($world);
    $payload = ['action' => 'approve', 'run_id' => $run->id, 'actor_id' => 'aad-'.$world->admin->id, 'token' => $token];

    $refused = postTeamsRunAction($this, $payload)->assertStatus(422);

    expect($refused->json('message'))->toContain('An override needs a reason.')
        ->toContain(route('migrations.runs.override', $run))
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Pending);

    postTeamsRunAction($this, [...$payload, 'reason' => 'On-call fix'])->assertOk();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and(AuditLog::where('action', 'migration_run.approved')->sole()->metadata['reason'])->toBe('On-call fix');
});

test('the Teams endpoint takes exactly one of request_id and run_id', function (array $ids) {
    $world = runChatWorld();
    runChatTeams($world, $world->dba);

    postTeamsRunAction($this, ['action' => 'approve', 'actor_id' => 'aad-'.$world->dba->id, 'token' => 'x', ...$ids])
        ->assertStatus(422)
        ->assertJsonValidationErrors('request_id');
})->with([
    'neither' => [[]],
    'both' => [['request_id' => 1, 'run_id' => 1]],
]);

test('the SQL of a run card follows the chat SQL mode', function (string $mode, string $shown, string $hidden) {
    config(['queryproxy.chat_include_sql' => $mode]);
    $world = runChatWorld(1);
    $world->migrations[1]->forceFill(['up_sql' => "UPDATE users SET note = 'secret-value <!channel>'"])->save();

    app(ChatNotifier::class)->runSubmitted($world->pendingRun());

    $card = json_encode(runChatCalls('chat.postMessage')[0]['blocks'], JSON_UNESCAPED_SLASHES);

    expect($card)->toContain($shown)
        ->not->toContain($hidden)
        ->not->toContain('<!channel>');
})->with([
    'redacted by default' => ['literals_redacted', 'UPDATE users SET note = ?', 'secret-value'],
    'none' => ['none', 'SQL preview disabled', 'UPDATE users'],
    'full, escaped for Slack' => ['full', 'secret-value &lt;!channel&gt;', '(SQL'],
]);

test('a finished run updates the card, answers in its thread and tells the webhook channels', function () {
    $world = runChatWorld();
    runChatTeams($world, $world->dba);
    [$run] = cardedRun($world);
    $run->forceFill(['status' => MigrationRunStatus::Failed, 'reviewed_by' => $world->dba->id])->save();

    ApprovalNotifier::runFinished($run);

    $updates = runChatCalls('chat.update');
    $replies = runChatCalls('chat.postMessage');
    $teams = runChatCalls('outlook.office.com');

    expect($updates)->toHaveCount(1)
        ->and($updates[0]['text'])->toBe("Migration run #{$run->id}: Failed.")
        ->and($replies)->toHaveCount(1)
        ->and($replies[0]['thread_ts'])->toBe(SlackApp::TS)
        ->and($replies[0]['text'])->toContain("Migration run #{$run->id}")->toContain('failed')
        ->and($teams)->toHaveCount(1)
        ->and($teams[0]['text'])->toContain('failed')->not->toContain('DROP TABLE');
});

test('the reminder posts the run card again with a fresh token and retires the earlier one', function () {
    $world = runChatWorld();
    [$run, $first] = cardedRun($world);
    $run->forceFill(['slack_ts' => '1600000000.000001'])->save();

    ApprovalNotifier::runReminder($run);

    $posts = runChatCalls('chat.postMessage');
    $value = collect($posts[0]['blocks'])->firstWhere('type', 'actions')['elements'][0]['value'];
    $updates = runChatCalls('chat.update');

    expect($posts[0]['text'])->toContain('Reminder')
        ->and($value)->toStartWith("approve_run:{$run->id}:")->not->toContain($first)
        ->and(ChatApprovalToken::where('migration_run_id', $run->id)->count())->toBe(2)
        ->and($updates[0]['ts'])->toBe('1600000000.000001')
        ->and($updates[0]['text'])->toContain('Moved');
});

test('approvers who opted in are told of a new run by direct message', function () {
    $world = runChatWorld();
    ChatIntegration::query()->update(['dm_approvers' => true]);

    app(ChatNotifier::class)->runSubmitted($world->pendingRun());

    $direct = collect(runChatCalls('chat.postMessage'))->filter(fn (Request $request) => $request['channel'] === 'U_DBA')->values();

    expect($direct)->toHaveCount(1)
        ->and($direct[0]['text'])->toContain('needs your review')
        ->and(json_encode($direct[0]['blocks']))->not->toContain('approve_run');
});

/*
 * "Running" on chat. The executor is the real one; every run here is refused by
 * a check that needs no target, so nothing may open a session on one.
 */

/**
 * A run requested and approved through the services, so that its card exists.
 *
 * @return array{0: MigrationRun, 1: MigrationStep}
 */
function runChatApprovedRun(MigrationRunWorld $world): array
{
    // The world freezes checksums without the down script it sets afterwards.
    foreach ($world->migrations as $migration) {
        $migration->forceFill(['checksum' => MigrationChecksum::ofMigration($migration)])->save();
    }

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    return [$run->refresh(), $run->steps()->orderBy('sequence')->first()];
}

/** Changed after the approval: the executor refuses the step and fails the run. */
function runChatExecuteRefused(MigrationStep $step): void
{
    $factory = Mockery::mock(DynamicConnectionFactory::class)->makePartial();
    $factory->shouldNotReceive('configure');
    app()->instance(DynamicConnectionFactory::class, $factory);

    ProjectMigration::whereKey($step->migration_id)->update(['up_sql' => 'DROP TABLE users']);

    app(MigrationExecutor::class)->execute($step->fresh(), 'worker-a');
}

/** @return list<string> the status each update of a card of this run stated, in order */
function runChatCardStatuses(MigrationRun $run): array
{
    $prefix = "Migration run #{$run->id}: ";

    return collect(runChatCalls('chat.update'))
        ->filter(fn (Request $request) => str_starts_with($request['text'], $prefix))
        ->map(fn (Request $request) => substr($request['text'], strlen($prefix)))
        ->values()
        ->all();
}

test('a run that starts to execute shows Running on its card, then its outcome', function () {
    $world = runChatWorld(1);
    [$run, $step] = runChatApprovedRun($world);

    runChatExecuteRefused($step);

    expect(runChatCardStatuses($run))->toBe(["Approved by {$world->dba->name} — queued for execution.", 'Running.', 'Failed.'])
        // The card and the reply with the outcome: starting posts no message of its own.
        ->and(runChatCalls('chat.postMessage'))->toHaveCount(2);
});

test('a run that starts to execute sends nothing to a webhook channel', function (string $provider, string $webhook, string $host) {
    $world = runChatWorld(1);

    // One integration per provider: the installed Slack app gives way to an incoming webhook.
    if ($provider === 'slack') {
        ChatIntegration::sole()->update(['bot_token' => null, 'webhook_url' => $webhook]);
        Http::fake([$webhook => Http::response('ok')]);
    } else {
        runChatTeams($world, $world->otherDba, $webhook);
    }

    [$run, $step] = runChatApprovedRun($world);

    runChatExecuteRefused($step);

    // The card with its buttons, the decision and the outcome; nothing about the start.
    $messages = collect(runChatCalls($host))->map(fn (Request $request) => json_encode($request->data()));

    expect($messages)->toHaveCount(3)
        ->and($messages[1])->toContain('was approved')
        ->and($messages[2])->toContain('failed');
})->with([
    'a Teams connector' => ['teams', RUN_TEAMS_WEBHOOK, 'outlook.office.com'],
    'a Teams Workflows URL' => ['teams', RUN_WORKFLOWS_WEBHOOK, 'powerplatform.com'],
    'a Slack incoming webhook' => ['slack', 'https://hooks.slack.com/services/T000/B000/runs', 'hooks.slack.com'],
]);

test('a run whose card was never posted says nothing when it starts', function () {
    $world = runChatWorld();
    $run = $world->pendingRun();
    $run->forceFill(['status' => MigrationRunStatus::Running])->save();

    (new AnnounceMigrationRunStarted($run->id))->handle(app(ChatNotifier::class));

    Http::assertNothingSent();
});

test('the migration does not wait for chat: Running is left to a job on the default queue', function () {
    Queue::fake([AnnounceMigrationRunStarted::class]);
    $world = runChatWorld(1);
    [$run, $step] = runChatApprovedRun($world);

    runChatExecuteRefused($step);

    Queue::assertPushed(AnnounceMigrationRunStarted::class, 1);
    Queue::assertPushed(AnnounceMigrationRunStarted::class, fn (AnnounceMigrationRunStarted $job) => $job->runId === $run->id && $job->queue === null && $job->connection === null);

    expect(runChatCardStatuses($run))->not->toContain('Running.')
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed);
});

test('a chat that cannot be told is logged and leaves the run as it would have ended', function (Closure $break, string $level, string $logged) {
    $world = runChatWorld(1);
    [$run, $step] = runChatApprovedRun($world);
    $break($world);
    Log::spy();

    runChatExecuteRefused($step);

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        // The reason is the migration's, not the chat's.
        ->and($step->fresh()->error_message)->toContain('checksum')
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked);

    Log::shouldHaveReceived($level)->withArgs(fn (string $message) => $message === $logged)->atLeast()->once();
})->with([
    'the queue is down' => [
        fn () => config(['queue.default' => 'no-such-connection']),
        'error',
        'Notifying about a migration run failed.',
    ],
    'the notifier cannot be built' => [
        fn () => app()->bind(ChatNotifier::class, fn () => throw new RuntimeException('chat down')),
        'error',
        'Notifying about a migration run failed.',
    ],
    'Slack times out as the run starts' => [
        fn () => Event::listen(RequestSending::class, function (RequestSending $event) {
            if (str_ends_with($event->request['text'], 'Running.')) {
                throw new ConnectionException('timed out');
            }
        }),
        'warning',
        'QueryProxy: Slack app call failed',
    ],
]);

test('a later step of a running run does not say Running again', function () {
    $world = runChatWorld(2);
    [$run, $step] = runChatApprovedRun($world);
    // As after the first step of the run: it is running already.
    $run->forceFill(['status' => MigrationRunStatus::Running, 'started_at' => now()])->save();
    Queue::fake([AnnounceMigrationRunStarted::class]);

    runChatExecuteRefused($step);

    Queue::assertNothingPushed();
});

test('a Running job picked up after the run ended sends nothing', function (MigrationRunStatus $status) {
    $world = runChatWorld();
    [$run] = cardedRun($world);
    $run->forceFill(['status' => $status])->save();

    (new AnnounceMigrationRunStarted($run->id))->handle(app(ChatNotifier::class));

    Http::assertNothingSent();
})->with([
    'succeeded' => [MigrationRunStatus::Succeeded],
    'failed' => [MigrationRunStatus::Failed],
    'stopped' => [MigrationRunStatus::Stopped],
]);

test('a run that ends while Running is on its way to Slack keeps its outcome on the card', function () {
    $world = runChatWorld();
    [$run] = cardedRun($world);
    $run->forceFill(['status' => MigrationRunStatus::Running])->save();
    // The migration worker finishes between the queue worker's read and Slack's answer.
    Event::listen(RequestSending::class, function (RequestSending $event) use ($run) {
        if (str_ends_with($event->request->url(), 'chat.update') && str_ends_with($event->request['text'], 'Running.')) {
            MigrationRun::whereKey($run->id)->update(['status' => MigrationRunStatus::Succeeded->value]);
        }
    });

    app(ChatNotifier::class)->runStarted($run);

    expect(runChatCardStatuses($run))->toBe(['Running.', 'Succeeded.']);
});

test('a retry shows Running on its own card, then its outcome', function () {
    $world = runChatWorld(1);
    [$failed, $step] = runChatApprovedRun($world);
    $original = $world->migrations[1]->up_sql;
    runChatExecuteRefused($step);
    ProjectMigration::whereKey($step->migration_id)->update(['up_sql' => $original]);

    $retry = app(MigrationRunService::class)->requestRetry($world->target->fresh(), $world->dba);
    app(MigrationRunApprovalService::class)->approve($retry, $world->otherDba);
    runChatExecuteRefused($retry->steps()->sole());

    expect(runChatCardStatuses($retry))->toBe(["Approved by {$world->otherDba->name} — queued for execution.", 'Running.', 'Failed.'])
        ->and(runChatCardStatuses($failed))->toBe(["Approved by {$world->dba->name} — queued for execution.", 'Running.', 'Failed.']);
});

test('a run the reaper settles ends as failed on its card, and a late Running changes nothing', function () {
    $world = runChatWorld(1);
    [$run, $step] = runChatApprovedRun($world);
    Queue::fake([AnnounceMigrationRunStarted::class]);

    // A worker that died mid-statement: run and step running, lease and heartbeat long gone.
    $run->forceFill(['status' => MigrationRunStatus::Running, 'started_at' => now()->subHour()])->save();
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();
    $step->forceFill([
        'status' => MigrationStepStatus::Running,
        'worker_id' => 'dead-worker',
        'started_at' => now()->subHour(),
        'heartbeat_at' => now()->subHour(),
        'lease_expires_at' => now()->subMinute(),
        'backend_pid' => 4242,
        'backend_session' => '2026-11-30 10:00:00+00',
        'pg_xid' => '777',
    ])->save();
    app(ConnectionMigrationSlot::class)->acquire($world->connection->id, $step->id, 600);
    $canceller = Mockery::mock(BackendCanceller::class);
    $canceller->shouldReceive('sessionExists')->andReturnFalse();
    $canceller->shouldReceive('transactionStatus')->andReturn(BackendCanceller::XACT_ABORTED);
    $this->instance(BackendCanceller::class, $canceller);
    app(ChatNotifier::class)->runStarted($run);

    expect(app(MigrationReaper::class)->reap()['settled'])->toBe(1);

    (new AnnounceMigrationRunStarted($run->id))->handle(app(ChatNotifier::class));

    expect(array_slice(runChatCardStatuses($run), -2))->toBe(['Running.', 'Failed.']);
});

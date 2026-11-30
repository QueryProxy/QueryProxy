<?php

use App\Enums\MailEvent;
use App\Enums\MigrationRunStatus;
use App\Livewire\NotificationBell;
use App\Models\MigrationRun;
use App\Models\User;
use App\Notifications\Channels\SafeMailChannel;
use App\Notifications\MigrationRunDecided;
use App\Notifications\MigrationRunFinished;
use App\Notifications\MigrationRunSubmitted;
use App\Notifications\MigrationTargetLocked;
use App\Services\Approvals\ApprovalNotifier;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\MigrationRunWorld;

test('requesting a run tells the other dbas of the team, not the requester, auditors or suspended dbas', function () {
    Notification::fake();
    $world = MigrationRunWorld::make();
    $world->otherDba->forceFill(['suspended_at' => now()])->save();
    $third = User::factory()->create();
    $world->team->users()->attach($third, ['role' => 'dba']);

    app(MigrationRunService::class)->requestApply($world->target, $world->dba);

    Notification::assertSentTo($third, MigrationRunSubmitted::class, fn ($notification) => $notification->reminder === false);
    Notification::assertSentTimes(MigrationRunSubmitted::class, 1);
    Notification::assertNotSentTo([$world->dba, $world->otherDba, $world->auditor, $world->writer], MigrationRunSubmitted::class);
});

test('an approval tells the requester', function () {
    Notification::fake();
    $world = MigrationRunWorld::make();
    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);

    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    Notification::assertSentTo($world->writer, MigrationRunDecided::class, function (MigrationRunDecided $notification) use ($world) {
        return $notification->toArray($world->writer)['kind'] === 'approved'
            && $notification->toArray($world->writer)['migration_run_id'] === $notification->run->id;
    });
});

test('a rejection tells the requester with the reason in the app copy only', function () {
    Notification::fake();
    $world = MigrationRunWorld::make();
    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);

    app(MigrationRunApprovalService::class)->reject($run, $world->dba, 'Not before the freeze ends');

    Notification::assertSentTo($world->writer, MigrationRunDecided::class, function (MigrationRunDecided $notification) use ($world) {
        $data = $notification->toArray($world->writer);
        $mail = implode(' ', $notification->toMail($world->writer)->introLines);

        return $data['kind'] === 'rejected'
            && str_contains($data['message'], 'Not before the freeze ends')
            && ! str_contains($mail, 'Not before the freeze ends');
    });
});

test('finishing and locking reach the right people', function () {
    Notification::fake();
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun($world->writer);
    $run->forceFill(['status' => MigrationRunStatus::Failed])->save();

    ApprovalNotifier::runFinished($run->fresh());
    ApprovalNotifier::targetLocked($world->target->fresh(), $run->fresh());

    Notification::assertSentTo($world->writer, MigrationRunFinished::class, fn ($n) => $n->toArray($world->writer)['kind'] === 'failed');
    // Both DBAs resolve a lock; the requester waits on it; the auditor and the other developer are left out.
    Notification::assertSentTo([$world->dba, $world->otherDba, $world->writer], MigrationTargetLocked::class);
    Notification::assertNotSentTo([$world->auditor, $world->reader], MigrationTargetLocked::class);
    Notification::assertSentTimes(MigrationTargetLocked::class, 3);
});

test('mail is opt-in per event and the reminder follows the existing reminder choice', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun($world->writer);

    $submitted = new MigrationRunSubmitted($run);
    $reminder = new MigrationRunSubmitted($run, reminder: true);

    expect($submitted->via($world->dba))->toBe(['database']);

    $world->dba->setMailPreferences([MailEvent::MigrationRunSubmitted->value => true]);
    $dba = $world->dba->fresh();

    expect($submitted->via($dba))->toBe(['database', SafeMailChannel::class])
        ->and($reminder->via($dba))->toBe(['database']);

    $dba->setMailPreferences([MailEvent::RequestReminder->value => true]);

    expect($reminder->via($dba->fresh()))->toBe(['database', SafeMailChannel::class])
        ->and(implode(' ', $submitted->toMail($dba)->introLines))->not->toContain('SELECT');
});

test('requests:remind nudges the reviewers of a pending run once, after the threshold', function () {
    Notification::fake();
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun($world->writer);

    $this->travel(3)->hours();
    $this->artisan('requests:remind')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(2)->hours();
    $this->artisan('requests:remind')->assertSuccessful();
    $this->artisan('requests:remind')->assertSuccessful();

    Notification::assertSentTo([$world->dba, $world->otherDba], MigrationRunSubmitted::class, fn ($n) => $n->reminder === true);
    Notification::assertSentTimes(MigrationRunSubmitted::class, 2);
    Notification::assertNotSentTo([$world->writer, $world->auditor], MigrationRunSubmitted::class);
    expect($run->fresh()->reminded_at)->not->toBeNull();
});

test('requests:remind leaves a decided run alone, and 0 turns it off', function () {
    Notification::fake();
    $world = MigrationRunWorld::make();
    $decided = $world->pendingRun($world->writer);
    MigrationRun::whereKey($decided->id)->update(['status' => MigrationRunStatus::Queued->value]);

    $this->travel(10)->hours();
    $this->artisan('requests:remind')->assertSuccessful();
    Notification::assertNothingSent();

    MigrationRun::whereKey($decided->id)->update(['status' => MigrationRunStatus::Pending->value]);
    config(['queryproxy.pending_remind_after_hours' => 0]);
    $this->artisan('requests:remind')->assertSuccessful();

    Notification::assertNothingSent();
});

test('the notification bell links a run notification to its page', function () {
    Notification::fake();
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun($world->writer);

    $urls = [];

    foreach ([new MigrationRunSubmitted($run), new MigrationRunDecided($run), new MigrationRunFinished($run), new MigrationTargetLocked($world->target, $run)] as $notification) {
        $urls[] = $notification->toArray($world->dba)['url'];
        $world->dba->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => $notification::class,
            'data' => $notification->toArray($world->dba),
        ]);
    }

    $this->actingAs($world->dba);

    $html = Livewire\Livewire::test(NotificationBell::class)->html();

    expect($urls)->toHaveCount(4)
        ->and($html)->not->toContain('href="#"');

    foreach ($urls as $url) {
        expect($html)->toContain('href="'.$url.'"');
    }
});

<?php

use App\Http\Controllers\AuditExportController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OidcController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Integrations\SlackInstallController;
use App\Http\Controllers\ResultDownloadController;
use App\Http\Controllers\SchemaController;
use App\Http\Controllers\TeamSwitchController;
use App\Http\Controllers\Webhooks\SlackCommandController;
use App\Http\Controllers\Webhooks\SlackEventsController;
use App\Http\Controllers\Webhooks\SlackInteractionController;
use App\Http\Controllers\Webhooks\TeamsActionController;
use App\Livewire\Admin\TeamMembers;
use App\Livewire\Admin\Teams;
use App\Livewire\Admin\Users;
use App\Livewire\Approvals\Index as ApprovalsIndex;
use App\Livewire\Approvals\Override as ApprovalOverride;
use App\Livewire\Audit\Index as AuditIndex;
use App\Livewire\Connections\Index as ConnectionsIndex;
use App\Livewire\Dashboard;
use App\Livewire\Masking\Index as MaskingIndex;
use App\Livewire\Migrations\MigrationEditor;
use App\Livewire\Migrations\MigrationShow;
use App\Livewire\Migrations\ProjectIndex as MigrationProjectIndex;
use App\Livewire\Migrations\ProjectShow as MigrationProjectShow;
use App\Livewire\Migrations\RunReview as MigrationRunReview;
use App\Livewire\Migrations\RunShow as MigrationRunShow;
use App\Livewire\Migrations\TargetResolve as MigrationTargetResolve;
use App\Livewire\Profile;
use App\Livewire\Requests\Index as RequestsIndex;
use App\Livewire\Requests\Show as RequestsShow;
use App\Livewire\Settings\ChatOps as ChatOpsSettings;
use App\Livewire\Settings\Scim as ScimSettings;
use App\Livewire\Studio\QueryStudio;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

// Slack: interactions, and for the Slack app (ADR-027) the slash command and
// the Events API (signed with the app's signing secret). Slack calls from a
// few shared addresses, so the budget is per workspace, counted by the
// signature middleware once a request is verified; the address limit here is
// only a flood guard (AppServiceProvider).
Route::prefix('webhooks/slack')->middleware('throttle:slack-ip')->group(function () {
    Route::post('/interactions', SlackInteractionController::class)
        ->middleware('slack.signature')
        ->name('webhooks.slack');

    Route::post('/commands', SlackCommandController::class)
        ->middleware('slack.signature')
        ->name('webhooks.slack.commands');

    Route::post('/events', SlackEventsController::class)
        ->middleware('slack.signature')
        ->name('webhooks.slack.events');
});

Route::prefix('webhooks')->middleware('throttle:60,1')->group(function () {
    Route::post('/teams/actions', TeamsActionController::class)
        ->middleware('teams.hmac')
        ->name('webhooks.teams');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:10,1');

    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])
        ->middleware('throttle:5,1')
        ->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:5,1')
        ->name('password.update');

    // Single sign-on (ADR-023). The limit is looser than the password routes: a
    // whole office can sit behind one address and arrive at nine o'clock. The
    // "oidc" prefix gives these routes a counter of their own; without it the
    // key is shared with every other throttled guest route of the same address.
    Route::get('/auth/oidc/redirect', [OidcController::class, 'redirect'])
        ->middleware('throttle:30,1,oidc')
        ->name('oidc.redirect');

    Route::get('/two-factor-challenge', [TwoFactorChallengeController::class, 'create'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])->middleware('throttle:5,1');
});

// The callback also serves a signed-in user who confirms an action through SSO
// again (ADR-024); the controller turns away any other signed-in arrival.
Route::get('/auth/oidc/callback', [OidcController::class, 'callback'])
    ->middleware('throttle:30,1,oidc')
    ->name('oidc.callback');

Route::middleware(['auth', '2fa.required'])->group(function () {
    Route::get('/auth/oidc/reauthenticate', [OidcController::class, 'reauthenticate'])
        ->middleware('throttle:30,1,oidc')
        ->name('oidc.reauthenticate');

    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::post('/teams/{team}/switch', TeamSwitchController::class)->name('teams.switch');

    Route::get('/dashboard', Dashboard::class)->name('dashboard');
    Route::get('/profile', Profile::class)->name('profile');

    Route::middleware('role:dba')->group(function () {
        Route::get('/connections', ConnectionsIndex::class)->name('connections.index');
        Route::get('/approvals', ApprovalsIndex::class)->name('approvals.index');
        Route::get('/masking', MaskingIndex::class)->name('masking.index');
        Route::get('/settings/chatops', ChatOpsSettings::class)->name('settings.chatops');

        // Slack app install (ADR-027): OAuth v2, protected by a single-use state in the session.
        Route::get('/integrations/slack/install', [SlackInstallController::class, 'install'])->name('integrations.slack.install');
        Route::get('/integrations/slack/callback', [SlackInstallController::class, 'callback'])->name('integrations.slack.callback');
    });

    // Outside the role groups on purpose: a Slack Approve press that would be an
    // override links here, and the request policy (not the current-team role)
    // decides who may review.
    Route::get('/requests/{queryRequest}/override', ApprovalOverride::class)->name('requests.override');

    // The same for a migration run (ADR-031): the review screen with the override
    // reason form, where a chat Approve that would be an override lands.
    Route::get('/migrations/runs/{run}/override', MigrationRunReview::class)
        ->middleware('migrations.enabled')
        ->whereNumber('run')
        ->name('migrations.runs.override');

    Route::middleware('role:auditor')->group(function () {
        Route::get('/audit', AuditIndex::class)->name('audit.index');
        Route::get('/audit/export', AuditExportController::class)->name('audit.export');
    });

    Route::middleware('role:dba,developer')->group(function () {
        Route::get('/studio', QueryStudio::class)->name('studio');

        // Table and column tree for the Studio (ADR-029); the controller checks the connection grant.
        Route::get('/connections/{connection}/schema', SchemaController::class)
            ->whereNumber('connection')
            ->middleware('throttle:60,1')
            ->name('connections.schema');
    });

    Route::middleware('role:dba,developer,auditor')->group(function () {
        Route::get('/requests', RequestsIndex::class)->name('requests.index');
        Route::get('/requests/{queryRequest}', RequestsShow::class)->name('requests.show');
        Route::get('/requests/{queryRequest}/download', ResultDownloadController::class)->name('requests.download');
    });

    // Migration management (ADR-031). Off until QUERYPROXY_MIGRATIONS_ENABLED is set: the
    // routes answer 404 then. The policies decide who sees and writes what inside.
    Route::middleware(['migrations.enabled', 'role:dba,developer,auditor'])
        ->prefix('migrations')
        ->name('migrations.')
        ->group(function () {
            Route::get('/', MigrationProjectIndex::class)->name('index');
            Route::get('/{project}', MigrationProjectShow::class)->whereNumber('project')->name('projects.show');
            Route::get('/{project}/migrations/create', MigrationEditor::class)->whereNumber('project')->name('create');
            Route::get('/{project}/migrations/{migration}', MigrationShow::class)
                ->whereNumber(['project', 'migration'])
                ->name('show');
            Route::get('/{project}/migrations/{migration}/edit', MigrationEditor::class)
                ->whereNumber(['project', 'migration'])
                ->name('edit');
            Route::get('/{project}/targets/{target}', MigrationTargetResolve::class)
                ->whereNumber(['project', 'target'])
                ->name('targets.resolve');
        });

    // Run pages are linked from notifications, so like the request page they are
    // decided by the run's own team (MigrationRunPolicy), not by the current one.
    Route::middleware('migrations.enabled')
        ->prefix('migrations/runs')
        ->name('migrations.runs.')
        ->group(function () {
            Route::get('/{run}', MigrationRunShow::class)->whereNumber('run')->name('show');
            Route::get('/{run}/review', MigrationRunReview::class)->whereNumber('run')->name('review');
        });

    // SCIM endpoint URL and tokens (ADR-026): system admins only.
    Route::get('/settings/scim', ScimSettings::class)->middleware('admin')->name('settings.scim');

    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/teams', Teams::class)->name('teams');
        Route::get('/teams/{team}/members', TeamMembers::class)->name('teams.members');
        Route::get('/users', Users::class)->name('users');
    });
});

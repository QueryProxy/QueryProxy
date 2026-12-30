<?php

namespace App\Livewire\Approvals;

use App\Enums\MigrationRunStatus;
use App\Livewire\Migrations\RunReview;
use App\Models\ConnectionGrant;
use App\Models\ConnectionGrantRequest;
use App\Models\MigrationRun;
use App\Models\ProjectMigration;
use App\Models\QueryRequest;
use App\Models\Team;
use App\Services\Approvals\ApprovalService;
use App\Services\Approvals\DecisionRules;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Connections\GrantException;
use App\Services\Connections\GrantService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Title('Approvals')]
class Index extends Component
{
    use WithPagination;

    /** A run is approved from the list only while every script of it fits on the card. */
    private const INLINE_MIGRATIONS = 5;

    private const INLINE_SCRIPT_BYTES = 20_000;

    /** "queries", "access" or, with migration management on, "migrations". */
    #[Url]
    public string $tab = 'queries';

    public ?int $rejectingId = null;

    public string $rejectionReason = '';

    public ?int $overridingId = null;

    public string $reason = '';

    public ?int $rejectingGrantId = null;

    public string $grantRejectionNote = '';

    #[Locked]
    public ?int $overridingRunId = null;

    public string $runReason = '';

    #[Locked]
    public ?int $rejectingRunId = null;

    public string $runRejectionReason = '';

    private function team(): Team
    {
        return auth()->user()->currentTeam() ?? abort(403);
    }

    public function approve(int $requestId, ApprovalService $approvals): void
    {
        $request = QueryRequest::forTeam($this->team())->findOrFail($requestId);

        // An override carries the reason typed into the inline form; a regular
        // DBA approval has none. ApprovalService refuses an override without it.
        $reason = $this->overridingId === $request->id ? $this->reason : null;

        $approvals->approve($request, auth()->user(), 'web', $reason);

        $this->reset('overridingId', 'reason');

        session()->flash('status', "Request #{$request->id} approved and queued for execution.");
    }

    public function startOverride(int $requestId): void
    {
        $this->overridingId = $requestId;
        $this->reason = '';
        $this->rejectingId = null;
        $this->resetErrorBag();
    }

    public function startReject(int $requestId): void
    {
        $this->rejectingId = $requestId;
        $this->overridingId = null;
        $this->rejectionReason = '';
        $this->resetErrorBag();
    }

    public function reject(ApprovalService $approvals): void
    {
        $this->validate([
            'rejectionReason' => ['required', 'string', 'max:1000'],
        ], attributes: ['rejectionReason' => 'rejection reason']);

        $request = QueryRequest::forTeam($this->team())->findOrFail($this->rejectingId);

        $approvals->reject($request, auth()->user(), $this->rejectionReason);

        $this->reset('rejectingId', 'rejectionReason');
    }

    public function showTab(string $tab): void
    {
        $this->tab = match (true) {
            $tab === 'access' => 'access',
            $tab === 'migrations' && config('queryproxy.migrations.enabled') => 'migrations',
            default => 'queries',
        };
        $this->rejectingGrantId = null;
        $this->reset('overridingRunId', 'runReason', 'rejectingRunId', 'runRejectionReason');
        $this->resetErrorBag();
    }

    /**
     * Approve an access request. The decision, the self-decision ban and the
     * team check all live in GrantService (ADR-025); the component only
     * shows its refusals.
     */
    public function approveGrant(int $grantRequestId, GrantService $grants): void
    {
        $this->resetErrorBag('grant');

        $grantRequest = ConnectionGrantRequest::forTeam($this->team())->findOrFail($grantRequestId);

        try {
            $decided = $grants->approve($grantRequest, auth()->user());
        } catch (GrantException $e) {
            $this->addError('grant', $e->getMessage());

            return;
        }

        $grant = $decided->connection->grantFor($decided->requester);

        session()->flash('status', sprintf(
            'Access request #%d approved: %s now has %s to %s.',
            $decided->id,
            $decided->requester->name,
            $grant?->describe() ?? 'access',
            $decided->connection->name,
        ));
    }

    public function startRejectGrant(int $grantRequestId): void
    {
        $this->rejectingGrantId = $grantRequestId;
        $this->grantRejectionNote = '';
        $this->resetErrorBag();
    }

    public function rejectGrant(GrantService $grants): void
    {
        $this->validate([
            'grantRejectionNote' => ['required', 'string', 'max:1000'],
        ], attributes: ['grantRejectionNote' => 'rejection reason']);

        $grantRequest = ConnectionGrantRequest::forTeam($this->team())->findOrFail($this->rejectingGrantId ?? abort(422));

        try {
            $decided = $grants->reject($grantRequest, auth()->user(), $this->grantRejectionNote);
        } catch (GrantException $e) {
            $this->addError('grant', $e->getMessage());
            $this->reset('rejectingGrantId', 'grantRejectionNote');

            return;
        }

        $this->reset('rejectingGrantId', 'grantRejectionNote');

        session()->flash('status', "Access request #{$decided->id} rejected.");
    }

    /** The decision rules of a run live in MigrationRunApprovalService (ADR-031), as for a request. */
    public function approveRun(int $runId, MigrationRunApprovalService $approvals): void
    {
        $run = $this->teamRun($runId);
        $reason = $this->overridingRunId === $run->id ? $this->runReason : null;

        if (! $this->decideRun($run, fn () => $approvals->approve($run, auth()->user(), 'web', $reason))) {
            return;
        }

        $this->reset('overridingRunId', 'runReason');

        session()->flash('status', "Run #{$run->id} approved and queued for execution.");
    }

    public function startRunOverride(int $runId): void
    {
        $this->overridingRunId = $runId;
        $this->runReason = '';
        $this->rejectingRunId = null;
        $this->resetErrorBag();
    }

    public function startRunReject(int $runId): void
    {
        $this->rejectingRunId = $runId;
        $this->runRejectionReason = '';
        $this->overridingRunId = null;
        $this->resetErrorBag();
    }

    public function closeRunDecision(): void
    {
        $this->reset('overridingRunId', 'runReason', 'rejectingRunId', 'runRejectionReason');
        $this->resetErrorBag();
    }

    public function rejectRun(MigrationRunApprovalService $approvals): void
    {
        $this->validate([
            'runRejectionReason' => ['required', 'string', 'max:'.DecisionRules::MAX_REASON_LENGTH],
        ], attributes: ['runRejectionReason' => 'rejection reason']);

        $run = $this->teamRun($this->rejectingRunId ?? 0);

        if (! $this->decideRun($run, fn () => $approvals->reject($run, auth()->user(), $this->runRejectionReason))) {
            return;
        }

        $this->reset('rejectingRunId', 'runRejectionReason');

        session()->flash('status', "Run #{$run->id} rejected.");
    }

    private function teamRun(int $runId): MigrationRun
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);

        return MigrationRun::query()
            ->whereHas('project', fn ($query) => $query->where('team_id', $this->team()->id))
            ->findOrFail($runId);
    }

    /**
     * @param  callable(): void  $decision
     * @return bool false when somebody else decided first
     */
    private function decideRun(MigrationRun $run, callable $decision): bool
    {
        $this->resetErrorBag();

        try {
            $decision();
        } catch (AuthorizationException $e) {
            if ($run->refresh()->status === MigrationRunStatus::Pending) {
                throw $e;
            }

            $this->addError('run', "Run #{$run->id} has already been decided.");

            return false;
        }

        return true;
    }

    /** @return ?LengthAwarePaginator<int, MigrationRun> null while migration management is off */
    private function pendingRuns(Team $team): ?LengthAwarePaginator
    {
        if (! config('queryproxy.migrations.enabled')) {
            return null;
        }

        return MigrationRun::query()
            ->where('status', MigrationRunStatus::Pending)
            ->whereHas('project', fn ($query) => $query->where('team_id', $team->id))
            ->with(['project.team', 'connection', 'requester'])
            ->oldest()
            ->paginate(20, pageName: 'runsPage');
    }

    /**
     * What a run's card shows: everything the review screen says about it, the
     * scripts when they are short enough to be read here (without them the card
     * offers no approval), and whether approving is an override.
     *
     * @return array<string, mixed> the values of RunReview::describe() plus `inline` and `override`
     */
    private function runCard(MigrationRun $run, MigrationRunApprovalService $approvals): array
    {
        $description = RunReview::describe($run);
        $migrations = $description['items']->pluck('migration');

        return [
            ...$description,
            'inline' => $migrations->isNotEmpty()
                && $migrations->count() <= self::INLINE_MIGRATIONS
                && $migrations->sum(fn (ProjectMigration $migration) => strlen($migration->up_sql) + strlen((string) $migration->down_sql)) <= self::INLINE_SCRIPT_BYTES,
            'override' => $approvals->isOverride($run, auth()->user()),
        ];
    }

    public function render(ApprovalService $approvals)
    {
        $team = $this->team();

        $requests = QueryRequest::forTeam($team)
            ->pending()
            ->with(['connection', 'requester', 'team'])
            ->oldest()
            ->paginate(20);

        $user = auth()->user();

        $grantRequests = ConnectionGrantRequest::forTeam($team)
            ->pending()
            ->with(['connection', 'requester'])
            ->oldest()
            ->paginate(20, pageName: 'grantsPage');

        if ($this->tab === 'migrations' && ! config('queryproxy.migrations.enabled')) {
            $this->tab = 'queries';
        }

        $runs = $this->pendingRuns($team);

        return view('livewire.approvals.index', [
            'runs' => $runs,
            // The scripts are read only for the tab that shows them.
            'runCards' => $runs !== null && $this->tab === 'migrations'
                ? $runs->getCollection()->mapWithKeys(fn (MigrationRun $run) => [$run->id => $this->runCard($run, app(MigrationRunApprovalService::class))])
                : collect(),
            'requests' => $requests,
            'grantRequests' => $grantRequests,
            'currentGrants' => $this->currentGrants($grantRequests->getCollection()),
            'overrideIds' => $requests->getCollection()
                ->filter(fn (QueryRequest $r) => $approvals->isOverride($r, $user))
                ->pluck('id')
                ->all(),
        ]);
    }

    /**
     * The grant each requester holds now, keyed "connection:user", so the card
     * can say what an approval would extend.
     *
     * @param  Collection<int, ConnectionGrantRequest>  $grantRequests
     * @return Collection<string, ConnectionGrant>
     */
    private function currentGrants(Collection $grantRequests): Collection
    {
        if ($grantRequests->isEmpty()) {
            return collect();
        }

        return ConnectionGrant::query()
            ->whereIn('connection_id', $grantRequests->pluck('connection_id'))
            ->whereIn('user_id', $grantRequests->pluck('user_id'))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get()
            ->keyBy(fn (ConnectionGrant $grant) => $grant->connection_id.':'.$grant->user_id);
    }
}

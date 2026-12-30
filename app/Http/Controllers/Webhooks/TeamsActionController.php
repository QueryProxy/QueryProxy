<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\MigrationRunStatus;
use App\Http\Controllers\Controller;
use App\Models\ChatApprovalToken;
use App\Models\ChatIdentity;
use App\Models\ChatIntegration;
use App\Models\MigrationRun;
use App\Models\QueryRequest;
use App\Services\Approvals\ApprovalService;
use App\Services\Approvals\MigrationRunApprovalService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Generic HMAC-verified action endpoint for Microsoft Teams automations
 * (Power Automate flows / custom automations).
 *
 * Expected JSON body:
 *   { "action": "approve"|"reject", "request_id": 123,
 *     "actor_id": "<AAD object id>", "token": "<action token>",
 *     "reason": "optional for reject; required for an approve that is an override" }
 *
 * A migration run (ADR-031) is decided the same way, with `run_id` in place of
 * `request_id`; exactly one of the two is sent.
 *
 * `token` is the single-use action token QueryProxy put in the `queryproxy`
 * envelope of the card it posted for this request or run. The HMAC alone proves only
 * that the caller knows the shared secret; the token proves the call answers a
 * card we actually sent, and it can be spent exactly once.
 *
 * The actor is resolved through the admin-managed ChatIdentity mapping, never
 * from a self-declared email, and must belong to the integration's team. That
 * narrows a secret holder to acting *within* the team on a request they were
 * genuinely notified about — it cannot make `actor_id` itself trustworthy, so
 * the policy still has the last word on role and self-review.
 */
class TeamsActionController extends Controller
{
    /** Vague on purpose — see SlackInteractionController::UNVERIFIED_ACTION. */
    private const UNVERIFIED_ACTION = 'This approval action could not be verified. Decide on the request in QueryProxy.';

    /** The control timed out but the request is still waiting: point at the newer card. */
    private const EXPIRED_ACTION = 'This approval action could not be verified: this button has expired. Use the button in the newer message, or decide on the request in QueryProxy.';

    /** The same for a migration run card. */
    private const EXPIRED_RUN_ACTION = 'This approval action could not be verified: this button has expired. Use the button in the newer message, or decide on the run in QueryProxy.';

    private const UNLINKED_USER = 'This Teams user is not linked to a QueryProxy user. Ask an admin to set the Teams ID in Teams & Users → Manage users.';

    public function __invoke(Request $request, ApprovalService $approvals): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:approve,reject'],
            'request_id' => ['nullable', 'required_without:run_id', 'prohibits:run_id', 'integer'],
            'run_id' => ['nullable', 'required_without:request_id', 'integer'],
            'actor_id' => ['required', 'string', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var ChatIntegration $integration */
        $integration = $request->attributes->get('chat_integration');

        if (isset($validated['run_id'])) {
            return $this->decideRun($integration, $validated);
        }

        $queryRequest = QueryRequest::query()
            ->where('team_id', $integration->team_id)
            ->find($validated['request_id']);

        if (! $queryRequest) {
            return response()->json(['ok' => false, 'message' => 'Query request not found.'], 404);
        }

        if (! ChatApprovalToken::isValidFor($queryRequest, $validated['token'])) {
            return response()->json([
                'ok' => false,
                'message' => ChatApprovalToken::hasExpiredFor($queryRequest, $validated['token'])
                    ? self::EXPIRED_ACTION
                    : self::UNVERIFIED_ACTION,
            ], 422);
        }

        $identity = $this->resolveIdentity($validated['actor_id']);

        if (! $identity) {
            return response()->json(['ok' => false, 'message' => self::UNLINKED_USER], 422);
        }

        $reviewer = $identity->user;

        // Defence in depth: an identity mapped to someone outside the team
        // must not reach the policy at all.
        if (! $reviewer->belongsToTeam($integration->team)) {
            return response()->json([
                'ok' => false,
                'message' => 'This user may not decide on the request.',
            ], 403);
        }

        try {
            if ($validated['action'] === 'approve') {
                $approvals->approve($queryRequest, $reviewer, 'teams', $validated['reason'] ?? null);
                $message = "Request #{$queryRequest->id} approved and queued.";
            } else {
                $reason = $validated['reason'] ?? "Rejected via Teams by {$reviewer->name}.";
                $approvals->reject($queryRequest, $reviewer, $reason, 'teams');
                $message = "Request #{$queryRequest->id} rejected.";
            }
        } catch (ValidationException $e) {
            // An override without a reason: nothing was applied and the token
            // is still unspent, so the card can be answered again with a reason.
            return response()->json([
                'ok' => false,
                'message' => $e->errors()['reason'][0] ?? 'The reason is invalid.',
            ], 422);
        } catch (AuthorizationException) {
            return response()->json([
                'ok' => false,
                'message' => 'This user may not decide on the request (wrong role or own request).',
            ], 403);
        }

        // Burn the token only after a decision actually landed, so a call the
        // policy turned away does not spend the card's one chance to act.
        if (! ChatApprovalToken::consume($queryRequest, $validated['token'])) {
            return response()->json(['ok' => false, 'message' => self::UNVERIFIED_ACTION], 422);
        }

        return response()->json(['ok' => true, 'message' => $message]);
    }

    /**
     * @param  array{action: string, run_id: int|string, actor_id: string, token: string, reason?: string|null}  $validated
     */
    private function decideRun(ChatIntegration $integration, array $validated): JsonResponse
    {
        $run = config('queryproxy.migrations.enabled')
            ? MigrationRun::query()
                ->whereRelation('project', 'team_id', $integration->team_id)
                ->find($validated['run_id'])
            : null;

        if (! $run) {
            return response()->json(['ok' => false, 'message' => 'Migration run not found.'], 404);
        }

        if (! ChatApprovalToken::isValidFor($run, $validated['token'])) {
            return response()->json([
                'ok' => false,
                'message' => ChatApprovalToken::hasExpiredFor($run, $validated['token'])
                    ? self::EXPIRED_RUN_ACTION
                    : self::UNVERIFIED_ACTION,
            ], 422);
        }

        $identity = $this->resolveIdentity($validated['actor_id']);

        if (! $identity) {
            return response()->json(['ok' => false, 'message' => self::UNLINKED_USER], 422);
        }

        $reviewer = $identity->user;

        if (! $reviewer->belongsToTeam($integration->team)) {
            return response()->json(['ok' => false, 'message' => 'This user may not decide on the run.'], 403);
        }

        if ($run->status !== MigrationRunStatus::Pending) {
            return response()->json(['ok' => false, 'message' => 'This run is no longer waiting for a decision.'], 422);
        }

        $approvals = app(MigrationRunApprovalService::class);

        try {
            if ($validated['action'] === 'approve') {
                $approvals->approve($run, $reviewer, 'teams', $validated['reason'] ?? null);
                $message = "Migration run #{$run->id} approved and queued.";
            } else {
                $reason = $validated['reason'] ?? "Rejected via Teams by {$reviewer->name}.";
                $approvals->reject($run, $reviewer, $reason, 'teams');
                $message = "Migration run #{$run->id} rejected.";
            }
        } catch (ValidationException $e) {
            // Nothing was applied and the token is unspent. An override without
            // a reason can be repeated with one, or completed in the web form.
            $error = collect($e->errors())->flatten()->first();

            if (isset($e->errors()['reason']) && blank($validated['reason'] ?? null)) {
                $error .= ' Send it as `reason`, or give it here: '.route('migrations.runs.override', $run);
            }

            return response()->json(['ok' => false, 'message' => $error], 422);
        } catch (AuthorizationException) {
            return response()->json([
                'ok' => false,
                'message' => 'This user may not decide on the run (wrong role or own request).',
            ], 403);
        }

        if (! ChatApprovalToken::consume($run, $validated['token'])) {
            return response()->json(['ok' => false, 'message' => self::UNVERIFIED_ACTION], 422);
        }

        return response()->json(['ok' => true, 'message' => $message]);
    }

    private function resolveIdentity(string $actorId): ?ChatIdentity
    {
        return ChatIdentity::query()
            ->where('provider', 'teams')
            ->where('external_id', $actorId)
            // Suspended and soft-deleted users do not resolve: their chat identity is dead.
            ->whereHas('user', fn ($query) => $query->active())
            ->first();
    }
}

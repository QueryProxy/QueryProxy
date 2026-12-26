<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\ChatProvider;
use App\Enums\MigrationRunStatus;
use App\Http\Controllers\Controller;
use App\Models\ChatApprovalToken;
use App\Models\ChatIdentity;
use App\Models\ChatIntegration;
use App\Models\MigrationRun;
use App\Models\QueryRequest;
use App\Services\Approvals\ApprovalService;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Chat\ChatNotifier;
use App\Services\Chat\SlackRequestForm;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Slack Block Kit callback endpoint: the Approve / Reject buttons of a request
 * card (`block_actions`) and the `/queryproxy` modal (`view_submission`,
 * ADR-027). The card of a migration run (ADR-031) has the same buttons, with
 * `approve_run` / `reject_run` values.
 *
 * Two kinds of signature reach it. A request signed with a team's own signing
 * secret (incoming-webhook mode) names its integration; one signed with the
 * Slack app's signing secret only proves Slack sent it, and the integration is
 * found from the workspace in the payload and the team of the request.
 *
 * The HMAC middleware only proves that *someone holding the team's signing
 * secret* sent this body — it says nothing about who the body claims to be.
 * `payload.user.id` is caller-supplied, and a Slack member ID is public inside
 * a workspace, so on its own it is a name tag, not a credential. Three checks
 * sit between that claim and a decision:
 *
 *  - the button value must carry a live, unused action token minted when the
 *    message was posted (so the caller must have seen our message, and each
 *    message decides exactly once);
 *  - the Slack ID must map to a ChatIdentity an admin created for the
 *    workspace the click came from;
 *  - that user must belong to the integration's team.
 *
 * The QueryRequestPolicy (for a run, the MigrationRunPolicy) then has the last
 * word on role and self-review.
 */
class SlackInteractionController extends Controller
{
    /**
     * Deliberately vague: a caller who cannot produce a valid token should not
     * learn whether the token was unknown, expired, already spent, or whether
     * the identity they claimed exists at all.
     */
    private const UNVERIFIED_ACTION = 'This approval action could not be verified. Open the request in QueryProxy to decide.';

    /** The control timed out but the request is still waiting: point at the newer card. */
    private const EXPIRED_ACTION = 'This approval action could not be verified: this button has expired. Use the button in the newer message, or open the request in QueryProxy.';

    /** The same for a migration run card. */
    private const EXPIRED_RUN_ACTION = 'This approval action could not be verified: this button has expired. Use the button in the newer message, or open the run in QueryProxy.';

    private const UNLINKED_USER = 'Your Slack account is not linked to a QueryProxy user. '
        .'Ask an admin to set your Slack member ID in Teams & Users → Manage users.';

    public function __invoke(Request $request, ApprovalService $approvals, SlackRequestForm $form): JsonResponse|Response
    {
        $payload = json_decode((string) $request->input('payload'), true);

        if (is_array($payload) && ($payload['type'] ?? null) === 'view_submission') {
            return $this->viewSubmission($request, $payload, $form);
        }

        if (! is_array($payload) || ($payload['type'] ?? null) !== 'block_actions') {
            return response()->json(['text' => 'Unsupported payload.'], 400);
        }

        /** @var ChatIntegration|null $integration null when the Slack app's signing secret signed the request */
        $integration = $request->attributes->get('chat_integration');

        $action = $payload['actions'][0]['value'] ?? '';

        if (! preg_match('/^(approve|reject)(_run)?:(\d+):([A-Za-z0-9]+)$/', $action, $matches)) {
            // A decision-shaped value without a token is either a message from
            // before tokens existed or a hand-rolled forgery; both are refused.
            if (preg_match('/^(approve|reject)(_run)?:/', (string) $action)) {
                return $this->ephemeral(self::UNVERIFIED_ACTION);
            }

            // Not an actionable button (e.g. the "Open in QueryProxy" link).
            return response()->json([]);
        }

        [, $verb, $runMarker, $requestId, $token] = $matches;

        if ($runMarker !== '') {
            return $this->decideRun($request, $payload, $integration, $verb, (int) $requestId, $token);
        }

        // Signed with the Slack app's secret: the integration is found below.
        $appSigned = $integration === null;

        $queryRequest = QueryRequest::query()
            ->when($integration, fn ($query) => $query->where('team_id', $integration->team_id))
            ->find((int) $requestId);

        if (! $queryRequest) {
            // An app-signed caller must not learn which request ids exist.
            return $this->ephemeral($appSigned ? self::UNVERIFIED_ACTION : 'This query request no longer exists.');
        }

        $integration = $this->resolveIntegration($request, $integration, $queryRequest->team_id, $payload);

        if ($integration === null) {
            return $this->ephemeral(self::UNVERIFIED_ACTION);
        }

        if (! ChatApprovalToken::isValidFor($queryRequest, $token)) {
            return $this->ephemeral(
                ChatApprovalToken::hasExpiredFor($queryRequest, $token) ? self::EXPIRED_ACTION : self::UNVERIFIED_ACTION,
            );
        }

        $identity = $this->resolveIdentity($payload);

        if (! $identity) {
            return $this->ephemeral(self::UNLINKED_USER);
        }

        $reviewer = $identity->user;

        // Defence in depth: the policy already requires the DBA role in this
        // team, but an identity mapped to an outsider must never even reach it.
        if (! $reviewer->belongsToTeam($integration->team)) {
            return $this->ephemeral('You are not allowed to decide on this request.');
        }

        // An override needs a written reason, and the card has no place to
        // type one. Nothing is applied and the token stays unspent: the
        // reviewer is sent to the web form, which collects the reason and
        // applies the override there.
        if ($verb === 'approve'
            && Gate::forUser($reviewer)->allows('review', $queryRequest)
            && $approvals->isOverride($queryRequest, $reviewer)) {
            return $this->ephemeral(
                'Approving this request would be an override, which needs a written reason. '
                .'Nothing was approved. Give the reason here: '.route('requests.override', $queryRequest),
            );
        }

        try {
            if ($verb === 'approve') {
                $approvals->approve($queryRequest, $reviewer, 'slack');
                $outcome = "✅ Request #{$queryRequest->id} approved by {$reviewer->name} — queued for execution.";
            } else {
                $approvals->reject($queryRequest, $reviewer, "Rejected via Slack by {$reviewer->name}.", 'slack');
                $outcome = "⛔ Request #{$queryRequest->id} rejected by {$reviewer->name}.";
            }
        } catch (AuthorizationException) {
            return $this->ephemeral('You are not allowed to decide on this request (wrong team role, or it is your own request).');
        }

        // Burn the token only once a decision actually landed, so a click the
        // policy turned away does not cost the channel its one chance to act.
        if (! ChatApprovalToken::consume($queryRequest, $token)) {
            return $this->ephemeral(self::UNVERIFIED_ACTION);
        }

        // With the Slack app the card was already updated in place (chat.update)
        // by the approval; replying here as well would overwrite it with the
        // short text. Without a stored message, or in webhook mode, replace it.
        if ($integration->bot_token !== null && filled($queryRequest->slack_ts)) {
            return response()->json([]);
        }

        // Replace the original message so the buttons disappear.
        return response()->json([
            'replace_original' => true,
            'text' => $outcome,
        ]);
    }

    /**
     * A button on a migration run card: the same checks as for a request, and
     * the decision goes through MigrationRunApprovalService.
     *
     * @param  array<string, mixed>  $payload
     */
    private function decideRun(Request $request, array $payload, ?ChatIntegration $integration, string $verb, int $runId, string $token): JsonResponse
    {
        if (! config('queryproxy.migrations.enabled')) {
            return $this->ephemeral(self::UNVERIFIED_ACTION);
        }

        $appSigned = $integration === null;

        $run = MigrationRun::query()
            ->when($integration, fn ($query) => $query->whereRelation('project', 'team_id', $integration->team_id))
            ->find($runId);

        if (! $run) {
            return $this->ephemeral($appSigned ? self::UNVERIFIED_ACTION : 'This migration run no longer exists.');
        }

        $integration = $this->resolveIntegration($request, $integration, $run->project->team_id, $payload);

        if ($integration === null) {
            return $this->ephemeral(self::UNVERIFIED_ACTION);
        }

        if (! ChatApprovalToken::isValidFor($run, $token)) {
            return $this->ephemeral(
                ChatApprovalToken::hasExpiredFor($run, $token) ? self::EXPIRED_RUN_ACTION : self::UNVERIFIED_ACTION,
            );
        }

        $identity = $this->resolveIdentity($payload);

        if (! $identity) {
            return $this->ephemeral(self::UNLINKED_USER);
        }

        $reviewer = $identity->user;

        if (! $reviewer->belongsToTeam($integration->team)) {
            return $this->ephemeral('You are not allowed to decide on this run.');
        }

        // Decided or cancelled elsewhere: take the buttons off the card.
        if ($run->status !== MigrationRunStatus::Pending) {
            return $this->settledRun($run);
        }

        $approvals = app(MigrationRunApprovalService::class);

        // As for a request: an override needs a written reason, so it is
        // completed in the web form and the token stays unspent.
        if ($verb === 'approve'
            && Gate::forUser($reviewer)->allows('review', $run)
            && $approvals->isOverride($run, $reviewer)) {
            return $this->ephemeral(
                'Approving this run would be an override, which needs a written reason. '
                .'Nothing was approved. Give the reason here: '.route('migrations.runs.override', $run),
            );
        }

        try {
            if ($verb === 'approve') {
                $approvals->approve($run, $reviewer, 'slack');
                $outcome = "✅ Migration run #{$run->id} approved by {$reviewer->name} — queued for execution.";
            } else {
                $approvals->reject($run, $reviewer, "Rejected via Slack by {$reviewer->name}.", 'slack');
                $outcome = "⛔ Migration run #{$run->id} rejected by {$reviewer->name}.";
            }
        } catch (AuthorizationException) {
            // The service reloaded the run: another decision may have won the race.
            return $run->status !== MigrationRunStatus::Pending
                ? $this->settledRun($run)
                : $this->ephemeral('You are not allowed to decide on this run (wrong team role, or it is your own request).');
        } catch (ValidationException $e) {
            // The range no longer holds; nothing was applied.
            return $this->ephemeral(collect($e->errors())->flatten()->first());
        }

        if (! ChatApprovalToken::consume($run, $token)) {
            return $this->ephemeral(self::UNVERIFIED_ACTION);
        }

        if ($integration->bot_token !== null && filled($run->slack_ts)) {
            return response()->json([]);
        }

        return response()->json([
            'replace_original' => true,
            'text' => $outcome,
        ]);
    }

    private function settledRun(MigrationRun $run): JsonResponse
    {
        app(ChatNotifier::class)->refreshRunCard($run);

        return $this->ephemeral(
            "Migration run #{$run->id} is no longer waiting for a decision ({$run->status->label()}). Nothing was changed.",
        );
    }

    /**
     * The integration a click belongs to. A request signed with a team's own
     * signing secret already names it; for the Slack app it is found from the
     * team of the subject and the workspace of the click.
     *
     * @param  ChatIntegration|null  $signed  the integration whose own secret signed the request
     * @param  array<string, mixed>  $payload
     */
    private function resolveIntegration(Request $request, ?ChatIntegration $signed, int $teamId, array $payload): ?ChatIntegration
    {
        // Slack app: the workspace that sent the click must be the one the
        // request's team installed the app in ...
        $signed ??= ChatIntegration::query()
            ->enabledFor(ChatProvider::Slack)
            ->where('team_id', $teamId)
            ->where('slack_team_id', (string) ($payload['team']['id'] ?? ''))
            ->whereNotNull('bot_token')
            ->first();

        // ... or, for a team still in webhook mode whose own signing secret is
        // the app's (it also verified this request), that team's integration.
        // A team with an installation is bound to its workspace and gets no
        // such fallback.
        return $signed ?? $request->attributes->get('slack_signed_integrations')
            ?->first(fn (ChatIntegration $candidate) => $candidate->team_id === $teamId && blank($candidate->bot_token));
    }

    /**
     * A Slack member id is only meaningful inside the workspace it was linked
     * in: the identity must belong to the workspace of this click.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveIdentity(array $payload): ?ChatIdentity
    {
        return ChatIdentity::query()
            ->forSlackWorkspace((string) ($payload['team']['id'] ?? ''))
            ->where('external_id', $payload['user']['id'] ?? '')
            // Suspended and soft-deleted users do not resolve: their chat identity is dead.
            ->whereHas('user', fn ($query) => $query->active())
            ->first();
    }

    /**
     * The `/queryproxy` modal was submitted. Only the Slack app can reach it:
     * the modal is opened by the app's slash command.
     *
     * @param  array<string, mixed>  $payload
     */
    private function viewSubmission(Request $request, array $payload, SlackRequestForm $form): JsonResponse|Response
    {
        abort_unless($request->attributes->get('slack_app_verified') === true, 401, 'Invalid Slack signature.');

        if (($payload['view']['callback_id'] ?? null) !== SlackRequestForm::CALLBACK_ID) {
            return response()->json(['text' => 'Unsupported payload.'], 400);
        }

        $result = $form->submit($payload);

        // An empty body closes the modal.
        return $result === [] ? response('', 200) : response()->json($result);
    }

    private function ephemeral(string $text): JsonResponse
    {
        return response()->json([
            'response_type' => 'ephemeral',
            'replace_original' => false,
            'text' => $text,
        ]);
    }
}

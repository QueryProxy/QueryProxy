<?php

namespace App\Services\Chat;

use App\Enums\AuditEvent;
use App\Enums\ChatProvider;
use App\Enums\ChatSqlMode;
use App\Enums\DbDriver;
use App\Enums\GrantRequestStatus;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Enums\QueryRequestStatus;
use App\Enums\TeamRole;
use App\Livewire\Migrations\RunReview;
use App\Models\ChatApprovalToken;
use App\Models\ChatIdentity;
use App\Models\ChatIntegration;
use App\Models\ConnectionGrant;
use App\Models\ConnectionGrantRequest;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Models\QueryRequest;
use App\Notifications\Concerns\DescribesMigrationRun;
use App\Services\Migrations\MigrationResume;
use App\Services\Sql\SqlInspector;
use App\Services\Sql\SqlRedactor;
use App\Support\ExecutionTimeout;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Posts the lifecycle messages of query requests and migration runs to the
 * team's configured chat channels.
 * Failures are logged, never thrown — chat being down must not break the flow.
 *
 * A Slack integration with an installed app (bot token and channel, ADR-027)
 * posts through chat.postMessage, remembers the channel and `ts` of each
 * request's or run's card and updates that card as it moves on. Every other
 * integration keeps the incoming webhook, which cannot update a message.
 */
class ChatNotifier
{
    use DescribesMigrationRun;

    /**
     * Teams webhook hosts that belong to Workflows (Power Automate), which
     * expects an Adaptive Card message. Every other Teams host is a legacy
     * Office 365 connector URL and keeps receiving the MessageCard.
     */
    public const WORKFLOWS_HOSTS = ['*.powerplatform.com', '*.logic.azure.com'];

    public function __construct(private readonly SlackClient $slack) {}

    public function requestSubmitted(QueryRequest $request): void
    {
        $this->postRequestCard($request);

        foreach ($this->integrations($request) as $integration) {
            if ($integration->usesSlackBot() && $integration->dm_approvers) {
                $this->directMessageApprovers($integration, $request);
            }
        }
    }

    /**
     * The "still waiting" nudge. It carries fresh action tokens, so the
     * buttons work even when the original message has aged out.
     */
    public function requestReminder(QueryRequest $request): void
    {
        $this->postRequestCard($request, sprintf(
            '⏰ Reminder: request #%d has been waiting for review since %s.',
            $request->id,
            $request->created_at->copy()->utc()->toDayDateTimeString().' UTC',
        ));
    }

    /**
     * The buttons of the earlier message have expired while the request is
     * still pending: post the card again with new tokens.
     */
    public function requestCardRenewed(QueryRequest $request): void
    {
        $this->postRequestCard($request, sprintf(
            '🔄 The buttons on the earlier message for request #%d have expired. Use the buttons on this message.',
            $request->id,
        ));
    }

    /** A migration run waits for a decision (ADR-031): its card, and the approvers' direct messages. */
    public function runSubmitted(MigrationRun $run): void
    {
        $this->guarded('posting the migration run card', $run, function () use ($run) {
            $this->postRunCard($run);

            foreach ($this->integrations($run) as $integration) {
                if ($integration->usesSlackBot() && $integration->dm_approvers) {
                    $this->directMessageApprovers($integration, $run);
                }
            }
        });
    }

    /** The "still waiting" nudge of a run, with fresh action tokens. */
    public function runReminder(MigrationRun $run): void
    {
        $this->guarded('posting the migration run reminder', $run, fn () => $this->postRunCard($run, sprintf(
            '⏰ Reminder: migration run #%d has been waiting for review since %s.',
            $run->id,
            $run->created_at->copy()->utc()->toDayDateTimeString().' UTC',
        )));
    }

    /**
     * The buttons of the earlier message have expired while the run is still
     * pending: post the card again with new tokens.
     */
    public function runCardRenewed(MigrationRun $run): void
    {
        $this->guarded('renewing the migration run card', $run, fn () => $this->postRunCard($run, sprintf(
            '🔄 The buttons on the earlier message for migration run #%d have expired. Use the buttons on this message.',
            $run->id,
        )));
    }

    /** Approved or rejected: the card shows it, a webhook gets a line of text. */
    public function runDecided(MigrationRun $run): void
    {
        $this->guarded('announcing the migration run decision', $run, function () use ($run) {
            // The status as stored now: a worker may already have moved the run on.
            $run = $run->fresh() ?? $run;
            $approved = $run->status !== MigrationRunStatus::Rejected;

            $text = sprintf(
                '%s Migration run #%d (%s) was %s by %s.',
                $approved ? '✅' : '⛔',
                $run->id,
                $this->runSummary($run),
                $approved ? 'approved' : 'rejected',
                $run->reviewer?->name ?? 'a reviewer',
            );

            foreach ($this->integrations($run) as $integration) {
                if (! $this->updateRunCard($integration, $run)) {
                    $this->postTextTo($integration, $text);
                }
            }
        });
    }

    /**
     * The run began to execute: the Slack app card says so. A webhook cannot
     * change a posted message, and the start of a run is not one of the things
     * PRD 3.11 announces, so nothing else is sent. Does nothing once the run
     * has ended.
     */
    public function runStarted(MigrationRun $run): void
    {
        $this->guarded('showing the migration run as running', $run, function () use ($run) {
            foreach ($this->integrations($run) as $integration) {
                // Read before every card: the run may have ended during the call before.
                $run = $run->fresh() ?? $run;

                if ($run->status !== MigrationRunStatus::Running) {
                    return;
                }

                $this->updateRunCard($integration, $run);
            }
        });
    }

    /**
     * The run succeeded, failed or was stopped. Every channel hears it (PRD
     * 3.11); the Slack app also updates the card and answers in its thread.
     * Never SQL text or the error message.
     */
    public function runFinished(MigrationRun $run): void
    {
        $this->guarded('announcing the migration run outcome', $run, function () use ($run) {
            $run = $run->fresh() ?? $run;
            $outcome = $this->runOutcome($run);

            foreach ($this->integrations($run) as $integration) {
                if ($this->updateRunCard($integration, $run)) {
                    $this->replyToRunCard($integration, $run, $outcome);
                } else {
                    $this->postTextTo($integration, $outcome);
                }
            }
        });
    }

    /** Redraw the card of a run that is no longer pending, without its buttons. Slack app only. */
    public function refreshRunCard(MigrationRun $run): void
    {
        $this->guarded('updating the Slack card', $run, function () use ($run) {
            // The caller's model may predate the card: read where it is now.
            $run = $run->fresh() ?? $run;

            foreach ($this->integrations($run) as $integration) {
                $this->updateRunCard($integration, $run);
            }
        });
    }

    private function postRunCard(MigrationRun $run, ?string $lead = null): void
    {
        $integrations = $this->integrations($run);

        if ($integrations->isEmpty()) {
            return;
        }

        $migrations = RunReview::migrationsOf($run);
        $facts = $this->runFacts($run, $migrations);
        $preview = $this->runSqlPreview($run, $migrations);

        foreach ($integrations as $integration) {
            $token = ChatApprovalToken::issueFor($run);

            $payload = match (true) {
                $integration->provider === ChatProvider::Slack => $this->slackRunMessage($run, $token, $facts, $preview, $lead),
                $this->usesAdaptiveCard($integration) => $this->teamsRunAdaptiveCard($run, $token, $facts, $preview, $lead),
                default => $this->teamsRunCard($run, $token, $facts, $preview, $lead),
            };

            if ($integration->usesSlackBot() && $this->postCardAsBot($integration, $run, $payload)) {
                continue;
            }

            $this->post($integration, $payload);
        }
    }

    private function postRequestCard(QueryRequest $request, ?string $lead = null): void
    {
        foreach ($this->integrations($request) as $integration) {
            // One token per integration, so a decision taken in Slack does not
            // silently invalidate the Teams card and vice versa.
            $token = ChatApprovalToken::issueFor($request);

            $payload = match (true) {
                $integration->provider === ChatProvider::Slack => $this->slackSubmittedMessage($request, $token, $lead),
                $this->usesAdaptiveCard($integration) => $this->teamsAdaptiveCard($request, $token, $lead),
                default => $this->teamsSubmittedCard($request, $token, $lead),
            };

            if ($integration->usesSlackBot() && $this->postCardAsBot($integration, $request, $payload)) {
                continue;
            }

            $this->post($integration, $payload);
        }
    }

    public function requestDecided(QueryRequest $request): void
    {
        $approved = $request->status !== QueryRequestStatus::Rejected;

        $text = sprintf(
            '%s Request #%d (%s) was %s by %s.',
            $approved ? '✅' : '⛔',
            $request->id,
            $request->connection->name,
            $approved ? 'approved' : 'rejected',
            $request->reviewer?->name ?? 'a reviewer',
        );

        foreach ($this->integrations($request) as $integration) {
            // The card shows the decision itself; a follow-up message would
            // only repeat it. Webhooks cannot update, so they get the text.
            if (! $this->updateCard($integration, $request)) {
                $this->postTextTo($integration, $text);
            }
        }
    }

    /** The approved request is picked up by a worker. Slack app only. */
    public function requestStarted(QueryRequest $request): void
    {
        $this->updateCards($request, QueryRequestStatus::Running);
    }

    /** A pending or running request was cancelled. Slack app only. */
    public function requestCancelled(QueryRequest $request): void
    {
        $this->updateCards($request);
    }

    /**
     * The run ended (completed or failed): update the card and reply in its
     * thread with the outcome. Slack app only; the webhook mode has no
     * message to update.
     */
    public function requestFinished(QueryRequest $request): void
    {
        $this->updateCards($request);

        $this->guarded('posting the Slack thread reply', $request, function () use ($request) {
            foreach ($this->integrations($request) as $integration) {
                $this->replyInThread($integration, $request);
            }
        });
    }

    /**
     * A developer asked for time-bound access (ADR-025). Text only, with no
     * action buttons: the DBA decides in the web UI. The free-text reason is
     * left out on purpose; the DBA reads it in the app. Names are escaped for
     * Slack in postText().
     */
    public function grantRequested(ConnectionGrantRequest $grantRequest): void
    {
        $this->postText($grantRequest->team_id, sprintf(
            '🔑 %s asked for %s access to %s for %s. Decide in QueryProxy.',
            $grantRequest->requester->name,
            $grantRequest->access_level->value,
            $grantRequest->connection->name,
            $grantRequest->durationLabel(),
        ));
    }

    /**
     * The DBA's decision on an access request (ADR-025). $grant is the grant
     * as stored after an approval, so the message states what is in force
     * (an earlier, wider grant is never shortened by an approval).
     */
    public function grantDecided(ConnectionGrantRequest $grantRequest, ?ConnectionGrant $grant = null): void
    {
        $approved = $grantRequest->status === GrantRequestStatus::Approved;

        $this->postText($grantRequest->team_id, sprintf(
            '%s Access request #%d (%s, %s) by %s was %s by %s%s.',
            $approved ? '✅' : '⛔',
            $grantRequest->id,
            $grantRequest->connection->name,
            $grantRequest->access_level->value,
            $grantRequest->requester->name,
            $approved ? 'approved' : 'rejected',
            $grantRequest->decider?->name ?? 'a reviewer',
            $approved && $grant !== null ? '; now in force: '.$grant->describe() : '',
        ));
    }

    /**
     * One plain-text message to every enabled integration of the team. Slack
     * reads `<!channel>` and similar in a message, so the three characters
     * Slack documents as control characters are escaped there; a user name
     * cannot raise a mention.
     */
    private function postText(int $teamId, string $text): void
    {
        $integrations = ChatIntegration::query()
            ->where('team_id', $teamId)
            ->where('enabled', true)
            ->get();

        foreach ($integrations as $integration) {
            $this->postTextTo($integration, $text);
        }
    }

    /** One plain-text message to one integration, through the bot when it has one. */
    private function postTextTo(ChatIntegration $integration, string $text): void
    {
        if ($integration->usesSlackBot()) {
            try {
                $this->slack->postMessage($integration->bot_token, $integration->slack_channel_id, ['text' => $this->slackEscape($text)]);

                return;
            } catch (SlackApiException $e) {
                $this->botFailed($integration, $e);
            }
        }

        $payload = match (true) {
            $integration->provider === ChatProvider::Slack => ['text' => $this->slackEscape($text)],
            $this->usesAdaptiveCard($integration) => $this->adaptiveMessage([
                ['type' => 'TextBlock', 'text' => $text, 'wrap' => true],
            ], $text),
            default => ['type' => 'MessageCard', '@context' => 'https://schema.org/extensions', 'summary' => $text, 'text' => $text],
        };

        $this->post($integration, $payload);
    }

    private function slackEscape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * @return Collection<int, ChatIntegration>
     */
    private function integrations(QueryRequest|MigrationRun $subject): Collection
    {
        return ChatIntegration::query()
            ->where('team_id', $subject instanceof MigrationRun ? $subject->project->team_id : $subject->team_id)
            ->where('enabled', true)
            ->get();
    }

    /** Is this Teams integration a Workflows URL (Adaptive Card) rather than a legacy connector? */
    private function usesAdaptiveCard(ChatIntegration $integration): bool
    {
        if ($integration->provider !== ChatProvider::Teams) {
            return false;
        }

        $host = strtolower((string) parse_url((string) $integration->webhook_url, PHP_URL_HOST));

        return collect(self::WORKFLOWS_HOSTS)->contains(fn (string $pattern) => Str::is($pattern, $host));
    }

    private function post(ChatIntegration $integration, array $payload): void
    {
        // An app-only Slack installation has no webhook to fall back to.
        if (blank($integration->webhook_url)) {
            return;
        }

        try {
            // No redirects: an allowed host must not be able to bounce the
            // request to an internal target (SSRF via 30x).
            Http::timeout(5)
                ->withOptions(['allow_redirects' => false])
                ->post($integration->webhook_url, $payload)
                ->throw();
        } catch (Throwable $e) {
            Log::warning('QueryProxy: chat notification failed', [
                'team_id' => $integration->team_id,
                'provider' => $integration->provider->value,
                'error' => $this->redactWebhookUrl($e->getMessage(), $integration),
            ]);
        }
    }

    /**
     * The webhook URL *is* the bearer credential — for a Slack incoming hook
     * the secret is the path itself — which is why it is stored encrypted and
     * never echoed back to the UI. Transport failures blow a hole in that:
     * Guzzle wraps the cURL message including the full effective URL, and its
     * own redaction only masks userinfo, never the path. So scrub the URL out
     * of anything derived from the exception before it reaches the log, the
     * same way DynamicConnectionFactory::redactError() scrubs DSN secrets.
     */
    private function redactWebhookUrl(string $message, ChatIntegration $integration): string
    {
        $url = (string) $integration->webhook_url;

        return $url === '' ? $message : str_replace($url, '[redacted-webhook]', $message);
    }

    /**
     * Slack Block Kit message with interactive Approve / Reject buttons.
     * Button clicks arrive at /webhooks/slack/interactions (HMAC-verified).
     *
     * The button values carry the single-use action token alongside the
     * request id; the callback endpoint refuses any value without one.
     *
     * @return array<string, mixed>
     */
    private function slackSubmittedMessage(QueryRequest $request, string $token, ?string $lead = null): array
    {
        $sqlPreview = $this->sqlPreview($request);

        return [
            'text' => ($lead ? $lead."\n" : '').sprintf(
                'New query request #%d from %s%s',
                $request->id,
                $request->requester->name,
                $request->is_ddl ? ' (DDL)' : '',
            ),
            'blocks' => [
                [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => ($lead ? "_{$lead}_\n" : '').sprintf(
                            "*New %s request #%d*%s\n*Requester:* %s\n*Connection:* %s%s",
                            strtoupper($request->type->value),
                            $request->id,
                            $request->is_ddl ? ' · *DDL*' : '',
                            $request->requester->name,
                            $request->connection->name,
                            $request->title ? "\n*Title:* {$request->title}" : '',
                        ),
                    ],
                ],
                [
                    'type' => 'section',
                    'text' => ['type' => 'mrkdwn', 'text' => "```{$sqlPreview}```"],
                ],
                [
                    'type' => 'actions',
                    'elements' => [
                        [
                            'type' => 'button',
                            'style' => 'primary',
                            'text' => ['type' => 'plain_text', 'text' => 'Approve'],
                            'action_id' => 'queryproxy_approve',
                            'value' => "approve:{$request->id}:{$token}",
                            'confirm' => [
                                'title' => ['type' => 'plain_text', 'text' => 'Approve request?'],
                                'text' => ['type' => 'plain_text', 'text' => "Request #{$request->id} will be executed."],
                                'confirm' => ['type' => 'plain_text', 'text' => 'Approve'],
                                'deny' => ['type' => 'plain_text', 'text' => 'Cancel'],
                            ],
                        ],
                        [
                            'type' => 'button',
                            'style' => 'danger',
                            'text' => ['type' => 'plain_text', 'text' => 'Reject'],
                            'action_id' => 'queryproxy_reject',
                            'value' => "reject:{$request->id}:{$token}",
                        ],
                        [
                            'type' => 'button',
                            'text' => ['type' => 'plain_text', 'text' => 'Open in QueryProxy'],
                            'action_id' => 'queryproxy_open',
                            'url' => route('requests.show', $request),
                        ],
                    ],
                ],
            ],
        ];
    }

    private function sqlPreview(QueryRequest $request): string
    {
        return $this->preview([['', (string) $request->sql_prepared]], $request->connection?->driver);
    }

    /**
     * SQL literals can carry sensitive values (ADR-017): by default they are
     * replaced by `?`, and SQL the redactor cannot parse is not sent at all.
     * Scripts beyond the preview limit are not read.
     *
     * @param  iterable<array{0: string, 1: string}>  $scripts  a header of our own and the SQL it introduces
     */
    private function preview(iterable $scripts, ?DbDriver $driver): string
    {
        $mode = ChatSqlMode::fromConfig(config('queryproxy.chat_include_sql'));

        if ($mode === ChatSqlMode::None) {
            return '(SQL preview disabled — review in QueryProxy)';
        }

        $preview = '';

        foreach ($scripts as [$header, $sql]) {
            if ($mode === ChatSqlMode::LiteralsRedacted) {
                $sql = app(SqlRedactor::class)->redact($sql, $driver);

                if ($sql === null) {
                    return '(SQL hidden — review in QueryProxy)';
                }
            }

            // The header is added after redaction, which drops comments.
            $preview .= ($preview === '' ? '' : "\n").$header.$sql;

            if (mb_strlen($preview) > 400) {
                break;
            }
        }

        return (string) str($preview)->limit(400);
    }

    /**
     * Teams MessageCard: informational with a deep link (interactive approval
     * for Teams runs through the generic HMAC action endpoint, e.g. from a
     * Power Automate flow).
     *
     * The single-use action token travels in a `queryproxy` envelope rather
     * than a visible fact: MessageCard renderers ignore unknown top-level
     * keys, so the automation reading the payload can pick it up without the
     * token being splashed across the channel.
     *
     * @return array<string, mixed>
     */
    private function teamsSubmittedCard(QueryRequest $request, string $token, ?string $lead = null): array
    {
        return [
            'queryproxy' => [
                'request_id' => $request->id,
                'action_token' => $token,
            ],
            'type' => 'MessageCard',
            '@context' => 'https://schema.org/extensions',
            'summary' => ($lead ? $lead.' ' : '').sprintf('New query request #%d%s', $request->id, $request->is_ddl ? ' (DDL)' : ''),
            'themeColor' => '6366F1',
            'title' => sprintf(
                'New %s request #%d%s',
                strtoupper($request->type->value),
                $request->id,
                $request->is_ddl ? ' · DDL' : '',
            ),
            'sections' => [
                [
                    'facts' => [
                        ['name' => 'Requester', 'value' => $request->requester->name],
                        ['name' => 'Connection', 'value' => $request->connection->name],
                        ['name' => 'Statements', 'value' => (string) $request->statement_count],
                    ],
                    'text' => ($lead ? $lead."\n\n" : '').'```'.$this->sqlPreview($request).'```',
                ],
            ],
            'potentialAction' => [
                [
                    '@type' => 'OpenUri',
                    'name' => 'Review in QueryProxy',
                    'targets' => [['os' => 'default', 'uri' => route('requests.show', $request)]],
                ],
            ],
        ];
    }

    /**
     * Teams Workflows (Power Automate) Adaptive Card 1.5: informational with a
     * deep link. Approval from Teams still goes through the HMAC-signed action
     * endpoint (ADR-004), called by the flow; the single-use token rides in the
     * same top-level `queryproxy` envelope the legacy card uses, which the
     * flow reads from the trigger body and Teams never renders.
     *
     * @return array<string, mixed>
     */
    private function teamsAdaptiveCard(QueryRequest $request, string $token, ?string $lead = null): array
    {
        $title = sprintf(
            'New %s request #%d%s',
            strtoupper($request->type->value),
            $request->id,
            $request->is_ddl ? ' · DDL' : '',
        );

        $body = [];

        if ($lead) {
            $body[] = ['type' => 'TextBlock', 'text' => $lead, 'wrap' => true, 'color' => 'Attention'];
        }

        $body[] = ['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true];
        $body[] = [
            'type' => 'FactSet',
            'facts' => [
                ['title' => 'Requester', 'value' => $request->requester->name],
                ['title' => 'Connection', 'value' => $request->connection->name],
                ['title' => 'Statements', 'value' => (string) $request->statement_count],
            ],
        ];
        // A TextRun is not parsed as markdown (a TextBlock is), so `a*b, c*d`
        // reaches the reviewer exactly as written.
        $body[] = [
            'type' => 'RichTextBlock',
            'inlines' => [[
                'type' => 'TextRun',
                'text' => $this->sqlPreview($request),
                'fontType' => 'Monospace',
            ]],
        ];

        return [
            'queryproxy' => [
                'request_id' => $request->id,
                'action_token' => $token,
            ],
        ] + $this->adaptiveMessage($body, sprintf(
            'New query request #%d%s',
            $request->id,
            $request->is_ddl ? ' (DDL)' : '',
        ), [
            [
                'type' => 'Action.OpenUrl',
                'title' => 'Review in QueryProxy',
                'url' => route('requests.show', $request),
            ],
        ]);
    }

    /**
     * What every card of a run states: who, which project and target, the
     * migration range, how the scripts run and for how long, and where a retry
     * picks up. The same facts the review screen shows (PRD 3.11), computed
     * without its redacted copies of every script.
     *
     * The mode of a rollback is read from its down script; with $parseScripts
     * off that line is left out.
     *
     * @param  Collection<int, ProjectMigration>  $migrations
     * @return array<string, string> label => value
     */
    private function runFacts(MigrationRun $run, Collection $migrations, bool $parseScripts = true): array
    {
        $ceiling = (int) config('queryproxy.migrations.timeout', ExecutionTimeout::MIGRATION_DEFAULT);

        $facts = [
            'Requester' => $run->requester->name,
            'Project' => $run->project->name,
            'Target' => $run->connection->name,
            'Migrations' => sprintf(
                '%s (%d)',
                $run->from_sequence === $run->to_sequence ? $run->from_sequence : $run->from_sequence.'-'.$run->to_sequence,
                $migrations->count(),
            ),
        ];

        $rollback = $run->kind === MigrationRunKind::Rollback;

        if (! $rollback || $parseScripts) {
            $facts['Transaction'] = $migrations
                ->map(fn (ProjectMigration $migration) => $rollback
                    ? $this->rollbackTxMode((string) $migration->down_sql, $run->connection->driver)
                    : $migration->tx_mode)
                ->map(fn (?MigrationTxMode $mode) => $mode?->label() ?? 'Unknown')
                ->unique()
                ->implode(', ');
        }

        $facts['Timeout'] = $migrations
            ->map(fn (ProjectMigration $migration) => ExecutionTimeout::forMigration($migration->timeout_seconds, $ceiling).' s')
            ->unique()
            ->implode(', ');
        $facts['Lock wait'] = (int) config('queryproxy.migrations.lock_timeout').' s';

        $retry = $this->retrySummary($run);

        if ($retry !== null) {
            $facts['Retry'] = $retry;
        }

        return $facts;
    }

    /** The mode a down script runs in, read the way the executor reads it; null when the guard refuses it. */
    private function rollbackTxMode(string $script, DbDriver $driver): ?MigrationTxMode
    {
        if (trim($script) === '') {
            return null;
        }

        try {
            return app(SqlInspector::class)->inspectMigration($script, $driver)->txMode;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** Where a retry picks the interrupted migration up again (K-4); null when the run is no retry. */
    private function retrySummary(MigrationRun $run): ?string
    {
        if ($run->retry_of_run_id === null) {
            return null;
        }

        $previous = MigrationStep::query()
            ->where('run_id', $run->retry_of_run_id)
            ->where('sequence', $run->from_sequence)
            ->first();

        if ($previous === null) {
            return "of run #{$run->retry_of_run_id}";
        }

        $done = MigrationResume::resumablePrefix($previous);

        return sprintf(
            'of run #%d; migration %d %s',
            $run->retry_of_run_id,
            $previous->sequence,
            $done > 0 ? 'resumes at statement '.($done + 1) : 'runs again from its first statement',
        );
    }

    /**
     * The start of the scripts the run would execute: `up` of an apply, `down`
     * of a rollback.
     *
     * @param  Collection<int, ProjectMigration>  $migrations
     */
    private function runSqlPreview(MigrationRun $run, Collection $migrations): string
    {
        $rollback = $run->kind === MigrationRunKind::Rollback;

        return $this->preview($migrations->toBase()->map(fn (ProjectMigration $migration) => [
            "-- migration {$migration->sequence}\n",
            (string) ($rollback ? $migration->down_sql : $migration->up_sql),
        ]), $run->connection->driver);
    }

    /**
     * @param  array<string, string>  $facts
     */
    private function slackRunText(MigrationRun $run, array $facts, string $heading): string
    {
        $lines = ["*{$heading} #{$run->id}*"];

        foreach ($facts as $label => $value) {
            $lines[] = "*{$label}:* ".$this->slackEscape($value);
        }

        return implode("\n", $lines);
    }

    /**
     * The button values name a run (`approve_run:`), so a press can never be
     * read as a decision on the query request with the same id.
     *
     * @param  array<string, string>  $facts
     * @return array<string, mixed>
     */
    private function slackRunMessage(MigrationRun $run, string $token, array $facts, string $preview, ?string $lead = null): array
    {
        $effect = $run->kind === MigrationRunKind::Rollback ? 'rolled back on' : 'applied to';

        return [
            'text' => $this->slackEscape(($lead ? $lead."\n" : '').sprintf(
                'New migration run #%d from %s: %s',
                $run->id,
                $run->requester->name,
                $this->runSummary($run),
            )),
            'blocks' => [
                [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => ($lead ? "_{$lead}_\n" : '').$this->slackRunText($run, $facts, "New migration {$run->kind->value} run"),
                    ],
                ],
                [
                    'type' => 'section',
                    'text' => ['type' => 'mrkdwn', 'text' => '```'.$this->slackEscape($preview).'```'],
                ],
                [
                    'type' => 'context',
                    'elements' => [['type' => 'mrkdwn', 'text' => 'Preview only: the full up and down scripts are in QueryProxy.']],
                ],
                [
                    'type' => 'actions',
                    'elements' => [
                        [
                            'type' => 'button',
                            'style' => 'primary',
                            'text' => ['type' => 'plain_text', 'text' => 'Approve'],
                            'action_id' => 'queryproxy_approve',
                            'value' => "approve_run:{$run->id}:{$token}",
                            'confirm' => [
                                'title' => ['type' => 'plain_text', 'text' => 'Approve migration run?'],
                                'text' => ['type' => 'plain_text', 'text' => "The migrations of run #{$run->id} will be {$effect} the target."],
                                'confirm' => ['type' => 'plain_text', 'text' => 'Approve'],
                                'deny' => ['type' => 'plain_text', 'text' => 'Cancel'],
                            ],
                        ],
                        [
                            'type' => 'button',
                            'style' => 'danger',
                            'text' => ['type' => 'plain_text', 'text' => 'Reject'],
                            'action_id' => 'queryproxy_reject',
                            'value' => "reject_run:{$run->id}:{$token}",
                        ],
                        [
                            'type' => 'button',
                            'text' => ['type' => 'plain_text', 'text' => 'Open in QueryProxy'],
                            'action_id' => 'queryproxy_open',
                            'url' => $this->runUrl($run),
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * The run card after a status change: no buttons, the status is stated.
     *
     * @return array<string, mixed>
     */
    private function slackRunStatusMessage(MigrationRun $run, MigrationRunStatus $status, ?string $emojiOverride = null, ?string $summaryOverride = null): array
    {
        [$emoji, $summary] = $this->runStatusSummary($run, $status);
        $emoji = $emojiOverride ?? $emoji;
        $summary = $summaryOverride ?? $summary;

        $migrations = RunReview::migrationsOf($run);
        // Reading a down script's mode takes seconds for a large one, and this
        // runs while Slack waits for the answer to a button press.
        $facts = $this->runFacts($run, $migrations, parseScripts: false);

        return [
            'text' => sprintf('Migration run #%d: %s', $run->id, $this->slackEscape($summary)),
            'blocks' => [
                [
                    'type' => 'section',
                    'text' => ['type' => 'mrkdwn', 'text' => $this->slackRunText($run, $facts, "Migration {$run->kind->value} run")],
                ],
                [
                    'type' => 'section',
                    'text' => ['type' => 'mrkdwn', 'text' => '```'.$this->slackEscape($this->runSqlPreview($run, $migrations)).'```'],
                ],
                [
                    'type' => 'context',
                    'elements' => [['type' => 'mrkdwn', 'text' => $emoji.' '.$this->slackEscape($summary)]],
                ],
                [
                    'type' => 'actions',
                    'elements' => [[
                        'type' => 'button',
                        'text' => ['type' => 'plain_text', 'text' => 'Open in QueryProxy'],
                        'action_id' => 'queryproxy_open',
                        'url' => $this->runUrl($run),
                    ]],
                ],
            ],
        ];
    }

    /**
     * @return array{0: string, 1: string} emoji and the status sentence
     */
    private function runStatusSummary(MigrationRun $run, MigrationRunStatus $status): array
    {
        $reviewer = $run->reviewer?->name ?? 'a reviewer';

        return match ($status) {
            MigrationRunStatus::Pending => ['⏳', 'Waiting for review.'],
            MigrationRunStatus::Approved, MigrationRunStatus::Queued => ['✅', "Approved by {$reviewer} — queued for execution."],
            MigrationRunStatus::Rejected => ['⛔', "Rejected by {$reviewer}."],
            MigrationRunStatus::Cancelled => ['🚫', 'Cancelled.'],
            MigrationRunStatus::Running => ['⚙️', 'Running.'],
            MigrationRunStatus::Succeeded => ['✅', 'Succeeded.'],
            MigrationRunStatus::Failed => ['❌', 'Failed.'],
            MigrationRunStatus::Stopped => ['⏹️', 'Stopped.'],
        };
    }

    /** One line on how a run ended, and whether its target now waits for a DBA. */
    private function runOutcome(MigrationRun $run): string
    {
        [$emoji, $verb] = match ($run->status) {
            MigrationRunStatus::Succeeded => ['✅', 'succeeded'],
            MigrationRunStatus::Stopped => ['⏹️', 'was stopped'],
            default => ['❌', 'failed'],
        };

        $locked = $run->status !== MigrationRunStatus::Succeeded
            && $run->target()?->state === MigrationTargetState::Locked;

        return sprintf(
            '%s Migration run #%d (%s) %s.%s',
            $emoji,
            $run->id,
            $this->runSummary($run),
            $verb,
            $locked ? ' The target is locked until a DBA resolves it.' : '',
        );
    }

    /**
     * Teams MessageCard of a run; the token travels in the same `queryproxy`
     * envelope as for a request, under `run_id`.
     *
     * @param  array<string, string>  $facts
     * @return array<string, mixed>
     */
    private function teamsRunCard(MigrationRun $run, string $token, array $facts, string $preview, ?string $lead = null): array
    {
        $title = sprintf('New migration %s run #%d', $run->kind->value, $run->id);

        return [
            'queryproxy' => [
                'run_id' => $run->id,
                'action_token' => $token,
            ],
            'type' => 'MessageCard',
            '@context' => 'https://schema.org/extensions',
            'summary' => ($lead ? $lead.' ' : '').$title,
            'themeColor' => '6366F1',
            'title' => $title,
            'sections' => [
                [
                    'facts' => collect($facts)->map(fn (string $value, string $name) => ['name' => $name, 'value' => $value])->values()->all(),
                    'text' => ($lead ? $lead."\n\n" : '').'```'.$preview.'```',
                ],
            ],
            'potentialAction' => [
                [
                    '@type' => 'OpenUri',
                    'name' => 'Review in QueryProxy',
                    'targets' => [['os' => 'default', 'uri' => $this->runUrl($run)]],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $facts
     * @return array<string, mixed>
     */
    private function teamsRunAdaptiveCard(MigrationRun $run, string $token, array $facts, string $preview, ?string $lead = null): array
    {
        $title = sprintf('New migration %s run #%d', $run->kind->value, $run->id);

        $body = [];

        if ($lead) {
            $body[] = ['type' => 'TextBlock', 'text' => $lead, 'wrap' => true, 'color' => 'Attention'];
        }

        $body[] = ['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true];
        $body[] = [
            'type' => 'FactSet',
            'facts' => collect($facts)->map(fn (string $value, string $name) => ['title' => $name, 'value' => $value])->values()->all(),
        ];
        // A TextRun is not parsed as markdown, as on the request card.
        $body[] = [
            'type' => 'RichTextBlock',
            'inlines' => [['type' => 'TextRun', 'text' => $preview, 'fontType' => 'Monospace']],
        ];

        return [
            'queryproxy' => [
                'run_id' => $run->id,
                'action_token' => $token,
            ],
        ] + $this->adaptiveMessage($body, $title, [
            ['type' => 'Action.OpenUrl', 'title' => 'Review in QueryProxy', 'url' => $this->runUrl($run)],
        ]);
    }

    /**
     * The Workflows "post card" envelope around an Adaptive Card 1.5.
     *
     * @param  list<array<string, mixed>>  $body
     * @param  list<array<string, mixed>>  $actions
     * @return array<string, mixed>
     */
    private function adaptiveMessage(array $body, string $fallbackText, array $actions = []): array
    {
        $card = [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type' => 'AdaptiveCard',
            'version' => '1.5',
            'fallbackText' => $fallbackText,
            'body' => $body,
            'msteams' => ['width' => 'Full'],
        ];

        if ($actions !== []) {
            $card['actions'] = $actions;
        }

        return [
            'type' => 'message',
            'attachments' => [
                [
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'contentUrl' => null,
                    'content' => $card,
                ],
            ],
        ];
    }

    /**
     * Post the card through the bot and remember where it landed, so later
     * status changes can update it. False when Slack refused: the caller then
     * falls back to the webhook, if the integration has one.
     *
     * @param  array<string, mixed>  $payload
     */
    private function postCardAsBot(ChatIntegration $integration, QueryRequest|MigrationRun $subject, array $payload): bool
    {
        try {
            $posted = $this->slack->postMessage($integration->bot_token, $integration->slack_channel_id, $payload);
        } catch (SlackApiException $e) {
            $this->botFailed($integration, $e);

            return false;
        }

        if ($posted['ts'] !== '') {
            $earlier = ['channel' => $subject->slack_channel, 'ts' => $subject->slack_ts];

            // The newest card is the one that has working buttons: it is the
            // one later status changes update.
            $subject->forceFill(['slack_channel' => $posted['channel'], 'slack_ts' => $posted['ts']])->saveQuietly();

            $this->retireEarlierCard($integration, $subject, $earlier);
        }

        return true;
    }

    /**
     * A reminder or a renewed card is posted as a new message. The one before
     * it would keep its buttons and a stale status for good, because only the
     * newest message is updated from now on: take its buttons away and point
     * to the new one. Best effort.
     *
     * @param  array{channel: string|null, ts: string|null}  $earlier
     */
    private function retireEarlierCard(ChatIntegration $integration, QueryRequest|MigrationRun $subject, array $earlier): void
    {
        if (blank($earlier['channel']) || blank($earlier['ts']) || $earlier['ts'] === $subject->slack_ts) {
            return;
        }

        try {
            $this->slack->updateMessage(
                $integration->bot_token,
                $earlier['channel'],
                $earlier['ts'],
                $subject instanceof MigrationRun
                    ? $this->slackRunStatusMessage($subject, MigrationRunStatus::Pending, '🔄', 'Moved: use the newer message for this run.')
                    : $this->slackStatusMessage($subject, QueryRequestStatus::Pending, '🔄', 'Moved: use the newer message for this request.'),
            );
        } catch (SlackApiException $e) {
            $this->botFailed($integration, $e);
        }
    }

    /** Update the card of the request on every Slack app integration of its team. */
    private function updateCards(QueryRequest $request, ?QueryRequestStatus $as = null): void
    {
        $this->guarded('updating the Slack card', $request, function () use ($request, $as) {
            foreach ($this->integrations($request) as $integration) {
                $this->updateCard($integration, $request, $as);
            }
        });
    }

    private function updateCard(ChatIntegration $integration, QueryRequest $request, ?QueryRequestStatus $as = null): bool
    {
        return $this->replaceCard($integration, $request, fn () => $this->slackStatusMessage($request, $as ?? $request->status));
    }

    /**
     * Draw the card with the status of the run. The migration worker, the queue
     * worker and web requests all draw it, so an older status can land after a
     * newer one: when the run moved on during the call, draw it again. A run
     * only moves forward, so this ends.
     */
    private function updateRunCard(ChatIntegration $integration, MigrationRun $run): bool
    {
        $draw = fn (MigrationRun $state): bool => $this->replaceCard(
            $integration,
            $state,
            fn () => $this->slackRunStatusMessage($state, $state->status),
        );

        if (! $draw($run)) {
            return false;
        }

        $drawn = $run->status;
        $current = $run->fresh();

        while ($current !== null && $current->status !== $drawn && $draw($current)) {
            $drawn = $current->status;
            $current = $current->fresh();
        }

        return true;
    }

    /**
     * chat.update on the stored message of the request or run. False when this
     * integration cannot (webhook mode, no stored message) or Slack refused.
     *
     * @param  callable(): array<string, mixed>  $message
     */
    private function replaceCard(ChatIntegration $integration, QueryRequest|MigrationRun $subject, callable $message): bool
    {
        if (! $this->canUpdateCard($integration, $subject)) {
            return false;
        }

        try {
            $this->slack->updateMessage($integration->bot_token, $subject->slack_channel, $subject->slack_ts, $message());

            return true;
        } catch (SlackApiException $e) {
            $this->botFailed($integration, $e);

            return false;
        }
    }

    private function canUpdateCard(ChatIntegration $integration, QueryRequest|MigrationRun $subject): bool
    {
        return $integration->provider === ChatProvider::Slack
            && filled($integration->bot_token)
            && filled($subject->slack_channel)
            && filled($subject->slack_ts);
    }

    /** The outcome of a run in the thread of its card. */
    private function replyToRunCard(ChatIntegration $integration, MigrationRun $run, string $outcome): void
    {
        try {
            $this->slack->postMessage(
                $integration->bot_token,
                $run->slack_channel,
                ['text' => $this->slackEscape($outcome).sprintf(' <%s|Open in QueryProxy>', $this->runUrl($run))],
                $run->slack_ts,
            );
        } catch (SlackApiException $e) {
            $this->botFailed($integration, $e);
        }
    }

    /**
     * The card after a status change: the buttons are gone, the status is
     * stated. The SQL preview follows the same chat_include_sql mode as the
     * original card.
     *
     * @return array<string, mixed>
     */
    private function slackStatusMessage(QueryRequest $request, QueryRequestStatus $status, ?string $emojiOverride = null, ?string $summaryOverride = null): array
    {
        [$emoji, $summary] = $this->statusSummary($request, $status);
        $emoji = $emojiOverride ?? $emoji;
        $summary = $summaryOverride ?? $summary;

        return [
            'text' => sprintf('Query request #%d: %s', $request->id, $summary),
            'blocks' => [
                [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => $this->slackEscape(sprintf(
                            "*%s request #%d*%s\n*Requester:* %s\n*Connection:* %s%s",
                            strtoupper($request->type->value),
                            $request->id,
                            $request->is_ddl ? ' · *DDL*' : '',
                            $request->requester->name,
                            $request->connection->name,
                            $request->title ? "\n*Title:* {$request->title}" : '',
                        )),
                    ],
                ],
                [
                    'type' => 'section',
                    'text' => ['type' => 'mrkdwn', 'text' => '```'.$this->slackEscape($this->sqlPreview($request)).'```'],
                ],
                [
                    'type' => 'context',
                    'elements' => [['type' => 'mrkdwn', 'text' => $emoji.' '.$this->slackEscape($summary)]],
                ],
                [
                    'type' => 'actions',
                    'elements' => [[
                        'type' => 'button',
                        'text' => ['type' => 'plain_text', 'text' => 'Open in QueryProxy'],
                        'action_id' => 'queryproxy_open',
                        'url' => route('requests.show', $request),
                    ]],
                ],
            ],
        ];
    }

    /**
     * @return array{0: string, 1: string} emoji and the status sentence
     */
    private function statusSummary(QueryRequest $request, QueryRequestStatus $status): array
    {
        $reviewer = $request->reviewer?->name ?? 'a reviewer';

        return match ($status) {
            QueryRequestStatus::Pending => ['⏳', 'Waiting for review.'],
            QueryRequestStatus::Approved, QueryRequestStatus::Queued => ['✅', "Approved by {$reviewer} — queued for execution."],
            QueryRequestStatus::Rejected => ['⛔', "Rejected by {$reviewer}."],
            QueryRequestStatus::Cancelled => ['🚫', 'Cancelled.'],
            QueryRequestStatus::Running => ['⚙️', 'Running.'],
            QueryRequestStatus::Completed => ['✅', 'Completed.'],
            QueryRequestStatus::Failed => ['❌', 'Execution failed.'],
        };
    }

    /**
     * The outcome in the thread of the card: status, row count, duration and
     * the web link. Never SQL text, result data or the error message.
     */
    private function replyInThread(ChatIntegration $integration, QueryRequest $request): void
    {
        if (! $this->canUpdateCard($integration, $request)
            || ! in_array($request->status, [QueryRequestStatus::Completed, QueryRequestStatus::Failed], true)) {
            return;
        }

        $completed = $request->status === QueryRequestStatus::Completed;
        $rows = $completed ? ($request->result_row_count ?? $request->affected_rows) : null;

        $parts = [$completed ? '✅ Completed' : '❌ Failed'];

        if ($rows !== null) {
            $parts[] = number_format((int) $rows).' '.((int) $rows === 1 ? 'row' : 'rows');
        }

        if ($request->duration_ms !== null) {
            $parts[] = $request->duration_ms < 1000
                ? $request->duration_ms.' ms'
                : number_format($request->duration_ms / 1000, 1).' s';
        }

        $parts[] = sprintf('<%s|Open in QueryProxy>', route('requests.show', $request));

        $this->guarded('posting the Slack thread reply', $request, function () use ($integration, $request, $parts) {
            try {
                $this->slack->postMessage(
                    $integration->bot_token,
                    $request->slack_channel,
                    ['text' => implode(' · ', $parts)],
                    $request->slack_ts,
                );
            } catch (SlackApiException $e) {
                $this->botFailed($integration, $e);
            }
        });
    }

    /**
     * Direct message to the team's DBAs who have a Slack identity (the opt-in
     * of the integration). Text and a link only: the decision is taken on the
     * channel card or in the web UI.
     */
    private function directMessageApprovers(ChatIntegration $integration, QueryRequest|MigrationRun $subject): void
    {
        $this->guarded('sending Slack direct messages', $subject, function () use ($integration, $subject) {
            [$team, $requesterId, $text, $url] = $subject instanceof MigrationRun
                ? [
                    $subject->project->team,
                    $subject->requested_by,
                    sprintf(
                        '🔔 New migration run #%d from %s needs your review: %s.',
                        $subject->id,
                        $subject->requester->name,
                        $this->runSummary($subject),
                    ),
                    $this->runUrl($subject),
                ]
                : [
                    $subject->team,
                    $subject->user_id,
                    sprintf(
                        '🔔 New %s request #%d%s from %s on %s needs your review.',
                        strtoupper($subject->type->value),
                        $subject->id,
                        $subject->is_ddl ? ' (DDL)' : '',
                        $subject->requester->name,
                        $subject->connection->name,
                    ),
                    route('requests.show', $subject),
                ];

            $approverIds = $team->users()
                ->wherePivot('role', TeamRole::Dba->value)
                ->where('users.id', '!=', $requesterId)
                ->whereNull('users.suspended_at')
                ->pluck('users.id');

            // Only members linked in the workspace the bot is installed in: an
            // id from another workspace would message a stranger or nobody.
            $slackIds = ChatIdentity::query()
                ->forSlackWorkspace($integration->slack_team_id)
                ->whereIn('user_id', $approverIds)
                ->pluck('external_id');

            $message = [
                'text' => $this->slackEscape($text),
                'blocks' => [
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $this->slackEscape($text)]],
                    [
                        'type' => 'actions',
                        'elements' => [[
                            'type' => 'button',
                            'text' => ['type' => 'plain_text', 'text' => 'Review in QueryProxy'],
                            'action_id' => 'queryproxy_open',
                            'url' => $url,
                        ]],
                    ],
                ],
            ];

            foreach ($slackIds as $slackId) {
                try {
                    // Posting to a member id opens (or reuses) the direct message.
                    $this->slack->postMessage($integration->bot_token, $slackId, $message);
                } catch (SlackApiException $e) {
                    $this->botFailed($integration, $e);

                    // One member outside this workspace must not stop the rest;
                    // a dead token does.
                    if ($e->isDeadToken()) {
                        return;
                    }
                }
            }
        });
    }

    /**
     * A Slack call failed. A token Slack no longer accepts ends the
     * installation (the webhook mode, if any, goes on); everything else is
     * logged and the notification is lost, as for the webhook.
     */
    private function botFailed(ChatIntegration $integration, SlackApiException $e): void
    {
        Log::warning('QueryProxy: Slack app call failed', [
            'team_id' => $integration->team_id,
            'method' => $e->method,
            'error' => $e->slackError,
        ]);

        if (! $e->isDeadToken()) {
            return;
        }

        $workspace = $integration->slack_team_id;

        $integration->clearSlackInstallation();

        audit()->record(AuditEvent::SlackUninstalled, team: $integration->team, metadata: [
            'slack_team_id' => $workspace,
            'reason' => 'token_rejected',
        ], system: true);
    }

    /**
     * Lifecycle notifications run inside the approval and execution paths:
     * whatever goes wrong here is logged and goes no further.
     */
    private function guarded(string $what, QueryRequest|MigrationRun $subject, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            Log::warning("QueryProxy: {$what} failed", [
                $subject instanceof MigrationRun ? 'migration_run_id' : 'query_request_id' => $subject->id,
                'exception' => $e::class,
            ]);
        }
    }
}

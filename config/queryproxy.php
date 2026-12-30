<?php

use App\Enums\ChatSqlMode;
use App\Services\Sql\SqlInspector;
use App\Support\ExecutionTimeout;
use App\Support\SecretFile;

/*
| QUERYPROXY_EXECUTION_TIMEOUT is validated by ExecutionTimeout::resolve(), the
| same rule docker/entrypoint.sh applies. The fallback to 300 is silent here:
| the logger is not available while config files load, and the entrypoint
| already warns about a bad value at container start.
*/
$executionTimeout = ExecutionTimeout::resolve(env('QUERYPROXY_EXECUTION_TIMEOUT', '300'));

return [

    /*
    |--------------------------------------------------------------------------
    | SELECT limit guards
    |--------------------------------------------------------------------------
    | Every SELECT without a LIMIT gets `select_default_limit` injected.
    | A LIMIT above `select_hard_limit` is clamped down to it.
    */

    'select_default_limit' => (int) env('QUERYPROXY_SELECT_DEFAULT_LIMIT', 1000),

    'select_hard_limit' => (int) env('QUERYPROXY_SELECT_HARD_LIMIT', 10000),

    /*
    |--------------------------------------------------------------------------
    | Execution
    |--------------------------------------------------------------------------
    | `result_disk` must be a PRIVATE filesystem disk. Result files are only
    | meant to be reachable through the download route, which enforces the
    | request policy; a publicly visible disk would serve them over a guessable
    | URL instead. QueryExecutor refuses to run a read request when this points
    | at `public` or at any disk configured with `visibility => public`.
    */

    'execution_timeout' => $executionTimeout,

    /*
    |--------------------------------------------------------------------------
    | Database lock timeout
    |--------------------------------------------------------------------------
    |
    | Seconds a statement waits for a lock on the target database before the
    | database gives up (pgsql lock_timeout, mysql / mariadb
    | innodb_lock_wait_timeout and, for write requests, lock_wait_timeout for
    | metadata locks, sqlsrv LOCK_TIMEOUT, sqlite busy timeout).
    | Digits only, 1 to 3600; anything else falls back to 5 (see ExecutionTimeout).
    | The statement timeout itself is derived from the execution timeout
    | above, minus a margin, so the database stops before the job does.
    |
    */

    'lock_timeout' => ExecutionTimeout::resolveLock(env('QUERYPROXY_LOCK_TIMEOUT', '5')),

    /*
    |--------------------------------------------------------------------------
    | Connection slots
    |--------------------------------------------------------------------------
    |
    | How many requests may run against one target connection at the same time
    | (a cache lock per slot). A request that finds every slot taken goes back
    | on the queue and starts again after `connection_slot_retry_delay`
    | seconds; it stays "queued" meanwhile. 0 disables the limit. With more
    | workers than slots, the extra workers simply re-queue jobs.
    */

    'connection_slots' => max(0, (int) env('QUERYPROXY_CONNECTION_SLOTS', 2)),

    'connection_slot_retry_delay' => max(1, (int) env('QUERYPROXY_CONNECTION_SLOT_RETRY_DELAY', 5)),

    /*
    |--------------------------------------------------------------------------
    | Schema explorer (ADR-029)
    |--------------------------------------------------------------------------
    |
    | The Studio's table and column tree is read from the target database's
    | catalog by fixed queries, without an approval. `schema_timeout` is the
    | statement timeout of that read in seconds (not the query execution
    | timeout); `schema_cache_ttl` is how long a connection's schema is kept in
    | the application cache in seconds (0 turns the cache off); a manual refresh
    | skips the cache and is limited to `schema_refresh_per_minute` per user and
    | connection. `schema_max_columns` caps one read; a larger schema is cut at a
    | table boundary, the default schema is listed first, and the answer says
    | `truncated`.
    */

    'schema_timeout' => max(1, (int) env('QUERYPROXY_SCHEMA_TIMEOUT', 5)),

    'schema_cache_ttl' => max(0, (int) env('QUERYPROXY_SCHEMA_CACHE_TTL', 3600)),

    'schema_max_columns' => max(1, (int) env('QUERYPROXY_SCHEMA_MAX_COLUMNS', 20000)),

    'schema_refresh_per_minute' => max(1, (int) env('QUERYPROXY_SCHEMA_REFRESH_LIMIT', 3)),

    'result_disk' => env('QUERYPROXY_RESULT_DISK', 'local'),

    'result_ttl_days' => (int) env('QUERYPROXY_RESULT_TTL_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Statement guard lists
    |--------------------------------------------------------------------------
    | `untrusted_languages` names the procedural languages that execute outside
    | the database's permission system. Installing one (CREATE EXTENSION) or
    | asking a DO block to run in one is refused; every other extension —
    | pg_stat_statements, pgcrypto, uuid-ossp, postgis — and a plain plpgsql
    | DO block are ordinary DBA work and pass. A language is also refused when
    | its name only follows PostgreSQL's "pl...u" convention for an untrusted
    | language, so this list does not have to name every one of them.
    |
    | `dangerous_variables` names the server settings whose value writes a
    | file, loads code into the server process or turns a protection off. On
    | MySQL / MariaDB, SET GLOBAL / PERSIST on one of them is refused and
    | SESSION-scoped writes are not guarded; on PostgreSQL, and when the
    | driver is unknown, SET in any scope (plain, SESSION, LOCAL) is refused.
    | set_config() with a listed name is refused on every driver. sql_mode
    | is the exception to the scope rule: it changes how quotes and
    | backslashes are read, so a write to it is refused in every scope.
    | `role` and `session_authorization` are listed as well, so set_config()
    | cannot switch the session's role or user. max_connections, wait_timeout,
    | work_mem and the rest pass.
    | Names are matched exactly, case-insensitively — there is no wildcard,
    | so related variables (`general_log`, `general_log_file`) are listed
    | one by one.
    |
    | The three function lists judge a call by its effect. A call to one of
    | `blocked_functions` (server control, dblink) is refused. A call to one
    | of `state_changing_functions` (sequences, advisory and named locks) or
    | `resource_consuming_functions` (sleep, benchmark) makes the statement a
    | write, so it goes through approval instead of passing as a read. Names
    | match case-insensitively; an entry ending in "*" matches every name with
    | that prefix. set_config() is judged against `dangerous_variables`.
    |
    | Every list is the class constant of App\Services\Sql\SqlInspector plus
    | whatever the environment adds. The env values can only EXTEND a list:
    | they are merged in, never substituted, and SqlInspector merges its own
    | constants back on top, so a shortened list here cannot disarm the guard.
    */

    'untrusted_languages' => array_values(array_unique(array_filter(array_merge(
        SqlInspector::UNTRUSTED_LANGUAGES,
        array_map('trim', explode(',', (string) env('QUERYPROXY_EXTRA_UNTRUSTED_LANGUAGES', ''))),
    )))),

    'dangerous_variables' => array_values(array_unique(array_filter(array_merge(
        SqlInspector::DANGEROUS_VARIABLES,
        array_map('trim', explode(',', (string) env('QUERYPROXY_EXTRA_DANGEROUS_VARIABLES', ''))),
    )))),

    'blocked_functions' => array_values(array_unique(array_filter(array_merge(
        SqlInspector::BLOCKED_FUNCTIONS,
        array_map('trim', explode(',', (string) env('QUERYPROXY_EXTRA_BLOCKED_FUNCTIONS', ''))),
    )))),

    'state_changing_functions' => array_values(array_unique(array_filter(array_merge(
        SqlInspector::STATE_CHANGING_FUNCTIONS,
        array_map('trim', explode(',', (string) env('QUERYPROXY_EXTRA_STATE_CHANGING_FUNCTIONS', ''))),
    )))),

    'resource_consuming_functions' => array_values(array_unique(array_filter(array_merge(
        SqlInspector::RESOURCE_CONSUMING_FUNCTIONS,
        array_map('trim', explode(',', (string) env('QUERYPROXY_EXTRA_RESOURCE_CONSUMING_FUNCTIONS', ''))),
    )))),

    // SQL Server system procedures QueryProxy refuses to invoke ("xp_*"
    // matches a prefix). The env list can only add to the floor.
    'blocked_procedures' => array_values(array_unique(array_filter(array_merge(
        SqlInspector::BLOCKED_PROCEDURES,
        array_map('trim', explode(',', (string) env('QUERYPROXY_EXTRA_BLOCKED_PROCEDURES', ''))),
    )))),

    // SQLite pragmas QueryProxy lets through — read-only, and never with a
    // value. The env list can only add to the floor; an added pragma is
    // allowed only in its bare form ("PRAGMA x"), since "PRAGMA x(v)" sets it.
    'sqlite_allowed_pragmas' => array_values(array_unique(array_filter(array_merge(
        SqlInspector::SQLITE_ALLOWED_PRAGMAS,
        array_map('trim', explode(',', (string) env('QUERYPROXY_EXTRA_SQLITE_PRAGMAS', ''))),
    )))),

    /*
    |--------------------------------------------------------------------------
    | Connection target restrictions
    |--------------------------------------------------------------------------
    | SQLite targets inside the application directory and connections to the
    | app's own database are always blocked. Optionally pin SQLite files to a
    | directory and blocklist extra hosts (comma-separated).
    */

    'sqlite_allowed_dir' => env('QUERYPROXY_SQLITE_ALLOWED_DIR'),

    'connection_host_denylist' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('QUERYPROXY_CONNECTION_HOST_DENYLIST', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | ChatOps
    |--------------------------------------------------------------------------
    | Outbound webhook URLs must resolve to one of these host patterns (SSRF
    | guard). Extend with a comma-separated list when your Teams flow lives on
    | a different domain. `chat_include_sql` controls the 400-char SQL preview in
    | the notification messages: `full`, `literals_redacted` (default; string and
    | number literals replaced by `?`) or `none`. The legacy booleans still work:
    | true -> full, false -> none (see App\Enums\ChatSqlMode).
    */

    'chat_webhook_allowed_hosts' => array_values(array_filter(array_merge(
        ['hooks.slack.com', '*.webhook.office.com', '*.logic.azure.com', '*.powerplatform.com'],
        array_map('trim', explode(',', (string) env('QUERYPROXY_CHAT_WEBHOOK_ALLOWED_HOSTS', ''))),
    ))),

    'chat_include_sql' => ChatSqlMode::fromConfig(env('QUERYPROXY_CHAT_INCLUDE_SQL'))->value,

    /*
    |--------------------------------------------------------------------------
    | Slack app (ADR-027)
    |--------------------------------------------------------------------------
    | `slack_api_url` is the Web API base (use https://slack-gov.com/api for
    | GovSlack). `slack_oauth_scopes` are the bot scopes the install asks for:
    | chat:write and chat:write.public post and update request cards,
    | incoming-webhook lets the installer pick the channel, commands is the
    | /queryproxy command, im:write the direct messages and users:read(.email)
    | the e-mail lookup behind identity suggestions.
    */

    'slack_api_url' => rtrim((string) env('QUERYPROXY_SLACK_API_URL', 'https://slack.com/api'), '/'),

    'slack_authorize_url' => (string) env('QUERYPROXY_SLACK_AUTHORIZE_URL', 'https://slack.com/oauth/v2/authorize'),

    // Requests per minute and Slack workspace (interactions, commands, events).
    'slack_rate_limit' => max(1, (int) env('QUERYPROXY_SLACK_RATE_LIMIT', 300)),

    'slack_oauth_scopes' => [
        'chat:write',
        'chat:write.public',
        'commands',
        'im:write',
        'incoming-webhook',
        'users:read',
        'users:read.email',
    ],

    /*
    |--------------------------------------------------------------------------
    | Pending request reminder
    |--------------------------------------------------------------------------
    | A request still pending after this many hours is reminded about once (the
    | team's DBAs and admins in-app, plus the chat channels with a fresh action
    | token). Requests never expire. 0 disables the reminder only: chat cards
    | whose buttons timed out are still re-posted (at most daily) while a
    | request stays pending.
    */

    'pending_remind_after_hours' => max(0, (int) env('QUERYPROXY_PENDING_REMIND_AFTER', 4)),

    /*
    |--------------------------------------------------------------------------
    | Two-factor authentication policy
    |--------------------------------------------------------------------------
    | none    2FA is optional for everyone.
    | admins  Required for system admins.
    | dba     Required for system admins and anyone with a DBA role.
    | all     Required for every account.
    */

    'require_two_factor' => env('QUERYPROXY_REQUIRE_2FA', 'none'),

    /*
    |--------------------------------------------------------------------------
    | Local (password) login scope
    |--------------------------------------------------------------------------
    | all          Everyone with a password may sign in with it (default).
    | admins_only  Only system admins may use a password (break-glass access);
    |              everyone else signs in through SSO.
    | none         Password login and password reset are disabled.
    | An unknown value falls back to admins_only: a typo must not widen the
    | scope, and system admins can still get in to fix the setting.
    */

    'local_login' => in_array($localLogin = strtolower(trim((string) env('QUERYPROXY_LOCAL_LOGIN', 'all'))), ['all', 'admins_only', 'none'], true)
        ? $localLogin
        : 'admins_only',

    /*
    |--------------------------------------------------------------------------
    | OpenID Connect single sign-on (ADR-023)
    |--------------------------------------------------------------------------
    | SSO is on when both `issuer` and `client_id` are set. `issuer` is the
    | URL whose /.well-known/openid-configuration describes the provider.
    |
    | `group_claim` names the claim that lists the user's groups (a dotted
    | path such as realm_access.roles is followed when no claim has that exact
    | name). `role_map` is a comma-separated list of group:team:role entries
    | (team = slug or name; role = dba, developer or auditor). `scopes` is the
    | space-separated scope list; some providers need "groups" added.
    */

    'oidc' => [
        'issuer' => trim((string) env('QUERYPROXY_OIDC_ISSUER', '')),
        'client_id' => trim((string) env('QUERYPROXY_OIDC_CLIENT_ID', '')),
        'client_secret' => (string) SecretFile::get('QUERYPROXY_OIDC_CLIENT_SECRET', ''),
        'group_claim' => trim((string) env('QUERYPROXY_OIDC_GROUP_CLAIM', 'groups')) ?: 'groups',
        'role_map' => (string) env('QUERYPROXY_OIDC_ROLE_MAP', ''),
        'scopes' => trim((string) env('QUERYPROXY_OIDC_SCOPES', 'openid email profile')) ?: 'openid email profile',
    ],

    /*
    |--------------------------------------------------------------------------
    | SCIM 2.0 provisioning (ADR-026)
    |--------------------------------------------------------------------------
    | /scim/v2 lets an identity provider create, update and suspend users and
    | sync groups. It is off by default: while `enabled` is false every SCIM
    | path answers 404. Clients authenticate with a SCIM token (see
    | `php artisan queryproxy:scim-token create`), which is not a personal access
    | token. `rate_limit_per_minute` is the request budget of each token, and
    | the number of failed authentications an address may make a minute before
    | it is answered with 429. Groups are mapped to team roles with
    | QUERYPROXY_OIDC_ROLE_MAP (see the OIDC section).
    */

    'scim' => [
        'enabled' => filter_var(env('QUERYPROXY_SCIM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        'rate_limit_per_minute' => max(1, (int) env('QUERYPROXY_SCIM_RATE_LIMIT', 300)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Migration management (ADR-031)
    |--------------------------------------------------------------------------
    | Off by default: while `enabled` is false the migration pages, the API
    | endpoints and the commands behave as if the feature did not exist.
    |
    | `timeout` is the ceiling, in seconds, for one migration (default 3600,
    | at most 86400); a migration may carry a shorter timeout of its own. The
    | `migrations` queue connection derives its timings from it, not from
    | `execution_timeout`. `lock_timeout` is how long a migration statement
    | waits for a table or metadata lock on the target before it fails (default
    | 5, at most 3600). Both follow the digits-only rule of ExecutionTimeout.
    */

    'migrations' => [
        'enabled' => filter_var(env('QUERYPROXY_MIGRATIONS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        'timeout' => ExecutionTimeout::resolveMigration(env('QUERYPROXY_MIGRATION_TIMEOUT', '3600')),

        'lock_timeout' => ExecutionTimeout::resolveLock(env('QUERYPROXY_MIGRATION_LOCK_TIMEOUT', '5')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Network trust
    |--------------------------------------------------------------------------
    | Both lists live here rather than being read with env() at runtime: the
    | container caches the configuration on every boot, and once a config cache
    | exists Laravel never loads .env again, so a runtime env() call silently
    | returns null for anything written to that file.
    |
    | `trusted_proxies` names the reverse proxies allowed to set X-Forwarded-*.
    | Empty means no proxy is trusted, which is correct when the app is reached
    | directly. Never use "*": any client could then forge X-Forwarded-For,
    | which hands out unlimited login and 2FA attempts (both throttles are keyed
    | per IP) and writes a false client IP into the audit trail.
    |
    | `trusted_hosts` adds hostnames this installation answers to, on top of
    | APP_URL's host. It exists so a multi-domain deployment keeps working while
    | a forged Host header still cannot rewrite password-reset links.
    */

    'trusted_proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', '')),
    ))),

    'trusted_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_HOSTS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Prometheus metrics (ADR-022)
    |--------------------------------------------------------------------------
    | GET /metrics is off until one of these is set. A scrape passes with the
    | Bearer `token` (QUERYPROXY_METRICS_TOKEN, or the file named by
    | QUERYPROXY_METRICS_TOKEN_FILE) or from an address in `allowed_ips`
    | (QUERYPROXY_METRICS_ALLOWED_IPS, comma-separated addresses or CIDR
    | ranges; the client address follows the TRUSTED_PROXIES rules above).
    | Anything else gets 401. Use a random token of 24+ characters
    | (`openssl rand -hex 24`); queryproxy:doctor warns about a shorter one.
    */

    'metrics' => [
        'token' => SecretFile::get('QUERYPROXY_METRICS_TOKEN'),

        'allowed_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('QUERYPROXY_METRICS_ALLOWED_IPS', '')),
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | REST API (ADR-024)
    |--------------------------------------------------------------------------
    | /api/v1 is authenticated with personal access tokens. A token always
    | expires: `token_max_days` is the longest lifetime one can be given (and
    | the age after which any token stops working, whatever its own expiry);
    | App\Services\Api\TokenService refuses a longer one. `rate_limit_per_minute`
    | is the request budget of each token.
    */

    'api' => [
        'token_max_days' => max(1, (int) env('QUERYPROXY_API_TOKEN_MAX_DAYS', 90)),

        'rate_limit_per_minute' => max(1, (int) env('QUERYPROXY_API_RATE_LIMIT', 60)),
    ],

    /*
    |--------------------------------------------------------------------------
    | External secret references (ADR-028)
    |--------------------------------------------------------------------------
    | A connection's password may be a reference instead of a value:
    |   vault://<mount>/<path>#<key>
    |   aws-sm://<secret-id>[#<json-key>]
    |   azure-kv://<vault-name>/<secret-name>[/<version>]
    | It is resolved when a connection is opened, right before the credentials
    | go to the database driver, and never stored. Resolved values are cached in
    | process memory only (not in Laravel's cache store) for `cache_ttl`
    | seconds; 0 turns the cache off. Which references a connection may use is
    | bounded per team (ADR-028 amendment): a system administrator sets the
    | reference prefixes of a team (`php artisan queryproxy:team:secret-prefixes`),
    | and a team without prefixes cannot use references. Run
    | `php artisan queryproxy:doctor` to check the settings below.
    */

    'secrets' => [
        'cache_ttl' => max(0, (int) env('QUERYPROXY_SECRET_CACHE_TTL', 300)),

        // Seconds a secret store may take to connect and to answer.
        'timeout' => max(1, (int) env('QUERYPROXY_SECRET_TIMEOUT', 5)),

        'vault' => [
            'address' => (string) env('QUERYPROXY_VAULT_ADDR', ''),
            'namespace' => (string) env('QUERYPROXY_VAULT_NAMESPACE', ''),
            'auth' => (string) env('QUERYPROXY_VAULT_AUTH', 'token'), // token | approle | kubernetes
            'token' => (string) SecretFile::get('QUERYPROXY_VAULT_TOKEN', ''),
            'role_id' => (string) env('QUERYPROXY_VAULT_ROLE_ID', ''),
            'secret_id' => (string) SecretFile::get('QUERYPROXY_VAULT_SECRET_ID', ''),
            'approle_mount' => (string) env('QUERYPROXY_VAULT_APPROLE_MOUNT', 'approle'),
            'kubernetes_role' => (string) env('QUERYPROXY_VAULT_K8S_ROLE', ''),
            'kubernetes_mount' => (string) env('QUERYPROXY_VAULT_K8S_MOUNT', 'kubernetes'),
            'kubernetes_jwt_path' => (string) env('QUERYPROXY_VAULT_K8S_JWT_PATH', '/var/run/secrets/kubernetes.io/serviceaccount/token'),
            'kv_version' => (string) env('QUERYPROXY_VAULT_KV_VERSION', '2'), // 2 | 1
            // KV mount paths (comma-separated, may contain slashes: `kv/prod`).
            // Required for KV v1, where nothing else tells a KV mount from any
            // other API path. Optional for v2 (the first path segment is then
            // the mount); when set it is an allowlist: only these mounts are read.
            'mounts' => array_values(array_filter(array_map(
                fn ($mount) => trim($mount, " \t\n\r\0\x0B/"),
                explode(',', (string) env('QUERYPROXY_VAULT_MOUNTS', '')),
            ))),
            'ca_file' => (string) env('QUERYPROXY_VAULT_CA_FILE', ''),
        ],

        // The AWS credentials are the SDK's default chain (environment, shared
        // files, IRSA web identity, ECS task role, instance profile).
        'aws' => [
            'region' => (string) env('QUERYPROXY_AWS_REGION', env('AWS_REGION', env('AWS_DEFAULT_REGION', ''))),
            'endpoint' => (string) env('QUERYPROXY_AWS_ENDPOINT', ''),
            // Whether the operator set AWS up for QueryProxy on purpose (a
            // generic AWS_REGION is often present for S3 and says nothing).
            'explicit' => env('QUERYPROXY_AWS_REGION') !== null || env('QUERYPROXY_AWS_ENDPOINT') !== null,
        ],

        'azure' => [
            'auth' => (string) env('QUERYPROXY_AZURE_AUTH', 'auto'), // auto | client_secret | workload_identity | managed_identity
            'tenant_id' => (string) env('QUERYPROXY_AZURE_TENANT_ID', env('AZURE_TENANT_ID', '')),
            'client_id' => (string) env('QUERYPROXY_AZURE_CLIENT_ID', env('AZURE_CLIENT_ID', '')),
            'client_secret' => (string) SecretFile::get('QUERYPROXY_AZURE_CLIENT_SECRET', ''),
            'federated_token_file' => (string) env('QUERYPROXY_AZURE_FEDERATED_TOKEN_FILE', env('AZURE_FEDERATED_TOKEN_FILE', '')),
            'authority_host' => (string) env('QUERYPROXY_AZURE_AUTHORITY_HOST', env('AZURE_AUTHORITY_HOST', '')),
            'vault_dns_suffix' => (string) env('QUERYPROXY_AZURE_VAULT_DNS_SUFFIX', ''),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SIEM sinks (ADR-021)
    |--------------------------------------------------------------------------
    | Every audit event can also be exported to external systems. All sinks are
    | off by default; `sinks` is a comma-separated list of the ones to turn on
    | (`stdout`, `syslog`, `webhook`, any combination). Delivery runs on the
    | queue after the audit record is committed, so a sink that is down never
    | blocks or rolls back the audit write. Webhook and syslog deliveries are
    | retried; one that keeps failing lands in `failed_jobs`, which is the
    | dead-letter queue. Delivery is at-least-once: receivers dedupe on `id`.
    |
    | Run a queue worker on `queue` (the default worker already serves
    | `default`). The event format is docs/audit-event.schema.json.
    */

    'siem' => [
        'sinks' => array_values(array_filter(array_map(
            fn ($name) => strtolower(trim($name)),
            explode(',', (string) env('QUERYPROXY_SIEM_SINKS', '')),
        ))),

        'queue' => (string) env('QUERYPROXY_SIEM_QUEUE', 'default'),

        // JSON lines, one event per line. Container logging picks up stdout.
        'stdout' => [
            'stream' => (string) env('QUERYPROXY_SIEM_STDOUT_STREAM', 'php://stdout'),
        ],

        // RFC 5424 message with the JSON event as its body.
        'syslog' => [
            'host' => (string) env('QUERYPROXY_SIEM_SYSLOG_HOST', ''),
            // Empty = the standard port of the transport: 514 (udp/tcp), 6514 (tls, RFC 5425).
            'port' => (int) env('QUERYPROXY_SIEM_SYSLOG_PORT') ?: (strtolower((string) env('QUERYPROXY_SIEM_SYSLOG_TRANSPORT', 'udp')) === 'tls' ? 6514 : 514),
            'transport' => strtolower((string) env('QUERYPROXY_SIEM_SYSLOG_TRANSPORT', 'udp')), // udp | tcp | tls
            'framing' => strtolower((string) env('QUERYPROXY_SIEM_SYSLOG_FRAMING', 'octet-counting')), // tcp/tls: octet-counting | newline
            'facility' => (int) env('QUERYPROXY_SIEM_SYSLOG_FACILITY', 13), // 13 = log audit
            'app_name' => (string) env('QUERYPROXY_SIEM_SYSLOG_APP_NAME', 'queryproxy'),
            'hostname' => (string) env('QUERYPROXY_SIEM_SYSLOG_HOSTNAME', ''),
            'tls_ca_file' => (string) env('QUERYPROXY_SIEM_SYSLOG_TLS_CA_FILE', ''),
            'timeout' => (int) env('QUERYPROXY_SIEM_SYSLOG_TIMEOUT', 5),
        ],

        // HTTPS POST signed with `X-QueryProxy-Signature: sha256=<hmac>`.
        // The secret must be at least 16 characters.
        'webhook' => [
            'url' => (string) env('QUERYPROXY_SIEM_WEBHOOK_URL', ''),
            'secret' => (string) SecretFile::get('QUERYPROXY_SIEM_WEBHOOK_SECRET', ''),
            'timeout' => (int) env('QUERYPROXY_SIEM_WEBHOOK_TIMEOUT', 5),
            'tries' => (int) env('QUERYPROXY_SIEM_WEBHOOK_TRIES', 6),
        ],
    ],

];

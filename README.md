# QueryProxy

Self-hosted portal for database access control, query approval and audited SQL execution.

[![CI](https://github.com/QueryProxy/QueryProxy/actions/workflows/ci.yml/badge.svg)](https://github.com/QueryProxy/QueryProxy/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/QueryProxy/QueryProxy)](https://github.com/QueryProxy/QueryProxy/releases/latest)
[![License](https://img.shields.io/github/license/QueryProxy/QueryProxy)](LICENSE)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/QueryProxy/QueryProxy/badge)](https://scorecard.dev/viewer/?uri=github.com/QueryProxy/QueryProxy)
[![Designed & Maintained with Tan](https://muhammetsafak.com/badges/designed-maintained-with-tan.svg)](https://muhammetsafak.com/tan/)

QueryProxy sits between your developers and your databases. Instead of handing out
production credentials, developers submit SQL through a guarded editor; DBAs approve
or reject from the web UI or straight from Slack / Teams; approved queries run
asynchronously on a worker, and results come back masked, limited and fully audited.

Built for small and mid-sized engineering teams, DevOps engineers and DBAs.
It is a single Laravel monolith with no external dependencies by default.

![A completed request: guards injected the LIMIT, a DBA approved from Slack, and the results came back masked](docs/assets/request-result.png)

<!-- markdownlint-disable MD033 -->
<details>
<summary>More screenshots: the approvals queue and the Query Studio</summary>
<!-- markdownlint-enable MD033 -->

![The DBA approvals queue with a pending write request](docs/assets/approvals.png)

![The Query Studio: connection picker and guarded SQL editor](docs/assets/query-studio.png)

<!-- markdownlint-disable MD033 -->
</details>
<!-- markdownlint-enable MD033 -->

## Features

- **RBAC with team isolation:** Admin, DBA, Developer and Auditor roles; every
  connection, request, masking rule and audit trail is scoped to a team.
- **Connection vault:** target database credentials (PostgreSQL, MySQL, MariaDB,
  SQL Server, SQLite) are AES-256-encrypted at rest; developers only see
  connections a DBA explicitly granted them.
- **Guarded Query Studio:** a CodeMirror SQL editor with server-side AST guards.
  `UPDATE` / `DELETE` without `WHERE` are rejected, `SELECT` without `LIMIT` gets
  `LIMIT 1000` injected (hard cap `10000`), and statements that hand out
  server-level code execution or file access are blocked outright.
- **Migrations** (from 0.5.0, off by default): versioned SQL scripts for
  PostgreSQL, MySQL and MariaDB targets, written in the web UI, applied and rolled
  back only after approval, with a ledger per target and no automatic rollback.
  See the [migrations guide](https://queryproxy.com/docs/migrations/).
- **Approval workflow:** pending requests wait until a DBA decides; self-approval
  is blocked; every decision records who, when and through which channel.
- **Time-bound access:** a DBA can grant a connection for a period and at a `read`
  or `write` level; a developer can ask for such access with a reason, and the
  grant ends by itself.
- **Single sign-on:** OpenID Connect (Keycloak, Entra ID, Okta, Google and other
  providers with discovery) with team roles taken from the provider's groups.
  MFA for these users is enforced at the provider. Signing out also ends the
  provider's session when it publishes an `end_session_endpoint`.
- **SCIM provisioning:** the identity provider creates, updates and suspends
  users and syncs groups over SCIM 2.0 (`/scim/v2`, off by default). Removing
  someone suspends the account, ending sessions and tokens; nothing is deleted.
- **External secret references:** a connection's password can be a reference to
  HashiCorp Vault, AWS Secrets Manager or Azure Key Vault, resolved when the
  connection opens and never stored; a system administrator sets which paths
  each team may reference.
- **Schema explorer:** the Query Studio lists the schemas, tables, views and
  columns of a connection beside the editor, marks masked columns, and completes
  table and column names in the dialect of the connection's driver.
- **REST API:** `/api/v1` with scoped personal access tokens that always expire,
  for CI and scripts. Requests still wait for human approval; the API has no
  override. The description is in [`docs/openapi.yaml`](docs/openapi.yaml).
- **`qp` command-line client:** files a request, waits for approval and prints
  the result from a terminal or pipeline (separate repository
  [`QueryProxy/qp`](https://github.com/QueryProxy/qp)).
- **ChatOps:** Slack messages with interactive Approve / Reject buttons that
  update in place (a Slack app with OAuth install and a `/queryproxy` command, or
  an incoming webhook) and Microsoft Teams cards with an HMAC-verified action
  endpoint.
- **Async execution:** approved queries run on a queue worker; reads stream
  through database cursors into NDJSON files with constant memory usage.
- **Dynamic data masking:** column-pattern, content-regex and checksum
  validator rules (full, partial, hash or keyed `hmac`) applied while results
  are written, so unmasked PII never reaches the result store.
- **Tamper-evident audit log:** every login, grant, submission, decision, execution
  and download, hash-chained and protected by database triggers
  (`php artisan audit:verify`), with a filterable auditor UI, CSV export and
  optional SIEM sinks (stdout, syslog, signed webhook).
- **Kubernetes:** a Helm chart (`deploy/helm/queryproxy`) with separate web,
  worker and scheduler Deployments and a high-availability reference setup on
  PostgreSQL and S3. With SQLite it renders one all-in-one pod. Each release
  publishes the chart to `oci://ghcr.io/queryproxy/charts/queryproxy`, signed
  with cosign.
- **PostgreSQL-compatible targets:** CockroachDB and YugabyteDB are tested in CI
  as target databases; [`docs/compatibility.md`](docs/compatibility.md) lists
  what differs.
- **Defence in depth on the target:** reads run in a read-only session with
  statement and lock timeouts (SQL Server has no such session: give it a
  separate read credential), new connections require TLS, a running query can
  be stopped, and `GET /metrics` plus `php artisan queryproxy:doctor` show the
  health of the install.

## Quick Start

You need Docker. Start one container that runs the whole stack:

```bash
docker run -d --name queryproxy \
  -p 7432:7432 \
  -v queryproxy-data:/var/www/html/storage/app \
  -e QUERYPROXY_ADMIN_EMAIL=you@example.com \
  -e QUERYPROXY_ADMIN_PASSWORD='choose-a-strong-password' \
  queryproxy/queryproxy
```

Open <http://localhost:7432> and log in with the address and password you set.
The container runs nginx and php-fpm (as a non-root user), the queue worker that
executes approved queries and the scheduler that prunes expired results. The
single volume holds the SQLite database, the generated `APP_KEY` and the result
files.

This setup suits evaluation. Before exposing it to a network, follow the
[production hardening guide](https://queryproxy.com/docs/production-hardening/).

## Installation

Images are published on release to Docker Hub (`queryproxy/queryproxy`) and
GitHub Container Registry (`ghcr.io/queryproxy/queryproxy`), as `latest` and
per-version tags, for `linux/amd64` and `linux/arm64`. `latest` is the most
recently published stable release; pre-releases get their version tag only.

**Kubernetes.** The Helm chart in [`deploy/helm/queryproxy`](deploy/helm/queryproxy)
runs the same image; see the
[Kubernetes guide](https://queryproxy.com/docs/kubernetes/) and the chart's README.
With SQLite it runs one pod; the separate web, worker and scheduler Deployments
need an external application database.

**Docker Compose.** [`docker-compose.yml`](docker-compose.yml) in this repository
is the same single service (`docker compose up -d`), with commented blocks for
running the worker as its own container or using MySQL / PostgreSQL for the
application database.

**Tested versions.** Target databases: PostgreSQL 17, MySQL 8.4, MariaDB 11.4
and 11.8, SQL Server 2022 and SQLite. Application database: SQLite, MySQL 8.4,
MariaDB 11.4 and 11.8, PostgreSQL 17 and SQL Server 2022 (the `mssql` image
variant; a raw SQL delete of a team or user is refused there only while a row
references it through one of eight specific foreign keys (rows that cascade
from it do not block it), see the [configuration
guide](https://queryproxy.com/docs/configuration/#application-database)). Other
versions may work but are not tested.

**Without Docker.** You need PHP 8.3 or newer (with the pdo drivers for your target
databases), Composer, and Node 20.19+ or 22.12+.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan queryproxy:create-admin
npm install && npm run build

php artisan serve              # development only
php artisan queue:work --queue=queries,default --tries=1 --timeout=310
php artisan schedule:work      # scheduler (optional)
```

The queue worker is not optional: approved queries execute there. The `--timeout`
value is `QUERYPROXY_EXECUTION_TIMEOUT` plus 10 (300 by default). Serve `public/`
through nginx and php-fpm in production. Details are in the
[manual installation guide](https://queryproxy.com/docs/manual-installation/).

## Usage

1. A developer opens the Query Studio, picks a connection a DBA granted them and
   submits SQL. The guards check the statement before anything runs.
2. A DBA approves or rejects the request in the web queue or from Slack / Teams.
3. The worker runs the approved query and writes a masked result.
4. The developer views the result in the browser or downloads it as CSV.

If you did not set the admin variables, create the first administrator by hand:

```bash
docker exec -it queryproxy php artisan queryproxy:create-admin
```

To explore with demo data, set `QUERYPROXY_SEED_DEMO=true`. It creates
`admin@example.com`, `dba@example.com`, `developer@example.com` and
`auditor@example.com`, which share one randomly generated password printed once
in the container logs (`docker logs queryproxy`). The seeder refuses to run while
`APP_ENV=production` unless you also set `QUERYPROXY_SEED_DEMO_FORCE=true`.

## How It Works

A request passes the SQL guards, waits for a DBA decision, runs on the queue worker
with cursor streaming, and lands as a masked NDJSON file that the viewer and
the CSV export read. Every step is written to the audit log. The
[introduction](https://queryproxy.com/docs/#how-it-works) has the full flow diagram.

## Configuration

Settings live in `.env`; `.env.example` lists the full set.

<!-- markdownlint-disable MD013 -->
| Key | Default | Meaning |
| :-- | :-- | :-- |
| `QUERYPROXY_ADMIN_EMAIL` / `_PASSWORD` / `_NAME` | none | First-boot administrator; ignored once any user exists |
| `QUERYPROXY_SELECT_DEFAULT_LIMIT` | `1000` | LIMIT injected into SELECTs without one |
| `QUERYPROXY_SELECT_HARD_LIMIT` | `10000` | Larger LIMITs are clamped to this |
| `QUERYPROXY_EXECUTION_TIMEOUT` | `300` | Max seconds per query execution: a whole number above zero, at most `86400` (a larger value is clamped; anything else falls back to `300`). The target database's own statement timeout is derived from it (minus 5 seconds) |
| `QUERYPROXY_LOCK_TIMEOUT` | `5` | Seconds a statement waits for a lock on the target database (1 to 3600). On MySQL and MariaDB it also bounds metadata lock waits of write requests |
| `QUERYPROXY_MIGRATIONS_ENABLED` | `false` | Turn migration management on |
| `QUERYPROXY_MIGRATION_TIMEOUT` / `_MIGRATION_LOCK_TIMEOUT` | `3600` / `5` | Seconds one migration may run (at most 86400), and a migration statement waits for a lock |
| `QUERYPROXY_CONNECTION_SLOTS` | `2` | Requests that may run on one target connection at once; `0` disables the limit |
| `QUERYPROXY_CONNECTION_SLOT_RETRY_DELAY` | `5` | Seconds before a request that found every slot busy retries |
| `QUERYPROXY_SCHEMA_TIMEOUT` / `_CACHE_TTL` / `_REFRESH_LIMIT` / `_MAX_COLUMNS` | `5` / `3600` / `3` / `20000` | Schema explorer: catalog read timeout in seconds, cache lifetime in seconds (`0` = off), manual refreshes per connection and minute, and the most columns one read returns |
| `QUERYPROXY_RESULT_DISK` | `local` | Disk for result files (`s3` supported) |
| `QUERYPROXY_RESULT_TTL_DAYS` | `30` | Retention for stored results |
| `QUERYPROXY_REQUIRE_2FA` | `none` | Enforce TOTP 2FA: `none`, `admins`, `dba` or `all` |
| `QUERYPROXY_LOCAL_LOGIN` | `all` | Who may sign in with a password: `all`, `admins_only` or `none` |
| `QUERYPROXY_OIDC_ISSUER` / `_CLIENT_ID` / `_CLIENT_SECRET` | none | Turn on OpenID Connect sign-in; also `_SCOPES`, `_GROUP_CLAIM` and `_ROLE_MAP`, see the [SSO guide](https://queryproxy.com/docs/sso-oidc/) |
| `QUERYPROXY_SCIM_ENABLED` / `QUERYPROXY_SCIM_RATE_LIMIT` | `false` / `300` | Turn on SCIM 2.0 provisioning under `/scim/v2`, and the requests per minute for each SCIM token; see the [SCIM guide](https://queryproxy.com/docs/scim/) |
| `QUERYPROXY_API_TOKEN_MAX_DAYS` / `QUERYPROXY_API_RATE_LIMIT` | `90` / `60` | Longest API token lifetime in days, and calls per minute for each token |
| `QUERYPROXY_CHAT_INCLUDE_SQL` | `literals_redacted` | SQL preview in chat: `literals_redacted`, `full` or `none` (`true` means `full`, `false` means `none`) |
| `QUERYPROXY_SLACK_CLIENT_ID` / `_CLIENT_SECRET` / `_SIGNING_SECRET` | none | Credentials of the Slack app; `QUERYPROXY_SLACK_RATE_LIMIT` (default `300`) is the requests per minute for each workspace. See the [Slack guide](https://queryproxy.com/docs/slack-integration/) |
| `QUERYPROXY_SECRET_CACHE_TTL` / `QUERYPROXY_SECRET_TIMEOUT` | `300` / `5` | External secret references: seconds a resolved value stays in memory (`0` = off) and the store timeout; the `QUERYPROXY_VAULT_*`, `QUERYPROXY_AWS_REGION` and `QUERYPROXY_AZURE_*` settings are in the [secret references guide](https://queryproxy.com/docs/external-secrets/) |
| `QUERYPROXY_PENDING_REMIND_AFTER` | `4` | Hours before one reminder for a `pending` request; `0` turns it off. Requests never expire |
| `QUERYPROXY_METRICS_TOKEN` / `QUERYPROXY_METRICS_ALLOWED_IPS` | none | Turn on `GET /metrics` for Prometheus (bearer token and/or address allowlist); off until one is set |
| `QUERYPROXY_SIEM_SINKS` | none | Export audit events to `stdout`, `syslog` and/or `webhook`; the `QUERYPROXY_SIEM_*` settings are in the [audit export guide](https://queryproxy.com/docs/audit-export/) |
| `APP_KEY_FILE`, `DB_PASSWORD_FILE`, … | none | Read a secret from a file (Docker and Kubernetes secrets); every `*_FILE` is listed in the [configuration guide](https://queryproxy.com/docs/configuration/#secrets-from-files) |
| `QUERYPROXY_RUN_WORKER` | `true` | Run the queue worker inside the container |
| `QUERYPROXY_WORKER_PROCESSES` | `1` | Number of queue workers |
| `QUERYPROXY_RUN_SCHEDULER` | `true` | Run the scheduler inside the container |
| `QUERYPROXY_SEED_DEMO` | `false` | Seed the demo team and accounts |
| `TRUSTED_PROXIES` | none | Reverse proxy IPs / CIDRs allowed to set `X-Forwarded-*` |
<!-- markdownlint-enable MD013 -->

The image derives the worker `--timeout` (`QUERYPROXY_WORKER_TIMEOUT`) from
`QUERYPROXY_EXECUTION_TIMEOUT` plus 10 on every start; a value you pass for it
is ignored, so change the execution timeout instead.

The application database defaults to SQLite; set the usual `DB_*` variables for
MySQL or PostgreSQL. The queue uses the database driver by default; set
`QUEUE_CONNECTION=redis` if you run Redis. The complete reference is in the
[configuration guide](https://queryproxy.com/docs/configuration/).

## Deployment

Mount a volume at `/var/www/html/storage/app`: it holds the SQLite database, the
generated `APP_KEY` and the result files. The container serves plain HTTP on port
`7432`, so put a TLS-terminating reverse proxy in front of it and set
`TRUSTED_PROXIES` to that proxy. Set `APP_KEY` explicitly and keep it stable,
because it encrypts every stored connection credential. Restrict the network path
between QueryProxy and the target databases, and give read-only teams a connection
whose database user has `SELECT` privileges only.

The [production hardening guide](https://queryproxy.com/docs/production-hardening/)
has the full checklist; the
[threat model](https://queryproxy.com/docs/threat-model/) says what QueryProxy
defends against and what stays with you. The default image ships `pdo_pgsql`,
`pdo_mysql` and `pdo_sqlite`; for SQL Server targets use the `mssql` image
variant (`queryproxy/queryproxy:<version>-mssql`), described in the
[SQL Server section](https://queryproxy.com/docs/configuration/#sql-server-targets).
To move the application database from SQLite to PostgreSQL, MySQL, MariaDB or
SQL Server, see `php artisan queryproxy:migrate-appdb` in the [configuration
guide](https://queryproxy.com/docs/configuration/#application-database).
Backups, upgrades and rollbacks are covered in [Upgrading](#upgrading), the
[upgrade guide](https://queryproxy.com/docs/upgrading/) and the [backup
guide](https://queryproxy.com/docs/backup-restore/). Run `php artisan
queryproxy:doctor` (in Docker: `docker exec queryproxy php artisan
queryproxy:doctor`) after every deploy; the [troubleshooting
guide](https://queryproxy.com/docs/troubleshooting/) explains each check.

## Upgrading

The container runs `php artisan migrate --force` on start, and migrations are not
reversed on downgrade. Back up before every upgrade, and read the
[changelog](CHANGELOG.md) and the [upgrade guide](https://queryproxy.com/docs/upgrading/)
for breaking changes first.

1. Stop the container and back up the volume (and your external database, if
   `DB_*` points to MySQL or PostgreSQL). The archive holds the `APP_KEY` next to
   the encrypted credentials, so it is written readable by its owner only; store
   it as carefully as the key itself:

   ```bash
   docker stop queryproxy
   docker run --rm -v queryproxy-data:/data -v "$PWD":/backup alpine \
     sh -c "umask 077 && tar czf /backup/queryproxy-data.tgz -C /data . \
       && chown $(id -u):$(id -g) /backup/queryproxy-data.tgz"
   ```

2. Save the container's settings before you remove it. This keeps only the
   variables you set yourself, by dropping every line the container's image already
   defines, and writes them to a private `queryproxy.env`:

   ```bash
   (
     umask 077
     docker image inspect "$(docker inspect queryproxy --format '{{.Image}}')" \
       --format '{{range .Config.Env}}{{println .}}{{end}}' > image-defaults.env
     docker inspect queryproxy \
       --format '{{range .Config.Env}}{{println .}}{{end}}' \
       | grep -vxF -f image-defaults.env > queryproxy.env
     rm image-defaults.env
   )
   ```

   Check that `queryproxy.env` lists the `APP_KEY`, `DB_*`, `QUERYPROXY_*` and other
   values you passed with `-e`. Once the administrator account exists, you can delete
   the `QUERYPROXY_ADMIN_*` lines; they are only used on first boot.

3. Pull the new image and recreate the container.

   > [!WARNING]
   > `docker rm` deletes the old container together with its settings. Run it only
   > after `queryproxy.env` holds **every** variable you set, especially
   > `APP_KEY` if you set one. A container started without its original `APP_KEY`
   > generates a new key, and the stored connection credentials and chat secrets
   > can no longer be decrypted.

   ```bash
   docker pull queryproxy/queryproxy:latest
   docker rm queryproxy
   docker run -d --name queryproxy -p 7432:7432 \
     --env-file queryproxy.env \
     -v queryproxy-data:/var/www/html/storage/app \
     queryproxy/queryproxy:latest
   ```

With Compose, the settings stay in the compose file. Stop the stack with
`docker compose stop`, back up as in step 1 with the volume name that
`docker volume ls` shows (Compose prefixes it with the project name, for example
`queryproxy_queryproxy-data`), then run
`docker compose pull && docker compose up -d`.

To roll back, restore the backup from step 1 (and your database backup) and start
the previous version tag with the same `queryproxy.env`.

> [!WARNING]
> The second command deletes everything in the `queryproxy-data` volume before it
> extracts the backup. Check that `queryproxy-data.tgz` is the archive you want
> first.

```bash
docker stop queryproxy && docker rm queryproxy
docker run --rm -v queryproxy-data:/data -v "$PWD":/backup alpine \
  sh -c 'find /data -mindepth 1 -delete \
    && tar xzf /backup/queryproxy-data.tgz -C /data'
docker run -d --name queryproxy -p 7432:7432 \
  --env-file queryproxy.env \
  -v queryproxy-data:/var/www/html/storage/app \
  queryproxy/queryproxy:0.4.4
```

## Verifying Releases

Release images are signed with cosign and carry an SBOM and a provenance
attestation. The commands to verify them (cosign v3 or later) are in the
[security policy](SECURITY.md#verifying-release-images). The project's
[OpenSSF Scorecard](https://scorecard.dev/viewer/?uri=github.com/QueryProxy/QueryProxy)
results are published weekly.

## Documentation

- [Introduction](https://queryproxy.com/docs/)
- [Quick start](https://queryproxy.com/docs/quickstart/)
- [Manual installation](https://queryproxy.com/docs/manual-installation/)
- [Configuration](https://queryproxy.com/docs/configuration/)
- [Production hardening](https://queryproxy.com/docs/production-hardening/)
- [Threat model](https://queryproxy.com/docs/threat-model/)
- [Troubleshooting](https://queryproxy.com/docs/troubleshooting/)
- [Backup and restore](https://queryproxy.com/docs/backup-restore/)
- [Upgrading and rolling back](https://queryproxy.com/docs/upgrading/)
- [Monitoring](https://queryproxy.com/docs/monitoring/)
- [Audit chain and SIEM export](https://queryproxy.com/docs/audit-export/)
- [SQL guards](https://queryproxy.com/docs/sql-guards/)
- [Approval workflow](https://queryproxy.com/docs/approval-workflow/)
- [Data masking](https://queryproxy.com/docs/data-masking/)
- [Slack integration](https://queryproxy.com/docs/slack-integration/) and
  [Teams integration](https://queryproxy.com/docs/teams-integration/)
- [Single sign-on with OpenID Connect](https://queryproxy.com/docs/sso-oidc/)
- [SCIM provisioning](https://queryproxy.com/docs/scim/)
- [REST API and personal access tokens](https://queryproxy.com/docs/api/)
- [The `qp` command-line client](https://queryproxy.com/docs/cli/)
- [Kubernetes, Helm and high availability](https://queryproxy.com/docs/kubernetes/)
- [External secret references](https://queryproxy.com/docs/external-secrets/)
- [PostgreSQL-compatible databases](https://queryproxy.com/docs/compatibility/)

All pages are at [queryproxy.com/docs](https://queryproxy.com/docs).

## Project Status

**Beta.** This source tree is version 0.5.0; the newest published one is the
[latest release](https://github.com/QueryProxy/QueryProxy/releases/latest).
Breaking changes can land in any 0.y release and are listed in the
[changelog](CHANGELOG.md).

## Contributing

Contributions are welcome. Read the [contributing guide](CONTRIBUTING.md)
before opening an issue or pull request.

## Security

Do not report security vulnerabilities through public issues; follow the
[security policy](SECURITY.md) instead.

## License

Licensed under the [GNU Affero General Public License v3.0](LICENSE) (`AGPL-3.0-only`).

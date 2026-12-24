# Slax architecture

Slax is a Slack-like chat built to show one application designed, deployed and operated end
to end on a small budget. This page explains how it is put together and why. Operations are
in [runbook.md](runbook.md), the acceptance steps in [recette.md](recette.md), the known
gaps in [known-limitations.md](known-limitations.md), the visual identity in
[design-system.md](design-system.md), and the original brief in
[the design spec](superpowers/specs/2026-10-30-slax-design.md).

Contents: [1. Services](#1-services) · [2. Data flows](#2-data-flows) ·
[3. Sign-in](#3-sign-in) · [4. Environments and delivery](#4-environments-and-delivery) ·
[5. Security model](#5-security-model) · [6. Decisions](#6-decisions) ·
[7. Cost](#7-cost) · [8. Next (v2)](#8-next-v2)

## 1. Services

```mermaid
flowchart LR
    browser["Browser<br/>Preact SPA"]
    edge["Caddy on the host<br/>TLS, HSTS, client IP"]
    subgraph cluster["k3s, namespace slax"]
        subgraph webpod["pod slax-app"]
            nginx["nginx (slax-web)<br/>SPA, CSP, routing"]
            fpm["PHP-FPM (slax-app)<br/>Laravel API"]
        end
        reverb["Reverb<br/>WebSocket, Pusher protocol"]
        workers["queue worker,<br/>scheduler"]
        scanner["scanner (Python)<br/>no egress"]
        pg[("PostgreSQL 16")]
        redis[("Redis 7")]
        jobs["CronJobs: backup, restore check,<br/>uptime and disk monitor"]
    end
    s3[("S3: files, backups<br/>(MinIO on dev)")]
    external["Google OIDC,<br/>Cloudflare Turnstile"]
    telegram["Telegram bot<br/>admin alerts"]

    browser -->|HTTPS| edge --> nginx
    nginx -->|"FastCGI: /api, /auth"| fpm
    nginx -->|"WebSocket: /app"| reverb
    browser -.->|"presigned GET"| s3
    fpm --> pg
    fpm --> redis
    fpm -->|"POST /scan"| scanner
    fpm --> s3
    fpm --> external
    workers -->|"broadcasts, HTTP API"| reverb
    workers --> pg
    workers --> redis
    reverb --> redis
    jobs -.-> pg
    jobs -.-> s3
    jobs -.->|"health checks"| webpod
    cluster -.->|"alerts [Dev] / [Prod]"| telegram
```

| Component | What it does | Image |
|---|---|---|
| SPA | Preact + TypeScript, plain modern CSS (logical properties, `@layer`, container queries), five themes, three languages; installable (manifest, a service worker that serves the public shell only) | built into `slax-web` |
| nginx | Serves the SPA, sets the CSP and the other headers, routes `/api`, `/auth`, `/sanctum`, `/broadcasting` to PHP-FPM on the pod's loopback (never stored by the browser: `no-store`) and `/app` to Reverb; `/apps` (Reverb's HTTP API) is never public; `/sw.js` always revalidated | `ghcr.io/yechpa/slax-web` |
| Laravel API | Accounts, channels, messages, threads, reactions, files, presence, task lists, moderation, audit log, channel authorization | `ghcr.io/yechpa/slax-app` |
| Reverb | Laravel's WebSocket server (Pusher protocol); presence channel for the workspace, private channel per conversation | `slax-app` |
| Queue worker | Broadcasts (after the transaction commits), channel revocations, one worker so their order holds; Web Push notifications to the browsers' push services, on their own `push` queue drained after `default` | `slax-app` |
| Scheduler | Demo reset (prod), audit pruning, orphan files, backup freshness check | `slax-app` |
| Scanner | Upload validation: type by signature (allowlist), size, hash, zip bombs and unsafe paths; reads nothing and calls nothing | `ghcr.io/yechpa/slax-scanner` |
| PostgreSQL, Redis | Data; sessions, cache, queue, presence | upstream, pinned by digest |
| Backup, restore check | Daily `pg_dump` to S3, weekly restore into a throwaway server | `ghcr.io/yechpa/slax-backup` |
| Uptime monitor | Every minute, outside Laravel: health, Reverb, PostgreSQL, Redis, the public URL, disks | `slax-backup` |
| Heartbeat | After every fully healthy monitor run, a ping to an outside dead man's switch (healthchecks.io): its silence reports a dead or switched-off node within minutes | `slax-backup` (`MONITOR_HEARTBEAT_URL`) |
| Outside probe | Scheduled every 5 minutes (GitHub runs it every few hours) from GitHub's runners: `/api/v1/health` of prod and (through NetBird) dev; a slow safety net | `.github/workflows/external-probe.yml` |


Every image is built for amd64 and arm64 by `.github/workflows/images.yml` from a commit,
tagged with its SHA, scanned by Trivy, and deployed by that tag only.

## 2. Data flows

### Sending a message

```mermaid
sequenceDiagram
    autonumber
    participant A as Browser (sender)
    participant API as Laravel (PHP-FPM)
    participant DB as PostgreSQL
    participant R as Redis (queue)
    participant Q as Queue worker
    participant RV as Reverb
    participant B as Browsers (members)
    A->>API: POST /api/v1/channels/{id}/messages {body, client_id}
    API->>API: member? not locked? not banned? rate limit (30/min)
    API->>DB: insert (unique client_id per sender: a retry is stored once)
    API-->>A: 201 the message
    API->>R: MessageCreated, queued after commit
    R->>Q: job
    Q->>RV: signed HTTP API call, event on private-channel.{id}
    RV-->>B: message.created over the WebSocket
    B->>B: dedupe by id / client_id, render
```

The sender shows its message at once (pending), then replaces it with the server's copy.
Nothing is lost across a reconnection: clients refetch what they missed (events are not
replayed). The load test measured this path at p50 59 ms, p99 89 ms from POST to arrival
on 50 sockets, with nothing lost or doubled ([load-test-results.md](load-test-results.md)).

### Realtime subscription and revocation

1. The SPA opens `wss://<host>/app/<key>` (nginx → Reverb) and gets a socket id.
2. For each channel it calls `POST /broadcasting/auth` with the session cookie and the
   XSRF token; Laravel checks membership **at that moment** and signs the subscription
   (with the user id inside, for presence and whispers). Besides one `private-channel.{id}`
   per channel and `presence-workspace.{id}`, each client subscribes to its own
   `private-App.Models.User.{id}`: `channel.added` (the channel id only) when someone else
   makes the user a member, and the client refetches its channel list; `task.changed` (the
   task id only) when a task the user created or holds changes, and the client refetches its
   lists and inbox (and the task page on screen).
3. When someone is removed from a private channel or banned, the server asks Reverb to
   close that user's connections (a custom broadcaster method); their client cannot
   subscribe again because the authorization is refused. Limits:
   [known-limitations.md](known-limitations.md#realtime-a-dishonest-client-can-keep-receiving-a-channel-after-removal).

### Files

1. Drag and drop → `POST /api/v1/files` (multipart, 10 MB, 20 uploads a minute, 100 MB per
   account).
2. Laravel streams it to the scanner (`POST /scan`): the real type from its bytes
   (PNG, JPEG, GIF, WebP, PDF, UTF-8 text, zip), the extension must agree, zips are checked
   for bombs and unsafe paths without being extracted. Refused: nothing is stored.
3. Accepted: stored privately in S3 under a random key, then the row; the file is attached
   to the message that is sent with it.
4. Download: `GET /api/v1/files/{id}/download` checks that the user may read the channel,
   then redirects to a short-lived presigned URL **on the bucket's own host** with the
   stored type and the disposition forced (`attachment` except images, PDFs and audio). The bytes
   never go through PHP, and a file never runs on the application's origin.

### Presence and typing

- Every open tab sends `POST /api/v1/presence/heartbeat {active}` every 25 s. Redis keeps
  `presence:{user}` for 60 s and `presence:active:{user}` for 5 minutes: online, away or
  offline fall out of the keys' expiry, with no cleanup job and no state to repair after
  a crash.
- The workspace presence channel (`presence-workspace.{id}`) tells clients who joined or
  left at once; the heartbeat state is the truth for everyone else.
- "X is typing…" is a client event (whisper) on the conversation's private channel, sent at
  most every few seconds by the client; the server never stores it.

### Push notifications

- A device turns notifications on from the account menu (`POST /api/v1/push/subscriptions`,
  the browser's push endpoint and keys; a push service's host only). After a message commits,
  a listener picks who to notify (DM members, @mentioned members, the thread's people; never
  the author, a banned account, a non-member or anyone `online`; `away` and `offline` are
  notified) and queues one job per device on the `push` queue (the worker drains `default`
  first). The job checks again (device, key, ban, membership, the message not deleted), encrypts `{type, title, body, url,
  tag}` (names and a generic line, never the text) for the browser and signs it with the
  VAPID key (minishlink/web-push); 404/410 deletes the device. Without VAPID keys all of it
  is off. The service worker shows every push and opens the conversation on a tap.

### Task lists

Design: [the task lists spec](superpowers/specs/2026-11-08-task-lists-design.md). The rules
live in `TaskService`; controllers validate and authorize (`TaskPolicy`, `TaskListPolicy`).

| Table | Columns | Notes |
|---|---|---|
| `task_lists` | `id`, `workspace_id`, `user_id` (owner), `name` (60), `position`, timestamps | Personal: only the owner sees, renames, reorders or deletes it. 50 per person. |
| `tasks` | `id`, `workspace_id`, `creator_id`, `assignee_id`, `list_id` (nullable), `group_id` (uuid, nullable: the copies of a task given to several people, never in the API), `title` (200 characters), `visibility` (`public` \| `private`, default `private`), `completed_at`, `position`, timestamps | `list_id` is always a list of the assignee (null: their "Assigned to me"); changing the assignee clears it. 500 per list, done ones included; 200 unfiled per person. |

- **Who sees what.** A public task: every non-banned member of the workspace. A private
  one: its creator and its assignee only (administrators included: no special access).
  An invisible task or list answers **404**, never 403; a visible task the caller may not
  change answers 403. The creator renames, changes the visibility, reassigns and deletes;
  the creator and the assignee tick; the assignee moves it between their own lists or back
  to their inbox, and gives back a task someone else wrote (it returns to the creator's
  inbox). Deleting a list deletes the owner's own tasks in it and puts the others' back in
  the owner's inbox.
- **Endpoints** (`/api/v1`, bare JSON; writes `throttle:tasks`, 60 a minute per person;
  a refusal by rule is 422 `{"error": "task_list_limit" | "task_limit" | "inbox_full" |
  "invalid_assignee" | "invalid_list"}`):

  | Method and path | What |
  |---|---|
  | `GET /task-lists` · `POST /task-lists` {name} | My lists (with `open_count`), a new one |
  | `PATCH /task-lists/{id}` {name?, position?} · `DELETE /task-lists/{id}` | Rename or reorder, delete |
  | `GET /task-lists/{id}/tasks` | The tasks of one of my lists |
  | `GET /tasks/inbox` · `GET /tasks/by-me` | "Assigned to me" (no list; all of them, the 200 cap is on assignment), "Assigned by me" |
  | `GET /users/{id}/tasks` | A colleague's page: `{user, lists: [{id, name, tasks}], unfiled}`, only what the caller may see (a list with nothing visible is left out; a banned account is 404) |
  | `POST /tasks` {title, visibility, list_id?, assignee_id? \| assignee_ids?} | For me: into the list given (the first one, "My tasks" created if none, when none is given); for someone else: their inbox. `assignee_ids` (1 to 10, me included): one copy each, all or nothing |
  | `POST /tasks/{id}/assign` {assignee_ids, list_id?} | Creator only: more copies for people who have none yet; answers the copies created |
  | `PATCH /tasks/{id}` {title?, visibility?, assignee_id?} | Creator only; a new assignee gets it in their inbox |
  | `PUT /tasks/{id}/completion` {completed} | Tick or untick |
  | `POST /tasks/{id}/move` {list_id: id \| null} | Assignee only, to one of their lists or their inbox |
  | `POST /tasks/{id}/return` · `DELETE /tasks/{id}` | Give back to the creator; delete (creator) |

- **Realtime.** Each change dispatches `TaskChanged` after the commit, broadcast as
  `task.changed` with `{"task_id": id}` only, on the private `App.Models.User.{id}` channel of
  the creator, the assignee and, on a handover, the previous assignee. The client refetches
  its lists and the page on screen over REST (debounced), where the authorization applies;
  the channel list's one-minute poll refreshes tasks too, for a missed event.
- **Push.** Assigning a task to someone else (at creation, by reassignment, or by giving it
  back) sends a push of type `task` to the new assignee, unless they are banned or online:
  `{type: "task", title: "<sender> assigned you a task", body: "New task", url: "/tasks/inbox",
  tag: "tasks"}`, in the device's language. Never the title.
- **Demo reset.** `slax:demo-reset` deletes every task a demo account created (even one held
  by a member) and every list a demo account owns; a task someone else created that sat in
  one of those lists goes back to its creator's inbox, whether the demo account survives or
  not. Before deleting an account, the tasks others had given it (unfiled) go back to their
  creator's inbox too; a surviving account keeps the ones in its inbox. Bulk and silent: no event, no push. `DemoSeeder` then puts back the
  sample lists and tasks (public and private) of the seed people, without duplicates.

### Claude agents (General Claude, Claudette)

Two members of the chat are not people (`users.account_type = agent`, an "AI" badge in the UI):
**General Claude** (everyone; sterile, no tools, Haiku, 20 requests per person per day and 200
in all) and **Claudette** (her owner only, Opus; memory only in a one-to-one DM with the owner).
Claude Code runs on the owner's machine (`yechpux`) with the owner's subscription (no API key):
Slax never calls a model itself.

```mermaid
sequenceDiagram
    autonumber
    participant U as Browser (person)
    participant API as Laravel
    participant DB as PostgreSQL
    participant W as Worker (yechpux)
    participant C as claude -p
    U->>API: POST message ("@General ..." or a DM with an agent)
    API->>DB: insert message; AgentRouter queues an agent_requests row (pending)
    W->>API: POST /api/v1/agent/requests/claim (agent token, every 2.5 s)
    API-->>W: 200 request + context (or 204)
    API-->>U: agent.typing (Reverb)
    W->>C: prompt on stdin, sandboxed profile
    C-->>W: JSON result
    W->>API: POST /agent/requests/{id}/reply {body}
    API->>DB: message posted as the agent, in the thread; request done
    API-->>U: message.created
```

The queue is the table: a claim takes the oldest `pending` row of that agent atomically (`FOR UPDATE
SKIP LOCKED`); a claim older than 6 minutes returns to `pending` (2 attempts, then `failed` and a
note). A message written by an agent never queues a request, and an edit never does: no loops.
The worker is one systemd user process per agent, polling dev and prod with one Sanctum token
(ability `agent`) per agent and environment; setup in [runbook.md](runbook.md) 4.12.

## 3. Sign-in

```mermaid
sequenceDiagram
    autonumber
    participant B as Browser
    participant T as Cloudflare Turnstile
    participant API as Laravel
    participant G as Google
    B->>T: widget (invisible or one click)
    T-->>B: token
    B->>API: POST /api/v1/auth/google/start {turnstile_token}
    API->>T: siteverify(token, client IP)
    API->>API: state and nonce, single use, in the session
    API-->>B: Google's authorization URL
    B->>G: consent (openid email profile)
    G-->>B: redirect /auth/google/callback?code&state
    B->>API: GET /auth/google/callback
    API->>API: state matches, then forgotten
    API->>G: code for tokens (server to server, client secret)
    API->>API: ID token: issuer, audience, expiry, nonce, email_verified
    API->>API: find or create the user by Google subject (banned: refused)
    API-->>B: session cookie (rotated), back to the app
```

- No password exists anywhere in Slax; Google vouches for the address
  (`email_verified`), so there is no confirmation e-mail and no outgoing mail at all.
- Administrators are the addresses in `ADMIN_EMAILS` (a Kubernetes Secret), applied at
  each sign-in.
- The SPA uses Laravel Sanctum's cookie session (`SameSite`, `Secure`, `HttpOnly`) with the
  `XSRF-TOKEN` double-submit cookie.
- A session lasts 14 days without a request, renewed by every request (decision 15); sign-out
  and a ban end it at once.
- Rate limits per IP on the start and the callback; Turnstile in front of the start.
- In the end-to-end stack only (`APP_ENV=e2e`), Google is replaced by a local account
  chooser; the binding is by environment, tested, and the cluster chart refuses any
  `APP_ENV` but `production`.

## 4. Environments and delivery

| | Workstation | End-to-end | Dev | Prod |
|---|---|---|---|---|
| Where | Docker Compose, `make up` | Compose project `slax-e2e`, `make e2e` | the owner's home server (amd64, shared), k3s | AWS EC2 t4g.small (arm64), eu-central-1, k3s |
| Reached at | `http://localhost:8080` | inside Docker only | `https://dev.slax.yechpa.com`, NetBird only | `https://slax.yechpa.com` |
| Front | nginx + Vite dev server | nginx + built SPA | Caddy on the host (DNS-01), NetBird address only, no ingress controller | Caddy on the host (Let's Encrypt), no ingress controller |
| Images | development PHP image, sources mounted | same | the release images (`<sha>`) | the same `<sha>` images dev ran |
| Files | MinIO | MinIO | MinIO | S3, through the instance role |
| Google | real (your client) | stand-in account chooser | real | real |
| Deployed by | you | `make e2e` (and CI) | GitHub Actions on every merge | GitHub Actions on a `v*` tag, after approval |

```mermaid
flowchart LR
    pr["Pull request"] --> ci["CI: lint, tests,<br/>e2e + load smoke,<br/>chart rules, gitleaks"]
    pr --> img["Images: build amd64 + arm64<br/>natively, Trivy"]
    ci --> merge["Merge to main"]
    img --> merge
    merge --> push["Images pushed<br/>ghcr.io/yechpa/slax-*:sha"]
    push --> devdeploy["Deploy dev: NetBird (ephemeral, group ci)<br/>helm upgrade --atomic, health check"]
    devdeploy --> tgdev["Telegram [Dev]"]
    merge --> tag["Tag vX.Y.Z (by hand)"]
    tag --> check["Release prod: tag on main,<br/>images public, CI green"]
    check --> approve{"Approval in GitHub<br/>(environment production)"}
    approve --> prod["helm upgrade --atomic<br/>same sha images"]
    prod --> verify["Public checks:<br/>health, HSTS, CSP"]
    verify -->|fail| rollback["helm rollback"]
    verify -->|ok| tgprod["Telegram [Prod]"]
    rollback --> tgprod
```

One Helm chart (`deploy/helm/slax`) with `values-dev.yaml` and `values-prod.yaml`;
`make chart-lint` renders both, validates them against the Kubernetes schemas and checks
about 90 rules (security contexts, network policies, which pod gets which secret, the
monitor's settings...). Migrations follow *expand then contract*, so a rollback is a
redeploy of the previous image without undoing the schema.

## 5. Security model

| Threat | What stops it | What remains |
|---|---|---|
| A hostile upload (an executable renamed `.txt`, a polyglot, a zip bomb) | Type from the bytes against an allowlist, the extension must agree, zip checks without extraction, 10 MB / 100 MB quota; the scanner has no network egress and a read-only filesystem; files are served from the bucket's own origin with the type and `attachment` forced; the CSP allows images from that exact host only | No antivirus (ClamAV costs about 1 GB of memory: the spec let it go first); a PDF opens inline, on the isolated origin |
| Cross-site scripting | Messages are plain text rendered by Preact (escaped), never HTML; a strict CSP (`default-src 'self'`, scripts from the app and Turnstile only, `frame-ancestors 'none'`); `nosniff`; every message isolated for bidi (`dir="auto"`), bidi overrides stripped from file names | Turnstile is allowed on every page (one document) |
| Cross-site request forgery | Sanctum's stateful cookie session limited to the app's host, `X-XSRF-TOKEN` on every write, `SameSite` cookies | – |
| Account takeover, bots | Google only (no password to steal or reset), `state` and `nonce`, verified e-mail only, Turnstile before the flow, rate limits on sign-in | A Google account is as strong as its owner keeps it |
| Reading what one should not | Every channel, message, file and subscription checked on the server (membership, live at subscription); private channels; files by channel membership | A removed member's own client may keep a socket briefly (known limitations) |
| Abuse of the public demo | Rate limits (messages 30/min, uploads 20/min, DMs, searches), quotas, administrators can ban, delete, lock; the nightly reset; banned accounts kept so they cannot sign up again | – |
| A shared device after sign-out, or an old app after a deploy | The service worker caches the public shell only, never the API, sign-in or another origin; a session's end empties Cache Storage; API responses are `no-store`; a new version waits and is announced on every screen until the person reloads, and navigations are network first, so a reload always gets the newest page; sign-out removes the device's push subscription (server and browser) | Offline, only the shell opens; an unsent draft is lost by the update's reload |
| Push notifications leaking messages, or the queue aimed at an internal host | Payloads carry names and a generic line, never text, addresses or file names, end-to-end encrypted to the browser; subscription endpoints must be a known push service (https, port 443); banned, non-member and connected people are never notified | Real delivery checked by hand only; names are visible on a lock screen |
| Admin actions without trace | Audit log of sensitive actions with the visitor's real IP (Caddy replaces any client `X-Forwarded-For`; nginx believes the pod network only), kept 180 days | – |
| A compromised pod | Pod Security *restricted* (non-root, read-only root, no capability, seccomp), default-deny network policies (the scanner reaches nothing; PostgreSQL and Redis admit named pods only), no Kubernetes API token in any pod, the instance metadata service denied to pods without AWS needs | App, queue and scheduler can use the instance role (the two buckets only; it cannot delete backups) |
| Infrastructure exposure | Only TCP 80/443 public (security group and a host firewall); SSH and the Kubernetes API over NetBird (self-hosted) only; dev not reachable outside NetBird; no SSH daemon in prod (NetBird SSH) | – |
| Secrets in a public repository | Secrets only in Kubernetes Secrets and GitHub environments; gitleaks in CI and pre-commit; GitHub secret scanning and push protection; alerts never carry a secret or a user's message | – |
| Supply chain | Base images and third-party actions pinned by digest or commit; Trivy fails a build on a fixable critical vulnerability; locked dependencies | Alpine packages are upgraded at build time (two builds of one commit may differ) |

## 6. Decisions

Short records: the choice, why, and what it costs.

1. **Laravel with Reverb.** PHP is the language to show; Laravel gives authentication,
   queues, broadcasting authorization and a first-party WebSocket server speaking the
   Pusher protocol, so the browser uses the mature `pusher-js` client. No realtime SaaS.
   Cost: one Reverb process, not horizontally scalable without Redis scaling (not needed
   on one node).
2. **PostgreSQL.** Relational data with real constraints (memberships, foreign keys that
   refuse to orphan a stored file, unique `client_id` per sender for idempotent sends),
   transactions around every write, and room for full-text search later.
3. **Redis for presence, with TTLs.** A heartbeat refreshes a key that expires on its own:
   presence is right after a crash or a deploy without any cleanup. Redis also carries
   sessions, cache and the queue (`volatile-lru`: when full, Redis evicts the least recently
   used keys that carry an expiry, which every session, cache entry, rate limit and presence
   key does, and never the queue, whose keys have none; a guest's session lives 2 hours at
   most, a signed-in one 14 days).
4. **The scanner as a separate Python service.** Parsing hostile files is the riskiest
   code; it runs alone, read-only, with no network egress, behind one small API. It also
   shows the multi-service shape the spec asked for.
5. **S3 with presigned downloads.** The bytes never pass through PHP, and every file lives
   on an origin that is not the app's. MinIO stands in on the workstation and dev.
6. **Helm over raw manifests.** One chart, two values files, revision history and
   `helm rollback`, `--atomic` upgrades; the rendered output is checked by schema and by
   project rules in CI. No GitOps controller (Argo CD) for one cluster each: push-based
   deploys over NetBird are enough.
7. **Caddy on the host in production.** Automatic certificates and HSTS in a few lines, the
   visitor's real address preserved, and k3s without Traefik and ServiceLB: nothing in the
   cluster listens on a public port, and less memory on a 2 GiB node.
8. **The EC2 instance role.** No AWS key anywhere: the SDKs take short-lived credentials
   from the metadata service; pods that need none are denied it.
9. **Google-only sign-in.** No passwords to store, reset or leak, verified addresses for
   free; other providers are out of the v1 scope by decision.
10. **No outgoing mail.** Google already verifies addresses, so there is no SES, SPF or
    DKIM to run; alerts go to Telegram.
11. **Telegram for administrators' alerts, and a monitor outside the app.** One bot, one
    private chat, `[Dev]` or `[Prod]` on every message. The app reports its own errors;
    a CronJob that needs no Laravel reports when the app itself is down, and the disks.
    No metrics stack: Prometheus and Grafana would not fit in 2 GiB beside everything else.
12. **Single-node k3s on t4g.small.** Kubernetes as the brief asked, at the smallest cost:
    the load test and an idle k3s measurement put the instance at about 63 % of its memory
    at the target load ([runbook.md §2](runbook.md#2-sizing-and-cost)).
13. **A hand-written service worker, no PWA framework.** About 130 lines in
    `frontend/src/pwa/` (the routing decision a pure, unit-tested function) and a small Vite
    step (`frontend/plugins/service-worker.ts`) that bakes the precache list and a content
    hash into `/sw.js`. It does one thing,
    the offline shell, and states plainly what it never touches; Workbox or vite-plugin-pwa
    would add a dependency on the newest Vite/rolldown for features Slax does not use.
    Cost: no runtime caching or background sync to switch on later without writing it.
14. **Web Push with VAPID from the queue, no third-party notification service.** The browsers'
    own push services, a maintained library (minishlink/web-push), keys in the Secret; no
    Firebase project, no new service, no cost. Payloads name the sender and the channel only.
    Cost: iPhones need iOS 16.4+ and the installed app; real delivery is checked by hand.
15. **Sessions last 14 days, rolling** (`session.lifetimeMinutes`, was Laravel's 2 hours), because a
    notification tap must not land on a sign-in (on iOS the installed app keeps its own cookies,
    and Google sign-in from there is a chore). Sign-out and an administrator's ban end sessions
    at once whatever the lifetime: the session id is tombstoned in Redis, and the client stops
    presence and holds every request before it sends the logout. Only signed-in sessions get the
    14 days: a session nobody signed in to (a visitor of the demo, a crawler) is kept 2 hours at
    most (`SESSION_DRIVER=redis-tiered`), so anonymous traffic cannot fill Redis. Cost: a lost,
    unlocked device stays signed in until someone signs out there or an administrator bans the
    account.
16. **Family accounts by an administrator's click, not an allowlist.** Everyone signs up as a
    `demo` account; Administration → Accounts makes a relative a `member`, whose content the
    nightly demo reset keeps. No e-mail address in configuration or the repository. Cost: one
    click per relative, the same day they first sign in.

## 7. Cost

Production: about **$20.9 a month** (t4g.small on demand $14.02, 30 GB gp3 $2.86, the
public IPv4 address $3.65, S3 about $0.40), slightly above the $15-20 target; a one-year
savings plan would bring it under. t4g.medium, if needed, would be about $34.9. Dev runs on
the owner's hardware; GitHub Actions (public repository), GHCR, NetBird (self-hosted on the owner's existing EC2 instance), Let's
Encrypt, Turnstile and Telegram cost nothing. Details: [runbook.md §2](runbook.md#2-sizing-and-cost).

## 8. Next (v2)

- **Calls** (audio, video, screen sharing): a media server (an SFU such as LiveKit or
  mediasoup) and a TURN server (coturn) beside the cluster, "in a call" as a presence
  state, signalling over the existing private channels. The spec reserved the room; it
  needs a bigger instance or a second one.
- **Search**: PostgreSQL full-text search (`tsvector` per language, Hebrew included,
  indexed per channel and respecting membership), before considering a search engine.
- **Push notifications**: Web Push (VAPID, a service worker) for mentions and direct
  messages; still no e-mail.
- **More than one workspace**: the data model already carries `workspace_id`.
- **Bots and integrations**: a Python service on the same pattern as the scanner.
- **Operations**: metrics with a light agent if the instance grows, Reverb's Redis scaling and a second node for upgrades
  without the few seconds of WebSocket reconnection.

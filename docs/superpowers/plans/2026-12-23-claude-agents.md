# Claude agents (General Claude, Claudette) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Two agent members in Slax, General Claude (everyone, sterile, frugal) and Claudette (owner only, with the owner's memory), answered by Claude Code on the owner's subscription from `yechpux`.

**Architecture:** Slax queues an `agent_requests` row when a message addresses an agent; a Python worker per agent on `yechpux` polls dev and prod through a token-protected agent API, runs `claude -p` with a per-agent sandbox, and posts the reply through the same code path as a human message.

**Tech Stack:** Laravel 12 / Pest / Sanctum tokens / Reverb (backend), Preact + signals / Vitest (frontend), Python 3.12 stdlib + pytest + Ruff (worker), Claude Code CLI 2.1.x, systemd user units, Syncthing.

**Spec:** `docs/superpowers/specs/2026-12-23-claude-agents-design.md`

## Global Constraints
- No Anthropic API key anywhere (code, config, docs). Claude Code runs with `CLAUDE_CODE_OAUTH_TOKEN` from `claude setup-token`.
- Agent slugs: `general` ("General Claude"), `claudette` ("Claudette"). `account_type = agent`.
- Claudette's owner: the user whose e-mail is `SLAX_CLAUDETTE_OWNER_EMAIL`.
- General Claude limits: 20 requests per person per day, 200 per day in all; the owner is never refused (but counted). Day = Asia/Jerusalem.
- Context: last 20 top-level messages (General), 50 (Claudette); bodies cut at 2 000 characters; whole thread when the request is in a thread.
- Stale claim: 6 minutes; max 2 attempts, then `failed` + failure note.
- Worker poll: 2.5 s idle. Timeouts: General 90 s, Claudette 300 s. Usage-limit pause: 15 minutes, both agents.
- Models: General `haiku`; Claudette `opus`.
- `memory_allowed` only for Claudette in a one-to-one DM (`kind = dm`) with the owner.
- Group DM = channel rule (mention required). One-to-one DM = every message.
- User-visible strings in en, he, fr.
- Secrets (agent tokens, OAuth token) never in the repo or in chat; commands print them once to the owner's terminal.
- Commit trailer: `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`; author `-c user.name=yechpa -c user.email=yechpa@gmail.com`.
- Checks: `make test` and `make lint` green at the end of every task.

## Review Focus
1. **An agent mentions the other agent** (General Claude's reply contains "@Claudette"): no request is queued from an agent's message, ever. Test in Task 4 (`agents never trigger agents`).
2. **The same message edited to add a mention**: edits do not queue (only `MessageCreated`). Test in Task 4 (`an edit adding a mention queues nothing`).
3. **A reply to a deleted parent / a channel the agent was removed from between claim and reply**: `reply` answers 409 `gone`, marks the request `failed` without posting. Test in Task 5 (`reply after the channel was deleted`).
4. **Claude prints nothing or non-JSON, or an empty `result`**: the worker calls `fail` with `bad_output`, never posts an empty message. Test in Task 8 (`empty result fails the request`).
5. **Two workers claim at once** (dev restart overlaps): one gets the request, the other 204. Test in Task 5 (`concurrent claims get distinct requests`).

---

### Task 1: Agent accounts, config and tokens

**Files:**
- Create: `backend/database/migrations/2026_12_23_100000_create_agents_table.php` (table `agents`: `user_id` PK FK users cascade, `slug` unique string, `enabled` bool default true, `owner_user_id` nullable FK users nullOnDelete, `context_messages` unsigned small int, timestamps)
- Create: `backend/database/migrations/2026_12_23_100100_create_personal_access_tokens_table.php` (Sanctum's standard table)
- Create: `backend/app/Models/Agent.php`
- Create: `backend/app/Console/Commands/AgentsInstall.php`, `backend/app/Console/Commands/AgentsToken.php`
- Modify: `backend/app/Models/User.php` (const `ACCOUNT_AGENT = 'agent'`, `HasApiTokens`, `isAgent(): bool`, `agent(): HasOne`)
- Modify: `backend/config/slax.php` (`agents.claudette_owner_email` ← `SLAX_CLAUDETTE_OWNER_EMAIL`, `agents.general_daily_per_person` 20, `agents.general_daily_total` 200)
- Modify: `backend/app/Services/PresenceService.php`, `backend/app/Services/Push/PushNotifier.php` (agents never present, never pushed)
- Test: `backend/tests/Feature/AgentInstallTest.php`

**Interfaces:**
- Produces: `Agent` (`slug`, `enabled`, `owner_user_id`, `context_messages`, `user(): BelongsTo`, `owner(): BelongsTo`, `static bySlug(string): ?Agent`, `mayBeUsedBy(User $u): bool` — general: any non-banned non-agent user; claudette: only owner), `Agent::GENERAL = 'general'`, `Agent::CLAUDETTE = 'claudette'`, `User::isAgent()`.
- Produces: `php artisan slax:agents:install` (idempotent: creates/updates both users with names "General Claude" / "Claudette", `account_type=agent`, no `google_sub`, a fixed avatar path `/agents/<slug>.svg`; sets Claudette's owner from config; fails with a clear message if the owner e-mail is unset or unknown). `php artisan slax:agents:token {slug}` deletes the agent's tokens, creates one named `worker` with abilities `['agent']`, prints the plain token once.

- [ ] **Step 1: Write failing tests** in `AgentInstallTest.php`:
  - `install creates both agents once` — run twice; `User::where('account_type','agent')->count() === 2`; `Agent::bySlug('claudette')->owner_user_id === $owner->id`; contexts 20 / 50.
  - `install refuses without an owner e-mail` — config null → exit code 1, no users.
  - `token prints a token with the agent ability and revokes the old one` — two runs; one row in `personal_access_tokens`; `abilities === ['agent']`.
  - `agents are kept by the demo reset` — with reset enabled, run `slax:demo-reset --force`; both agent users still exist.
  - `agents get no push and no presence` — mention `@General` by a member in a channel where General is a member; `FakeWebPushSender` records nothing for the agent.
- [ ] **Step 2: Run** `make test` → the new tests FAIL (command/table missing).
- [ ] **Step 3: Implement** the migrations, model, commands, config and exclusions above. Add `public/agents/general.svg` and `public/agents/claudette.svg` in `frontend/public/` (simple monogram circles).
- [ ] **Step 4: Run** `make test` → PASS; `make lint` → clean.
- [ ] **Step 5: Commit** `feat(agents): agent accounts, install and token commands`.

### Task 2: `is_agent` in every user shape, and who sees Claudette

**Files:**
- Modify: `backend/app/Http/Resources/MessageResource.php` (`user.is_agent`), `ChannelResource.php` (`members[].is_agent`), `UserController.php` (items `is_agent`; Claudette left out unless the caller is her owner), `ChannelController@members` (`is_agent`)
- Modify: `backend/app/Http/Controllers/DirectChannelController.php` (a participant list containing Claudette is refused with the same 422 `invalid_participants` unless the caller is the owner)
- Modify: `backend/app/Http/Controllers/ChannelController.php` `addMember` (adding Claudette: 403 unless the caller is the owner)
- Test: `backend/tests/Feature/AgentVisibilityTest.php`

**Interfaces:**
- Consumes: `Agent::bySlug`, `Agent::mayBeUsedBy`, `User::isAgent` (Task 1).
- Produces: JSON field `is_agent: bool` on every user summary the API returns.

- [ ] **Step 1: Write failing tests**: `message user carries is_agent`; `directory hides Claudette from others and shows her to the owner`; `directory shows General Claude to everyone`; `a DM with Claudette is refused to others (422 invalid_participants)`; `the owner can open a DM with Claudette`; `only the owner can add Claudette to a channel or group DM`.
- [ ] **Step 2: Run** `make test` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `make test` / `make lint` → PASS.
- [ ] **Step 5: Commit** `feat(agents): is_agent in user summaries, Claudette for her owner only`.

### Task 3: One code path to post a message

**Files:**
- Create: `backend/app/Services/MessagePoster.php`
- Modify: `backend/app/Http/Controllers/MessageController.php` (`store` delegates the transaction to the service; validation, replay, parent and file checks stay or move with it, behaviour unchanged)
- Test: existing `backend/tests/Feature/MessageTest.php`, `MessageFileTest.php`, `PushNotificationTest.php` unchanged and green; add `backend/tests/Feature/MessagePosterTest.php`

**Interfaces:**
- Produces: `MessagePoster::post(User $author, Channel $channel, string $body, ?int $parentId, string $clientId, array $fileIds = []): ?Message` — locks the channel, re-checks `Gate::forUser($author)->authorize('post', $channel)`, inserts with `ON CONFLICT (user_id, client_id) DO NOTHING`, attaches files, dispatches `MessageCreated`; returns null on a client_id replay.

- [ ] **Step 1: Write failing test** `MessagePosterTest`: `posts a reply as the given author and broadcasts it` (event faked, `parent_id` set, `MessageCreated` dispatched once); `same client_id twice returns null the second time`.
- [ ] **Step 2: Run** `make test` → FAIL (class missing).
- [ ] **Step 3: Implement** by moving the transaction out of `MessageController::store`.
- [ ] **Step 4: Run** `make test` → all PASS, including the untouched message tests.
- [ ] **Step 5: Commit** `refactor(messages): MessagePoster, one path for every new message`.

### Task 4: Queueing requests, limits, refusals

**Files:**
- Create: `backend/database/migrations/2026_12_23_100200_create_agent_requests_table.php` (`id`, `agent_user_id` FK users cascade, `message_id` FK messages cascade, `channel_id` FK channels cascade, `thread_root_id` nullable FK messages cascade, `requester_id` FK users cascade, `status` string, `attempts` small int default 0, `claimed_at` nullable, `error` nullable string, timestamps; unique (`agent_user_id`,`message_id`); index (`agent_user_id`,`status`,`id`))
- Create: `backend/app/Models/AgentRequest.php` (consts `PENDING`, `CLAIMED`, `DONE`, `FAILED`, `REFUSED`)
- Create: `backend/app/Services/Agents/AgentRouter.php`, `backend/app/Services/Agents/AgentLimits.php`, `backend/app/Services/Agents/AgentNotes.php`
- Create: `backend/app/Listeners/QueueAgentRequests.php` (after commit, errors reported and swallowed, like `QueuePushNotifications`)
- Create: `backend/lang/{en,fr,he}/agents.php` (`limit`, `off`, `failed`)
- Test: `backend/tests/Feature/AgentQueueTest.php`

**Interfaces:**
- Consumes: `MessagePoster::post` (Task 3), `Mentions::mentioned` (existing), `Agent` (Task 1).
- Produces: `AgentRouter::route(Message $message): void`; `AgentLimits::allows(Agent $agent, User $requester): bool`; `AgentNotes::post(Agent $agent, AgentRequest $request, string $key): void` (posts `__("agents.$key", locale: requester locale)` as the agent, in the request's thread or DM; client_id = UUIDv5 of `"$key:{$request->id}"` so it never posts twice).
- Rules in `route`: skip if author `isAgent()`; for each agent: addressed = (channel `kind === dm` and agent is the other member) or (agent mentioned via `Mentions::mentioned($body, [$agentUserId => $name])` and the channel is public, or the agent is a member); skip unless `mayBeUsedBy(author)` (silent); public channel and not a member → `addMember`. Agent `enabled = false` → `REFUSED` with error `off`, note `off` only if no `off` note in the same (agent, channel, thread root) since the start of today. Over limits → `REFUSED`/`limit` + note `limit`. Else `PENDING`. `thread_root_id` = `parent_id ?? (kind === dm ? null : message id)`.

- [ ] **Step 1: Write failing tests** (`AgentQueueTest`): `mention in a public channel queues and joins the agent`; `mention in a private channel the agent is not in queues nothing`; `every message in a one-to-one DM queues`; `group DM needs a mention`; `thread mention keeps the thread root`; `Claudette ignores everyone but her owner` (no row, no note); `agents never trigger agents`; `an edit adding a mention queues nothing`; `21st request of the day is refused with the limit note in the requester's language`; `200 in all refuses others but not the owner`; `a disabled agent posts the off note once per thread per day`; `the demo reset deletes agent replies with the visitor's thread` (parent cascade).
- [ ] **Step 2: Run** `make test` → FAIL.
- [ ] **Step 3: Implement** the migration, model, services, listener (register for `MessageCreated` next to `QueuePushNotifications`) and lang files. Copy: en `limit` "You have used today's questions to :agent. Try again tomorrow.", `off` ":agent is off for now.", `failed` "I could not answer. Try again later."; fr « Tu as utilisé tes questions du jour à :agent. Réessaie demain. », « :agent est coupé pour le moment. », « Je n'ai pas pu répondre. Réessaie plus tard. »; he: translate the same three.
- [ ] **Step 4: Run** `make test` / `make lint` → PASS.
- [ ] **Step 5: Commit** `feat(agents): queue requests from mentions and DMs, daily limits`.

### Task 5: Agent API (claim, reply, fail) and the typing event

**Files:**
- Create: `backend/app/Http/Middleware/EnsureAgent.php` (403 unless `user()->isAgent()` and `tokenCan('agent')`)
- Create: `backend/app/Http/Controllers/AgentRequestController.php`
- Create: `backend/app/Services/Agents/AgentContext.php`
- Create: `backend/app/Events/AgentTyping.php` (broadcast on `private-channel.{channel_id}` as `agent.typing`, payload `{user_id, parent_id, typing}`)
- Modify: `backend/routes/api.php` (group `v1/agent`, `auth:sanctum`, `agent` middleware, `throttle:agent` 120/min)
- Test: `backend/tests/Feature/AgentApiTest.php`

**Interfaces:**
- Consumes: `AgentRequest`, `AgentNotes`, `MessagePoster` (Tasks 3–4).
- Produces (HTTP, used by Task 8):
  - `POST /api/v1/agent/requests/claim` → 204, or 200 `{id, kind: "dm"|"channel"|"thread", channel: {id, name, kind}, requester: {id, name}, memory_allowed: bool, context: [{author, is_agent, at, body, files: [name]}], message: {author, at, body, files}}`. Before selecting: claims older than 6 min go back to `pending` (attempts < 2) or `failed` + note `failed`. Select with `lockForUpdate()->skipLocked()`, oldest first; sets `claimed`, `attempts++`, `claimed_at`; dispatches `AgentTyping(typing: true)`.
  - `POST /api/v1/agent/requests/{id}/reply {body: string ≤ Message::MAX_BODY}` → 201 message JSON; posts via `MessagePoster` as the agent with `client_id` UUIDv5 of `"reply:{id}"`, in `thread_root_id`; marks `done`; `AgentTyping(false)`. 404 if not this agent's request; 409 `{error:"not_claimed"}` if status ≠ claimed; 409 `{error:"gone"}` if the channel/message is gone or posting is denied (marks `failed`, posts nothing).
  - `POST /api/v1/agent/requests/{id}/fail {code: "timeout"|"usage_limit"|"bad_output"|"error"}` → 204; marks `failed` with the code, note `failed`, `AgentTyping(false)`.
- `AgentContext::for(AgentRequest $r): array` — thread root + replies when `thread_root_id`, else the last `context_messages` top-level messages of the channel before and including the message; oldest first; deleted messages skipped; bodies cut at 2 000 characters with "…".

- [ ] **Step 1: Write failing tests** (`AgentApiTest`): `a session user cannot call the agent API`; `a token without the agent ability gets 403`; `claim returns the oldest pending request with its context` (assert JSON shape, `memory_allowed` false in a channel, true in Claudette's DM with the owner, false in a group DM with the owner); `claim returns 204 when empty`; `concurrent claims get distinct requests` (two pending, two claims, distinct ids); `a stale claim returns to pending, then fails with a note after 2 attempts` (travel 7 min); `reply posts in the thread as the agent and marks done`; `replying twice posts once`; `reply after the channel was deleted answers 409 gone`; `fail posts the failure note`; `claim broadcasts agent.typing` (event faked).
- [ ] **Step 2: Run** `make test` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `make test` / `make lint` → PASS.
- [ ] **Step 5: Commit** `feat(agents): agent API to claim, reply and fail, typing event`.

### Task 6: Admin switches and counts

**Files:**
- Modify: `backend/app/Http/Controllers/AdminController.php` (`agents()`, `agentEnabled()`), `backend/routes/api.php` (`GET /admin/agents`, `POST /admin/agents/{slug}/enabled` in the `admin-writes` group), `backend/app/Services/AuditLogger.php` (action `AGENT_TOGGLED`; request audit `AGENT_REQUEST` written by Task 4/5 code paths with agent, requester, channel, outcome — add here and call from `AgentRouter` and the controller)
- Modify: `frontend/src/components/Admin.tsx`, `frontend/src/api/` admin client, `frontend/src/i18n/{en,fr,he}.json`
- Test: `backend/tests/Feature/AgentAdminTest.php`, `frontend/src/components/Admin.test.tsx`

**Interfaces:**
- Produces: `GET /api/v1/admin/agents` → `[{slug, name, enabled, today: {pending, done, failed, refused}}]`; `POST /api/v1/admin/agents/{slug}/enabled {enabled: bool}` → 200 same item; audited.

- [ ] **Step 1: Write failing tests**: backend `admin lists agents with today's counts`, `toggle is audited and idempotent`, `non-admin gets 403`, `each request outcome writes one audit row without message text`; frontend `Admin shows an Agents section with a switch per agent and calls the toggle`.
- [ ] **Step 2: Run** `make test` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `make test` / `make lint` → PASS.
- [ ] **Step 5: Commit** `feat(agents): admin on/off switch and daily counts`.

### Task 7: Frontend: AI badge, pickers, agent typing

**Files:**
- Modify: `frontend/src/api/types.ts` (`UserSummary.is_agent?: boolean`; `AgentTypingEvent {user_id, parent_id, typing}`), `frontend/src/store/people.ts` (keep `is_agent`)
- Create: `frontend/src/components/ui/AgentBadge.tsx` (small "AI" pill, `aria-label` from i18n `agent.badge`)
- Modify: `MessageItem.tsx`, `ChannelDetails.tsx` (member list), `PeoplePicker.tsx` / `NewMessageDialog.tsx`, `ui/MentionMenu.tsx`, `Sidebar.tsx` (DM names) — badge after the name when `is_agent`
- Modify: `frontend/src/store/typing.ts` + the channel subscription (`realtime/`) to treat `agent.typing` like a whisper from `user_id` (true starts, false stops; expires like a whisper)
- Modify: `frontend/src/i18n/{en,fr,he}.json` (`agent.badge`: "AI" / « IA » / "AI")
- Test: `MessageItem.test.tsx`, `NewMessageDialog.test.tsx`, `frontend/src/store/typing.test.ts` (create if absent)

**Interfaces:**
- Consumes: `is_agent` (Task 2), `agent.typing` (Task 5).

- [ ] **Step 1: Write failing tests**: `MessageItem shows the AI badge for an agent author`; `NewMessageDialog lists agents with the badge`; `agent.typing true shows the agent as typing in its thread and false clears it`.
- [ ] **Step 2: Run** `make test` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `make test` / `make lint` → PASS.
- [ ] **Step 5: Commit** `feat(frontend): AI badge and agent typing`.

### Task 8: The worker (`services/agent-worker`)

**Files:**
- Create: `services/agent-worker/pyproject.toml` (pytest + Ruff config as `services/scanner`), `requirements-dev.txt` (pytest, ruff pinned as scanner)
- Create: `services/agent-worker/worker/config.py`, `slax.py`, `claude.py`, `prompt.py`, `pause.py`, `main.py`
- Create: `services/agent-worker/tests/fake_claude.py` (executable stand-in driven by env: `FAKE_MODE=ok|timeout|usage_limit|empty|garbage`, records argv and env to a JSON file)
- Create: `services/agent-worker/tests/test_claude.py`, `test_prompt.py`, `test_main.py`
- Modify: `Makefile` (`test`/`lint`/`fmt` run pytest and Ruff for `services/agent-worker` too)

**Interfaces:**
- Consumes: the agent API (Task 5).
- Produces:
  - `config.load(path) -> Config` from a TOML file: `profile` (`general`|`claudette`), `environments: [{name, base_url, token_file}]`, `claude_bin`, `oauth_token_file`, `pause_file`, `home` (agent's base dir). Tokens are read from files, never from the config itself.
  - `slax.Client(base_url, token)`: `claim() -> dict | None`, `reply(id, body) -> None`, `fail(id, code) -> None` (urllib; 10 s timeout; `Authorization: Bearer`).
  - `prompt.build(request: dict, profile: str) -> tuple[str, str]` → (system prompt, user prompt). System prompt per spec (General: name, Slax team chat, answer in the asker's language, short ≈150 words unless asked, no memory, no access beyond the conversation; Claudette: name, owner's assistant, and — only when `memory_allowed` — the memory layout under `$CLAUDE_CONFIG_DIR/projects/*/memory`, save notes only in `projects/-claudette/memory/` using the memory file format with frontmatter and an index line in its `MEMORY.md`). User prompt: the context as `[time] Author (AI): body` lines, then the message to answer.
  - `claude.run(profile: str, memory_allowed: bool, system: str, prompt: str, cfg: Config) -> str` raising `Timeout`, `UsageLimit`, `BadOutput`. argv: `[claude_bin, "-p", "--output-format", "json", "--model", MODEL, "--no-session-persistence", "--strict-mcp-config", "--setting-sources", "", "--system-prompt", system]` plus:
    - sterile (General, or Claudette without memory): `--tools ""`, `--max-turns 1`, env `CLAUDE_CONFIG_DIR=<home>/sterile-config`, cwd a fresh `tempfile.TemporaryDirectory()`.
    - Claudette with memory: `--tools Read Glob Grep Write Edit`, `--permission-mode dontAsk`, `--settings` JSON with `permissions.allow` = `Read(<mem>/**)`, `Glob(<mem>/**)`, `Grep(<mem>/**)`, `Write(<mem>/projects/-claudette/memory/**)`, `Edit(<mem>/projects/-claudette/memory/**)` and `permissions.deny` = `Bash`, `WebFetch`, `WebSearch`; `--max-turns 8`; env `CLAUDE_CONFIG_DIR=<mem>` where `<mem> = <home>/claude-home`; cwd `<mem>`.
    - env always: `CLAUDE_CODE_OAUTH_TOKEN` from `oauth_token_file`; `ANTHROPIC_API_KEY` removed from the child env.
    - Verify each flag against `claude --help` on `yechpux` (CLI 2.1.347 locally has them all); if `dontAsk` is not a valid mode there, use the closest non-interactive mode that denies everything not allowed.
    - Parse stdout JSON: `is_error` with a usage-limit message → `UsageLimit`; missing/blank `result` or invalid JSON → `BadOutput`.
  - `pause.active(path) -> bool`, `pause.start(path, minutes=15)` (timestamp file shared by both workers).
  - `main.run_once(cfg, clients) -> bool` (handled something?) and `main.loop(cfg)` (round-robin over environments; sleep 2.5 s when idle; skip while paused).
- MODEL / timeouts: `general` → `haiku`, 90 s; `claudette` → `opus`, 300 s.

- [ ] **Step 1: Write failing tests**:
  - `test_claude.py`: `general passes no tools and an empty config dir` (fake records argv: `--tools ""`, `--model haiku`, `CLAUDE_CONFIG_DIR` ends with `sterile-config`, no `ANTHROPIC_API_KEY`); `claudette without memory is sterile`; `claudette with memory may write only her folder` (settings JSON allow/deny exact); `timeout raises Timeout`; `usage limit raises UsageLimit`; `empty result fails the request` (raises `BadOutput`); `garbage output raises BadOutput`.
  - `test_prompt.py`: `context lines mark agents with (AI)`; `memory section only when memory_allowed`.
  - `test_main.py` (fake `slax.Client`): `success replies with the result`; `Timeout → fail("timeout")`; `UsageLimit → fail("usage_limit") and pause starts`; `paused worker does not claim`; `204 sleeps and claims the next environment`.
- [ ] **Step 2: Run** `make test` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `make test` / `make lint` → PASS.
- [ ] **Step 5: Commit** `feat(agent-worker): Claude Code worker for the Slax agents`.

### Task 9: Deployment, docs, e2e

**Files:**
- Create: `deploy/agents/slax-agent@.service` (systemd user template: `ExecStart=%h/slax-agent-worker/.venv/bin/python -m worker.main --config %h/.slax-agents/%i/worker.toml`, `Restart=on-failure`, `RestartSec=10`), `deploy/agents/worker.example.toml`, `deploy/agents/stignore` (keeps `CLAUDE.md` and `projects/*/memory/**`, ignores everything else and `projects/-home-yechpa--config-Claude-scratch-*`)
- Modify: the Helm values for dev and prod to pass `SLAX_CLAUDETTE_OWNER_EMAIL` (from the existing secret mechanism, not plain values, if the e-mail is treated as private there)
- Modify: `docs/runbook.md` (new section "Claude agents": on each environment `slax:agents:install` + `slax:agents:token general|claudette` run by the owner, tokens saved with `read -rs` into `~/.slax-agents/<slug>/<env>.token` on `yechpux`; on `yechpux`: install Claude Code for the user, `claude setup-token` into `~/.slax-agents/oauth.token` (mode 600), Syncthing on laptop and `yechpux` with `deploy/agents/stignore` between `~/.claude` and `~/.slax-agents/claudette/claude-home`, `systemctl --user enable --now slax-agent@general slax-agent@claudette`, `loginctl enable-linger`; kill switch = Admin › Agents or `systemctl --user stop`)
- Modify: `docs/family-guide.md` (General Claude: what it is, 20 questions a day, what it reads goes to Anthropic), `docs/architecture.md` (one paragraph + the queue flow)
- Create: `e2e/tests/agents.spec.ts` (fake agent: token from `docker compose exec app php artisan slax:agents:token general`; a user mentions `@General` → typing shows → the fake claims and replies → the reply appears in the thread with the AI badge)
- Modify: `e2e/support/global-setup.ts` (run `slax:agents:install` with a test owner e-mail)

- [ ] **Step 1: Write the e2e spec**; run `make e2e` → FAIL until setup runs install.
- [ ] **Step 2: Add the setup, units, docs and values.**
- [ ] **Step 3: Run** `make e2e`, `make test`, `make lint` → PASS.
- [ ] **Step 4: Commit** `feat(agents): deployment units, runbook, family guide, e2e`.
- [ ] **Step 5 (manual, with the owner, on dev after merge):** owner runs the install/token commands and the `yechpux` setup; check: `@General` in a channel answers in the thread; a DM to Claudette from the owner saves a memory that appears on the laptop under `~/.claude/projects/-claudette/memory/`; another account mentioning Claudette gets nothing; Admin switch off → off note.

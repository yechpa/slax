# Claude agents in Slax: General Claude and Claudette

## Why
The owner wants Claude as a member of Slax: someone you can talk to directly, or bring into a
conversation to help and give an opinion, without leaving Slax to paste the discussion into
claude.ai.

Two agents:
- **General Claude**: for everyone in the workspace. Sterile (no memory, no tools) and frugal
  with tokens.
- **Claudette**: for the owner only. Linked to the owner's Claude memory, which she can read and
  write. Not frugal.

Both run on the owner's **Claude subscription** through **Claude Code on the owner's home
server `yechpux`**, as the owner's other tools do (dashboard-perso). There is **no Anthropic API
key** anywhere.

## Goals
- `@GeneralClaude` / `@Claudette` in a channel or thread, or a DM with either, gets an answer
  posted as that agent, in real time, like a human reply.
- Anyone can talk to General Claude. Only the owner can talk to Claudette.
- Claudette sees the owner's Claude memory in a DM with the owner and can add to it; what she
  writes reaches the owner's laptop.
- Works for dev (dev.slax.yechpa.com) and prod (slax.yechpa.com) from the same server.

## Non-goals
- Agents acting in Slax beyond posting a reply: no tasks, files, reactions, channel management.
- Agents reading channels on their own, or answering without being addressed.
- Images, files or voice notes sent to the agents (text only; a file in the message is
  mentioned to the agent by name, not read).
- Streaming a reply word by word.
- Claude.ai memory (it has no API).

## Anti-goals (a failure even if it works)
- An API key, or any Anthropic billing other than the subscription.
- Claudette leaking the owner's memory into a channel others can read.
- Prod reaching into the home network (no inbound connection to `yechpux`).
- General Claude eating the owner's usage limits: one chatty user must not drain the
  subscription.
- Losing a request silently: whoever asked always gets an answer or a short failure note.

## Constraints and known risks
- **Subscription terms.** The subscription is personal. Serving family or team members through
  General Claude is sharing the owner's account. Anthropic's terms normally point such use to the
  API. Raised with the owner on 2026-12-23; the owner chose to go ahead. A kill switch (below)
  stops it at once.
- Every General Claude answer comes out of the owner's own usage limits. Hence Haiku, short
  answers, a small context and daily caps.
- Messages an agent reads (the thread or recent channel messages) are sent to Anthropic. The
  family guide says so.
- The owner's memory lives on the laptop (`yechpatitude`), which is not always on; `yechpux` is.
- `yechpux` also runs slax-dev (k3s) and dashboard-perso. The prod node is on AWS and reaches
  `yechpux` only if `yechpux` connects out.
- Nightly demo reset (`slax:demo-reset`) erases non-`member` accounts' content: agent accounts
  and their messages must survive it. When the reset deletes a visitor's thread or
  conversation, the agent replies inside it go with it; every other agent message stays.
  *(Builder-check call.)*

## Approaches
**How the agents learn they are addressed.**
1. **(chosen) A request queue in Slax, polled by a worker on `yechpux`.** Slax records a pending
   request when a message addresses an agent; the worker asks every 2–3 s, claims it, runs
   Claude Code, posts the reply. Outbound HTTPS only; a request waits while `yechpux` is down;
   easy to test. Costs up to 3 s before work starts, small next to Claude's own time.
2. A worker connected to Slax's real-time channel (Reverb). Instant, but must handle
   disconnects, and a request sent during a disconnect is lost unless approach 1's queue is
   added anyway.
3. Slax calls a webhook on `yechpux`. Rejected: prod on AWS would have to reach into the home
   network.

**Where Claudette runs.** (chosen) On `yechpux`, always on, with the memory synced both ways
with the laptop. Rejected: on the laptop (no sync, but answers only when the laptop is awake).

## Design

### What users see
- Two new members, **General Claude** and **Claudette**, with an "AI" badge next to their name
  everywhere a name shows (messages, member lists, DM list, mention autocomplete). They cannot
  sign in.
- Mention handles follow the existing rules (`Mentions.php`: first name or whole name without
  spaces): `@General`, `@GeneralClaude`, `@Claudette`.
- **In a channel**: a message mentioning the agent gets the agent's reply **in that message's
  thread** (a top-level message becomes a thread). A mention inside a thread gets the reply in
  that thread. Follow-ups in a channel need the mention again.
- **In a DM** with the agent (one-to-one): every message gets a reply, top-level in the DM
  (conversation style, no threads).
- **In a group DM** (three people or more): the channel rule. Only a mention gets a reply, in
  the thread. An agent can be part of a group DM; Claudette only when the owner adds her.
  *(Builder-check call.)*
- While the agent works, the usual "… is typing" shows for it in that channel/thread.
- **Claudette and others**: if someone other than the owner mentions Claudette or DMs her,
  nothing happens: no reply, no queue entry. Starting a DM with Claudette is refused to anyone
  but the owner (she is hidden from the DM picker for them).
- Agents are added to a public channel when first mentioned there. In a private channel they
  must be added like any member; a mention in a private channel they are not in does nothing.
  The `@` menu of a public channel offers the agents the person may mention (`GET /agents`:
  General Claude for everyone, Claudette for her owner only), members there or not yet.
- **Limits reached** (General Claude): Slax itself replies with a short fixed message in the
  user's language ("You have used today's questions to General Claude; try again tomorrow"),
  at no Claude cost.
- **Failure** (timeout, usage limit of the subscription, Claude error after retries): the agent
  posts a short note ("I could not answer, try again later"). Never silence.
- **Admin page**: an "Agents" section with an on/off switch per agent (audited). Off: mentions
  and DMs are not queued, and Slax answers once per thread "General Claude is off for now".
  It also shows today's request count per agent.

### Slax backend
- **Agent accounts.** New `account_type = agent`. Two users created by an idempotent artisan
  command (`slax:agents:install`), never by sign-in. Kept by `slax:demo-reset` with their
  messages. Not counted as people in admin user lists, presence, push, or "join public
  channels" automation. Config:
  - General Claude: open to all members (and demo accounts on the public demo).
  - Claudette: `owner_user_id` = the account of `SLAX_CLAUDETTE_OWNER_EMAIL` (the owner).
- **Requests table** `agent_requests`: agent user, message, channel, thread root, requester,
  status (`pending`, `claimed`, `done`, `failed`, `refused`), attempts, claimed_at, error code,
  timestamps. Unique on (agent, message).
- **Queueing.** A listener on `MessageCreated` (after commit, swallowing errors like
  `QueuePushNotifications`) creates a request when the message is not by an agent and:
  it mentions the agent in a channel the agent can see, or it is in a DM with the agent;
  and the requester may use the agent (Claudette: owner only); and the agent is on; and limits
  allow. Over a limit, the request is stored as `refused` and the fixed message is posted.
- **Limits** (config, General Claude only): 20 requests per person per day, 200 per day in all
  (owner's requests count but are never refused). Day = Asia/Jerusalem.
- **Agent API** under `/api/v1/agent/`, Sanctum token with ability `agent`, only for
  `account_type = agent` users; one token per agent per environment, created by an artisan
  command that prints it once (the owner stores it, never in chat or the repo).
  - `POST /agent/requests/claim` → oldest pending request of this agent, claimed atomically
    (`FOR UPDATE SKIP LOCKED`), or 204. Returns: request id, kind (`dm`, `channel`,
    `thread`), channel name and type, requester name, and the context: the thread (root plus
    replies) or the last N top-level messages of the DM/channel, oldest first, each with author
    name, "is agent" flag, time, body, file names. N = 20 for General Claude, 50 for Claudette;
    bodies cut at 2 000 characters. Also `memory_allowed`: true only for Claudette in a
    one-to-one DM with the owner (never a group DM). Claiming starts the typing indicator (server-side broadcast).
  - `POST /agent/requests/{id}/reply {body}` → posts the message as the agent through the same
    path as a human message (broadcast, push, mentions), in the right thread; marks `done`.
    Body limit as for humans.
  - `POST /agent/requests/{id}/fail {code}` → marks `failed` and posts the short failure note.
  - A claim older than 6 minutes returns to `pending` (max 2 attempts, then `failed` + note).
- **Audit**: one audit row per request (agent, requester, channel, outcome), no message text.

### Worker on `yechpux` (`services/agent-worker/`, Python, like `services/scanner`)
- One process per agent (2 units), each polling both environments (dev and prod) in turn;
  systemd **user** services that restart on failure. Each has the agent profile (general or
  claudette) and, per environment, the Slax base URL and the agent token. One Claudette process
  means a single writer to her memory folder. *(Builder-check call.)*
  Not in k3s: it needs the host's Claude Code login and the synced memory folder.
- Loop: claim → build the prompt from the context → run `claude -p` → reply, or fail.
  Poll every 2.5 s when idle; one request at a time per agent (requests queue up in Slax).
- **Claude Code login**: subscription only. The owner runs `claude setup-token` once on
  `yechpux` and stores the token in a file only the worker user reads
  (`CLAUDE_CODE_OAUTH_TOKEN`). No API key. If Claude reports the usage limit, the request
  fails with code `usage_limit` and **both** agents pause 15 minutes (the limit is the
  subscription's, shared by both; the pause is a timestamp file both workers read). Nothing
  reserves part of the subscription for Claudette beyond General Claude's daily caps.
  *(Builder-check call.)*
- **General Claude profile (sterile, frugal)**:
  - Own empty `CLAUDE_CONFIG_DIR` (no CLAUDE.md, no memory, auto-memory off), empty temp
    working directory, no MCP servers, no user settings loaded.
  - No tools at all; one turn; model Haiku; timeout 90 s.
  - System prompt: you are General Claude, a member of the Slax team chat; answer in the
    asker's language; short (a few sentences, about 150 words at most unless asked for more);
    give your opinion when asked; you have no memory and no access to anything but this
    conversation.
- **Claudette profile**:
  - Model Opus; timeout 5 min.
  - **In a DM with the owner** (`memory_allowed`): the synced copy of the owner's memory and
    global `CLAUDE.md` lives in `<home>/claude-home`. Config dir and working directory are
    throwaway temp dirs, never that copy (Claude Code reads its working directory without a
    rule). Tools: read-only (Read, Glob, Grep) on `CLAUDE.md` and `projects/*/memory/**` only; Write/Edit **only** in her own memory folder (`projects/-claudette/memory/`),
    enforced by permission rules (allow that path, deny everything else, no Bash, no web).
    System prompt tells her the memory layout and to save what the owner asks her to remember
    or what clearly matters, following the same memory file format.
  - **Anywhere else**: same model, but a config dir with no memory and no tools (General
    Claude's sandboxing), so nothing private can leak into a shared channel.
- **Memory sync (Syncthing)** between the laptop's `~/.claude` and
  `yechpux:~/.slax-agents/claudette/claude-home/`, send-and-receive both sides, with an ignore
  file that keeps only `CLAUDE.md` and `projects/*/memory/**` (no transcripts, no settings, no
  credentials). Claudette writes only in her own folder, so the two sides never edit the same
  file. Scratch-workspace project folders are excluded.
  Her folder shows up on the laptop as `~/.claude/projects/-claudette/memory/`; whether the
  owner's own sessions should read it (for example a pointer in the global `CLAUDE.md`) is the
  owner's call, not done by this work.

### Frontend
- "AI" badge on agent accounts (from `account_type` in the user resources).
- DM picker: General Claude for everyone; Claudette only for the owner.
- Typing indicator for agents comes from the server event, shown like a person's.
- Admin "Agents" section: switches and today's counts.
- Strings in en/he/fr.

### Deployment
- Slax changes: dev first (auto-deploy on merge), prod at the next `v*` release.
- On each environment, the owner runs `slax:agents:install` and creates the two tokens.
- On `yechpux`: install Claude Code for the worker user, `claude setup-token`, Syncthing on
  both machines, the worker units. Docs: a runbook section, and a family-guide paragraph on what
  General Claude is, its daily limit, and that what it reads goes to Anthropic.

## Testing
- Backend: queueing rules (mention, DM, thread, private channel, Claudette owner-only, agent
  off, limits and the refusal message, no self-trigger loop between agents), atomic claim,
  stale-claim return, reply in the right thread, demo reset keeps agents, API ability checks.
- Worker: unit tests with a fake `claude` binary (success, timeout, usage limit, garbage
  output); a check that the General profile passes no tools and an empty config dir, and that
  Claudette gets memory only when `memory_allowed`.
- e2e: a fake agent worker answering through the real API: mention → typing → reply in thread.
- Manual on dev: real Claude Code on `yechpux`, a DM with Claudette that saves a memory, which
  then appears on the laptop.

## Left to the builder
- Exact table/column names, config keys, routes and the systemd unit layout.
- How the server-side typing broadcast fits the existing `Typing.tsx` whisper.
- Exact `claude` CLI flags for "no tools / no settings / permission rules" in the installed
  version (verify against `claude --help` on `yechpux`).
- Prompt wording, within the rules above.

/**
 * Shapes of the Slax API (Laravel resources under backend/app/Http/Resources).
 * Bare objects and arrays: the API does not wrap resources in {"data": …},
 * except paginated message lists ({data, has_more}).
 */
import type { Locale } from '../i18n/index.ts'
import type { Theme } from '../theme.ts'

/** GET /api/v1/me (UserResource). */
export interface Me {
  id: number
  name: string
  email: string
  avatar_url: string | null
  locale: Locale
  theme: Theme
  is_admin: boolean
  /** The single workspace (its presence channel is `presence-workspace.{id}`). */
  workspace_id: number | null
}

/** A person as embedded in messages and conversations: no e-mail address. */
export interface UserSummary {
  id: number
  name: string
  avatar_url: string | null
  /** A Claude agent member (General Claude, Claudette): shown with an "AI" badge. */
  is_agent?: boolean
}

export type ChannelKind = 'public' | 'private' | 'dm' | 'group_dm'

/** GET /api/v1/channels, /channels/{id} (ChannelResource). */
export interface Channel {
  id: number
  kind: ChannelKind
  /** Null for direct conversations, which are titled after their members. */
  name: string | null
  topic: string | null
  is_member: boolean
  member_count: number
  /** The caller's read pointer (top-level message id), null when never read or not a member. */
  last_read_message_id: number | null
  /** True count of new messages by others; the UI caps what it shows. */
  unread_count: number
  /** Only for dm and group_dm. */
  members?: UserSummary[]
  /** Locked by an administrator: members read, only administrators post (403 `channel_locked`). */
  locked?: boolean
}

/** {emoji, count, reacted_by_me, user_ids (first 50 reactors)}: broadcasts always say reacted_by_me=false. */
export interface Reaction {
  emoji: string
  count: number
  reacted_by_me: boolean
  user_ids: number[]
}

export interface FileInfo {
  id: number
  name: string
  mime: string
  size: number
  /** image, pdf, audio or other. */
  kind: string
  /** Same-origin; redirects to a short-lived URL of the object. */
  download_url: string
}

/** GET /channels/{id}/members: public profile and role, owners first. */
export interface ChannelMember extends UserSummary {
  role: 'owner' | 'member'
}

export type PresenceState = 'online' | 'away' | 'offline'

interface MessageBase {
  id: number
  channel_id: number
  parent_id: number | null
  created_at: string
  reply_count: number
  last_reply_at: string | null
}

export interface LiveMessage extends MessageBase {
  deleted: false
  client_id: string
  user: UserSummary
  body: string
  edited_at: string | null
  reactions: Reaction[]
  files: FileInfo[]
}

/** What remains of a deleted message: no author, body, reactions or files. */
export interface DeletedMessage extends MessageBase {
  deleted: true
}

/** MessageResource: a live message or a tombstone. */
export type Message = LiveMessage | DeletedMessage

/** GET /channels/{id}/messages and /messages/{id}/replies: one page, ascending ids. */
export interface MessagePage {
  data: Message[]
  has_more: boolean
}

export interface RepliesPage extends MessagePage {
  parent: Message
}

/** `agent.typing` on `private-channel.{id}`, sent by the server (not a whisper): the agent is working on a reply. */
export interface AgentTypingEvent {
  user_id: number
  parent_id: number | null
  typing: boolean
}

/** Typing whisper on `private-channel.{id}` (client event `client-typing`); `user_id` is tagged by Reverb. */
export interface TypingWhisper {
  typing: boolean
  /** The thread being replied to, or null for the channel itself. */
  parent_id: number | null
}

/** Realtime events on `private-channel.{id}`; every payload is a MessageResource. */
export type MessageEventName = 'message.created' | 'message.updated' | 'message.deleted' | 'reaction.changed'

/** GET /admin/status: each service `ok` or `degraded`, with its probe's time. */
export interface ServiceHealth {
  name: 'database' | 'redis' | 'reverb' | 'scanner' | 's3'
  status: 'ok' | 'degraded'
  latency_ms: number
}

export interface AdminStatus {
  environment: string
  checked_at: string
  services: ServiceHealth[]
}

/** GET /admin/audit: ids and display names, never an e-mail address or content. */
export interface AuditEntry {
  id: number
  action: string
  created_at: string
  ip: string | null
  actor: { id: number; name: string } | null
  target: { type: string; id: number | null; label: string | null } | null
}

export interface AuditPage {
  data: AuditEntry[]
  page: number
  per_page: number
  has_more: boolean
}

/** A person as administrators see them: POST /admin/users/{id}/ban, GET /admin/users/banned. */
export interface ModeratedUser extends UserSummary {
  banned: boolean
  banned_at: string | null
}

/** GET /admin/users: the accounts people sign in with (names, never addresses). */
export interface AdminAccount extends UserSummary {
  /** `member`: a family account, kept by the nightly demo reset; `demo`: a visitor's. */
  account_type: 'member' | 'demo'
  /** An administrator is a member whatever account_type says, and is not changed here. */
  administrator: boolean
  banned: boolean
  last_seen_at: string | null
}

/** GET /admin/channels: every public and private channel, members or not. */
export interface AdminChannel {
  id: number
  name: string
  kind: 'public' | 'private'
  locked: boolean
  member_count: number
}

/** GET /admin/agents, POST /admin/agents/{slug}/enabled: an agent with today's requests. */
export interface AdminAgent {
  slug: string
  name: string
  enabled: boolean
  today: { pending: number; done: number; failed: number; refused: number }
}

export type TaskVisibility = 'public' | 'private'

/** GET /tasks/inbox, /tasks/by-me, /task-lists/{id}/tasks, POST /tasks… (TaskResource). */
export interface Task {
  id: number
  title: string
  visibility: TaskVisibility
  completed: boolean
  /** ISO 8601, null while open. */
  completed_at: string | null
  /** A list of the assignee; null: unfiled (in the assignee's inbox). */
  list_id: number | null
  creator: UserSummary
  assignee: UserSummary
  created_at: string
}

/** GET /task-lists (TaskListResource): one of the caller's own lists. */
export interface TaskList {
  id: number
  name: string
  position: number
  /** The owner's uncompleted tasks in the list. */
  open_count: number
}

/** GET /users/{id}/tasks: what a colleague holds that the caller may see (empty lists are left out). */
export interface ColleagueTasks {
  user: UserSummary
  lists: { id: number; name: string; tasks: Task[] }[]
  unfiled: Task[]
}

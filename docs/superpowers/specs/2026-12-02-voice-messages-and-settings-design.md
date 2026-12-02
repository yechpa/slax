# Voice messages and a Settings page

## Why
Users want to send audio (record a voice note or attach an audio file) and to reach their
settings from an obvious "Settings" link instead of the `[+]` account menu.

## Goals
- Record a voice message from the composer; attach mp3/ogg/m4a/webm audio files.
- Play audio inline in the message.
- A `/settings` page, reached by a "Settings" link above the user's name and by clicking the name.

## Non-goals
- Waveforms, transcription, server-side transcoding, a dedicated "voice message" type.
- Changing message deletion (own and admin deletion already exist).

## Approaches
**Audio.** (a, chosen) A voice note is an ordinary file: same upload, scanner, quota and
10 MB limit. (b) A dedicated voice-message type with duration and server transcoding: needs
ffmpeg and a schema change, too heavy for the gain.

**Settings.** (a, chosen) A real route `/settings`, like `/admin` and `/tasks`: linkable,
works on a phone. (b) A modal dialog: less handy on mobile, not linkable.

## Design
### Audio
- Composer: a mic button beside attach. Click starts recording (MediaRecorder), click again
  stops; a timer and Cancel show while recording; auto-stop at 5 min. The result
  `voice-YYYYMMDD-HHMM.webm` (or `.m4a` where the browser records mp4) goes to the upload tray
  like any picked file; Enter sends.
- Accepted audio (scanner `ALLOWED_TYPES`, backend `File::EXTENSIONS`, frontend `lib/files.ts`):
  mp3, ogg/opus, m4a, webm. The exact libmagic MIME strings are checked against real samples.
- `File::kind()` gains `audio`, served `inline`; `Attachments` renders `<audio controls>`,
  falling back to a file chip on error.
- Web headers (`docker/web/entrypoint.sh`): `microphone=(self)` in Permissions-Policy and
  `media-src 'self'` + the files host in the CSP. Security-relevant: called out in the release.
- No mic support / permission refused: the button is hidden, or a toast explains.

### Settings
- Sidebar foot: a "Settings" link above the name; the name button navigates to `/settings`.
  The `[+]` panel goes away.
- Page: who is signed in, language, theme, install, notifications, Administration (admins),
  sign out — the existing components, moved.
- i18n in en/fr/he.

## Left to the builder
Layout details of the recording bar and the settings page; test updates for UserMenu/Admin.

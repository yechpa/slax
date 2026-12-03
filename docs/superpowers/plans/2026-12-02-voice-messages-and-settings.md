# Voice messages and Settings page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Send and play audio (recorded voice notes and audio files) in messages, and move account settings to a `/settings` page reached from a link above the user's name.

**Architecture:** Audio rides the existing file pipeline (scanner → `File` → `FileResource.kind`), adding the `audio` kind and an `<audio>` player; a `VoiceRecorder` in the composer produces a `File` fed to the existing `addFiles`. Settings becomes a route rendered by `Workspace` like `/admin`; the sidebar foot becomes a link + name button.

**Tech Stack:** Python/FastAPI + libmagic (scanner), Laravel/Pest (backend), Preact + signals + Vitest (frontend), nginx entrypoint shell (web).

**Spec:** `docs/superpowers/specs/2026-12-02-voice-messages-and-settings-design.md`

## Global Constraints

- Max file size stays 10 MB (`File::MAX_BYTES`); max recording 5 min (300 s).
- Accepted audio, detected MIME → extensions (canonical first), measured with the scanner's libmagic:
  `audio/mpeg` → `mp3`; `audio/ogg` → `ogg`, `opus`; `audio/x-m4a` → `m4a`; `video/mp4` → `m4a`, `mp4`; `video/webm` → `webm`.
- Same table in scanner `ALLOWED_TYPES`, backend `File::EXTENSIONS`, frontend `lib/files.ts` (`ALLOWED_EXTENSIONS` + `ALLOWED_TYPES`, which also lists the browser-reported `audio/mp4`, `audio/webm`, `audio/ogg`, `audio/mpeg`, `audio/x-m4a`, `video/mp4`, `video/webm`).
- Every new string in `en.json`, `fr.json`, `he.json`.
- Tests: `make test` (Pest, Vitest, pytest); headers: `make web-check`; lint: `make lint`.

## Review Focus

- Browser without `MediaRecorder` or `getUserMedia` (old Safari, insecure origin): mic button absent, nothing breaks.
- Microphone permission refused: toast `error.micDenied`, no stuck "recording" state, stream tracks stopped.
- Leaving the channel/thread while recording: recording discarded, tracks stopped (no lingering mic indicator).
- A `.mp3` name on non-audio content: scanner `extension_mismatch` (existing rule, new extension).
- `/settings` on a narrow screen: the drawer closes after the link is used, Back returns to the channel.

---

### Task 1: Scanner accepts audio

**Files:**
- Modify: `services/scanner/app/validation.py:20-28`
- Modify: `services/scanner/tests/samples.py` (add `mp3()`, `ogg_opus()`, `m4a()`, `mp4_audio()`, `webm()` — header-only builders as measured: ID3+MPEG frame; `OggS` page with `OpusHead`; `ftyp` brand `M4A `; `ftyp` brand `iso5`; EBML with DocType `webm`)
- Modify: `services/scanner/README.md` (type list), `services/scanner/tests/test_scan.py`

- [ ] **Step 1:** Add parametrized test `test_audio_accepted` over (sample, filename, expected_mime): `(mp3, "a.mp3", "audio/mpeg")`, `(ogg_opus, "a.ogg", "audio/ogg")`, `(ogg_opus, "a.opus", "audio/ogg")`, `(m4a, "a.m4a", "audio/x-m4a")`, `(mp4_audio, "voice.m4a", "video/mp4")`, `(webm, "voice.webm", "video/webm")` → `ok is True`, `detected_mime == expected`. And `test_audio_extension_mismatch`: `png()` named `a.mp3` → `reason == "extension_mismatch"`.
- [ ] **Step 2:** Run `make test` (pytest part) → the new tests FAIL with `type_not_allowed`.
- [ ] **Step 3:** Add the five MIME entries from Global Constraints to `ALLOWED_TYPES`.
- [ ] **Step 4:** Run pytest → PASS.
- [ ] **Step 5:** Commit `feat(scanner): accept mp3, ogg/opus, m4a, mp4 and webm audio`.

### Task 2: Backend audio kind

**Files:**
- Modify: `backend/app/Models/File.php` (`EXTENSIONS`, `kind()`, docblocks)
- Test: `backend/tests/Feature/FileTest.php`

**Interfaces:** Produces `FileResource.kind === 'audio'` for `audio/*`, `video/webm`, `video/mp4`; `contentDisposition()` `inline` for it.

- [ ] **Step 1:** Pest tests: a `File` factory with mime `video/webm` has `kind() === 'audio'` and `contentDisposition()` starting `inline;`; `audio/mpeg` likewise; an upload where the fake scanner reports `audio/ogg` for `note` (no extension) is stored as `note.ogg`.
- [ ] **Step 2:** Run `make test` → FAIL.
- [ ] **Step 3:** Add the five entries to `File::EXTENSIONS`; `kind()` returns `'audio'` for `str_starts_with($mime, 'audio/') || in_array($mime, ['video/webm', 'video/mp4'])`.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit `feat(files): audio kind, played inline`.

### Task 3: Web headers allow the mic and audio playback

**Files:**
- Modify: `docker/web/entrypoint.sh:82,90` (CSP `media-src 'self'${files};` after `img-src`; Permissions-Policy `microphone=(self)`)
- Modify: `docker/web/check.sh:64-67`, `deploy/aws/test/proxy-test.sh:112` if its regex breaks

- [ ] **Step 1:** In `check.sh` expect `media-src 'self' https://files.example.test;` and `microphone=\(self\)`.
- [ ] **Step 2:** `make web-check` → FAIL.
- [ ] **Step 3:** Edit `entrypoint.sh` (and its header comment).
- [ ] **Step 4:** `make web-check` (and `make proxy-test`) → PASS.
- [ ] **Step 5:** Commit `feat(web): microphone for this origin, audio from the files host`.

### Task 4: Frontend accepts and plays audio

**Files:**
- Modify: `frontend/src/lib/files.ts` (extensions/types per Global Constraints)
- Modify: `frontend/src/components/Attachments.tsx` (add `AudioPlayer`)
- Modify: `frontend/src/api/types.ts` (`FileInfo.kind: 'image' | 'pdf' | 'audio' | 'other'`), styles for `.attachment-audio`
- Test: `frontend/src/lib/files.test.ts` (create if absent), `frontend/src/components/MessageItem.test.tsx`

**Interfaces:** Produces `checkFile()` accepting `.mp3/.ogg/.opus/.m4a/.mp4/.webm`.

- [ ] **Step 1:** Tests: `checkFile({name:'v.webm',size:10,type:'audio/webm'})` → `null`; `'v.flac'` → `'type_not_allowed'`; a message with a file `kind:'audio'` renders `audio.attachment-audio[controls][preload="none"]` with `src=download_url` and the file name as `aria-label`; firing `error` on it renders a `FileChip` instead.
- [ ] **Step 2:** `make test` → FAIL.
- [ ] **Step 3:** Implement; `AudioPlayer({ file })` mirrors `ImagePreview` (state `broken`).
- [ ] **Step 4:** → PASS.
- [ ] **Step 5:** Commit `feat(frontend): audio attachments with an inline player`.

### Task 5: Voice recorder in the composer

**Files:**
- Create: `frontend/src/components/VoiceRecorder.tsx`, `frontend/src/lib/recorder.ts`
- Modify: `frontend/src/components/ui/Composer.tsx` (new optional prop `recorder?: ComponentChildren` rendered in the bar next to attach), `frontend/src/components/ChatComposer.tsx` (passes `<VoiceRecorder onRecorded={(f) => addFiles(chat, channel.id, parentId, [f])} />`), i18n, CSS
- Test: `frontend/src/components/VoiceRecorder.test.tsx`

**Interfaces:**
- `recorder.ts`: `canRecord(): boolean` (`MediaRecorder` and `navigator.mediaDevices?.getUserMedia` exist); `pickMime(): string` (first of `audio/webm;codecs=opus`, `audio/ogg;codecs=opus`, `audio/mp4` passing `MediaRecorder.isTypeSupported`, else `''`); `extensionFor(mime: string): 'webm' | 'ogg' | 'm4a'`; `voiceFileName(date: Date, ext: string): string` → `voice-YYYYMMDD-HHMM.<ext>` (local time).
- `VoiceRecorder({ onRecorded: (file: File) => void })`. States idle → recording → idle. Constant `MAX_RECORDING_MS = 300_000`.
- i18n keys: `composer.record` ("Record a voice message"), `composer.stopRecording` ("Stop and attach"), `composer.cancelRecording` ("Cancel"), `composer.recording` ("Recording {time}"), `error.micDenied` ("Microphone access was refused."), `error.micFailed` ("Recording failed.").

- [ ] **Step 1:** Tests with a fake `MediaRecorder` and `getUserMedia` on `globalThis`: (a) `canRecord()` false → no button; (b) click record → `getUserMedia({audio:true})` called, button label becomes stop, timer text shown; click stop → `onRecorded` called once with a `File` named `voice-20261202-1830.webm` (fake timers at 2026-12-02 18:30 local), type `audio/webm`, and every track `stop()`ed; (c) cancel → `onRecorded` not called, tracks stopped; (d) `getUserMedia` rejects `NotAllowedError` → toast `error.micDenied`, back to idle; (e) after 300 s of fake time → stops and calls `onRecorded`; (f) unmount while recording → tracks stopped, no `onRecorded`. Unit tests for `voiceFileName` and `extensionFor('audio/mp4') === 'm4a'`.
- [ ] **Step 2:** `make test` → FAIL.
- [ ] **Step 3:** Implement. Pass `pickMime()` (if non-empty) to `MediaRecorder`; build the `File` from collected chunks with the recorder's actual `mimeType` (stripped of `;codecs=…`).
- [ ] **Step 4:** → PASS; `make lint` clean.
- [ ] **Step 5:** Commit `feat(frontend): record a voice message from the composer`.

### Task 6: Settings page

**Files:**
- Create: `frontend/src/components/Settings.tsx`
- Modify: `frontend/src/router.ts` (route `{ name: 'settings' }`, `SETTINGS_PATH = '/settings'`, docblock), `frontend/src/components/Workspace.tsx` (render `Settings` like `Admin`, include `'settings'` in the "don't redirect home" check), `frontend/src/components/UserMenu.tsx` (becomes the sidebar foot: link + name), i18n, CSS
- Test: `frontend/src/router.test.ts` (or existing), `frontend/src/components/Settings.test.tsx`, update `Admin.test.tsx` (`openUserMenu` → navigate to `/settings`) and any `Sidebar.test.tsx` use of `.user-menu__toggle`

**Interfaces:**
- `Settings({ navOpen, onToggleNav, toggleRef })` — same props as `Admin`. Content, in order: signed-in-as (name + email), `LocaleSwitcher` (save + `refreshPush`), `ThemeSwitcher` (save), `InstallPrompt`, `PushSettings`, admin link (admins only, class `settings__admin`), sign-out button — logic moved verbatim from `UserMenu`.
- `UserMenu` (keep the file name): renders `<a class="user-menu__settings" href="/settings">{t('settings.link')}</a>` above `<a class="user-menu__toggle" href="/settings">` (avatar + name); both close `navOpen`; the link has `aria-current="page"` on `/settings`.
- i18n: `settings.link` ("Settings" / "Configuration" / "הגדרות"), `settings.title` (same).

- [ ] **Step 1:** Tests: `parseRoute('/settings')` and `'/settings/'` → `{name:'settings'}`; mounted at `/c/7`, clicking `.user-menu__settings` shows the Settings page (heading `settings.title`) and URL `/settings`; clicking the name does the same; a non-admin sees no `.settings__admin`, an admin sees it; sign-out button calls logout. Update Admin tests to find the admin link on `/settings`.
- [ ] **Step 2:** `make test` → FAIL.
- [ ] **Step 3:** Implement; remove the disclosure panel and its listeners from `UserMenu`.
- [ ] **Step 4:** `make test` and `make lint` → PASS.
- [ ] **Step 5:** Commit `feat(frontend): settings page, linked above the name`.

### Task 7: Check in the running app

- [ ] Run the stack (`make up`), at `http://localhost:8080`: record a 3 s voice note, send, play it; attach an mp3; open Settings from the link and from the name, in fr and he, desktop and mobile width. Console free of CSP/Permissions-Policy errors.

/**
 * The composer's microphone: a click records (asking for the microphone the first time), a
 * second click stops and hands the recording over as a file, to be uploaded like any other;
 * Cancel throws it away. It stops by itself after MAX_RECORDING_MS. Leaving the place while
 * recording throws it away too. Every way out releases the microphone. Absent where the
 * browser cannot record.
 */
import { useEffect, useRef, useState } from 'preact/hooks'
import { t } from '../i18n/index.ts'
import { MAX_RECORDING_MS, canRecord, extensionFor, pickMime, voiceFileName } from '../lib/recorder.ts'
import { withWebmDuration } from '../lib/webmDuration.ts'
import { showToast } from '../store/ui.ts'
import { Button } from './ui/Button.tsx'

type Props = { onRecorded: (file: File) => void }

type Session = { recorder: MediaRecorder; stream: MediaStream; chunks: Blob[]; keep: boolean; startedAt: number }

const clock = (ms: number) => {
  const seconds = Math.floor(ms / 1000)
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`
}

export function VoiceRecorder({ onRecorded }: Props) {
  const [recording, setRecording] = useState(false)
  const [starting, setStarting] = useState(false)
  const [elapsed, setElapsed] = useState(0)
  const session = useRef<Session | null>(null)
  // False once unmounted: a microphone granted after leaving is released at once.
  const alive = useRef(true)
  const delivered = useRef(onRecorded)
  delivered.current = onRecorded

  const finish = (keep: boolean) => {
    const current = session.current
    if (!current) return
    current.keep = keep
    if (current.recorder.state !== 'inactive') current.recorder.stop()
    else release(current)
  }

  const release = (current: Session) => {
    for (const track of current.stream.getTracks()) track.stop()
    if (session.current === current) session.current = null
  }

  // Timer and the 5 minute limit while recording.
  useEffect(() => {
    if (!recording) return
    const tick = setInterval(() => setElapsed(Date.now() - (session.current?.startedAt ?? Date.now())), 1000)
    const limit = setTimeout(() => finish(true), MAX_RECORDING_MS)
    return () => {
      clearInterval(tick)
      clearTimeout(limit)
    }
  }, [recording])

  // Leaving: discard, free the microphone (and any granted later: see start).
  useEffect(() => {
    alive.current = true
    return () => {
      alive.current = false
      finish(false)
    }
  }, [])

  if (!canRecord()) return null

  const start = async () => {
    if (starting || session.current) return
    setStarting(true)
    let stream: MediaStream
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: true })
    } catch (error) {
      setStarting(false)
      const denied = error instanceof Error && (error.name === 'NotAllowedError' || error.name === 'SecurityError')
      showToast({ tone: 'error', text: t(denied ? 'error.micDenied' : 'error.micFailed'), key: 'mic' })
      return
    }
    if (!alive.current) {
      // Left while the browser was asking: no recording, and the microphone goes off.
      for (const track of stream.getTracks()) track.stop()
      return
    }
    try {
      const mime = pickMime()
      const recorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined)
      const current: Session = { recorder, stream, chunks: [], keep: false, startedAt: Date.now() }
      recorder.ondataavailable = (event) => {
        if (event.data.size > 0) current.chunks.push(event.data)
      }
      recorder.onstop = async () => {
        const length = Date.now() - current.startedAt
        release(current)
        setRecording(false)
        if (!current.keep || current.chunks.length === 0) return
        const type = (recorder.mimeType || mime || 'audio/webm').split(';')[0]!
        const recorded = new Blob(current.chunks, { type })
        // WebM is recorded with no length: written in, so the player shows it and can seek.
        const sound = type === 'audio/webm' ? await withWebmDuration(recorded, length) : recorded
        delivered.current(new File([sound], voiceFileName(new Date(), extensionFor(type)), { type }))
      }
      session.current = current
      recorder.start()
      setElapsed(0)
      setRecording(true)
    } catch {
      // A recorder that would not start: forgotten, so the button can try again.
      session.current = null
      for (const track of stream.getTracks()) track.stop()
      showToast({ tone: 'error', text: t('error.micFailed'), key: 'mic' })
    } finally {
      setStarting(false)
    }
  }

  if (!recording) {
    return (
      <Button variant="quiet" size="sm" onClick={() => void start()} disabled={starting} aria-label={t('composer.record')} title={t('composer.record')}>
        <span class="voice-recorder__mic" aria-hidden="true">
          ●
        </span>
      </Button>
    )
  }
  return (
    <span class="voice-recorder">
      <span class="voice-recorder__status" role="status">
        <span class="voice-recorder__dot" aria-hidden="true" />
        {t('composer.recording', { time: clock(elapsed) })}
      </span>
      <Button variant="quiet" size="sm" onClick={() => finish(false)}>
        {t('composer.cancelRecording')}
      </Button>
      <Button variant="secondary" size="sm" onClick={() => finish(true)} aria-label={t('composer.stopRecording')} title={t('composer.stopRecording')}>
        ■
      </Button>
    </span>
  )
}

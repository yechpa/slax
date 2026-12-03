import { render } from 'preact'
import { act } from 'preact/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setLocale } from '../i18n/index.ts'
import { extensionFor, voiceFileName } from '../lib/recorder.ts'
import { toasts } from '../store/ui.ts'
import { VoiceRecorder } from './VoiceRecorder.tsx'

let host: HTMLElement
let track: { stop: ReturnType<typeof vi.fn> }
let getUserMedia: ReturnType<typeof vi.fn>

/** Enough of MediaRecorder: stop() hands over one chunk, then says it stopped. */
class FakeRecorder {
  static isTypeSupported = (type: string) => type === 'audio/webm;codecs=opus'
  static last: FakeRecorder | null = null
  state = 'inactive'
  mimeType: string
  ondataavailable: ((event: { data: Blob }) => void) | null = null
  onstop: (() => void) | null = null
  constructor(_stream: unknown, options?: { mimeType?: string }) {
    this.mimeType = options?.mimeType ?? 'audio/webm'
    FakeRecorder.last = this
  }
  start() {
    this.state = 'recording'
  }
  stop() {
    this.state = 'inactive'
    this.ondataavailable?.({ data: new Blob(['opus'], { type: this.mimeType }) })
    this.onstop?.()
  }
}

beforeEach(() => {
  setLocale('en')
  vi.useFakeTimers()
  vi.setSystemTime(new Date(2026, 11, 2, 18, 30))
  track = { stop: vi.fn() }
  getUserMedia = vi.fn(async () => ({ getTracks: () => [track] }))
  vi.stubGlobal('MediaRecorder', FakeRecorder)
  Object.defineProperty(navigator, 'mediaDevices', { value: { getUserMedia }, configurable: true })
  toasts.value = []
  host = document.createElement('div')
  document.body.append(host)
})

afterEach(() => {
  render(null, host)
  host.remove()
  vi.useRealTimers()
  vi.unstubAllGlobals()
  Object.defineProperty(navigator, 'mediaDevices', { value: undefined, configurable: true })
})

const button = (label: string) => [...host.querySelectorAll<HTMLButtonElement>('button')].find((b) => b.getAttribute('aria-label') === label || b.textContent === label)

async function click(label: string) {
  await act(async () => {
    button(label)!.click()
    await Promise.resolve()
  })
}

async function startRecording(onRecorded = vi.fn()) {
  await act(async () => {
    render(<VoiceRecorder onRecorded={onRecorded} />, host)
  })
  await click('Record a voice message')
  return onRecorded
}

describe('VoiceRecorder', () => {
  it('shows nothing where the browser cannot record', () => {
    vi.stubGlobal('MediaRecorder', undefined)
    render(<VoiceRecorder onRecorded={vi.fn()} />, host)
    expect(host.querySelector('button')).toBeNull()
  })

  it('records, shows the time, and hands over a named file when stopped', async () => {
    const onRecorded = await startRecording()
    expect(getUserMedia).toHaveBeenCalledWith({ audio: true })
    await act(async () => {
      vi.advanceTimersByTime(12_000)
    })
    // Parameters come wrapped in bidi isolates (FSI … PDI).
    expect(host.textContent!.replace(/[\u2066-\u2069]/g, '')).toContain('Recording 0:12')

    await click('Stop and attach')
    expect(onRecorded).toHaveBeenCalledTimes(1)
    const file = onRecorded.mock.calls[0][0] as File
    expect(file.name).toBe('voice-20261202-1830.webm')
    expect(file.type).toBe('audio/webm')
    expect(track.stop).toHaveBeenCalled()
    expect(button('Record a voice message')).toBeDefined()
  })

  it('cancel discards the recording and frees the microphone', async () => {
    const onRecorded = await startRecording()
    await click('Cancel')
    expect(onRecorded).not.toHaveBeenCalled()
    expect(track.stop).toHaveBeenCalled()
    expect(button('Record a voice message')).toBeDefined()
  })

  it('a refused microphone is said, and nothing stays recording', async () => {
    getUserMedia.mockRejectedValueOnce(Object.assign(new Error('denied'), { name: 'NotAllowedError' }))
    const onRecorded = await startRecording()
    expect(toasts.value.map((t) => t.text)).toContain('Microphone access was refused.')
    expect(onRecorded).not.toHaveBeenCalled()
    expect(button('Record a voice message')).toBeDefined()
  })

  it('stops by itself after 5 minutes', async () => {
    const onRecorded = await startRecording()
    await act(async () => {
      vi.advanceTimersByTime(300_000)
    })
    expect(onRecorded).toHaveBeenCalledTimes(1)
    expect(track.stop).toHaveBeenCalled()
  })

  it('a recorder that fails to start leaves the button usable for another try', async () => {
    const start = vi.spyOn(FakeRecorder.prototype, 'start').mockImplementationOnce(() => {
      throw new DOMException('busy', 'NotSupportedError')
    })
    await startRecording()
    expect(track.stop).toHaveBeenCalled()
    expect(toasts.value.at(-1)?.text).toBe('Recording failed.')
    await click('Record a voice message')
    expect(getUserMedia).toHaveBeenCalledTimes(2)
    expect(host.querySelector('.voice-recorder__status')).not.toBeNull()
    start.mockRestore()
  })

  it('leaving while recording discards it and frees the microphone', async () => {
    const onRecorded = await startRecording()
    await act(async () => {
      render(null, host)
    })
    expect(onRecorded).not.toHaveBeenCalled()
    expect(track.stop).toHaveBeenCalled()
  })
})

describe('VoiceRecorder, left while the microphone is being asked for', () => {
  it('frees the microphone once it comes, and never starts recording', async () => {
    let grant: (stream: unknown) => void = () => undefined
    getUserMedia.mockImplementationOnce(() => new Promise((resolve) => (grant = resolve)))
    FakeRecorder.last = null
    const onRecorded = vi.fn()
    await act(async () => {
      render(<VoiceRecorder onRecorded={onRecorded} />, host)
    })
    await click('Record a voice message')
    await act(async () => {
      render(null, host)
    })
    await act(async () => {
      grant({ getTracks: () => [track] })
      await Promise.resolve()
    })
    expect(track.stop).toHaveBeenCalled()
    expect(FakeRecorder.last).toBeNull()
    expect(onRecorded).not.toHaveBeenCalled()
  })
})

describe('recording names', () => {
  it('voice-YYYYMMDD-HHMM in local time', () => {
    expect(voiceFileName(new Date(2026, 0, 5, 9, 7), 'm4a')).toBe('voice-20260105-0907.m4a')
  })

  it('extension of the recorded type', () => {
    expect(extensionFor('audio/webm;codecs=opus')).toBe('webm')
    expect(extensionFor('audio/ogg')).toBe('ogg')
    expect(extensionFor('audio/mp4')).toBe('m4a')
  })
})

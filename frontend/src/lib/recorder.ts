/**
 * Voice messages: what this browser can record, and how the recording is named. Chrome and
 * Firefox record Opus in WebM, Safari AAC in MP4; the server accepts all of them as audio.
 */

/** Recordings stop by themselves after 5 minutes (a few MB of Opus, well under 10 MB). */
export const MAX_RECORDING_MS = 300_000

const PREFERRED = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4']

export function canRecord(): boolean {
  return typeof globalThis.MediaRecorder === 'function' && typeof navigator.mediaDevices?.getUserMedia === 'function'
}

/** The first type this browser records, or '' to let it choose. */
export function pickMime(): string {
  return PREFERRED.find((type) => MediaRecorder.isTypeSupported?.(type)) ?? ''
}

/** The file extension of a recorded type (parameters such as `;codecs=` ignored). */
export function extensionFor(mime: string): 'webm' | 'ogg' | 'm4a' {
  const type = mime.split(';')[0].trim()
  if (type.endsWith('/ogg')) return 'ogg'
  if (type.endsWith('/mp4')) return 'm4a'
  return 'webm'
}

const two = (n: number) => String(n).padStart(2, '0')

/** voice-YYYYMMDD-HHMM.<ext>, in local time. */
export function voiceFileName(date: Date, ext: string): string {
  const day = `${date.getFullYear()}${two(date.getMonth() + 1)}${two(date.getDate())}`
  return `voice-${day}-${two(date.getHours())}${two(date.getMinutes())}.${ext}`
}

import { render } from 'preact'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import type { FileInfo } from '../api/types.ts'
import { setLocale } from '../i18n/index.ts'
import { Attachments } from './Attachments.tsx'

let host: HTMLElement

beforeEach(() => {
  setLocale('en')
  host = document.createElement('div')
  document.body.append(host)
})

afterEach(() => {
  render(null, host)
  host.remove()
})

const voice: FileInfo = { id: 5, name: 'voice-20261202-1830.webm', mime: 'video/webm', size: 4096, kind: 'audio', download_url: '/api/v1/files/5/download' }

describe('audio attachments', () => {
  it('play inline, loaded only when asked to', () => {
    render(<Attachments files={[voice]} />, host)
    const audio = host.querySelector<HTMLAudioElement>('audio.attachment-audio')!
    expect(audio.hasAttribute('controls')).toBe(true)
    expect(audio.getAttribute('preload')).toBe('none')
    expect(audio.getAttribute('src')).toBe('/api/v1/files/5/download')
    expect(audio.getAttribute('aria-label')).toBe('voice-20261202-1830.webm')
  })

  it('fall back to a file chip when the browser cannot play them', async () => {
    render(<Attachments files={[voice]} />, host)
    host.querySelector('audio')!.dispatchEvent(new Event('error'))
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(host.querySelector('audio')).toBeNull()
    expect(host.querySelector('.file-chip')?.textContent).toContain('voice-20261202-1830.webm')
  })
})

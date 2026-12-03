import { describe, expect, it } from 'vitest'
import { ACCEPT, checkFile } from './files.ts'

const file = (name: string, type = '') => ({ name, size: 10, type })

describe('checkFile', () => {
  it('accepts audio files and browser recordings', () => {
    for (const name of ['a.mp3', 'a.ogg', 'a.opus', 'a.m4a', 'a.mp4', 'voice-20261202-1830.webm']) expect(checkFile(file(name))).toBeNull()
    expect(checkFile(file('v.webm', 'audio/webm'))).toBeNull()
    expect(checkFile(file('recording', 'audio/mp4'))).toBeNull()
  })

  it('still refuses other types', () => {
    expect(checkFile(file('a.flac'))).toBe('type_not_allowed')
    expect(checkFile(file('noext', 'audio/flac'))).toBe('type_not_allowed')
  })

  it('offers audio in the file picker', () => {
    expect(ACCEPT.split(',')).toEqual(expect.arrayContaining(['.mp3', '.ogg', '.opus', '.m4a', '.mp4', '.webm']))
  })
})

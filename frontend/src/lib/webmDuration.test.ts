import { describe, expect, it } from 'vitest'
import { withWebmDuration } from './webmDuration.ts'

/** An EBML element: id bytes, a size written on `sizeLength` bytes, then the payload. */
function element(id: number[], payload: number[], sizeLength = 1): number[] {
  const size: number[] = []
  let value = payload.length
  for (let i = sizeLength - 1; i >= 0; i--) {
    size[i] = value & 0xff
    value = Math.floor(value / 256)
  }
  size[0] |= 0x80 >> (sizeLength - 1)
  return [...id, ...size, ...payload]
}

const EBML_HEADER = element([0x1a, 0x45, 0xdf, 0xa3], [0x42, 0x82, 0x84, 0x77, 0x65, 0x62, 0x6d]) // DocType "webm"
const TIMECODE_SCALE = element([0x2a, 0xd7, 0xb1], [0x0f, 0x42, 0x40]) // 1 000 000 ns: milliseconds
const CLUSTER = element([0x1f, 0x43, 0xb6, 0x75], [0xe7, 0x81, 0x00, 0xa3, 0x81, 0x00])
/** A Segment of unknown size, as MediaRecorder writes it while streaming. */
const SEGMENT_START = [0x18, 0x53, 0x80, 0x67, 0x01, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff]

/** Chrome's shape: an Info with no Duration, its size on 8 bytes. */
const recording = (info: number[]) => new Blob([new Uint8Array([...EBML_HEADER, ...SEGMENT_START, ...element([0x15, 0x49, 0xa9, 0x66], info, 8), ...CLUSTER])], { type: 'audio/webm' })

/** The Duration found in the Info of `bytes`, in the file's time unit. */
function durationOf(bytes: Uint8Array): number | null {
  for (let i = 0; i < bytes.length - 2; i++) {
    if (bytes[i] === 0x44 && bytes[i + 1] === 0x89) {
      const size = bytes[i + 2] & 0x7f
      const view = new DataView(bytes.buffer, bytes.byteOffset + i + 3, size)
      return size === 8 ? view.getFloat64(0) : view.getFloat32(0)
    }
  }
  return null
}

describe('withWebmDuration', () => {
  it('writes the duration into a recording that has none, keeping the rest', async () => {
    const original = recording(TIMECODE_SCALE)
    const fixed = await withWebmDuration(original, 2345)
    const bytes = new Uint8Array(await fixed.arrayBuffer())
    expect(durationOf(bytes)).toBe(2345)
    expect(fixed.type).toBe('audio/webm')
    expect(fixed.size).toBe(original.size + 11)
    // The cluster (the sound itself) is untouched at the end.
    expect([...bytes.slice(-CLUSTER.length)]).toEqual(CLUSTER)
  })

  it('replaces a duration already there', async () => {
    const zero = element([0x44, 0x89], [0, 0, 0, 0, 0, 0, 0, 0])
    const fixed = await withWebmDuration(recording([...TIMECODE_SCALE, ...zero]), 900)
    expect(durationOf(new Uint8Array(await fixed.arrayBuffer()))).toBe(900)
  })

  it('leaves anything it cannot read as it is', async () => {
    const odd = new Blob([new Uint8Array([1, 2, 3, 4])], { type: 'audio/webm' })
    expect(await withWebmDuration(odd, 1000)).toBe(odd)
  })
})

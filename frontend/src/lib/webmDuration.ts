/**
 * Chrome and Firefox record WebM as a stream: the file says nothing of its length, so a player
 * shows no duration and cannot seek. Once the recording is over its length is known: it is
 * written into the Segment's Info (EBML element Duration, in TimecodeScale units, which
 * MediaRecorder sets to milliseconds). Only the head of the file is rewritten; anything not
 * shaped as expected is handed back untouched.
 */

const ID = { segment: 0x18538067, info: 0x1549a966, cluster: 0x1f43b675, duration: 0x4489, timecodeScale: 0x2ad7b1 }
/** Where Info is looked for: it comes before the first cluster, within the first bytes. */
const HEAD_BYTES = 64 * 1024

type Vint = { value: number; length: number; unknown: boolean }

/** A variable-length integer; `keepMarker` for element ids, which keep their length bit. */
function readVint(bytes: Uint8Array, at: number, keepMarker: boolean): Vint | null {
  const first = bytes[at]
  if (first === undefined || first === 0) return null
  const length = Math.clz32(first) - 23
  if (length > 8 || at + length > bytes.length) return null
  let value = keepMarker ? first : first & (0xff >> length)
  let allOnes = value === 0xff >> length
  for (let i = 1; i < length; i++) {
    value = value * 256 + bytes[at + i]!
    allOnes &&= bytes[at + i] === 0xff
  }
  return { value, length, unknown: !keepMarker && allOnes }
}

/** `value` as a size on exactly `length` bytes, or null when it does not fit. */
function writeSize(value: number, length: number): number[] | null {
  if (value >= 2 ** (7 * length) - 1) return null
  const out: number[] = []
  for (let i = length - 1; i >= 0; i--) {
    out[i] = value % 256
    value = Math.floor(value / 256)
  }
  out[0]! |= 0x80 >> (length - 1)
  return out
}

type Element = { id: number; start: number; dataStart: number; size: number; sizeLength: number; unknown: boolean }

function readElement(bytes: Uint8Array, at: number): Element | null {
  const id = readVint(bytes, at, true)
  if (!id) return null
  const size = readVint(bytes, at + id.length, false)
  if (!size) return null
  return { id: id.value, start: at, dataStart: at + id.length + size.length, size: size.value, sizeLength: size.length, unknown: size.unknown }
}

/** The recording with its duration (in milliseconds) written in, or the same blob if it cannot be. */
export async function withWebmDuration(blob: Blob, durationMs: number): Promise<Blob> {
  const head = new Uint8Array(await blob.slice(0, HEAD_BYTES).arrayBuffer())
  const patched = patchHead(head, durationMs)
  if (!patched) return blob
  return new Blob([patched, blob.slice(head.length)], { type: blob.type })
}

function patchHead(bytes: Uint8Array<ArrayBuffer>, durationMs: number): Uint8Array<ArrayBuffer> | null {
  const header = readElement(bytes, 0)
  if (!header || header.unknown) return null
  const segment = readElement(bytes, header.dataStart + header.size)
  if (!segment || segment.id !== ID.segment) return null

  // Segment children up to Info.
  let at = segment.dataStart
  let info: Element | null = null
  while (at < bytes.length) {
    const child = readElement(bytes, at)
    if (!child || child.unknown || child.id === ID.cluster) return null
    if (child.id === ID.info) {
      info = child
      break
    }
    at = child.dataStart + child.size
  }
  const infoEnd = info ? info.dataStart + info.size : 0
  if (!info || infoEnd > bytes.length) return null

  // A Duration already there is overwritten in place; the time unit must be milliseconds.
  let scale = 1_000_000
  let existing: Element | null = null
  for (let child = readElement(bytes, info.dataStart); child && child.start < infoEnd; child = readElement(bytes, child.dataStart + child.size)) {
    if (child.id === ID.duration) existing = child
    if (child.id === ID.timecodeScale) {
      scale = 0
      for (let i = 0; i < child.size; i++) scale = scale * 256 + bytes[child.dataStart + i]!
    }
    if (child.dataStart + child.size >= infoEnd) break
  }
  if (scale <= 0) return null
  const units = (durationMs * 1_000_000) / scale

  if (existing) {
    const out = bytes.slice()
    const view = new DataView(out.buffer, existing.dataStart, existing.size)
    if (existing.size === 8) view.setFloat64(0, units)
    else if (existing.size === 4) view.setFloat32(0, units)
    else return null
    return out
  }

  const duration = new Uint8Array(11)
  duration.set([0x44, 0x89, 0x88])
  new DataView(duration.buffer).setFloat64(3, units)
  const size = writeSize(info.size + duration.length, info.sizeLength)
  if (!size) return null
  const idLength = info.dataStart - info.sizeLength - info.start
  const out = new Uint8Array(bytes.length + duration.length)
  out.set(bytes.subarray(0, info.start + idLength))
  out.set(size, info.start + idLength)
  out.set(bytes.subarray(info.dataStart, infoEnd), info.dataStart)
  out.set(duration, infoEnd)
  out.set(bytes.subarray(infoEnd), infoEnd + duration.length)
  return out
}

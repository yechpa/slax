/**
 * Voice messages through the production front (nginx with its Content-Security-Policy and
 * Permissions-Policy, the scanner, MinIO): Chromium's fake microphone records, the recording
 * is uploaded and sent like any file, and the player loads it from the files host.
 */
import { expect, test } from '@playwright/test'
import { closeAll, signIn, ui, type Person } from '../support/app.ts'
import { t } from '../support/i18n.ts'

// A fake device answering getUserMedia, and no permission prompt.
test.use({ launchOptions: { args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] } })

let person: Person | undefined
test.afterEach(async () => {
  await closeAll(person)
  person = undefined
})

test('a voice message is recorded, sent, and plays from the files host', async ({ browser }) => {
  person = await signIn(browser, 'Vera')
  await person.context.grantPermissions(['microphone'])
  const { page } = person
  const view = ui(person)
  const violations: string[] = []
  page.on('console', (message) => {
    if (/Content Security Policy|Permissions Policy|permissions policy/i.test(message.text())) violations.push(message.text())
  })

  const footer = page.locator('.shell__footer')
  await footer.getByRole('button', { name: t('en', 'composer.record') }).click()
  await expect(footer.locator('.voice-recorder__status')).toBeVisible()
  await page.waitForTimeout(1500)
  await footer.getByRole('button', { name: t('en', 'composer.stopRecording') }).click()

  const chip = view.tray.locator('.file-chip--ready')
  await expect(chip).toContainText(/voice-\d{8}-\d{4}\.webm/)
  await view.composer.press('Enter')

  const audio = page.locator('.message-list article.message:not(.message--pending) audio.attachment-audio')
  await expect(audio).toHaveCount(1)
  // Loads (redirect to the presigned URL on the files host, allowed by media-src) and is a real recording.
  const duration = await audio.evaluate(
    (element: HTMLAudioElement) =>
      new Promise<number>((resolve, reject) => {
        element.addEventListener('loadedmetadata', () => resolve(element.duration), { once: true })
        element.addEventListener('error', () => reject(new Error(`audio error ${element.error?.code}`)), { once: true })
        element.preload = 'metadata'
        element.load()
      }),
  )
  // Finite: the length is written into the WebM at the end of the recording (lib/webmDuration.ts).
  expect(Number.isFinite(duration)).toBe(true)
  expect(duration).toBeGreaterThan(0)
  expect(violations).toEqual([])
})

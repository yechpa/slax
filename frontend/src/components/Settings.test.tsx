import { afterEach, describe, expect, it } from 'vitest'
import type { Me } from '../api/types.ts'
import { navOpen } from '../store/ui.ts'
import { ME, channel, live } from '../test/fixtures.ts'
import { mountApp, plain, settle, type Mounted } from '../test/mountApp.tsx'

let app: Mounted | null = null
afterEach(() => {
  app?.cleanup()
  app = null
})

const routes = (me: Me = ME) => ({
  'GET /api/v1/me': () => ({ body: me }),
  'GET /api/v1/channels': () => ({ body: [channel(7, { name: 'general' })] }),
  'GET /api/v1/channels/7/messages': () => ({ body: { data: [live(1, { body: 'hello' })], has_more: false } }),
})

const title = () => app!.host.querySelector('#channel-title')?.textContent

describe('settings', () => {
  it('one link, "Settings" above the name, opens the settings page', async () => {
    app = await mountApp(routes(), '/c/7')
    const foot = app.host.querySelector('.user-menu')!
    // A single tap target and a single stop for the keyboard, not two links side by side.
    const links = foot.querySelectorAll<HTMLAnchorElement>('a')
    expect(links).toHaveLength(1)
    const link = links[0]!
    const label = link.querySelector('.user-menu__settings')!
    const name = link.querySelector('.user-menu__name')!
    expect(plain(label.textContent)).toBe('Settings')
    expect(plain(name.textContent)).toBe(ME.name)
    // Above the name.
    expect(label.compareDocumentPosition(name) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()

    link.click()
    await settle()
    expect(location.pathname).toBe('/settings')
    expect(title()).toBe('Settings')
    expect(link.getAttribute('aria-current')).toBe('page')
    const page = app.host.querySelector('.settings')!
    expect(plain(page.textContent)).toContain(ME.email)
    expect(page.querySelector('[role="radiogroup"], .segmented')).not.toBeNull()
    expect(page.querySelector('.settings__signout')).not.toBeNull()
    expect(page.querySelector('.settings__admin')).toBeNull()
  })

  it('closes the channel drawer it sits in on a phone', async () => {
    app = await mountApp(routes(), '/c/7')
    navOpen.value = true
    app.host.querySelector<HTMLAnchorElement>('.user-menu a')!.click()
    await settle()
    expect(location.pathname).toBe('/settings')
    expect(navOpen.value).toBe(false)
  })

  it('an administrator finds the administration link there', async () => {
    app = await mountApp(routes({ ...ME, is_admin: true }), '/settings')
    expect(app.host.querySelector('.settings__admin')?.getAttribute('href')).toBe('/admin')
  })

  it('/settings is not sent back to a channel', async () => {
    app = await mountApp(routes(), '/settings')
    await settle()
    expect(location.pathname).toBe('/settings')
    expect(title()).toBe('Settings')
  })
})

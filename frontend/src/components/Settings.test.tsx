import { afterEach, describe, expect, it } from 'vitest'
import type { Me } from '../api/types.ts'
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
  it('a "Settings" link above the name opens the settings page', async () => {
    app = await mountApp(routes(), '/c/7')
    const foot = app.host.querySelector('.user-menu')!
    const link = foot.querySelector<HTMLAnchorElement>('.user-menu__settings')!
    const name = foot.querySelector<HTMLAnchorElement>('.user-menu__toggle')!
    expect(plain(link.textContent)).toBe('Settings')
    // Above the name.
    expect(link.compareDocumentPosition(name) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()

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

  it('clicking the name opens it too', async () => {
    app = await mountApp(routes(), '/c/7')
    app.host.querySelector<HTMLAnchorElement>('.user-menu__toggle')!.click()
    await settle()
    expect(location.pathname).toBe('/settings')
    expect(title()).toBe('Settings')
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

/**
 * Five themes: `console` (dark: phosphor green on near-black), `listing` (light: green-bar
 * printer paper), and three flags for fun: `tricolore` (France: blue, white, red), `tekhelet`
 * (Israel: blue and white) and `reggae` (dark: red, gold and green). The active one is the `data-theme`
 * attribute on <html>; tokens.css keys every colour off it.
 *
 * Until the user picks one, the theme follows `prefers-color-scheme` (and keeps
 * following it live). An explicit choice is persisted and wins from then on.
 *
 * The browser's own chrome (address bar, installed app's title bar) follows too: every
 * `<meta name="theme-color">` of index.html gets the active theme's background.
 */
import { readPref, writePref } from './lib/prefs.ts'

export type Theme = 'console' | 'listing' | 'tricolore' | 'tekhelet' | 'reggae'

export const THEMES: readonly Theme[] = ['console', 'listing', 'tricolore', 'tekhelet', 'reggae']
/** The dark ones (color-scheme: dark in tokens.css); the system default picks console or listing only. */
export const DARK_THEMES: readonly Theme[] = ['console', 'reggae']
/** Each theme's page background (--color-bg in tokens.css; console's and listing's also in index.html and the manifest). */
export const THEME_COLORS: Readonly<Record<Theme, string>> = {
  console: '#0b0f0d',
  listing: '#f6f9ef',
  tricolore: '#fbfcfe',
  tekhelet: '#fbfdff',
  reggae: '#0d0b08',
}
const STORAGE_KEY = 'slax.theme'
const LIGHT_QUERY = '(prefers-color-scheme: light)'

const listeners = new Set<(theme: Theme) => void>()
let current: Theme = 'console'
let stopFollowingSystem: (() => void) | null = null

export const isTheme = (value: unknown): value is Theme => THEMES.includes(value as Theme)
export const getTheme = (): Theme => current

/** The theme matching the OS preference: light → listing, anything else → console. */
export function preferredTheme(): Theme {
  return globalThis.matchMedia?.(LIGHT_QUERY).matches ? 'listing' : 'console'
}

/** Explicit user choice: applied, persisted, and system changes are no longer followed. */
export function setTheme(theme: Theme): void {
  stopFollowingSystem?.()
  stopFollowingSystem = null
  apply(theme)
  writePref(STORAGE_KEY, theme)
}

export function onThemeChange(listener: (theme: Theme) => void): () => void {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

/** Applies the stored choice, or the system preference (followed live until a choice is made). */
export function initTheme(): Theme {
  stopFollowingSystem?.()
  stopFollowingSystem = null
  const stored = readPref(STORAGE_KEY)
  if (isTheme(stored)) {
    apply(stored)
    return current
  }
  apply(preferredTheme())
  const media = globalThis.matchMedia?.(LIGHT_QUERY)
  if (media?.addEventListener) {
    const follow = () => apply(preferredTheme())
    media.addEventListener('change', follow)
    stopFollowingSystem = () => media.removeEventListener('change', follow)
  }
  return current
}

function apply(theme: Theme): void {
  if (!isTheme(theme)) return
  const changed = theme !== current
  current = theme
  const root = globalThis.document?.documentElement
  if (root) root.dataset.theme = theme
  // Both metas (one per colour scheme in index.html): the chosen theme wins over the system's.
  globalThis.document?.querySelectorAll<HTMLMetaElement>('meta[name="theme-color"]').forEach((meta) => {
    meta.content = THEME_COLORS[theme]
  })
  if (changed) listeners.forEach((listener) => listener(theme))
}

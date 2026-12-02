/**
 * The settings page (/settings), opened from the "Settings" link above the name at the foot
 * of the sidebar, or the name itself: who is signed in, language and theme (applied at once,
 * remembered on this device and saved to the account), installing the app (where the browser
 * can, see pwa/install.ts), notifications on this device (pwa/push.ts), administration
 * (administrators only), sign out (session.ts signOut: presence and every other request stop
 * first, then this device's notifications go, then the logout).
 */
import type { Ref } from 'preact'
import { useContext, useEffect, useState } from 'preact/hooks'
import { api } from '../api/endpoints.ts'
import { t } from '../i18n/index.ts'
import { useLocale } from '../i18n/useLocale.ts'
import { InstallPrompt } from '../pwa/InstallPrompt.tsx'
import { refreshPush } from '../pwa/push.ts'
import { PushSettings } from '../pwa/PushSettings.tsx'
import { ADMIN_PATH } from '../router.ts'
import { signOut } from '../session.ts'
import { me } from '../store/session.ts'
import { navOpen, showToast } from '../store/ui.ts'
import { ChatContext } from './chatContext.ts'
import { NavToggle } from './NavToggle.tsx'
import { Button } from './ui/Button.tsx'
import { LocaleSwitcher } from './ui/LocaleSwitcher.tsx'
import { ThemeSwitcher } from './ui/ThemeSwitcher.tsx'

/** Saved to the account in the background; the choice already applies locally. */
function save(changes: Parameters<typeof api.updateMe>[0]): void {
  api.updateMe(changes).catch(() => undefined)
}

type Props = {
  navOpen: boolean
  onToggleNav: () => void
  toggleRef: Ref<HTMLButtonElement>
}

export function Settings({ navOpen: open, onToggleNav, toggleRef }: Props) {
  useLocale()

  useEffect(() => {
    document.title = `${t('settings.title')} · slax`
  }, [])

  return (
    <>
      <header class="channel-header">
        <NavToggle open={open} onToggle={onToggleNav} buttonRef={toggleRef} />
        <div class="channel-header__title">
          <h2 class="channel-header__name" id="channel-title">
            {t('settings.title')}
          </h2>
        </div>
      </header>
      <div class="settings-page" id="messages" tabIndex={-1}>
        <SettingsPanel />
      </div>
      <div />
    </>
  )
}

/** The settings themselves (also rendered alone by tests). */
export function SettingsPanel() {
  useLocale()
  const user = me.value
  const [leaving, setLeaving] = useState(false)
  const chat = useContext(ChatContext)
  if (!user) return null

  const leave = async () => {
    setLeaving(true)
    // Presence first, then every request, then this device's notifications, then the logout.
    if (!(await signOut(chat?.presence))) {
      setLeaving(false)
      showToast({ tone: 'error', text: t('error.signOutFailed'), key: 'sign-out' })
    }
  }

  return (
    <section class="settings" aria-labelledby="channel-title">
      <p class="settings__who">
        {t('user.signedInAs', { name: user.name })}
        <bdi class="settings__email">{user.email}</bdi>
      </p>
      <LocaleSwitcher
        onChange={(locale) => {
          save({ locale })
          void refreshPush()
        }}
      />
      <ThemeSwitcher onChange={(theme) => save({ theme })} />
      <InstallPrompt />
      <PushSettings />
      {user.is_admin && (
        <a
          class="settings__admin"
          href={ADMIN_PATH}
          onClick={() => {
            navOpen.value = false
          }}
        >
          {t('admin.open')}
        </a>
      )}
      <Button variant="secondary" size="sm" class="settings__signout" onClick={() => void leave()} disabled={leaving}>
        {t('action.signOut')}
      </Button>
    </section>
  )
}

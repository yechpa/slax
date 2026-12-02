/**
 * The foot of the sidebar: a "Settings" link above who is signed in; both open the settings
 * page (Settings.tsx), and close the channel drawer they sit in on small screens.
 */
import { t } from '../i18n/index.ts'
import { useLocale } from '../i18n/useLocale.ts'
import { SETTINGS_PATH, route } from '../router.ts'
import { me } from '../store/session.ts'
import { navOpen } from '../store/ui.ts'
import { Avatar } from './ui/Avatar.tsx'
import { userHue } from './ui/hue.ts'

const closeDrawer = () => {
  navOpen.value = false
}

/** Prop-less: re-rendered on a change of language by useLocale only (see Workspace). */
export function UserMenu() {
  useLocale()
  const user = me.value
  if (!user) return null
  const here = route.value.name === 'settings'

  return (
    <div class="user-menu">
      <a class="user-menu__settings" href={SETTINGS_PATH} aria-current={here ? 'page' : undefined} onClick={closeDrawer}>
        {t('settings.link')}
      </a>
      <a class="user-menu__toggle" href={SETTINGS_PATH} onClick={closeDrawer}>
        <Avatar name={user.name} hue={userHue(String(user.id))} size="sm" />
        <bdi class="user-menu__name">{user.name}</bdi>
        <span class="sr-only">{t('user.menu')}</span>
      </a>
    </div>
  )
}

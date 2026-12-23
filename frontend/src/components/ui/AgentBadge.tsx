import { t } from '../../i18n/index.ts'

/** A small "AI" pill after the name of a Claude agent member. */
export function AgentBadge() {
  return (
    <span class="agent-badge" role="img" aria-label={t('agent.badge')}>
      <span aria-hidden="true">{t('agent.badge')}</span>
    </span>
  )
}

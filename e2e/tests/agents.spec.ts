/**
 * A Claude agent answering, with a fake worker in place of Claude Code: the test calls the real
 * agent API with General Claude's token (issued by `make e2e` through the app container, passed
 * as E2E_AGENT_TOKEN_GENERAL). A person mentions @General, the typing indicator shows once the
 * request is claimed, the fake replies with a fixed body, and the reply is in the thread with the
 * "AI" badge.
 */
import { expect, request, test } from '@playwright/test'
import { BASE_URL, api, closeAll, openChannel, reload, signIn, ui, uniq, type Person } from '../support/app.ts'
import { t } from '../support/i18n.ts'

const REPLY = 'Hello from the fake General Claude.'
let person: Person | undefined
test.afterEach(async () => {
  await closeAll(person)
  person = undefined
})

test('a mention of @General is answered in the thread by the agent, with typing and the AI badge', async ({ browser }) => {
  const token = process.env.E2E_AGENT_TOKEN_GENERAL
  if (!token) throw new Error('E2E_AGENT_TOKEN_GENERAL is not set: `make e2e` issues it with slax:agents:token general.')

  person = await signIn(browser, `Ari ${uniq('n')}`)
  // A name sorted after #general: new members land on the first channel by name (journey.spec.ts).
  const room = uniq('mention')
  const { id: roomId } = await api(person.page).createChannel(room)
  await reload(person)
  await openChannel(person, room)

  // The question: a message that mentions the agent, then its thread open on screen.
  const view = ui(person)
  const question = `@General what is two plus two? ${uniq('q')}`
  await view.composer.fill(question)
  await view.composer.press('Enter')
  const parent = view.sent(question)
  await expect(parent).toHaveCount(1)
  await parent.hover()
  await parent.getByRole('button', { name: t('en', 'action.reply'), exact: true }).click()
  await expect(view.thread).toBeVisible()

  // The fake agent: polls the real API until it gets the request (200), as the worker does.
  const agent = await request.newContext({ baseURL: BASE_URL, extraHTTPHeaders: { Authorization: `Bearer ${token}`, Accept: 'application/json' } })
  try {
    let claimed: { id: number; channel: { id: number } } | undefined
    await expect
      .poll(
        async () => {
          const response = await agent.post('/api/v1/agent/requests/claim')
          if (response.status() === 200) claimed = await response.json()
          return response.status()
        },
        { intervals: [500], timeout: 30_000 },
      )
      .toBe(200)
    expect(claimed?.channel.id).toBe(roomId)

    // Claiming starts the typing indicator, until the reply. (The agent joined the room after this
    // browser loaded its member list, so it may still be shown as "someone".)
    await expect(view.thread.locator('.typing')).toContainText(/is typing/)

    const reply = await agent.post(`/api/v1/agent/requests/${claimed?.id}/reply`, { data: { body: REPLY } })
    expect(reply.status()).toBeLessThan(300)
  } finally {
    await agent.dispose()
  }

  // The answer is in the thread, written by the agent, whose name carries the badge.
  const answer = view.reply(REPLY)
  await expect(answer).toHaveCount(1)
  await expect(answer).toContainText('General Claude')
  await expect(answer.getByRole('img', { name: t('en', 'agent.badge'), exact: true })).toBeVisible()
  // (The indicator's live region stays in the page: it is its text that goes.)
  await expect(view.thread.locator('.typing')).not.toContainText(/is typing/)
})

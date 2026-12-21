import { act, createElement } from 'react'
import { createRoot } from 'react-dom/client'
import { expect, it, vi } from 'vitest'
import { resetCsrfToken } from '../src/api/client'
import { ChangePassword } from '../src/features/profile/ChangePassword'

it('checks confirmation locally and shows the result of a CSRF-protected password change', async () => {
  resetCsrfToken()
  vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true)
  const fetcher = vi.fn<typeof fetch>()
    .mockResolvedValueOnce(new Response('csrf-fixture'))
    .mockResolvedValueOnce(Response.json({ error: {
      code: 'incorrect_password', message: 'Incorrect password.', fields: { current_password: 'Your current password is incorrect.' },
    } }, { status: 422 }))
    .mockResolvedValueOnce(Response.json({ data: { message: 'Your password was changed.' } }))
  vi.stubGlobal('fetch', fetcher)
  const element = document.createElement('div')
  document.body.append(element)
  const root = createRoot(element)
  try {
    await act(async () => root.render(createElement(ChangePassword)))
    const toggle = element.querySelector('button')!
    await act(async () => toggle.click())
    const [current, next, confirm] = element.querySelectorAll('input')
    const type = (input: HTMLInputElement, value: string) => {
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, value)
      input.dispatchEvent(new Event('input', { bubbles: true }))
    }
    const form = element.querySelector('form')!
    const submit = () => act(async () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })))
    await act(async () => {
      type(current, 'wrong password fixture')
      type(next, 'new password fixture')
      type(confirm, 'mismatched password')
    })
    await submit()
    expect(element.textContent).toContain('The new passwords do not match.')
    expect(fetcher).not.toHaveBeenCalled()

    await act(async () => type(confirm, 'new password fixture'))
    await submit()
    expect(element.textContent).toContain('Your current password is incorrect.')
    expect(current.value).toBe('')
    await act(async () => type(current, 'current password fixture'))
    await submit()
    expect(fetcher).toHaveBeenLastCalledWith('/api/v1/auth/password-change', expect.objectContaining({
      method: 'POST',
      headers: expect.objectContaining({ 'X-CSRF-Token': 'csrf-fixture' }),
      body: JSON.stringify({ current_password: 'current password fixture', new_password: 'new password fixture' }),
    }))
    expect(element.querySelector('[role="status"]')?.textContent).toBe('Your password was changed.')
    await act(async () => toggle.click())
    expect([...element.querySelectorAll('input')].map((input) => input.value)).toEqual(['', '', ''])
  } finally {
    await act(async () => root.unmount())
    element.remove()
    vi.unstubAllGlobals()
    resetCsrfToken()
  }
})

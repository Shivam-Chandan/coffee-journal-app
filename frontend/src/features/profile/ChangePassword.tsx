import { useId, useState, type FormEvent } from 'react'
import { ApiError } from '../../api/client'
import { FormError, TextField } from '../../components/Field'
import { Icon } from '../../components/Icon'
import { changePassword } from '../auth/useAuth'

export function ChangePassword() {
  const formId = useId()
  const [open, setOpen] = useState(false)
  const [message, setMessage] = useState('')
  const [pending, setPending] = useState(false)

  function onSuccess(result: string) {
    setMessage(result)
    setOpen(false)
  }

  return (
    <div className="cj-settings-row">
      <button
        type="button"
        className="cj-settings-action"
        aria-expanded={open}
        aria-controls={formId}
        disabled={pending}
        onClick={() => {
          setMessage('')
          setOpen(!open)
        }}
      >
        <Icon name="lock" />
        <span>Change password</span>
        <Icon name="chevron" className={`cj-settings-chevron${open ? ' is-open' : ''}`} />
      </button>
      <div id={formId} hidden={!open} className="cj-settings-row__panel">
        {open && <PasswordForm pending={pending} setPending={setPending} onSuccess={onSuccess} />}
      </div>
      <div role="status">{message && <p className="cj-form-success cj-profile-password__status">{message}</p>}</div>
    </div>
  )
}

function PasswordForm({ pending, setPending, onSuccess }: {
  pending: boolean
  setPending: (pending: boolean) => void
  onSuccess: (message: string) => void
}) {
  const [current, setCurrent] = useState('')
  const [next, setNext] = useState('')
  const [confirm, setConfirm] = useState('')
  const [fields, setFields] = useState<Record<string, string>>({})
  const [error, setError] = useState('')

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (pending) return
    setError('')
    const errors: Record<string, string> = {}
    if (!current) errors.current_password = 'Enter your current password.'
    if ([...next].length < 15) errors.new_password = 'Use at least 15 characters.'
    if (!confirm) errors.confirm = 'Confirm your new password.'
    else if (confirm !== next) errors.confirm = 'The new passwords do not match.'
    setFields(errors)
    if (Object.keys(errors).length) return

    setPending(true)
    try {
      onSuccess(await changePassword(current, next))
    } catch (cause) {
      if (cause instanceof ApiError && Object.keys(cause.fields).length) {
        setFields(cause.fields)
        if (cause.fields.current_password) setCurrent('')
      } else {
        setError(cause instanceof ApiError && cause.structured ? cause.message : 'Could not change your password. Please try again.')
      }
    } finally {
      setPending(false)
    }
  }

  return (
    <form className="cj-form cj-profile-password__form" aria-label="Change password" onSubmit={submit} noValidate>
      {error && <FormError>{error}</FormError>}
      <fieldset className="cj-form cj-profile-password__fields" disabled={pending}>
        <TextField label="Current password" type="password" autoComplete="current-password" required
          value={current} onChange={setCurrent} error={fields.current_password} />
        <TextField label="New password" type="password" autoComplete="new-password" required
          value={next} onChange={setNext} error={fields.new_password} hint="Use at least 15 characters." />
        <TextField label="Confirm new password" type="password" autoComplete="new-password" required
          value={confirm} onChange={setConfirm} error={fields.confirm} />
        <button type="submit" className="cj-button cj-button--primary">
          {pending ? 'Saving…' : 'Save new password'}
        </button>
      </fieldset>
    </form>
  )
}

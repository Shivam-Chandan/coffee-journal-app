import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { useState, type FormEvent } from 'react'
import { z } from 'zod'
import { ApiError, getJson, mutate } from '../../api/client'
import { FormError, TextField } from '../../components/Field'
import { State } from '../../components/State'
import { useSession } from '../auth/useAuth'

const usersPath = '/api/v1/admin/users'
const userSchema = z.object({
  id: z.number().int().positive(),
  name: z.string(),
  email: z.string(),
  active: z.boolean(),
})
const usersResponse = z.object({ data: z.object({
  items: z.array(userSchema),
  next_before: z.number().int().positive().nullable(),
}) })
const createdResponse = z.object({ data: z.object({ user: userSchema, setup_url: z.url() }) })

export function AdminUsersPage() {
  const session = useSession()
  if (session.isError) return <State title="Could not check your session." retry={() => void session.refetch()} />
  if (session.isPending) return <State title="Checking your session…" />
  if (session.isAnonymous) return (
    <State title="Sign in to manage users.">
      <Link className="cj-button cj-button--quiet" to="/login" search={{ redirect: '/admin/users' }}>Sign in</Link>
    </State>
  )
  if (!session.account?.can_administer_users) return <State title="You do not have access to manage users." />
  return <AdminUsers key={session.account.id} accountId={session.account.id} />
}

function AdminUsers({ accountId }: { accountId: number }) {
  const queryClient = useQueryClient()
  const queryKey = ['private', accountId, 'admin-users'] as const
  const users = useInfiniteQuery({
    queryKey,
    initialPageParam: null as number | null,
    queryFn: ({ pageParam, signal }) => getJson(
      pageParam === null ? usersPath : `${usersPath}?before=${pageParam}`, usersResponse, signal,
    ),
    getNextPageParam: (lastPage) => lastPage.data.next_before,
  })
  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [copyStatus, setCopyStatus] = useState('')
  const createUser = useMutation({
    // The link is a credential. Keep the result only while this screen uses it.
    gcTime: 0,
    mutationFn: (input: { name: string; email: string }) =>
      mutate(usersPath, createdResponse, { method: 'POST', body: input }),
    onSuccess: () => {
      setName('')
      setEmail('')
      void queryClient.invalidateQueries({ queryKey })
    },
  })
  const fields = createUser.error instanceof ApiError ? createUser.error.fields : {}
  const created = createUser.data?.data

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (createUser.isPending || created) return
    setCopyStatus('')
    createUser.mutate({ name: name.trim(), email: email.trim() })
  }

  async function copyLink(url: string) {
    try {
      await navigator.clipboard.writeText(url)
      setCopyStatus('Link copied.')
    } catch {
      setCopyStatus('Could not copy automatically. Select and copy the link above.')
    }
  }

  if ([users.error, createUser.error].some((error) => error instanceof ApiError && [401, 403].includes(error.status))) {
    return <State title="Could not verify access to manage users." />
  }

  return (
    <div className="cj-admin-users">
      <header className="cj-view-heading">
        <p className="cj-eyebrow">ADMINISTRATION</p>
        <h1>Users<span className="cj-heading-dot">.</span></h1>
        <p className="cj-page-description">View Drupal accounts and invite new users to choose a password.</p>
      </header>
      <section className="cj-admin-panel" aria-labelledby="add-user-heading">
        <h2 className="cj-section-label" id="add-user-heading">Add a user</h2>
        {created ? (
          <div className="cj-form">
            <p className="cj-form-success" role="status">Account created for {created.user.name}.</p>
            <p className="cj-page-description">Share this Drupal link privately with {created.user.email}. They can use it once to sign in and set their password.</p>
            <div className="cj-field">
              <label className="cj-field__label" htmlFor="cj-admin-setup-url">One-time password setup link</label>
              <input id="cj-admin-setup-url" className="cj-input" type="text" value={created.setup_url} readOnly onFocus={(event) => event.currentTarget.select()} />
            </div>
            <div className="cj-admin-actions">
              <button className="cj-button cj-button--primary" type="button" onClick={() => void copyLink(created.setup_url)}>Copy setup link</button>
              <button className="cj-button cj-button--quiet" type="button" onClick={() => { createUser.reset(); setCopyStatus('') }}>Done</button>
            </div>
            {copyStatus && <p role="status">{copyStatus}</p>}
          </div>
        ) : (
          <form className="cj-form" onSubmit={submit} autoComplete="off">
            <TextField label="Username" value={name} onChange={setName} required error={fields.name} />
            <TextField label="Email address" value={email} onChange={setEmail} type="email" required error={fields.email} />
            {createUser.error && <FormError>{createUser.error.message}</FormError>}
            <button className="cj-button cj-button--primary" disabled={createUser.isPending || !name.trim() || !email.trim()}>
              {createUser.isPending ? 'Creating account…' : 'Create user and get link'}
            </button>
          </form>
        )}
      </section>
      <section className="cj-admin-panel" aria-labelledby="users-heading">
        <h2 className="cj-section-label" id="users-heading">User directory</h2>
        {users.isPending && <p role="status">Loading users…</p>}
        {users.isError && !users.data && <State title="Could not load users." retry={() => void users.refetch()} />}
        {users.data && (
          <>
            {users.data.pages[0]?.data.items.length === 0 && <p>No user accounts found.</p>}
            <ul className="cj-admin-users-list">
              {users.data.pages.flatMap((page) => page.data.items).map((user) => (
                <li key={user.id}>
                  <div><strong>{user.name}</strong><div className="cj-count">{user.email || 'No email address'}</div></div>
                  <span className={`cj-chip${user.active ? ' cj-chip--filled' : ''}`}>{user.active ? 'Active' : 'Blocked'}</span>
                </li>
              ))}
            </ul>
            {users.isFetchNextPageError && <FormError>Could not load more users. Please try again.</FormError>}
            {users.hasNextPage && (
              <button className="cj-button cj-button--quiet" type="button" disabled={users.isFetching} onClick={() => void users.fetchNextPage()}>
                {users.isFetchingNextPage ? 'Loading…' : 'Load more users'}
              </button>
            )}
          </>
        )}
      </section>
    </div>
  )
}

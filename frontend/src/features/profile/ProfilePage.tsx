import { useInfiniteQuery, useQuery } from '@tanstack/react-query'
import { Link, useNavigate, useSearch } from '@tanstack/react-router'
import { myBrewsOptions, profileQuery, savedQuery } from '../../api/queries'
import { Icon } from '../../components/Icon'
import { State } from '../../components/State'
import { BeanTile } from '../beans/BeanTile'
import { BrewCardItem } from '../brews/BrewCardItem'
import { useLogout, useSession } from '../auth/useAuth'
import { AssistantConnectionControls } from './AssistantConnectionControls'
import { ChangePassword } from './ChangePassword'

const TABS = [
  { id: 'posts', label: 'Brews' },
  { id: 'saved', label: 'Saved' },
] as const

export function ProfilePage() {
  const { tab } = useSearch({ from: '/user/profile' })
  const navigate = useNavigate()
  const { account, isPending, isError, error, refetch } = useSession()
  const logout = useLogout()

  if (isPending) return <State title="Loading your profile…" />
  if (isError) return <State title={(error as Error).message} retry={() => void refetch()} />
  if (!account) {
    return (
      <State title="Sign in to see your profile.">
        <Link to="/login" search={{ redirect: '/user/profile' }} className="cj-button cj-button--primary">Sign in</Link>
      </State>
    )
  }

  return (
    <div className="cj-profile-page">
      <ProfileHeader uid={account.id} name={account.name} email={account.email} />

      <section className="cj-profile-section" aria-label="Activity">
        <div className="cj-tabs" role="tablist" aria-label="Profile sections">
          {TABS.map((item, index) => (
            <button
              key={item.id}
              type="button"
              role="tab"
              id={`tab-${item.id}`}
              aria-selected={tab === item.id}
              aria-controls={`panel-${item.id}`}
              tabIndex={tab === item.id ? 0 : -1}
              className="cj-tab"
              onClick={() => void navigate({ to: '/user/profile', search: { tab: item.id } })}
              onKeyDown={(event) => {
                let nextIndex = -1
                if (event.key === 'ArrowRight') nextIndex = (index + 1) % TABS.length
                else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + TABS.length) % TABS.length
                else if (event.key === 'Home') nextIndex = 0
                else if (event.key === 'End') nextIndex = TABS.length - 1
                if (nextIndex === -1) return
                event.preventDefault()
                const nextTab = TABS[nextIndex]
                void navigate({ to: '/user/profile', search: { tab: nextTab.id } })
                document.getElementById(`tab-${nextTab.id}`)?.focus()
              }}
            >
              {item.label}
            </button>
          ))}
        </div>

        <div role="tabpanel" id={`panel-${tab}`} aria-labelledby={`tab-${tab}`}>
          {tab === 'saved' ? <SavedTab uid={account.id} /> : <BrewsTab uid={account.id} />}
        </div>
      </section>

      <AccountSettings
        uid={account.id}
        logout={logout}
      />
    </div>
  )
}

function ProfileHeader({ uid, name, email }: { uid: number; name: string; email: string }) {
  const query = useQuery(profileQuery(uid))
  const stats = query.data?.data.stats
  return (
    <header className="cj-profile-card">
      <div className="cj-profile-card__identity">
        <span className="cj-profile__avatar" aria-hidden="true">{name.slice(0, 1).toUpperCase()}</span>
        <div className="cj-profile-card__text">
          <h1 className="cj-profile__name">{name}</h1>
          <p className="cj-profile__meta">{email}</p>
        </div>
      </div>
      <dl className="cj-stat-strip">
        <Stat label="Coffees" value={stats?.beans} />
        <Stat label="Brews" value={stats?.brews} />
        <Stat label="Likes" value={stats?.likes} />
      </dl>
    </header>
  )
}

function AccountSettings({ uid, logout }: { uid: number; logout: ReturnType<typeof useLogout> }) {
  const query = useQuery(profileQuery(uid))
  const chatgptAppUrl = query.data?.data.chatgpt_app_url
  const claudeConnectorsUrl = query.data?.data.claude_connectors_url
  const connections = query.data?.data.assistant_connections
  const hasConnectors = Boolean(chatgptAppUrl || connections?.enabled)
  const isIPhone = typeof navigator !== 'undefined' && /iPhone|iPod/.test(navigator.userAgent)
  const chatgptLaunchUrl = isIPhone && chatgptAppUrl
    ? chatgptAppUrl.replace(/^https:\/\/chatgpt\.com\//, 'chatgpt://')
    : chatgptAppUrl ?? undefined

  return (
    <section className="cj-profile-section" aria-labelledby="account-heading">
      <h2 className="cj-section-heading cj-profile-section__heading" id="account-heading">Account</h2>

      {hasConnectors && (
        <section className="cj-settings-card" aria-labelledby="assistant-connection-title">
          <div className="cj-settings-card__head">
            <h3 id="assistant-connection-title">
              <Icon name="sparkles" />
              Assistant connectors
            </h3>
            <span className="cj-chip">Pilot</span>
          </div>
          {connections?.enabled ? (
            <AssistantConnectionControls
              uid={uid}
              initial={connections}
              launchUrls={{
                chatgpt: chatgptLaunchUrl,
                claude: claudeConnectorsUrl ?? undefined,
              }}
            />
          ) : (
            chatgptAppUrl && (
              <div className="cj-assistant-row">
                <div className="cj-assistant-row__info">
                  <strong>ChatGPT</strong>
                  <p className="cj-assistant-row__meta">Use your personal connector token inside ChatGPT.</p>
                </div>
                <a href={chatgptLaunchUrl} className="cj-button cj-button--quiet cj-button--compact">
                  <Icon name="link" />Open
                </a>
              </div>
            )
          )}
          {chatgptAppUrl && isIPhone && (
            <p className="cj-settings-card__note">On iPhone, open Coffee Journal from Plugins inside ChatGPT if the deep link does not launch.</p>
          )}
        </section>
      )}

      <div className="cj-settings-card">
        <ChangePassword key={uid} />
        <div className="cj-settings-row cj-settings-row--signout">
          <button
            type="button"
            className="cj-settings-action cj-settings-action--danger"
            disabled={logout.isPending}
            onClick={() => logout.mutate()}
          >
            <Icon name="logout" />
            <span>{logout.isPending ? 'Signing out…' : 'Sign out'}</span>
          </button>
          {logout.isError && <p className="cj-field__error" role="alert">Could not sign out. Please try again.</p>}
        </div>
      </div>
    </section>
  )
}

function Stat({ label, value }: { label: string; value?: number }) {
  return (
    <div className="cj-stat-strip__item">
      <dt className="cj-stat-strip__label">{label}</dt>
      <dd className="cj-stat-strip__value">{value ?? '—'}</dd>
    </div>
  )
}

function BrewsTab({ uid }: { uid: number }) {
  const query = useInfiniteQuery(myBrewsOptions(uid))
  if (query.isPending) return <State title="Loading your brews…" />
  if (query.isError) return <State title={query.error.message} retry={() => void query.refetch()} />
  const brews = query.data.pages.flatMap((page) => page.data)
  if (!brews.length) {
    return (
      <State title="No brews yet.">
        <Link to="/brews/new" search={{ method: '', bean: '' }} className="cj-button cj-button--primary">Log a brew</Link>
      </State>
    )
  }
  return (
    <>
      <div className="cj-feed-stack">
        {brews.map((brew) => <BrewCardItem key={brew.id} brew={brew} uid={uid} canEngage />)}
      </div>
      {query.hasNextPage && (
        <button className="cj-load-more-btn" disabled={query.isFetchingNextPage} onClick={() => void query.fetchNextPage()}>
          {query.isFetchingNextPage ? 'Loading…' : 'Load more'}
        </button>
      )}
    </>
  )
}

function SavedTab({ uid }: { uid: number }) {
  const query = useQuery(savedQuery(uid))
  if (query.isPending) return <State title="Loading saved items…" />
  if (query.isError) return <State title={query.error.message} retry={() => void query.refetch()} />
  const items = query.data.data
  if (!items.length) {
    return <State title="Nothing saved yet.">Tap the bookmark on any brew to keep it here.</State>
  }
  const beans = items.filter((item) => item.kind === 'bean')
  const brews = items.filter((item) => item.kind === 'brew')
  return (
    <>
      {brews.length > 0 && (
        <div className="cj-feed-stack">
          {brews.map((brew) => <BrewCardItem key={brew.id} brew={brew} uid={uid} canEngage />)}
        </div>
      )}
      {beans.length > 0 && (
        <div className="cj-journal-grid cj-journal-grid--spaced">
          {beans.map((bean) => <BeanTile key={bean.id} bean={bean} />)}
        </div>
      )}
    </>
  )
}

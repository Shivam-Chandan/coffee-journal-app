import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { getJson, mutate } from '../../api/client'
import { privateKey } from '../../api/queries'
import { assistantConnectionsResponse, type AssistantConnections, type AssistantGrant } from '../../api/schemas'
import { Icon } from '../../components/Icon'

const scopeLabels: Record<string, string> = { 'beans:read': 'Read coffees', 'beans:create': 'Create coffees' }
const providerLabels: Record<AssistantGrant['provider'], string> = { chatgpt: 'ChatGPT', claude: 'Claude' }

export interface AssistantLaunchUrls {
  chatgpt?: string
  claude?: string
}

/** Status comes from server grants, never from opening an assistant's page. */
export function AssistantConnectionControls({ uid, initial, launchUrls }: {
  uid: number
  initial: AssistantConnections
  launchUrls: AssistantLaunchUrls
}) {
  const cache = useQueryClient()
  const key = privateKey(uid, 'assistant-connections')
  const status = useQuery({
    queryKey: key,
    queryFn: ({ signal }) => getJson('/api/v1/me/connections', assistantConnectionsResponse, signal),
    initialData: { data: initial },
    initialDataUpdatedAt: 0,
    staleTime: 0,
    refetchOnWindowFocus: 'always',
    retry: false,
  })
  const disconnect = useMutation({
    mutationFn: (provider: AssistantGrant['provider']) =>
      mutate(`/api/v1/me/connections/${provider}`, assistantConnectionsResponse, { method: 'DELETE' }),
    onSuccess: async (result) => {
      cache.setQueryData(key, result)
      await cache.invalidateQueries({ queryKey: privateKey(uid, 'profile') })
    },
  })

  if (status.isError) {
    return (
      <p role="status">
        Connection status is unavailable.{' '}
        <button type="button" className="cj-inline-button" onClick={() => void status.refetch()}>Try again</button>
      </p>
    )
  }

  const { providers, mcp_url: mcpUrl } = status.data.data
  return (
    <ul className="cj-assistant-list">
      {providers.map((grant) => {
        const isConnected = grant.status === 'authorized'
        const needsReconnect = grant.status === 'reconnect_required'
        const statusText = isConnected
          ? 'Connected'
          : needsReconnect
            ? 'reconnect from its connector settings'
            : 'not connected'
        const scopeText = grant.scopes?.map((scope) => scopeLabels[scope] ?? scope).join(' · ')
        const authDate = grant.authorized_at
          ? new Date(grant.authorized_at * 1000).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })
          : ''

        return (
          <li key={grant.provider} className="cj-assistant-row">
            <div className="cj-assistant-row__main">
              <div className="cj-assistant-row__info">
                <div className="cj-assistant-row__title" role="status">
                  <span
                    className={`cj-status-dot${isConnected ? ' is-connected' : needsReconnect ? ' is-warn' : ''}`}
                    aria-hidden="true"
                  />
                  <strong>{providerLabels[grant.provider]}</strong>
                  <span className="cj-assistant-row__state">{statusText}</span>
                </div>
                {isConnected && (scopeText || authDate) && (
                  <p className="cj-assistant-row__meta">
                    {[scopeText, authDate ? `Since ${authDate}` : ''].filter(Boolean).join(' · ')}
                  </p>
                )}
              </div>
              {isConnected ? (
                <button
                  type="button"
                  className="cj-button cj-button--quiet cj-button--compact"
                  disabled={disconnect.isPending}
                  onClick={() => disconnect.mutate(grant.provider)}
                >
                  {disconnect.isPending && disconnect.variables === grant.provider
                    ? 'Disconnecting…'
                    : `Disconnect ${providerLabels[grant.provider]}`}
                </button>
              ) : (
                launchUrls[grant.provider] && (
                  <a
                    href={launchUrls[grant.provider]}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="cj-button cj-button--primary cj-button--compact"
                  >
                    <Icon name="link" />Connect {providerLabels[grant.provider]}
                    <span className="sr-only"> (opens in a new tab)</span>
                  </a>
                )
              )}
            </div>
            {grant.provider === 'claude' && !isConnected && mcpUrl && (
              <CopyableUrl url={mcpUrl} />
            )}
          </li>
        )
      })}
      {disconnect.isError && <li className="cj-field__error" role="alert">Could not disconnect. Please try again.</li>}
    </ul>
  )
}

/** Claude's dialog asks for the server URL, so keep it compact and one-tap copyable. */
function CopyableUrl({ url }: { url: string }) {
  const [copied, setCopied] = useState(false)
  return (
    <div className="cj-assistant__url">
      <span className="cj-assistant__url-label">MCP server URL</span>
      <div className="cj-assistant__url-row">
        <code>{url}</code>
        <button
          type="button"
          className="cj-button cj-button--quiet cj-button--compact"
          onClick={async () => {
            try {
              await navigator.clipboard.writeText(url)
              setCopied(true)
            }
            catch {
              setCopied(false)
            }
          }}
        >
          {copied ? <><Icon name="check" />Copied</> : 'Copy'}
        </button>
      </div>
    </div>
  )
}

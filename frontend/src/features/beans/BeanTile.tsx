import { Link } from '@tanstack/react-router'
import type { BeanCard } from '../../api/schemas'
import { Icon } from '../../components/Icon'
import { ROAST_LABELS } from './labels'
import { ProvenanceBadge } from '../../components/ProvenanceBadge'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { beanQuery } from '../../api/queries'
import { useSession } from '../auth/useAuth'
import { OrderHistory } from './OrderHistory'

/** One coffee in the journal grid. */
export function BeanTile({ bean }: { bean: BeanCard }) {
  const [expanded, setExpanded] = useState(false)
  const { account } = useSession()
  const history = useQuery({ ...beanQuery(account?.id ?? 0, bean.id), enabled: expanded && Boolean(account) })
  const orderSummary = [
    bean.order_count !== undefined ? `${bean.order_count} ${bean.order_count === 1 ? 'order' : 'orders'}` : '',
    bean.current_order ? `${bean.current_order.quantity}${bean.current_order.quantity_unit} bag` : '',
  ].filter(Boolean).join(' · ')

  const metaLine = [
    bean.brand,
    bean.roast ? ROAST_LABELS[bean.roast] ?? bean.roast : '',
  ].filter(Boolean)

  return (
    <article className="cj-journal-tile" data-roast={bean.roast || undefined}>
      <Link to="/beans/$beanId" params={{ beanId: bean.id }} className="cj-journal-tile__link">
        <div className="cj-journal-tile__top">
          <h2 className="cj-journal-tile__name">{bean.title}</h2>
          <span className="cj-journal-tile__rating">
            <span className="sr-only">Rating: {bean.rating} out of 5</span>
            <Icon name="star" />
            <span aria-hidden="true">{bean.rating.toFixed(1)}</span>
          </span>
        </div>

        {(metaLine.length > 0 || bean.roast) && (
          <p className="cj-journal-tile__subline">
            {bean.roast && <span className="cj-roast-dot" data-roast={bean.roast} aria-hidden="true" />}
            <span>{metaLine.join(' · ')}</span>
          </p>
        )}

        {(orderSummary || bean.finished || bean.provenance?.channel === 'ai_connector') && (
          <div className="cj-journal-tile__footer">
            {orderSummary && <span className="cj-journal-tile__stats">{orderSummary}</span>}
            {bean.finished && <span className="cj-journal-tile__flag">Finished</span>}
            <ProvenanceBadge provenance={bean.provenance} />
          </div>
        )}
      </Link>
      <details className="cj-card-orders" onToggle={(event) => setExpanded(event.currentTarget.open)}>
        <summary>
          <span>Order history</span>
          <Icon name="chevron" />
        </summary>
        {expanded && (
          <div className="cj-card-orders__body">
            {history.isPending
              ? <p role="status" className="cj-empty-inline">Loading orders…</p>
              : history.isError
                ? <p role="alert" className="cj-empty-inline">Could not load orders. <button type="button" className="cj-inline-button" onClick={() => void history.refetch()}>Retry</button></p>
                : <OrderHistory orders={history.data.data.orders ?? []} />}
          </div>
        )}
      </details>
    </article>
  )
}

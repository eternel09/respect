import { useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { motion } from 'motion/react'
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import AdminLayout from '../../components/AdminLayout'
import PageShell from '../../components/PageShell'
import Icon from '../../components/ui/Icon'
import api, { apiErrorMessage } from '../../lib/axios'
import { ORDER_STATUS, fmtDay, money, moneyShort } from '../../lib/ticketing'
import { StatusPill } from './StatusPill'

// Recharts attend des couleurs littérales.
const VIOLET = '#7c3aed'
const PERIODS = [[7, '7 jours'], [30, '30 jours'], [90, '3 mois'], [365, '12 mois']]

const container = { hidden: {}, show: { transition: { staggerChildren: 0.06 } } }
const item = { hidden: { opacity: 0, y: 12 }, show: { opacity: 1, y: 0, transition: { duration: 0.35 } } }

/**
 * Billetterie — tableau de bord pro de l'organisateur : recettes, billets
 * vendus, entrées, évolution des ventes, événements, catégories et
 * dernières commandes.
 */
export default function TicketingDashboardPage() {
  const [days, setDays] = useState(30)
  const [data, setData] = useState(null)
  const [err, setErr] = useState(null)
  const navigate = useNavigate()

  useEffect(() => {
    let alive = true
    api.get('/ticketing/dashboard', { params: { days } })
      .then(res => { if (alive) { setData(res.data); setErr(null) } })
      .catch(e => { if (alive) setErr(apiErrorMessage(e, 'Chargement impossible.')) })
    return () => { alive = false }
  }, [days])

  const cur = data?.currency || 'CDF'
  const k = data?.kpis
  const empty = data && data.events.length === 0

  return (
    <AdminLayout>
      <PageShell title="Ventes" subtitle="Votre billetterie en un coup d’œil : recettes, billets, entrées."
        actions={(
          <div className="flex items-center gap-1 rounded-xl bg-white ring-1 ring-black/5 p-1 shadow-sm" role="group" aria-label="Période">
            {PERIODS.map(([d, label]) => (
              <button key={d} onClick={() => setDays(d)} aria-pressed={days === d}
                className={`px-3 py-1.5 rounded-lg text-sm font-medium transition-colors ${days === d ? 'bg-violet-600 text-white' : 'text-gray-600 hover:bg-gray-100'}`}>
                {label}
              </button>
            ))}
          </div>
        )}>
        {err && <div className="mb-4 rounded-xl px-4 py-2.5 text-sm bg-red-50 text-red-600">{err}</div>}

        {!data ? (
          !err && <div className="py-24 text-center"><span className="inline-block animate-spin h-7 w-7 border-2 border-violet-600 border-t-transparent rounded-full" /></div>
        ) : empty ? (
          <EmptyState onCreate={() => navigate('/pro/billetterie/evenements?nouveau=1')} />
        ) : (
          <motion.div variants={container} initial="hidden" animate="show" className="space-y-5" data-testid="ticketing-dashboard">
            {/* KPI */}
            <div className="grid grid-cols-2 xl:grid-cols-4 gap-3 sm:gap-4">
              <Kpi icon="payments" tone="violet" label="Recettes" value={money(k.revenue, cur)} change={k.revenue_change}
                sub={`${money(k.revenue_total, cur)} depuis le début`} />
              <Kpi icon="confirmation_number" tone="amber" label="Billets vendus" value={k.tickets_sold.toLocaleString('fr-FR')} change={k.tickets_change}
                sub={`${k.tickets_total.toLocaleString('fr-FR')} depuis le début`} />
              <Kpi icon="shopping_bag" tone="sky" label="Panier moyen" value={money(k.average_basket, cur)}
                sub={`${k.orders.toLocaleString('fr-FR')} commande(s) payée(s)`} />
              <Kpi icon="how_to_reg" tone="emerald" label="Entrées contrôlées" value={k.checked_in.toLocaleString('fr-FR')}
                sub={k.checkin_rate === null ? 'Aucun billet vendu' : `${k.checkin_rate.toLocaleString('fr-FR')} % des billets vendus`} />
            </div>

            {k.pending_orders > 0 && (
              <motion.div variants={item} className="flex items-start gap-3 rounded-2xl bg-amber-50 ring-1 ring-amber-200/60 px-4 py-3 text-sm text-amber-800">
                <Icon name="hourglass_top" size={20} className="mt-0.5" />
                <p><b>{k.pending_orders} commande(s) en attente de paiement</b> ({money(k.pending_amount, cur)}). Les paiements validés à la main se confirment depuis la page de l’événement ; les réservations en ligne non payées expirent seules.</p>
              </motion.div>
            )}

            {/* Courbe des ventes */}
            <motion.section variants={item} className="bg-white rounded-2xl ring-1 ring-black/5 shadow-sm p-5">
              <div className="flex flex-wrap items-baseline justify-between gap-2 mb-4">
                <h2 className="font-semibold text-gray-900">Évolution des recettes</h2>
                <p className="text-xs text-gray-400">{data.series.granularity === 'month' ? 'par mois' : 'par jour'} · {cur}</p>
              </div>
              <div className="h-60" data-testid="sales-chart">
                <ResponsiveContainer width="100%" height="100%">
                  <AreaChart data={data.series.points} margin={{ top: 5, right: 8, left: -8, bottom: 0 }}>
                    <defs>
                      <linearGradient id="ticketGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="5%" stopColor={VIOLET} stopOpacity={0.25} />
                        <stop offset="95%" stopColor={VIOLET} stopOpacity={0} />
                      </linearGradient>
                    </defs>
                    <CartesianGrid strokeDasharray="3 3" stroke="#eef0f3" vertical={false} />
                    <XAxis dataKey="date" tickFormatter={d => (data.series.granularity === 'month'
                      ? new Date(`${d}-01T00:00:00`).toLocaleDateString('fr-FR', { month: 'short' })
                      : fmtDay(d))}
                      tick={{ fontSize: 11, fill: '#9ca3af' }} axisLine={false} tickLine={false} minTickGap={24} />
                    <YAxis tickFormatter={moneyShort} tick={{ fontSize: 11, fill: '#9ca3af' }} axisLine={false} tickLine={false} width={48} />
                    <Tooltip content={<ChartTip cur={cur} monthly={data.series.granularity === 'month'} />} />
                    <Area type="monotone" dataKey="revenue" stroke={VIOLET} strokeWidth={2.2} fill="url(#ticketGrad)" />
                  </AreaChart>
                </ResponsiveContainer>
              </div>
            </motion.section>

            <div className="grid lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)] gap-5">
              {/* Événements */}
              <motion.section variants={item} className="bg-white rounded-2xl ring-1 ring-black/5 shadow-sm overflow-hidden">
                <div className="flex items-center justify-between px-5 pt-5 pb-3">
                  <h2 className="font-semibold text-gray-900">Événements</h2>
                  <Link to="/pro/billetterie/evenements" className="text-sm font-medium text-violet-700 hover:underline">Tout voir</Link>
                </div>
                <ul className="divide-y divide-gray-50">
                  {data.events.slice(0, 6).map(ev => <EventRow key={ev.id} ev={ev} />)}
                </ul>
              </motion.section>

              {/* Catégories */}
              <motion.section variants={item} className="bg-white rounded-2xl ring-1 ring-black/5 shadow-sm p-5">
                <h2 className="font-semibold text-gray-900 mb-4">Meilleures catégories</h2>
                {data.categories.length === 0 ? (
                  <p className="text-sm text-gray-400 py-6 text-center">Aucune vente pour l’instant.</p>
                ) : (
                  <ul className="space-y-3.5">
                    {data.categories.map((c, i) => {
                      const max = data.categories[0].revenue || 1
                      return (
                        <li key={i}>
                          <div className="flex items-baseline justify-between gap-3 text-sm">
                            <span className="min-w-0 truncate"><b className="font-semibold text-gray-800">{c.name}</b> <span className="text-gray-400">· {c.event}</span></span>
                            <span className="font-semibold text-gray-900 tabular-nums whitespace-nowrap">{money(c.revenue, c.currency)}</span>
                          </div>
                          <div className="mt-1.5 h-1.5 rounded-full bg-gray-100 overflow-hidden">
                            <div className="h-full rounded-full bg-violet-500" style={{ width: `${Math.max(4, (c.revenue / max) * 100)}%` }} />
                          </div>
                          <p className="text-[11px] text-gray-400 mt-1">{c.sold} billet(s)</p>
                        </li>
                      )
                    })}
                  </ul>
                )}
              </motion.section>
            </div>

            {/* Dernières commandes */}
            <motion.section variants={item} className="bg-white rounded-2xl ring-1 ring-black/5 shadow-sm overflow-hidden">
              <h2 className="font-semibold text-gray-900 px-5 pt-5 pb-3">Dernières commandes</h2>
              {data.recent_orders.length === 0 ? (
                <p className="text-sm text-gray-400 pb-8 text-center">Aucune commande pour l’instant.</p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead><tr className="bg-gray-50/70">
                      {['Réf.', 'Acheteur', 'Événement', 'Billets', 'Montant', 'Statut'].map(h => (
                        <th key={h} className="text-left px-5 py-2.5 text-[11px] font-bold text-gray-400 uppercase tracking-wide whitespace-nowrap">{h}</th>
                      ))}
                    </tr></thead>
                    <tbody>
                      {data.recent_orders.map(o => {
                        const st = ORDER_STATUS[o.status] || ORDER_STATUS.pending
                        return (
                          <tr key={o.id} className="border-t border-gray-50 hover:bg-gray-50/60 cursor-pointer" onClick={() => navigate(`/pro/billetterie/evenements/${o.event_id}`)}>
                            <td className="px-5 py-3 font-mono text-xs text-gray-500 whitespace-nowrap">{o.reference}</td>
                            <td className="px-5 py-3 text-gray-800 whitespace-nowrap">{o.buyer_name}
                              <span className="ml-1.5 text-[11px] text-gray-400">{o.online ? 'en ligne' : 'guichet'}</span></td>
                            <td className="px-5 py-3 text-gray-600 max-w-[220px] truncate">{o.event}</td>
                            <td className="px-5 py-3 text-gray-600 tabular-nums">{o.tickets}</td>
                            <td className="px-5 py-3 font-semibold text-gray-900 tabular-nums whitespace-nowrap">{money(o.total_cents, o.currency)}</td>
                            <td className="px-5 py-3"><span className={`text-[11px] font-semibold rounded-full px-2.5 py-1 whitespace-nowrap ${st.cls}`}>{st.label}</span></td>
                          </tr>
                        )
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </motion.section>
          </motion.div>
        )}
      </PageShell>
    </AdminLayout>
  )
}

const TONES = {
  violet: 'bg-violet-50 text-violet-700',
  amber: 'bg-amber-50 text-amber-700',
  sky: 'bg-sky-50 text-sky-700',
  emerald: 'bg-emerald-50 text-emerald-700',
}

function Kpi({ icon, tone, label, value, sub, change }) {
  const up = change !== null && change !== undefined && change >= 0
  return (
    <motion.div variants={item} className="bg-white rounded-2xl p-4 sm:p-5 ring-1 ring-black/5 shadow-sm min-w-0">
      <div className="flex items-center justify-between gap-2">
        <span className={`w-10 h-10 rounded-xl flex items-center justify-center ${TONES[tone]}`}><Icon name={icon} size={21} /></span>
        {change !== null && change !== undefined && (
          <span className={`text-[11px] font-semibold rounded-full px-2 py-0.5 ${up ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-600'}`}
            title="Par rapport à la période précédente">
            {up ? '▲' : '▼'} {Math.abs(change).toLocaleString('fr-FR')} %
          </span>
        )}
      </div>
      <p className="text-sm text-gray-500 mt-3">{label}</p>
      <p className="text-xl sm:text-[1.6rem] leading-tight font-bold text-gray-900 mt-1 tracking-tight tabular-nums break-words">{value}</p>
      {sub && <p className="text-[11px] sm:text-xs text-gray-400 mt-1">{sub}</p>}
    </motion.div>
  )
}

function ChartTip({ active, payload, cur, monthly }) {
  if (!active || !payload?.length) return null
  const p = payload[0].payload
  const when = monthly
    ? new Date(`${p.date}-01T00:00:00`).toLocaleDateString('fr-FR', { month: 'long', year: 'numeric' })
    : new Date(`${p.date}T00:00:00`).toLocaleDateString('fr-FR', { weekday: 'short', day: 'numeric', month: 'long' })
  return (
    <div className="rounded-xl bg-white ring-1 ring-black/10 shadow-lg px-3 py-2 text-xs">
      <p className="text-gray-500">{when}</p>
      <p className="font-semibold text-gray-900 mt-0.5">{money(p.revenue, cur)}</p>
      <p className="text-gray-500">{p.tickets} billet(s) · {p.orders} commande(s)</p>
    </div>
  )
}

function EventRow({ ev }) {
  const pct = ev.capacity ? Math.min(100, Math.round((ev.sold / ev.capacity) * 100)) : null
  return (
    <li>
      <Link to={`/pro/billetterie/evenements/${ev.id}`} className="flex items-center gap-4 px-5 py-3.5 hover:bg-gray-50/70">
        <div className="w-11 h-11 rounded-xl bg-violet-50 text-violet-700 flex flex-col items-center justify-center flex-shrink-0 leading-none">
          <span className="text-[15px] font-bold">{new Date(`${ev.date}T00:00:00`).getDate()}</span>
          <span className="text-[10px] uppercase mt-0.5">{new Date(`${ev.date}T00:00:00`).toLocaleDateString('fr-FR', { month: 'short' }).replace('.', '')}</span>
        </div>
        <div className="min-w-0 flex-1">
          <p className="font-semibold text-gray-900 truncate">{ev.name}</p>
          <p className="text-xs text-gray-500 mt-0.5 flex items-center gap-2">
            <StatusPill ev={ev} />
            <span className="truncate">{ev.sold} vendu(s){ev.capacity ? ` / ${ev.capacity}` : ''}</span>
          </p>
          {pct !== null && (
            <div className="mt-1.5 h-1 rounded-full bg-gray-100 overflow-hidden"><div className="h-full bg-violet-500 rounded-full" style={{ width: `${pct}%` }} /></div>
          )}
        </div>
        <p className="text-sm font-semibold text-gray-900 tabular-nums whitespace-nowrap">{money(ev.revenue, ev.currency)}</p>
      </Link>
    </li>
  )
}


function EmptyState({ onCreate }) {
  return (
    <div className="bg-white rounded-3xl ring-1 ring-black/5 shadow-sm p-8 sm:p-12 text-center max-w-xl mx-auto">
      <div className="w-14 h-14 rounded-2xl bg-violet-50 text-violet-700 flex items-center justify-center mx-auto"><Icon name="confirmation_number" size={30} /></div>
      <h2 className="font-display text-2xl font-medium text-gray-900 mt-4">Lancez votre première billetterie</h2>
      <p className="text-gray-500 text-sm mt-2">Créez un événement, ajoutez vos catégories de billets (VIP, standard…), publiez : vos clients achètent en ligne et reçoivent leurs e-billets QR.</p>
      <button onClick={onCreate} className="mt-6 inline-flex items-center gap-2 text-sm font-semibold text-white bg-violet-600 hover:bg-violet-700 rounded-xl px-5 py-3 shadow-lg shadow-violet-600/25">
        <Icon name="add" size={20} />Créer un événement
      </button>
    </div>
  )
}

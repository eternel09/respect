import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import Icon from '../../components/ui/Icon'
import api, { apiErrorMessage } from '../../lib/axios'
import { fmtLongDate, fmtTime, money } from '../../lib/ticketing'

const field = 'w-full rounded-xl border border-gray-200 bg-white px-3.5 py-3 text-sm outline-none focus:ring-2 focus:ring-violet-500/30 focus:border-violet-500'

/**
 * Page publique d'un événement (billetterie) : affiche, informations,
 * catégories en vente, quantités, coordonnées puis paiement. S'ouvre par
 * l'adresse lisible (/billetterie/mon-concert) ou par le numéro (anciens liens).
 * Paiement en ligne → page de paiement ; sinon → suivi de la réservation.
 */
export default function BilletteriePage() {
  const { id } = useParams()
  const navigate = useNavigate()
  const [data, setData] = useState(null)      // { occasion, ticket_types, payment }
  const [loading, setLoading] = useState(true)
  const [err, setErr] = useState(null)
  const [qty, setQty] = useState({})          // { [typeId]: n }
  const [buyer, setBuyer] = useState({ buyer_name: '', buyer_phone: '', buyer_email: '' })
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => {
    api.get(`/public/ticketing/events/${encodeURIComponent(id)}`)
      .then(res => setData(res.data))
      .catch(e => setErr(apiErrorMessage(e, 'Événement introuvable.')))
      .finally(() => setLoading(false))
  }, [id])
  useEffect(load, [load])
  useEffect(() => { if (data?.occasion?.name) document.title = `${data.occasion.name} · Billetterie` }, [data])

  const setQ = (tid, n) => setQty(q => ({ ...q, [tid]: Math.max(0, Math.min(50, n)) }))

  const total = useMemo(() => (data ? data.ticket_types.reduce((s, t) => s + (qty[t.id] || 0) * t.price_cents, 0) : 0), [data, qty])
  const count = Object.values(qty).reduce((s, n) => s + n, 0)
  const items = useMemo(() =>
    Object.entries(qty).filter(([, n]) => n > 0).map(([tid, n]) => ({ ticket_type_id: Number(tid), quantity: n })),
  [qty])

  // Message d'erreur visible même depuis la barre de paiement mobile.
  const fail = (msg) => {
    setErr(msg)
    document.getElementById('commande')?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  }

  const submit = async (e) => {
    e?.preventDefault()
    setErr(null)
    if (items.length === 0) { fail('Choisissez au moins un billet.'); return }
    if (!buyer.buyer_name.trim()) { fail('Indiquez votre nom.'); return }
    if (!buyer.buyer_phone.trim() && !buyer.buyer_email.trim()) { fail('Indiquez un numéro WhatsApp ou un e-mail pour recevoir vos billets.'); return }
    setBusy(true)
    try {
      const res = await api.post(`/public/ticketing/events/${encodeURIComponent(id)}/orders`, {
        buyer_name: buyer.buyer_name.trim(),
        buyer_phone: buyer.buyer_phone.trim() || null,
        buyer_email: buyer.buyer_email.trim() || null,
        items,
      })
      const url = res.data.payment?.redirect_url
      if (url && /^https?:\/\//.test(url)) { window.location.assign(url); return }
      navigate(url || `/billetterie/commande/${res.data.order.token}`)
    } catch (e2) {
      fail(apiErrorMessage(e2, 'Impossible de finaliser la commande.'))
      load() // places restantes à jour
    } finally { setBusy(false) }
  }

  if (loading) return <Centered><span className="inline-block animate-spin h-8 w-8 border-2 border-violet-600 border-t-transparent rounded-full" /></Centered>
  if (!data) return <Centered><div className="text-4xl mb-3">🎟️</div><p className="text-gray-600">{err}</p><Link to="/billetterie" className="mt-4 inline-block text-sm font-semibold text-violet-700 hover:underline">Voir les événements en vente</Link></Centered>

  const { occasion: ev, ticket_types: types, payment } = data
  const cur = types[0]?.currency || 'CDF'
  const time = fmtTime(ev.starts_at)
  const closed = ev.closed
  const allSoldOut = types.length > 0 && types.every(t => t.sold_out)
  const place = [ev.location, ev.address].filter(Boolean).join(', ')

  return (
    <div className="min-h-screen bg-[#faf8ff] pb-28 lg:pb-12">
      {/* Bandeau : affiche floutée en fond */}
      <header className="relative overflow-hidden bg-[#1b1033] text-white">
        {ev.poster_url && <img src={ev.poster_url} alt="" aria-hidden className="absolute inset-0 w-full h-full object-cover scale-110 blur-2xl opacity-40" />}
        <div className="relative max-w-5xl mx-auto px-4 sm:px-6 pt-5 pb-8 sm:pb-12">
          <Link to="/billetterie" className="inline-flex items-center gap-1.5 text-sm text-white/75 hover:text-white">
            <Icon name="arrow_back" size={18} />Tous les événements
          </Link>
          <div className="mt-6 flex flex-col sm:flex-row gap-6 sm:items-end">
            <div className="w-40 sm:w-52 aspect-[4/5] rounded-2xl overflow-hidden shadow-2xl ring-1 ring-white/20 bg-gradient-to-br from-violet-600 via-fuchsia-600 to-amber-500 flex-shrink-0">
              {ev.poster_url
                ? <img src={ev.poster_url} alt={`Affiche — ${ev.name}`} className="w-full h-full object-cover" />
                : <div className="w-full h-full flex items-center justify-center"><Icon name="confirmation_number" size={56} className="text-white/40" /></div>}
            </div>
            <div className="min-w-0">
              {ev.organizer && <p className="text-xs font-semibold uppercase tracking-[0.18em] text-fuchsia-300">{ev.organizer}</p>}
              <h1 className="font-display text-3xl sm:text-4xl font-medium tracking-tight mt-1.5">{ev.name}</h1>
              <div className="mt-3 space-y-1.5 text-sm text-white/85">
                <p className="flex items-center gap-2"><Icon name="calendar_month" size={18} />{fmtLongDate(ev.date)}{time ? ` · ${time}` : ''}</p>
                {place && <p className="flex items-center gap-2"><Icon name="location_on" size={18} />{place}</p>}
              </div>
            </div>
          </div>
        </div>
      </header>

      <main className="max-w-5xl mx-auto px-4 sm:px-6 mt-6 grid lg:grid-cols-[minmax(0,1fr)_360px] gap-6 items-start">
        <div className="space-y-6 min-w-0">
          {ev.description && (
            <section className="bg-white rounded-3xl ring-1 ring-black/5 p-6">
              <h2 className="font-semibold text-gray-900 mb-2">À propos</h2>
              <p className="text-sm text-gray-600 leading-relaxed whitespace-pre-line">{ev.description}</p>
            </section>
          )}

          <section className="bg-white rounded-3xl ring-1 ring-black/5 p-6" aria-labelledby="billets">
            <h2 id="billets" className="font-semibold text-gray-900 mb-4">Billets</h2>
            {closed ? (
              <p className="text-center text-sm text-gray-500 py-6">La billetterie de cet événement est fermée.</p>
            ) : types.length === 0 ? (
              <p className="text-center text-sm text-gray-500 py-6">Aucun billet en vente pour le moment.</p>
            ) : (
              <div className="space-y-3">
                {allSoldOut && <p className="rounded-xl bg-gray-50 px-4 py-3 text-sm text-gray-600">Cet événement est complet.</p>}
                {types.map(t => {
                  const n = qty[t.id] || 0
                  return (
                    <div key={t.id} className={`rounded-2xl border p-4 transition-colors ${t.sold_out ? 'border-gray-100 bg-gray-50 opacity-60' : n > 0 ? 'border-violet-300 bg-violet-50/40' : 'border-gray-200'}`} data-testid="ticket-type">
                      <div className="flex items-center justify-between gap-3">
                        <div className="min-w-0">
                          <p className="font-semibold text-gray-900">{t.name}</p>
                          {t.description && <p className="text-xs text-gray-500 mt-0.5">{t.description}</p>}
                          <p className="text-sm font-bold text-violet-700 mt-1">{t.price_cents === 0 ? 'Gratuit' : money(t.price_cents, t.currency)}</p>
                          {t.remaining !== null && (
                            <p className={`text-[11px] mt-0.5 ${t.sold_out ? 'text-gray-500' : t.remaining <= 20 ? 'text-amber-700 font-medium' : 'text-gray-400'}`}>
                              {t.sold_out ? 'Complet' : t.remaining <= 20 ? `Plus que ${t.remaining} place(s)` : `${t.remaining} places restantes`}
                            </p>
                          )}
                        </div>
                        {!t.sold_out && (
                          <div className="flex items-center gap-2 flex-shrink-0">
                            <button type="button" onClick={() => setQ(t.id, n - 1)} disabled={n === 0} aria-label={`Retirer un billet ${t.name}`}
                              className="w-9 h-9 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold disabled:opacity-40">−</button>
                            <span className="w-6 text-center font-semibold tabular-nums" aria-live="polite">{n}</span>
                            <button type="button" onClick={() => setQ(t.id, n + 1)} aria-label={`Ajouter un billet ${t.name}`}
                              disabled={(t.remaining !== null && n >= t.remaining) || n >= 50}
                              className="w-9 h-9 rounded-full bg-violet-600 hover:bg-violet-700 text-white font-bold disabled:opacity-40">+</button>
                          </div>
                        )}
                      </div>
                    </div>
                  )
                })}
              </div>
            )}
          </section>
        </div>

        {/* Commande */}
        {!closed && types.length > 0 && !allSoldOut && (
          <form onSubmit={submit} className="bg-white rounded-3xl ring-1 ring-black/5 p-6 lg:sticky lg:top-6" id="commande" data-testid="checkout">
            <h2 className="font-semibold text-gray-900">Vos coordonnées</h2>
            <p className="text-xs text-gray-500 mt-0.5 mb-4">Vos e-billets vous sont envoyés sur WhatsApp et restent téléchargeables en ligne.</p>
            <div className="space-y-2.5">
              <input value={buyer.buyer_name} onChange={e => setBuyer(b => ({ ...b, buyer_name: e.target.value }))} autoComplete="name"
                placeholder="Nom complet *" aria-label="Nom complet" className={field} />
              <input value={buyer.buyer_phone} onChange={e => setBuyer(b => ({ ...b, buyer_phone: e.target.value }))} autoComplete="tel" inputMode="tel"
                placeholder="Numéro WhatsApp (+243…)" aria-label="Numéro WhatsApp" className={field} />
              <input value={buyer.buyer_email} onChange={e => setBuyer(b => ({ ...b, buyer_email: e.target.value }))} autoComplete="email" inputMode="email"
                placeholder="E-mail (facultatif)" aria-label="E-mail" className={field} />
            </div>

            <div className="mt-5 pt-4 border-t border-gray-100 space-y-1.5 text-sm">
              {types.filter(t => qty[t.id] > 0).map(t => (
                <div key={t.id} className="flex justify-between text-gray-600"><span>{qty[t.id]} × {t.name}</span><span className="tabular-nums">{money(qty[t.id] * t.price_cents, t.currency)}</span></div>
              ))}
              <div className="flex items-baseline justify-between pt-1">
                <span className="text-gray-500">Total</span>
                <span className="text-xl font-bold text-gray-900 tabular-nums" data-testid="checkout-total">{money(total, cur)}</span>
              </div>
            </div>

            {err && <p className="mt-3 text-sm text-red-600" role="alert">{err}</p>}

            <button type="submit" disabled={busy || count === 0} data-testid="checkout-submit"
              className="hidden lg:flex mt-4 w-full py-3.5 rounded-2xl text-white font-semibold bg-violet-600 hover:bg-violet-700 transition-colors disabled:opacity-50 items-center justify-center gap-2">
              {busy && <span className="animate-spin h-4 w-4 border-2 border-white border-t-transparent rounded-full" />}
              {payment?.online ? (total === 0 ? 'Réserver' : `Payer ${money(total, cur)}`) : 'Réserver mes billets'}
            </button>
            <PaymentNote payment={payment} />
          </form>
        )}
      </main>

      {/* Barre de paiement mobile */}
      {!closed && types.length > 0 && !allSoldOut && (
        <div className="lg:hidden fixed inset-x-0 bottom-0 z-20 bg-white/95 backdrop-blur border-t border-gray-200 px-4 py-3 flex items-center gap-3">
          <div className="min-w-0">
            <p className="text-[11px] text-gray-500">{count} billet(s)</p>
            <p className="font-bold text-gray-900 tabular-nums">{money(total, cur)}</p>
          </div>
          <button type="button" onClick={() => (count === 0 ? fail('Choisissez au moins un billet.') : document.getElementById('commande')?.requestSubmit())} disabled={busy}
            className="ml-auto flex-1 max-w-[220px] py-3 rounded-2xl text-white font-semibold bg-violet-600 hover:bg-violet-700 disabled:opacity-50 flex items-center justify-center gap-2" data-testid="checkout-submit-mobile">
            {busy && <span className="animate-spin h-4 w-4 border-2 border-white border-t-transparent rounded-full" />}
            {payment?.online && total > 0 ? 'Payer' : 'Réserver'}
          </button>
        </div>
      )}

      <p className="text-center text-[11px] text-gray-400 mt-10">Billetterie propulsée par Signiq</p>
    </div>
  )
}

function PaymentNote({ payment }) {
  if (!payment) return null
  return (
    <p className="mt-3 text-[11px] text-gray-500 flex items-start gap-1.5">
      <Icon name={payment.online ? 'lock' : 'info'} size={14} className="mt-px" />
      {payment.online
        ? <span>Paiement sécurisé : Mobile Money ou carte. Vos places sont réservées pendant le paiement.{payment.test_mode && <b className="text-amber-700"> Mode test — aucun débit réel.</b>}</span>
        : <span>Votre commande est réservée ; l’organisateur confirme le paiement, puis vos billets sont disponibles.</span>}
    </p>
  )
}

function Centered({ children }) {
  return (
    <div className="min-h-screen flex items-center justify-center bg-[#faf8ff] p-6">
      <div className="max-w-sm w-full bg-white rounded-3xl ring-1 ring-black/5 shadow-sm p-8 text-center">{children}</div>
    </div>
  )
}

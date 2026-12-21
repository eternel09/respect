import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import api, { apiErrorMessage, downloadFile } from '../../lib/axios'
import Icon from '../../components/ui/Icon'
import { fmtLongDate, fmtTime, money } from '../../lib/ticketing'

const STATUS = {
  pending:   { label: 'En attente de paiement', cls: 'text-amber-700 bg-amber-50', icon: 'hourglass_top' },
  paid:      { label: 'Payée',                  cls: 'text-emerald-700 bg-emerald-50', icon: 'check_circle' },
  cancelled: { label: 'Annulée',                cls: 'text-gray-600 bg-gray-100', icon: 'cancel' },
}

/** Temps restant « 12:34 » avant l'expiration de la réservation, ou null. */
function useCountdown(iso) {
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    if (!iso) return undefined
    const t = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(t)
  }, [iso])
  if (!iso) return null
  const s = Math.max(0, Math.floor((new Date(iso).getTime() - now) / 1000))
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`
}

/**
 * Suivi public d'une commande de billets (par jeton) : statut, événement,
 * paiement à finaliser (paiement en ligne) puis e-billets à télécharger.
 * Aucun compte requis. Se rafraîchit seul tant que le paiement est attendu.
 */
export default function BilletterieOrderPage() {
  const { token } = useParams()
  const navigate = useNavigate()
  const [data, setData] = useState(null)   // { order, occasion, payment }
  const [loading, setLoading] = useState(true)
  const [err, setErr] = useState(null)

  const load = useCallback(() => {
    api.get(`/public/orders/${token}`)
      .then(res => { setData(res.data); setErr(null) })
      .catch(e => setErr(apiErrorMessage(e, 'Commande introuvable.')))
      .finally(() => setLoading(false))
  }, [token])
  useEffect(load, [load])

  const pending = data?.order?.status === 'pending'
  useEffect(() => {
    if (!pending) return undefined
    const t = setInterval(load, 8000)
    return () => clearInterval(t)
  }, [pending, load])

  const left = useCountdown(pending && data?.payment?.online ? data.payment.expires_at : null)

  if (loading) return <Centered><span className="inline-block animate-spin h-8 w-8 border-2 border-violet-600 border-t-transparent rounded-full" /></Centered>
  if (!data) return <Centered><div className="text-4xl mb-3">🎟️</div><p className="text-gray-600">{err}</p></Centered>

  const { order, occasion: ev, payment } = data
  const st = STATUS[order.status] || STATUS.pending
  const paid = order.status === 'paid'
  const tickets = (order.tickets || []).filter(t => t.status !== 'void')
  const time = ev ? fmtTime(ev.starts_at) : null
  const goPay = () => {
    const url = payment?.checkout_url
    if (!url) return
    if (/^https?:\/\//.test(url)) window.location.assign(url)
    else navigate(url)
  }

  return (
    <div className="min-h-screen bg-[#faf8ff] py-8 px-4">
      <div className="w-full max-w-md mx-auto">
        <div className="bg-white rounded-3xl ring-1 ring-black/5 shadow-sm overflow-hidden" data-testid="order-page">
          {ev && (
            <div className="relative bg-[#1b1033] text-white px-6 py-5 overflow-hidden">
              {ev.poster_url && <img src={ev.poster_url} alt="" aria-hidden className="absolute inset-0 w-full h-full object-cover opacity-30 blur-sm scale-110" />}
              <div className="relative">
                <p className="font-semibold text-lg leading-snug">{ev.name}</p>
                <p className="text-sm text-white/80 mt-1">{fmtLongDate(ev.date)}{time ? ` · ${time}` : ''}</p>
                {(ev.location || ev.address) && <p className="text-sm text-white/70">{[ev.location, ev.address].filter(Boolean).join(', ')}</p>}
              </div>
            </div>
          )}

          <div className="p-6 text-center">
            <p className="text-[11px] font-bold uppercase tracking-[0.2em] text-violet-700">Commande {order.reference}</p>
            <div className={`inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold mt-3 ${st.cls}`} data-testid="order-status">
              <Icon name={st.icon} size={18} />{st.label}
            </div>

            <div className="mt-5 text-left space-y-1.5 text-sm">
              <Row k="Acheteur" v={order.buyer_name} />
              <Row k="Billets" v={`${tickets.length}`} />
              <Row k="Total" v={money(order.total_cents, order.currency)} />
            </div>

            <div className="my-5 h-px bg-gray-100" />

            {paid ? (
              <>
                <p className="text-sm text-gray-600 mb-3">Vos e-billets sont prêts. Présentez le QR à l’entrée{order.buyer_phone ? ' — ils vous sont aussi envoyés sur WhatsApp' : ''}.</p>
                <button onClick={() => downloadFile(`/download/orders/${token}/tickets`, `billets-${order.reference}.pdf`)}
                  className="w-full py-3.5 rounded-2xl text-white font-semibold bg-violet-600 hover:bg-violet-700 transition-colors flex items-center justify-center gap-2" data-testid="download-tickets">
                  <Icon name="download" size={18} />
                  Télécharger mes billets (PDF)
                </button>
                <div className="mt-4 space-y-2 text-left">
                  {tickets.map(t => (
                    <div key={t.id} className="flex items-center justify-between rounded-xl bg-gray-50 px-3.5 py-2 text-sm">
                      <span className="font-medium text-gray-800">{t.type_name}{t.holder_name ? ` — ${t.holder_name}` : ''}</span>
                      {t.status === 'used' && <span className="text-[11px] text-gray-400">déjà entré</span>}
                    </div>
                  ))}
                </div>
              </>
            ) : order.status === 'cancelled' ? (
              <>
                <p className="text-sm text-gray-500">
                  {payment?.expires_at && new Date(payment.expires_at) <= new Date() ? 'Le paiement n’a pas été finalisé à temps : la réservation a expiré et les places ont été remises en vente.' : 'Cette commande a été annulée (paiement non abouti ou annulation par l’organisateur).'}
                </p>
                {ev?.slug && <Link to={`/billetterie/${ev.slug}`} className="mt-4 inline-block text-sm font-semibold text-violet-700 hover:underline">Commander à nouveau</Link>}
              </>
            ) : payment?.online ? (
              <>
                <p className="text-sm text-gray-600">Vos places sont réservées. Finalisez le paiement pour recevoir vos billets.</p>
                {left && <p className="mt-2 text-xs text-gray-500">Réservation valable encore <b className="tabular-nums text-gray-800">{left}</b></p>}
                <button onClick={goPay} className="mt-4 w-full py-3.5 rounded-2xl text-white font-semibold bg-violet-600 hover:bg-violet-700 flex items-center justify-center gap-2" data-testid="resume-payment">
                  <Icon name="lock" size={18} />Payer {money(order.total_cents, order.currency)}
                </button>
                {payment.test_mode && <p className="mt-2 text-[11px] text-amber-700 font-medium">Mode test — aucun débit réel.</p>}
              </>
            ) : (
              <>
                <p className="text-sm text-gray-600">Votre commande est réservée. Vos billets seront disponibles ici
                  dès que l’organisateur aura confirmé le paiement — vous les recevrez aussi sur WhatsApp.</p>
                <button onClick={load} className="mt-4 text-sm text-violet-700 font-semibold underline hover:text-violet-800">Actualiser</button>
              </>
            )}
          </div>
        </div>
        <p className="text-center text-[11px] text-gray-400 mt-6">Gardez ce lien : il donne accès à vos billets. · <Link to="/billetterie" className="hover:underline">Billetterie Signiq</Link></p>
      </div>
    </div>
  )
}

function Row({ k, v }) {
  return <div className="flex justify-between"><span className="text-gray-500">{k}</span><span className="font-medium text-gray-800">{v}</span></div>
}

function Centered({ children }) {
  return (
    <div className="min-h-screen flex items-center justify-center bg-[#faf8ff] p-6">
      <div className="max-w-sm w-full bg-white rounded-2xl ring-1 ring-black/5 shadow-sm p-8 text-center">{children}</div>
    </div>
  )
}

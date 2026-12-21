import { useEffect, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import Icon from '../../components/ui/Icon'
import api, { apiErrorMessage } from '../../lib/axios'
import { money } from '../../lib/ticketing'

const METHODS = [
  ['mpesa', 'M-Pesa'],
  ['orange', 'Orange Money'],
  ['airtel', 'Airtel Money'],
  ['card', 'Carte bancaire'],
]

/**
 * Page de paiement de TEST : imite la page hébergée d'un agrégateur Mobile
 * Money / carte, sans aucun débit. « Payer » confirme la commande, « Simuler
 * un refus » l'annule. N'existe que si le mode test est activé côté serveur.
 */
export default function SandboxPaymentPage() {
  const { token } = useParams()
  const navigate = useNavigate()
  const [order, setOrder] = useState(null)
  const [err, setErr] = useState(null)
  const [method, setMethod] = useState('mpesa')
  const [phone, setPhone] = useState('')
  const [busy, setBusy] = useState(null)

  useEffect(() => {
    api.get(`/public/payments/sandbox/${token}`)
      .then(res => {
        if (res.data.status !== 'pending') navigate(`/billetterie/commande/${token}`, { replace: true })
        else setOrder(res.data)
      })
      .catch(e => setErr(apiErrorMessage(e, 'Paiement introuvable.')))
  }, [token, navigate])

  const complete = async (outcome) => {
    setBusy(outcome); setErr(null)
    try {
      await api.post(`/public/payments/sandbox/${token}`, { outcome })
      navigate(`/billetterie/commande/${token}`, { replace: true })
    } catch (e) { setErr(apiErrorMessage(e, 'Paiement impossible.')); setBusy(null) }
  }

  if (!order) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-slate-100 p-6">
        {err ? <p className="text-gray-600 text-center">{err}</p> : <span className="inline-block animate-spin h-8 w-8 border-2 border-slate-700 border-t-transparent rounded-full" />}
      </div>
    )
  }

  return (
    <div className="min-h-screen bg-slate-100 flex flex-col items-center px-4 py-8">
      <div className="w-full max-w-sm">
        <div className="rounded-xl bg-amber-100 text-amber-900 text-xs font-semibold px-3 py-2 text-center mb-4" role="note">
          MODE TEST — simulation de paiement, aucun débit réel
        </div>
        <div className="bg-white rounded-3xl shadow-sm ring-1 ring-black/5 overflow-hidden" data-testid="sandbox-payment">
          <div className="bg-slate-900 text-white px-6 py-5">
            <p className="text-xs text-white/60 flex items-center gap-1.5"><Icon name="lock" size={14} />Paiement sécurisé</p>
            <p className="text-3xl font-bold mt-2 tabular-nums">{money(order.total_cents, order.currency)}</p>
            <p className="text-sm text-white/70 mt-1">{order.event} · commande {order.reference}</p>
          </div>
          <div className="p-6">
            <p className="text-sm font-medium text-gray-700 mb-2">Moyen de paiement</p>
            <div className="grid grid-cols-2 gap-2">
              {METHODS.map(([k, l]) => (
                <button key={k} type="button" onClick={() => setMethod(k)} aria-pressed={method === k}
                  className={`rounded-xl border px-3 py-2.5 text-sm font-medium ${method === k ? 'border-slate-900 bg-slate-900 text-white' : 'border-gray-200 text-gray-700 hover:bg-gray-50'}`}>{l}</button>
              ))}
            </div>
            {method !== 'card' && (
              <input value={phone} onChange={e => setPhone(e.target.value)} inputMode="tel" placeholder="Numéro Mobile Money (simulé)"
                className="mt-3 w-full rounded-xl border border-gray-200 px-3.5 py-3 text-sm outline-none focus:ring-2 focus:ring-slate-400" />
            )}
            {err && <p className="mt-3 text-sm text-red-600">{err}</p>}
            <button onClick={() => complete('paid')} disabled={!!busy} data-testid="sandbox-pay"
              className="mt-5 w-full py-3.5 rounded-2xl text-white font-semibold bg-emerald-600 hover:bg-emerald-700 disabled:opacity-60 flex items-center justify-center gap-2">
              {busy === 'paid' && <span className="animate-spin h-4 w-4 border-2 border-white border-t-transparent rounded-full" />}
              Payer {money(order.total_cents, order.currency)}
            </button>
            <button onClick={() => complete('failed')} disabled={!!busy} data-testid="sandbox-fail"
              className="mt-2 w-full py-3 rounded-2xl text-sm font-medium text-gray-600 hover:bg-gray-100 disabled:opacity-60">
              Simuler un refus de paiement
            </button>
          </div>
        </div>
        <p className="text-center text-[11px] text-gray-400 mt-5">Le vrai agrégateur remplacera cette page dès que le compte marchand sera branché.</p>
      </div>
    </div>
  )
}

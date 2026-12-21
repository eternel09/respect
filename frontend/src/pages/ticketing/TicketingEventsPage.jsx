import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import AdminLayout from '../../components/AdminLayout'
import PageShell from '../../components/PageShell'
import Icon from '../../components/ui/Icon'
import api, { apiErrorMessage } from '../../lib/axios'
import { TICKETING_TYPES, fmtShortDate, money } from '../../lib/ticketing'
import { StatusPill } from './StatusPill'

const input = 'w-full px-3.5 py-2.5 rounded-xl text-sm bg-white border border-gray-200 focus:outline-none focus:ring-2 focus:ring-violet-500/30 focus:border-violet-500'

/** Billetterie — liste des événements de l'organisateur + création. */
export default function TicketingEventsPage() {
  const [events, setEvents] = useState(null)
  const [err, setErr] = useState(null)
  const [params, setParams] = useSearchParams()
  const creating = params.get('nouveau') === '1'
  const navigate = useNavigate()

  const load = useCallback(() => {
    api.get('/ticketing/events')
      .then(res => setEvents(res.data.data))
      .catch(e => setErr(apiErrorMessage(e, 'Chargement impossible.')))
  }, [])
  useEffect(load, [load])

  const upcoming = (events || []).filter(e => !e.past)
  const past = (events || []).filter(e => e.past)

  return (
    <AdminLayout>
      <PageShell title="Mes événements" subtitle="Créez un événement, ajoutez vos billets, publiez-le : il est en vente."
        actions={(
          <button onClick={() => setParams({ nouveau: '1' })} data-testid="new-event"
            className="inline-flex items-center gap-2 text-sm font-semibold text-white bg-violet-600 hover:bg-violet-700 rounded-xl px-4 py-2.5 shadow-lg shadow-violet-600/25">
            <Icon name="add" size={20} />Nouvel événement
          </button>
        )}>
        {err && <div className="mb-4 rounded-xl px-4 py-2.5 text-sm bg-red-50 text-red-600">{err}</div>}

        {events === null ? (
          !err && <div className="py-24 text-center"><span className="inline-block animate-spin h-7 w-7 border-2 border-violet-600 border-t-transparent rounded-full" /></div>
        ) : events.length === 0 ? (
          <div className="bg-white rounded-3xl ring-1 ring-black/5 shadow-sm p-10 text-center">
            <p className="text-gray-500">Aucun événement pour l’instant.</p>
            <button onClick={() => setParams({ nouveau: '1' })} className="mt-4 text-sm font-semibold text-violet-700 hover:underline">Créer mon premier événement</button>
          </div>
        ) : (
          <>
            <Grid events={upcoming} empty="Aucun événement à venir." />
            {past.length > 0 && (
              <>
                <h2 className="font-semibold text-gray-500 text-sm uppercase tracking-wide mt-10 mb-3">Terminés</h2>
                <Grid events={past} />
              </>
            )}
          </>
        )}
      </PageShell>

      {creating && <CreateEventModal onClose={() => setParams({})} onCreated={(id) => navigate(`/pro/billetterie/evenements/${id}`)} />}
    </AdminLayout>
  )
}

function Grid({ events, empty }) {
  if (events.length === 0) return empty ? <p className="text-sm text-gray-400">{empty}</p> : null
  return (
    <div className="grid sm:grid-cols-2 xl:grid-cols-3 gap-4">
      {events.map(ev => {
        const pct = ev.capacity ? Math.min(100, Math.round((ev.sold / ev.capacity) * 100)) : null
        return (
          <Link key={ev.id} to={`/pro/billetterie/evenements/${ev.id}`} data-testid="event-card"
            className="group bg-white rounded-2xl ring-1 ring-black/5 shadow-sm overflow-hidden hover:shadow-lg hover:-translate-y-0.5 transition-all">
            <div className="relative aspect-[16/9] bg-gradient-to-br from-violet-600 via-fuchsia-600 to-amber-500">
              {ev.poster_url
                ? <img src={ev.poster_url} alt="" className="absolute inset-0 w-full h-full object-cover" loading="lazy" />
                : <span className="absolute inset-0 flex items-center justify-center"><Icon name="confirmation_number" size={56} className="text-white/35" /></span>}
              <span className="absolute top-3 left-3"><StatusPill ev={ev} /></span>
            </div>
            <div className="p-4">
              <p className="font-semibold text-gray-900 truncate group-hover:text-violet-700">{ev.name}</p>
              <p className="text-xs text-gray-500 mt-0.5 truncate">{fmtShortDate(ev.date)}{ev.location ? ` · ${ev.location}` : ''}</p>
              <div className="mt-3 flex items-end justify-between gap-3">
                <div className="min-w-0 flex-1">
                  <p className="text-xs text-gray-500">{ev.sold} vendu(s){ev.capacity ? ` / ${ev.capacity}` : ''}</p>
                  <div className="mt-1 h-1.5 rounded-full bg-gray-100 overflow-hidden">
                    <div className="h-full bg-violet-500 rounded-full" style={{ width: `${pct ?? (ev.sold ? 100 : 0)}%`, opacity: pct === null ? 0.35 : 1 }} />
                  </div>
                </div>
                <p className="text-sm font-bold text-gray-900 tabular-nums whitespace-nowrap">{money(ev.revenue, ev.currency)}</p>
              </div>
              {ev.categories === 0 && <p className="mt-3 text-[11px] font-medium text-amber-700">Ajoutez vos catégories de billets pour publier.</p>}
            </div>
          </Link>
        )
      })}
    </div>
  )
}

function CreateEventModal({ onClose, onCreated }) {
  const [form, setForm] = useState({ name: '', type: 'concert', date: '', time: '', location: '', address: '', description: '' })
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState(null)
  const set = (k, v) => setForm(f => ({ ...f, [k]: v }))

  const submit = async (e) => {
    e.preventDefault()
    setErr(null)
    if (!form.name.trim() || !form.date) { setErr('Le nom et la date sont obligatoires.'); return }
    setBusy(true)
    try {
      const res = await api.post('/occasions', {
        name: form.name.trim(), type: form.type, date: form.date,
        starts_at: form.time ? `${form.date}T${form.time}` : null,
        location: form.location.trim() || null, address: form.address.trim() || null,
        description: form.description.trim() || null,
        features: ['ticketing'],
      })
      onCreated(res.data.id)
    } catch (e2) {
      setErr(apiErrorMessage(e2, 'Création impossible.'))
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" onClick={onClose}>
      <form onSubmit={submit} onClick={e => e.stopPropagation()} className="w-full max-w-lg bg-white rounded-3xl shadow-xl p-6 max-h-[92vh] overflow-y-auto" data-testid="create-event">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold text-gray-900">Nouvel événement</h2>
          <button type="button" onClick={onClose} className="text-gray-400 hover:text-gray-700" aria-label="Fermer"><Icon name="close" size={22} /></button>
        </div>
        {err && <div className="mb-3 px-3 py-2 rounded-lg text-sm bg-red-50 text-red-600">{err}</div>}
        <div className="space-y-3">
          <div><label className="block text-sm font-medium text-gray-700 mb-1">Nom de l’événement</label>
            <input className={input} value={form.name} onChange={e => set('name', e.target.value)} placeholder="Concert de fin d’année" autoFocus maxLength={200} /></div>
          <div className="grid grid-cols-2 gap-3">
            <div><label className="block text-sm font-medium text-gray-700 mb-1">Type</label>
              <select className={input} value={form.type} onChange={e => set('type', e.target.value)}>
                {Object.entries(TICKETING_TYPES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
              </select></div>
            <div><label className="block text-sm font-medium text-gray-700 mb-1">Date</label>
              <input type="date" className={input} value={form.date} onChange={e => set('date', e.target.value)} /></div>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div><label className="block text-sm font-medium text-gray-700 mb-1">Heure <span className="text-gray-400 font-normal">(opt.)</span></label>
              <input type="time" className={input} value={form.time} onChange={e => set('time', e.target.value)} /></div>
            <div><label className="block text-sm font-medium text-gray-700 mb-1">Lieu</label>
              <input className={input} value={form.location} onChange={e => set('location', e.target.value)} placeholder="Salle, stade…" maxLength={200} /></div>
          </div>
          <div><label className="block text-sm font-medium text-gray-700 mb-1">Adresse <span className="text-gray-400 font-normal">(opt.)</span></label>
            <input className={input} value={form.address} onChange={e => set('address', e.target.value)} placeholder="Avenue, commune, ville" maxLength={255} /></div>
          <div><label className="block text-sm font-medium text-gray-700 mb-1">Présentation <span className="text-gray-400 font-normal">(opt.)</span></label>
            <textarea className={input} rows={3} value={form.description} onChange={e => set('description', e.target.value)} maxLength={1000}
              placeholder="Artistes, programme, informations pratiques…" /></div>
        </div>
        <div className="flex gap-3 pt-5">
          <button type="button" onClick={onClose} className="flex-1 py-2.5 rounded-xl text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200">Annuler</button>
          <button type="submit" disabled={busy} className="flex-1 py-2.5 rounded-xl text-sm font-semibold text-white bg-violet-600 hover:bg-violet-700 disabled:opacity-60 flex items-center justify-center gap-2">
            {busy && <span className="animate-spin h-4 w-4 border-2 border-white border-t-transparent rounded-full" />}
            Créer et ajouter les billets
          </button>
        </div>
      </form>
    </div>
  )
}

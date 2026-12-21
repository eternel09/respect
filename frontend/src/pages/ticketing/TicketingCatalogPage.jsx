import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import Icon from '../../components/ui/Icon'
import api, { apiErrorMessage } from '../../lib/axios'
import { TICKETING_TYPES, fmtTime, money } from '../../lib/ticketing'

/**
 * Billetterie — catalogue public : tous les événements en vente, recherche
 * par nom ou lieu, filtre par type. Aucun compte requis.
 */
export default function TicketingCatalogPage() {
  const [params, setParams] = useSearchParams()
  const q = params.get('q') || ''
  const type = params.get('type') || ''
  const page = Number(params.get('page') || 1)
  const [search, setSearch] = useState(q)
  const [data, setData] = useState(null)
  const [err, setErr] = useState(null)

  useEffect(() => {
    let alive = true
    api.get('/public/ticketing/events', { params: { q: q || undefined, type: type || undefined, page } })
      .then(res => { if (alive) { setData(res.data); setErr(null) } })
      .catch(e => { if (alive) setErr(apiErrorMessage(e, 'Catalogue indisponible.')) })
    return () => { alive = false }
  }, [q, type, page])

  useEffect(() => { document.title = 'Billetterie · Signiq' }, [])

  const update = (next) => {
    const p = { q, type, ...next }
    setParams(Object.fromEntries(Object.entries(p).filter(([, v]) => v && v !== 1)))
  }

  return (
    <div className="min-h-screen bg-[#faf8ff]">
      {/* En-tête */}
      <header className="relative overflow-hidden bg-[#1b1033] text-white">
        <div className="absolute -top-24 -right-24 w-96 h-96 rounded-full bg-fuchsia-500/30 blur-3xl" aria-hidden />
        <div className="absolute -bottom-32 -left-20 w-96 h-96 rounded-full bg-violet-500/30 blur-3xl" aria-hidden />
        <div className="relative max-w-6xl mx-auto px-4 sm:px-6 pt-6 pb-12 sm:pb-16">
          <div className="flex items-center gap-2 text-sm font-semibold">
            <span className="w-8 h-8 rounded-lg bg-white/10 flex items-center justify-center"><Icon name="confirmation_number" size={18} /></span>
            Signiq <span className="text-white/50 font-normal">Billetterie</span>
          </div>
          <h1 className="font-display text-3xl sm:text-5xl font-medium tracking-tight mt-10 max-w-2xl">Vos prochaines sorties, billet en poche.</h1>
          <p className="text-white/70 mt-3 max-w-xl">Concerts, galas, conférences : réservez en ligne et recevez vos e-billets QR sur WhatsApp.</p>
          <form onSubmit={e => { e.preventDefault(); update({ q: search.trim(), page: 1 }) }} className="mt-7 flex gap-2 max-w-xl">
            <label className="relative flex-1">
              <span className="sr-only">Rechercher un événement</span>
              <Icon name="search" size={20} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
              <input value={search} onChange={e => setSearch(e.target.value)} placeholder="Artiste, événement, ville…"
                className="w-full rounded-2xl bg-white text-gray-900 pl-11 pr-4 py-3.5 text-sm outline-none focus:ring-4 focus:ring-fuchsia-400/40" data-testid="catalog-search" />
            </label>
            <button className="rounded-2xl bg-fuchsia-500 hover:bg-fuchsia-400 px-5 text-sm font-semibold">Chercher</button>
          </form>
        </div>
      </header>

      <main className="relative z-10 max-w-6xl mx-auto px-4 sm:px-6 -mt-5 pb-16">
        {/* Filtres */}
        <div className="flex gap-2 overflow-x-auto pb-2 -mx-1 px-1" role="group" aria-label="Type d’événement">
          {[['', 'Tout'], ...Object.entries(TICKETING_TYPES)].map(([k, l]) => (
            <button key={k} onClick={() => update({ type: k, page: 1 })} aria-pressed={type === k}
              className={`whitespace-nowrap rounded-full px-4 py-2 text-sm font-medium shadow-sm ring-1 transition-colors ${type === k ? 'bg-violet-600 text-white ring-violet-600' : 'bg-white text-gray-700 ring-black/5 hover:bg-violet-50'}`}>
              {l}
            </button>
          ))}
        </div>

        {err && <p className="mt-8 text-center text-red-600 text-sm">{err}</p>}

        {!data ? (
          !err && <div className="py-24 text-center"><span className="inline-block animate-spin h-8 w-8 border-2 border-violet-600 border-t-transparent rounded-full" /></div>
        ) : data.data.length === 0 ? (
          <div className="mt-10 bg-white rounded-3xl ring-1 ring-black/5 p-10 text-center">
            <div className="text-4xl">🎟️</div>
            <p className="text-gray-600 mt-3">{q || type ? 'Aucun événement ne correspond à votre recherche.' : 'Aucun événement en vente pour le moment. Revenez bientôt !'}</p>
            {(q || type) && <button onClick={() => { setSearch(''); setParams({}) }} className="mt-4 text-sm font-semibold text-violet-700 hover:underline">Voir tous les événements</button>}
          </div>
        ) : (
          <>
            <p className="text-sm text-gray-500 mt-6 mb-3">{data.meta.total} événement(s) en vente</p>
            <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3" data-testid="catalog-grid">
              {data.data.map(ev => <EventCard key={ev.slug} ev={ev} />)}
            </div>
            {data.meta.last_page > 1 && (
              <div className="flex items-center justify-center gap-3 mt-10">
                <button disabled={page <= 1} onClick={() => update({ page: page - 1 })} className="rounded-xl bg-white ring-1 ring-black/5 px-4 py-2 text-sm font-medium disabled:opacity-40">Précédent</button>
                <span className="text-sm text-gray-500">Page {page} / {data.meta.last_page}</span>
                <button disabled={page >= data.meta.last_page} onClick={() => update({ page: page + 1 })} className="rounded-xl bg-white ring-1 ring-black/5 px-4 py-2 text-sm font-medium disabled:opacity-40">Suivant</button>
              </div>
            )}
          </>
        )}
      </main>

      <footer className="text-center text-xs text-gray-400 pb-8">
        Organisateur ? <Link to="/register?module=billetterie" className="font-semibold text-violet-700 hover:underline">Vendez vos billets avec Signiq</Link>
      </footer>
    </div>
  )
}

function EventCard({ ev }) {
  const d = new Date(`${ev.date}T00:00:00`)
  const time = fmtTime(ev.starts_at)
  return (
    <Link to={`/billetterie/${ev.slug}`} className="group bg-white rounded-3xl ring-1 ring-black/5 shadow-sm overflow-hidden hover:shadow-xl hover:-translate-y-1 transition-all" data-testid="catalog-card">
      <div className="relative aspect-[4/3] bg-gradient-to-br from-violet-700 via-fuchsia-600 to-amber-500">
        {ev.poster_url
          ? <img src={ev.poster_url} alt="" loading="lazy" className="absolute inset-0 w-full h-full object-cover group-hover:scale-[1.03] transition-transform duration-500" />
          : <span className="absolute inset-0 flex items-center justify-center"><Icon name="confirmation_number" size={64} className="text-white/30" /></span>}
        <div className="absolute top-3 left-3 rounded-2xl bg-white/95 backdrop-blur px-3 py-1.5 text-center leading-none shadow">
          <span className="block text-lg font-bold text-gray-900">{d.getDate()}</span>
          <span className="block text-[10px] font-semibold uppercase text-violet-700 mt-0.5">{d.toLocaleDateString('fr-FR', { month: 'short' }).replace('.', '')}</span>
        </div>
        {ev.sold_out && <span className="absolute top-3 right-3 rounded-full bg-gray-900/85 text-white text-[11px] font-semibold px-2.5 py-1">Complet</span>}
        {ev.few_left && <span className="absolute top-3 right-3 rounded-full bg-amber-400 text-gray-900 text-[11px] font-semibold px-2.5 py-1">Dernières places</span>}
      </div>
      <div className="p-5">
        <h2 className="font-semibold text-gray-900 text-lg leading-snug line-clamp-2 group-hover:text-violet-700">{ev.name}</h2>
        <p className="text-sm text-gray-500 mt-1.5 flex items-center gap-1.5">
          <Icon name="schedule" size={16} />
          {d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' })}{time ? ` · ${time}` : ''}
        </p>
        {ev.location && <p className="text-sm text-gray-500 mt-1 flex items-center gap-1.5 truncate"><Icon name="location_on" size={16} />{ev.location}</p>}
        <div className="mt-4 flex items-center justify-between">
          <span className="text-xs text-gray-400 truncate">{ev.organizer}</span>
          <span className="text-sm font-bold text-violet-700 whitespace-nowrap">
            {ev.price_from === 0 ? 'Gratuit' : ev.price_from != null ? `Dès ${money(ev.price_from, ev.currency)}` : ''}
          </span>
        </div>
      </div>
    </Link>
  )
}

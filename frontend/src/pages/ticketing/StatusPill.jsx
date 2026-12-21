/** Pastille d'état d'un événement billetterie : en vente, brouillon, terminé. */
export function StatusPill({ ev }) {
  const [label, cls] = ev.past ? ['Terminé', 'bg-gray-100 text-gray-500']
    : ev.published ? ['En vente', 'bg-emerald-50 text-emerald-700']
    : ['Brouillon', 'bg-amber-50 text-amber-700']
  return <span className={`text-[10px] font-semibold rounded-full px-2 py-0.5 whitespace-nowrap ${cls}`}>{label}</span>
}

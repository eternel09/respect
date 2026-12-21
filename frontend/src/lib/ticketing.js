// Billetterie autonome — utilitaires partagés (espace pro + vitrine publique).

/** Montant en centimes → « 12 500 CDF » (sans décimales inutiles). */
// L'espace fine insécable de fr-FR (U+202F) disparaît dans certaines polices en
// grande taille (« 4535000 ») : on la remplace par une espace insécable normale.
export const money = (cents, cur = 'CDF') =>
  `${(Number(cents || 0) / 100).toLocaleString('fr-FR', { maximumFractionDigits: 2 }).replace(/\u202f/g, '\u00a0')}\u00a0${cur}`

/** Montant compact pour les axes / tuiles : « 1,2 M », « 350 k ». */
export const moneyShort = (cents) => {
  const v = Number(cents || 0) / 100
  if (v >= 1e6) return `${(v / 1e6).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} M`
  if (v >= 1e3) return `${(v / 1e3).toLocaleString('fr-FR', { maximumFractionDigits: 0 })} k`
  return v.toLocaleString('fr-FR')
}

export const fmtDay = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' })
export const fmtLongDate = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
export const fmtShortDate = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('fr-FR', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
// Heure telle que saisie par l'organisateur (lue dans l'ISO, sans conversion de fuseau).
export const fmtTime = (iso) => {
  const m = iso && /T(\d{2}):(\d{2})/.exec(iso)
  return m ? `${m[1]}h${m[2]}` : null
}

/** Lien public d'un événement : adresse lisible si publié, sinon numéro. */
export const publicEventPath = (ev) => `/billetterie/${ev.published && ev.slug ? ev.slug : ev.id}`

export const ORDER_STATUS = {
  pending:   { label: 'En attente', cls: 'bg-amber-50 text-amber-700' },
  paid:      { label: 'Payée',      cls: 'bg-emerald-50 text-emerald-700' },
  cancelled: { label: 'Annulée',    cls: 'bg-gray-100 text-gray-500' },
}

// Types d'événement proposés par la billetterie (clés du backend).
export const TICKETING_TYPES = {
  concert: 'Concert',
  gala: 'Gala / soirée',
  ceremonie: 'Conférence / cérémonie',
  autre: 'Autre',
}

import { useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import SelecteurProduit from '@/components/SelecteurProduit';
import SelecteurTiers from '@/components/SelecteurTiers';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import { useT } from '@/lib/langue';
import { useConfirmer } from '@/components/Confirmation';

interface CategorieTarifaire {
    id: number;
    name: string;
    description: string | null;
    is_default: boolean;
    tarifs_count: number;
}

interface Conditionnement {
    id: number;
    nom: string;
    quantite_base: number;
    barcode: string | null;
    is_default: boolean;
}

interface LigneTarif {
    id: number;
    categorie_tarifaire_id: number | null;
    categorie: string | null;
    tiers_id: number | null;
    client: string | null;
    quantite_min: number;
    prix: string;
}

const errMsg = (err: any, fallback: string): string => {
    const messages = err?.response?.data?.errors;
    if (messages) return (Object.values(messages).flat() as string[]).join(' ');
    return err?.response?.data?.message ?? fallback;
};

export default function Tarifs() {
    const t = useT();
    const confirmer = useConfirmer();
    const queryClient = useQueryClient();
    const [error, setError] = useState<string | null>(null);
    const [produitId, setProduitId] = useState<string>('');

    /* --- Catégories tarifaires --- */
    const [nom, setNom] = useState('');
    const [parDefaut, setParDefaut] = useState(false);

    const { data: categories } = useQuery({
        queryKey: ['categories-tarifaires'],
        queryFn: async () =>
            (await api.get<{ data: CategorieTarifaire[] }>('/categories-tarifaires')).data.data,
    });

    // L'article se CHERCHE (SelecteurProduit) : la liste chargée d'avance
    // s'arrêtait aux 500 premiers, et les suivants n'avaient pas de grille.

    const { data: grille } = useQuery({
        queryKey: ['produit-tarifs', produitId],
        queryFn: async () =>
            (await api.get<{ data: LigneTarif[]; prix_catalogue: string }>(`/produits/${produitId}/tarifs`)).data,
        enabled: produitId !== '',
    });

    const creerCategorie = useMutation({
        mutationFn: () => api.post('/categories-tarifaires', { name: nom, is_default: parDefaut }),
        onSuccess: () => {
            setNom('');
            setParDefaut(false);
            setError(null);
            queryClient.invalidateQueries({ queryKey: ['categories-tarifaires'] });
        },
        onError: (err) => setError(errMsg(err, 'Création impossible.')),
    });

    // Le ✕ part avec son niveau : le focus irait sur <body>. Le titre de la
    // section, lui, reste.
    const titreNiveaux = useRef<HTMLHeadingElement>(null);

    const supprimerCategorie = useMutation({
        mutationFn: (id: number) => api.delete(`/categories-tarifaires/${id}`),
        onSuccess: () => {
            setError(null);
            queryClient.invalidateQueries({ queryKey: ['categories-tarifaires'] });
            titreNiveaux.current?.focus();
        },
        onError: (err) => setError(errMsg(err, 'Suppression impossible.')),
    });

    // Les prix du niveau tombent avec lui (cascade) et ses clients repassent
    // au prix catalogue : ce que window.confirm résumait en « et ses prix ».
    const demanderSuppressionCategorie = async (c: CategorieTarifaire) => {
        const oui = await confirmer({
            titre: t('Supprimer le niveau « {nom} » ?', { nom: c.name }),
            message:
                c.tarifs_count === 0
                    ? t('Les clients rattachés à ce niveau repassent au prix catalogue. La suppression est définitive.')
                    : t(
                          'Ses prix ({n}) sont supprimés avec lui, et les clients rattachés à ce niveau repassent au prix catalogue. La suppression est définitive.',
                          { n: c.tarifs_count },
                      ),
            action: t('Supprimer'),
            danger: true,
        });
        if (oui) supprimerCategorie.mutate(c.id);
    };

    /* --- Lignes de tarif --- */
    const [cible, setCible] = useState(''); // "cat:3" ou "cli:7"
    // Les niveaux tiennent dans une liste ; les clients non (ils étaient
    // tronqués à 300). Le choix se fait donc en deux temps : le GENRE de cible,
    // puis le niveau dans sa liste ou le client par recherche. `cible` garde
    // son format « genre:id », que l'enregistrement sait déjà lire.
    const [genreCible, setGenreCible] = useState<'cat' | 'cli'>('cat');
    const [qteMin, setQteMin] = useState('1');
    const [prix, setPrix] = useState('');

    const ajouterTarif = useMutation({
        mutationFn: () => {
            const [genre, id] = cible.split(':');
            return api.post(`/produits/${produitId}/tarifs`, {
                categorie_tarifaire_id: genre === 'cat' ? Number(id) : null,
                tiers_id: genre === 'cli' ? Number(id) : null,
                quantite_min: Number(qteMin),
                prix: Number(prix),
            });
        },
        onSuccess: () => {
            setPrix('');
            setQteMin('1');
            setError(null);
            queryClient.invalidateQueries({ queryKey: ['produit-tarifs', produitId] });
        },
        onError: (err) => setError(errMsg(err, 'Ajout du tarif impossible.')),
    });

    const supprimerTarif = useMutation({
        mutationFn: (id: number) => api.delete(`/tarifs/${id}`),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['produit-tarifs', produitId] }),
    });

    /* --- Conditionnements (carton, palette) --- */
    const [condNom, setCondNom] = useState('');
    const [condQte, setCondQte] = useState('');
    const [condBarcode, setCondBarcode] = useState('');

    const { data: conditionnements } = useQuery({
        queryKey: ['produit-conditionnements', produitId],
        queryFn: async () =>
            (await api.get<{ data: Conditionnement[] }>(`/produits/${produitId}/conditionnements`)).data.data,
        enabled: produitId !== '',
    });

    const rafraichirCond = () =>
        queryClient.invalidateQueries({ queryKey: ['produit-conditionnements', produitId] });

    const ajouterConditionnement = useMutation({
        mutationFn: () =>
            api.post(`/produits/${produitId}/conditionnements`, {
                nom: condNom,
                quantite_base: Number(condQte),
                barcode: condBarcode || null,
            }),
        onSuccess: () => {
            setCondNom('');
            setCondQte('');
            setCondBarcode('');
            setError(null);
            rafraichirCond();
        },
        onError: (err) => setError(errMsg(err, 'Ajout du conditionnement impossible.')),
    });

    const supprimerConditionnement = useMutation({
        mutationFn: (id: number) => api.delete(`/conditionnements/${id}`),
        onSuccess: rafraichirCond,
    });

    const champ = 'rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none';

    return (
        <div className="space-y-4">
            {/* Région toujours là, seul son texte change : une région qui naît
                avec son message n'est pas lue partout (VoiceOver). Après une
                confirmation, le focus est loin d'ici. Vide, `empty:m-0` lui ôte
                l'écart de space-y. */}
            <div role="alert" className="empty:m-0">
                {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
            </div>

            {/* Catégories tarifaires */}
            <section className="rounded-xl bg-white p-5 shadow-sm">
                <h2 ref={titreNiveaux} tabIndex={-1} className="font-medium text-slate-900 focus:outline-none">
                    {t('Niveaux de tarif')}
                </h2>
                <p className="mt-1 text-sm text-slate-500">
                    Créez vos niveaux — par exemple <strong>Gros</strong>, <strong>Demi-gros</strong> et{' '}
                    <strong>{t('Détail')}</strong>. Le niveau par défaut s'applique aux clients qui n'en ont pas.
                </p>

                <div className="mt-4 flex flex-wrap items-center gap-3">
                    <input
                        value={nom}
                        onChange={(e) => setNom(e.target.value)}
                        placeholder={t('Nom du niveau')}
                        className={champ}
                    />
                    <label className="flex items-center gap-2 text-sm text-slate-600">
                        <input
                            type="checkbox"
                            checked={parDefaut}
                            onChange={(e) => setParDefaut(e.target.checked)}
                            className="rounded border-slate-300"
                        />
                        {t('Par défaut')}
                    </label>
                    <button
                        onClick={() => creerCategorie.mutate()}
                        disabled={!nom || creerCategorie.isPending}
                        className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-50"
                    >
                        {t('Ajouter')}
                    </button>
                </div>

                <div className="mt-4 flex flex-wrap gap-2">
                    {(categories ?? []).map((c) => (
                        <span
                            key={c.id}
                            className={`flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm ${
                                c.is_default
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                    : 'border-slate-200 text-slate-700'
                            }`}
                        >
                            {c.name}
                            {c.is_default && <span className="text-xs text-emerald-600">{t('défaut')}</span>}
                            <span className="text-xs text-slate-400">{c.tarifs_count} prix</span>
                            <button
                                type="button"
                                onClick={() => demanderSuppressionCategorie(c)}
                                aria-label={t('Supprimer le niveau « {nom} »', { nom: c.name })}
                                className="text-slate-300 transition hover:text-red-500"
                            >
                                <span aria-hidden>✕</span>
                            </button>
                        </span>
                    ))}
                    {(categories ?? []).length === 0 && (
                        <span className="text-sm text-slate-400">{t('Aucun niveau. Commencez par en créer un.')}</span>
                    )}
                </div>
            </section>

            {/* Grille par article */}
            <section className="rounded-xl bg-white p-5 shadow-sm">
                <h2 className="font-medium text-slate-900">{t('Prix par article')}</h2>
                <p className="mt-1 text-sm text-slate-500">
                    Choisissez un article, puis fixez son prix par niveau ou pour un client précis. La{' '}
                    <strong>{t('quantité minimum')}</strong> crée un palier dégressif.
                </p>

                <SelecteurProduit
                    className="mt-4 w-full max-w-md"
                    value={produitId === '' ? null : Number(produitId)}
                    onChange={(choisi) => setProduitId(choisi === null ? '' : String(choisi))}
                    placeholder={t('Choisir un article…')}
                    aria-label={t('Article')}
                />


                {produitId !== '' && grille && (
                    <>
                        <div className="mt-4 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-600">
                            Prix catalogue : <strong>{formatMAD(grille.prix_catalogue)}</strong> — appliqué quand aucun
                            tarif ne correspond.
                        </div>

                        <div className="mt-3 flex flex-wrap items-end gap-3">
                            <div className="min-w-0 max-w-full">
                                <label htmlFor="tarif-cible" className="mb-1 block text-xs text-slate-500">
                                    {t('Pour')}
                                </label>
                                <div className="flex flex-wrap gap-2">
                                    <select
                                        value={genreCible}
                                        onChange={(e) => {
                                            setGenreCible(e.target.value as 'cat' | 'cli');
                                            setCible('');
                                        }}
                                        aria-label={t('Type de cible du tarif')}
                                        className={champ}
                                    >
                                        <option value="cat">{t('Niveau de tarif')}</option>
                                        <option value="cli">{t('Client précis')}</option>
                                    </select>
                                    {genreCible === 'cat' ? (
                                        <select
                                            id="tarif-cible"
                                            value={cible}
                                            onChange={(e) => setCible(e.target.value)}
                                            className={champ}
                                        >
                                            <option value="">{t('Choisir…')}</option>
                                            {(categories ?? []).map((c) => (
                                                <option key={`cat-${c.id}`} value={`cat:${c.id}`}>
                                                    {c.name}
                                                </option>
                                            ))}
                                        </select>
                                    ) : (
                                        <SelecteurTiers
                                            id="tarif-cible"
                                            type="client"
                                            className="w-64 max-w-full"
                                            value={cible.startsWith('cli:') ? Number(cible.slice(4)) : null}
                                            onChange={(choisi) => setCible(choisi === null ? '' : `cli:${choisi}`)}
                                            placeholder={t('Rechercher un client…')}
                                        />
                                    )}
                                </div>
                            </div>
                            <div>
                                <label className="mb-1 block text-xs text-slate-500">{t('À partir de (qté)')}</label>
                                <input
                                    type="number"
                                    min="0.001"
                                    step="any"
                                    value={qteMin}
                                    onChange={(e) => setQteMin(e.target.value)}
                                    className={`w-32 ${champ}`}
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs text-slate-500">{t('Prix unitaire HT')}</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    value={prix}
                                    onChange={(e) => setPrix(e.target.value)}
                                    className={`w-36 ${champ}`}
                                />
                            </div>
                            <button
                                onClick={() => ajouterTarif.mutate()}
                                disabled={!cible || !prix || ajouterTarif.isPending}
                                className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-50"
                            >
                                {t('Enregistrer le prix')}
                            </button>
                        </div>

                        <div className="mt-5 overflow-x-auto rounded-lg border border-slate-200">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                    <tr>
                                        <th className="px-4 py-2">{t('Pour')}</th>
                                        <th className="px-4 py-2 text-right">{t('À partir de')}</th>
                                        <th className="px-4 py-2 text-right">{t('Prix HT')}</th>
                                        <th className="px-4 py-2" />
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {grille.data.length === 0 && (
                                        <tr>
                                            <td colSpan={4} className="px-4 py-6 text-center text-slate-400">
                                                {t('Aucun tarif : cet article se vend au prix catalogue.')}
                                            </td>
                                        </tr>
                                    )}
                                    {grille.data.map((ligne) => (
                                        <tr key={ligne.id} className="hover:bg-slate-50">
                                            <td className="px-4 py-2">
                                                {ligne.client ? (
                                                    <span className="rounded bg-indigo-100 px-1.5 py-0.5 text-xs text-indigo-700">
                                                        {ligne.client}
                                                    </span>
                                                ) : (
                                                    <span className="rounded bg-emerald-100 px-1.5 py-0.5 text-xs text-emerald-700">
                                                        {ligne.categorie}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2 text-right tabular-nums text-slate-600">
                                                {ligne.quantite_min}
                                            </td>
                                            <td className="px-4 py-2 text-right font-medium tabular-nums text-slate-800">
                                                {formatMAD(ligne.prix)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                <button
                                                    onClick={() => supprimerTarif.mutate(ligne.id)}
                                                    className="text-xs text-slate-400 hover:text-red-600"
                                                >
                                                    {t('Supprimer')}
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}
            </section>

            {/* Conditionnements de l'article sélectionné */}
            {produitId !== '' && (
                <section className="rounded-xl bg-white p-5 shadow-sm">
                    <h2 className="font-medium text-slate-900">{t('Conditionnements')}</h2>
                    <p className="mt-1 text-sm text-slate-500">
                        Vendez au carton ou à la palette : le stock reste tenu à l'unité. Un code-barres par colis
                        permet de le scanner en caisse.
                    </p>

                    <div className="mt-4 flex flex-wrap items-end gap-3">
                        <div>
                            <label className="mb-1 block text-xs text-slate-500">{t('Nom')}</label>
                            <input
                                value={condNom}
                                onChange={(e) => setCondNom(e.target.value)}
                                placeholder={t('Carton de 12')}
                                className={champ}
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs text-slate-500">{t('Contient (unités)')}</label>
                            <input
                                type="number"
                                step="any"
                                min="0.001"
                                value={condQte}
                                onChange={(e) => setCondQte(e.target.value)}
                                className={`w-32 ${champ}`}
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs text-slate-500">{t('Code-barres (optionnel)')}</label>
                            <input
                                value={condBarcode}
                                onChange={(e) => setCondBarcode(e.target.value)}
                                className={champ}
                            />
                        </div>
                        <button
                            onClick={() => ajouterConditionnement.mutate()}
                            disabled={!condNom || !condQte || ajouterConditionnement.isPending}
                            className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-50"
                        >
                            {t('Ajouter')}
                        </button>
                    </div>

                    <div className="mt-4 flex flex-wrap gap-2">
                        {(conditionnements ?? []).map((c) => (
                            <span
                                key={c.id}
                                className="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-1.5 text-sm text-slate-700"
                            >
                                <strong>{c.nom}</strong>
                                <span className="text-xs text-slate-500">= {c.quantite_base} unités</span>
                                {c.barcode && <span className="font-mono text-xs text-slate-400">{c.barcode}</span>}
                                <button
                                    onClick={() => supprimerConditionnement.mutate(c.id)}
                                    className="text-slate-300 transition hover:text-red-500"
                                >
                                    ✕
                                </button>
                            </span>
                        ))}
                        {(conditionnements ?? []).length === 0 && (
                            <span className="text-sm text-slate-400">
                                {t("Aucun colis : cet article se vend à l'unité.")}
                            </span>
                        )}
                    </div>
                </section>
            )}
        </div>
    );
}
